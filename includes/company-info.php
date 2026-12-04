<?php
/**
 * AJAX action get_company_info — what the page script (company-detect.php) asks on every page load.
 *
 * It answers one of:
 *   - branding only (logo, QR, company link) for the fixed pages and for course-list pages;
 *   - a redirect (not signed in, no access, waiting time not over);
 *   - the entry to show again ("return") or its form id so the answers can be pre-filled.
 *
 * It used to be one 330-line function. Now: get_company_info() reads the request and picks the
 * path; each step below is small and answers through xfusion_company_info_respond(), which never
 * returns. The answers, their order and their keys are unchanged.
 *
 * @package XFusion
 */

defined('ABSPATH') || exit;

add_action('wp_ajax_get_company_info', 'get_company_info');
add_action('wp_ajax_nopriv_get_company_info', 'get_company_info', 1, 3);

function get_company_info()
{
    $url = isset($_POST['url']) ? sanitize_text_field(wp_unslash($_POST['url'])) : '';
    $userId = (int) get_current_user_id();

    $limit = xfusion_company_info_course_list_row($url);

    if ($limit === null) {
        // Not a course-list page: only the fixed branded pages get an answer, and only for signed-in people.
        if ($userId !== 0) {
            xfusion_company_info_plain_page($url, $userId);
        }

        xfusion_company_info_respond(['logo_url' => null, 'qrcode_url' => null, 'tools' => null]);
    }

    if ($userId === 0) {
        xfusion_company_info_login_redirect($limit);
    }

    xfusion_company_info_course_page($limit, $url, $userId);
}

/** Send the JSON answer and stop. Never returns. */
function xfusion_company_info_respond(array $payload): void
{
    wp_send_json_success($payload);
    wp_die();
}

/**
 * The course-list row of this page, or null. Match the exact URL and also the canonical page URL
 * after stripping a company slug (e.g. /dheas-company/quarterly-business-review/ →
 * /quarterly-business-review/); FUSION modules are registered in the course list without the
 * company slug, so renaming a company does not break branding.
 */
function xfusion_company_info_course_list_row(string $url): ?object
{
    global $wpdb;

    $candidates = function_exists('xfusion_course_list_url_candidates')
        ? xfusion_course_list_url_candidates($url)
        : [$url];
    if ($candidates === []) {
        return null;
    }

    $placeholders = implode(',', array_fill(0, count($candidates), '%s'));
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built from count().
    $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM wp_course_lists WHERE url IN ({$placeholders})", ...$candidates));

    return is_array($rows) && $rows !== [] ? $rows[0] : null;
}

/**
 * The pages that get the company branding and, with company subdomains on, live on the company's
 * subdomain. Single source of truth: xfusion_tenant_static_paths() (includes/tenant-routing.php).
 * The literal list is only a fallback if that file is not loaded.
 */
function xfusion_company_info_static_paths(int $userId): array
{
    if (function_exists('xfusion_tenant_static_paths')) {
        return xfusion_tenant_static_paths();
    }

    $user = get_userdata($userId);
    $login = $user ? str_replace(' ', '+', strtolower((string) $user->user_login)) : '';

    return [
        "/user/$login/",
        '/lms-home-screen/',
        '/topics/dependability/',
        '/account/',
        '/resources/resource-menu/',
        '/start-here/',
        '/individual-contributor/',
        '/leader/',
    ];
}

/** The company row of a person (logo / QR / link), or null. */
function xfusion_company_info_company_row(int $userId): ?object
{
    global $wpdb;

    $companyId = (int) get_user_meta($userId, 'company', true);
    $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM wp_companies WHERE id = %d', $companyId));

    // The id is unique; with a duplicate the last row won, as before.
    return is_array($rows) && $rows !== [] ? end($rows) : null;
}

/** A page outside the course list: branding for the fixed pages, nothing for any other page. */
function xfusion_company_info_plain_page(string $url, int $userId): void
{
    if (! in_array(parse_url($url, PHP_URL_PATH), xfusion_company_info_static_paths($userId), true)) {
        wp_die();
    }

    $company = xfusion_company_info_company_row($userId);
    xfusion_company_info_respond([
        'logo_url' => $company->logo_url ?? '',
        'qrcode_url' => $company->qrcode_url ?? '',
        'company_url' => $company->company_url ?? '',
    ]);
}

/** A course-list page opened while signed out: back to the home screen. */
function xfusion_company_info_login_redirect(object $limit): void
{
    $scheme = ! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https://' : 'http://';

    xfusion_company_info_respond([
        'url' => $scheme . $_SERVER['HTTP_HOST'] . '/lms-home-screen/',
        'status' => 'redirect',
        'message' => 'You need login ',
        'tools' => $limit->repeat_entry,
    ]);
}

