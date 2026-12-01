<?php
/**
 * After Gravity Forms submission: look up wp_course_lists by wp_gf_form_id,
 * then mark the linked LearnDash topic (lms_topic_id) complete for the user.
 *
 * Replaces a hardcoded form_id → lesson_id map: mapping lives in Laravel admin (course list + LMS topic).
 *
 * @package XFusion
 */

defined('ABSPATH') || exit;

add_action('gform_after_submission', 'xfusion_gform_after_submission_mark_ld_topic_from_course_list', 10, 2);

/**
 * Every submitted form tells Laravel (/api/next-course), whatever happens to the LearnDash topic.
 * Laravel then refreshes that person's course progress from their form entries. This used to be
 * called only when this function had just marked a topic complete, so a form with no LMS topic
 * mapped, a topic that was already complete, or a failed mark-complete never reached Laravel and
 * the progress stayed out of date until someone pressed "Refresh Progress".
 *
 * @param array<string, mixed> $entry
 * @param array<string, mixed> $form
 */
function xfusion_gform_after_submission_mark_ld_topic_from_course_list(array $entry, array $form): void
{
    try {
        xfusion_mark_ld_topic_for_submission($entry, $form);
    } finally {
        $entry_id = isset($entry['id']) ? (int) $entry['id'] : 0;
        $user_id = (int) ($entry['created_by'] ?? 0) ?: get_current_user_id();
        if ($entry_id > 0 && $user_id > 0) {
            xfusion_post_next_course_api($entry_id);
        }
    }
}

/**
 * Marks the LearnDash topic linked to the form (wp_course_lists.lms_topic_id) complete, if there is one.
 *
 * @param array<string, mixed> $entry
 * @param array<string, mixed> $form
 */
function xfusion_mark_ld_topic_for_submission(array $entry, array $form): void
{
    if (!isset($form['id'])) {
        return;
    }

    $form_id = (int) $form['id'];
    if ($form_id < 1) {
        return;
    }

    global $wpdb;

    /** @see App\Models\CourseList — table name matches Laravel */
    $row = $wpdb->get_row(
        $wpdb->prepare(
            'SELECT lms_topic_id FROM wp_course_lists WHERE wp_gf_form_id = %d AND lms_topic_id IS NOT NULL AND lms_topic_id > 0 ORDER BY id ASC LIMIT 1',
            $form_id
        ),
        ARRAY_A
    );

    if (!$row || empty($row['lms_topic_id'])) {
        return;
    }

    $topic_id = (int) $row['lms_topic_id'];
    if ($topic_id < 1) {
        return;
    }

    $user_id = get_current_user_id();
    if ($user_id < 1 && !empty($entry['created_by'])) {
        $user_id = (int) $entry['created_by'];
    }

    if ($user_id < 1) {
        return;
    }

    if (!function_exists('learndash_process_mark_complete')) {
        return;
    }

    if (function_exists('learndash_is_topic_complete') && learndash_is_topic_complete($user_id, $topic_id)) {
        return;
    }

    learndash_process_mark_complete($user_id, $topic_id);
}

/**
 * Admin Laravel untuk /api/next-course: sandbox WP → admin.sandbox, produksi WP → admin (tanpa sandbox).
 * Fallback: XFUSION_LARAVEL_API_BASE jika host tidak dikenali.
 */
function xfusion_next_course_admin_base_url(): string
{
    $host = wp_parse_url(home_url('/'), PHP_URL_HOST);
    $host = $host ? strtolower((string) $host) : '';
    $host = (string) preg_replace('/^www\./', '', $host);

    if ($host !== '' && str_contains($host, 'sandbox.xperiencefusion.com')) {
        return 'https://admin.sandbox.xperiencefusion.com';
    }

    if ($host !== '' && str_ends_with($host, 'xperiencefusion.com') && !str_contains($host, 'sandbox')) {
        return 'https://admin.xperiencefusion.com';
    }

    if (defined('XFUSION_LARAVEL_API_BASE') && XFUSION_LARAVEL_API_BASE !== '') {
        return rtrim((string) XFUSION_LARAVEL_API_BASE, '/');
    }

    return 'https://admin.sandbox.xperiencefusion.com';
}