/** Does this person's access list cover the course of the page? Administrators, editors and Super Admins always do. */
function xfusion_company_info_has_access(object $limit, array $roles, string $userRole, int $userId): bool
{
    if (in_array('administrator', $roles, true) || in_array('editor', $roles, true) || $userRole === 'Super Admin') {
        return true;
    }

    $access = strtolower(str_replace(' ', '-', (string) get_user_meta($userId, 'user_access', true)));
    $course = strtolower(str_replace(' ', '-', (string) $limit->course_title));
    $course = [
        'revitalize-resources' => 'revitalize',
        'transform-resources' => 'transform-resource',
        'sustain-resources' => 'sustain-resource',
    ][$course] ?? $course;

    // stripos() is false for "not found" and 0 for "found at the start": the start does not count (kept as it was).
    return (bool) stripos($access, $course);
}

/** A course-list page opened by a signed-in person. Always answers. */
function xfusion_company_info_course_page(object $limit, string $url, int $userId): void
{
    global $wpdb;

    $user = get_userdata($userId);
    $roles = $user ? (array) $user->roles : [];
    $userRole = (string) get_user_meta($userId, 'user_role', true);

    if (! xfusion_company_info_has_access($limit, $roles, $userRole, $userId)) {
        xfusion_company_info_respond([
            'url' => $limit->url_redirect,
            'status' => 'redirect',
            'message' => "You don't have access to this page",
            'access' => strtolower(str_replace(' ', '-', (string) get_user_meta($userId, 'user_access', true))),
            'access2' => $limit->course_title,
        ]);
    }

    $company = xfusion_company_info_company_row($userId);
    // company_url is not part of the answer on this path (the page then keeps its logo link as '#').
    $branding = [
        'logo_url' => ($company->logo_url ?? '') ?: null,
        'qrcode_url' => ($company->qrcode_url ?? '') ?: null,
        'company_url' => null,
    ];
    $tools = $limit->repeat_entry;
    $formId = (int) $limit->wp_gf_form_id;

    // Opening somebody else's entry (?dataId=…): an administrator, or a company admin for their own
    // company, following a progress link. The answer must carry the entry's form id so the page can
    // pre-fill it; the owner-only lookup below finds nothing for them, which left the form empty.
    $viewedId = function_exists('xfusion_requested_data_id') ? xfusion_requested_data_id() : 0;
    if ($viewedId > 0 && function_exists('xfusion_viewable_entry_for_form')) {
        $viewed = xfusion_viewable_entry_for_form($viewedId, $formId);
        if ($viewed !== null && (int) ($viewed['created_by'] ?? 0) !== $userId) {
            xfusion_company_info_respond($branding + ['form_id' => $formId, 'url_next' => $limit->url_next, 'tools' => $tools]);
        }
    }

    // The person's own entry for this form: show it again, or let the page pre-fill it.
    // Only an entry made in the company the person is in now counts as "done": someone who moved
    // company can fill the form again there (their old entry stays with the old company).
    $scope = function_exists('xfusion_entry_current_company_sql') ? xfusion_entry_current_company_sql('wp_gf_entry', $userId) : '1=1';
    $entry = $wpdb->get_row($wpdb->prepare(
        'SELECT id, form_id FROM wp_gf_entry WHERE form_id = %d AND created_by = %d AND status = %s',
        $formId,
        $userId,
        'active'
    ) . ' AND ' . $scope);
    if ($entry !== null) {
        $param = isset($_POST['param']) ? (string) $_POST['param'] : null;
        $opened = $param !== null && strpos($param, (string) $entry->id) !== false;

        if ($opened || $limit->repeat_entry == 1) {
            xfusion_company_info_respond($branding + ['form_id' => $entry->form_id, 'url_next' => $limit->url_next, 'tools' => $tools]);
        }

        xfusion_company_info_respond([
            'url' => $url . '?dataId=' . $entry->id . '&' . ($param ?? ''),
            'dataId' => $entry->id,
            'form_id' => $entry->form_id,
            'status' => 'return',
            'message' => "You've done the topic",
        ] + $branding + ['tools' => $tools, 'url_next' => $limit->url_next]);
    }

    // No entry yet: is the person allowed to start this topic?
    $keapTags = explode(';', (string) get_user_meta($userId, 'access_tags', true));
    $open = $branding + ['tools' => $tools];

    if ($limit->keap_tag == null || $limit->keap_tag == false || $limit->keap_tag == '') {
        xfusion_company_info_respond($open); // the topic needs no tag
    }
    if (in_array($limit->keap_tag, $keapTags)) {
        xfusion_company_info_respond($open); // the person has the tag
    }
    if (in_array('administrator', $roles, true) || $userRole === 'Super Admin') {
        xfusion_company_info_respond($open);
    }
    if (in_array($limit->keap_tag_parent, $keapTags)) {
        xfusion_company_info_respond([
            'url' => $limit->url_redirect,
            'status' => 'redirect',
            'message' => 'You need waiting ' . ($limit->delay + 5) . 'minutes from last submit',
            'tools' => $tools,
        ]);
    }

    xfusion_company_info_respond([
        'url' => $limit->url_redirect,
        'status' => 'redirect',
        'message' => "You don't have access to this page",
        'tools' => $tools,
    ]);
}