/**
 * Memanggil Laravel /api/next-course setelah topic LearnDash ditandai selesai (sinkronisasi keap/progress).
 *
 * @param int $entry_id Gravity Forms entry ID (mis. ?entry_id=2938).
 */
function xfusion_post_next_course_api(int $entry_id): void
{
    if ($entry_id < 1 || !function_exists('wp_remote_post')) {
        return;
    }

    $base = xfusion_next_course_admin_base_url();

    $url = $base . '/api/next-course?entry_id=' . $entry_id;

    $args = [
        'timeout' => 20,
        'sslverify' => true,
        'blocking' => true,
        'headers' => [
            'Accept' => 'application/json',
        ],
        'body' => [
            'entry_id' => $entry_id,
        ],
    ];

    if (defined('XFUSION_API_BEARER_TOKEN') && XFUSION_API_BEARER_TOKEN !== '') {
        $args['headers']['Authorization'] = 'Bearer ' . XFUSION_API_BEARER_TOKEN;
    }

    $response = wp_remote_post($url, $args);

    // Leave a trace in the PHP error log, so "progress not detected" can be told apart:
    // WordPress never reached Laravel (error / non-200) versus Laravel ran but found no topic.
    if (is_wp_error($response)) {
        error_log('[xfusion] next-course entry ' . $entry_id . ' failed: ' . $response->get_error_message());
        xfusion_next_course_record($entry_id, false, 0, '', $response->get_error_message());

        return;
    }

    $code = (int) wp_remote_retrieve_response_code($response);
    $body = (string) wp_remote_retrieve_body($response);
    if ($code !== 200) {
        error_log('[xfusion] next-course entry ' . $entry_id . ' answered HTTP ' . $code . ': ' . substr($body, 0, 300));
    }

    $json = json_decode($body, true);
    $message = is_array($json) && isset($json['message']) ? (string) $json['message'] : substr(wp_strip_all_tags($body), 0, 200);
    $ok = $code === 200 && is_array($json) && ($json['status'] ?? '') === 'success';
    xfusion_next_course_record($entry_id, $ok, $code, is_array($json) ? (string) ($json['topic'] ?? '') : '', $message);
}

const XFUSION_NEXT_COURSE_LOG_OPTION = 'xfusion_next_course_log';
const XFUSION_NEXT_COURSE_LOG_MAX = 100;

/**
 * Remember how the last next-course calls went (newest first, 100 kept), so the FUSION Overview can
 * list the form submissions whose progress was not recorded. A new call for the same entry replaces
 * the older line, so a retry that works clears the problem.
 */
function xfusion_next_course_record(int $entry_id, bool $ok, int $http, string $topic, string $message): void
{
    global $wpdb;
    $entry = $wpdb->get_row(
        $wpdb->prepare("SELECT created_by, form_id FROM {$wpdb->prefix}gf_entry WHERE id = %d", $entry_id),
        ARRAY_A
    );

    $log = get_option(XFUSION_NEXT_COURSE_LOG_OPTION, []);
    $log = is_array($log) ? $log : [];
    $log = array_values(array_filter($log, static fn ($row) => (int) ($row['entry_id'] ?? 0) !== $entry_id));
    array_unshift($log, [
        'entry_id' => $entry_id,
        'user_id' => (int) ($entry['created_by'] ?? 0),
        'form_id' => (int) ($entry['form_id'] ?? 0),
        'time' => time(),
        'ok' => $ok,
        'http' => $http,
        'topic' => $topic,
        'message' => mb_substr($message, 0, 200),
    ]);

    // autoload off: this is read only on the overview page.
    update_option(XFUSION_NEXT_COURSE_LOG_OPTION, array_slice($log, 0, XFUSION_NEXT_COURSE_LOG_MAX), false);
}

/**
 * Calls from the kept log that need a look: those that failed (WordPress could not reach Laravel, or
 * Laravel answered with an error), and those that worked but found no topic for the form (progress
 * for that submission could not be recorded).
 *
 * @return list<array<string, mixed>>
 */
function xfusion_next_course_problems(): array
{
    $log = get_option(XFUSION_NEXT_COURSE_LOG_OPTION, []);

    return is_array($log)
        ? array_values(array_filter($log, static fn ($row) => empty($row['ok']) || ($row['topic'] ?? '') === 'topic_missing'))
        : [];
}
