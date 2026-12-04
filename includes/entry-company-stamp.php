<?php
/**
 * Stamp every new Gravity Forms entry with the company its author belongs to when submitting it
 * (entry meta `xfusion_company_id`).
 *
 * Why: a person can move to another company. Their entries stay where they were made: the old company
 * keeps counting them, the new company does not see them. Laravel's company reports read this stamp;
 * entries from before it existed are placed by the membership history (wp_xfusion_company_memberships).
 * Nothing about the entry itself changes, and nothing is ever moved or deleted.
 *
 * @package XFusion
 */

defined('ABSPATH') || exit;

const XFUSION_ENTRY_COMPANY_META = 'xfusion_company_id';

/** The company a person is in now: user meta `company`, else their row in wp_company_employees; 0 = none. */
function xfusion_entry_company_for_user(int $user_id): int
{
    if ($user_id < 1) {
        return 0;
    }

    $company = (int) get_user_meta($user_id, 'company', true);
    if ($company > 0) {
        return $company;
    }

    global $wpdb;

    return (int) $wpdb->get_var($wpdb->prepare(
        "SELECT company_id FROM {$wpdb->prefix}company_employees WHERE user_id = %d ORDER BY id DESC LIMIT 1",
        $user_id
    ));
}

add_action('gform_entry_created', static function ($entry, $form): void {
    if (! function_exists('gform_update_meta') || ! is_array($entry) || empty($entry['id'])) {
        return;
    }

    $user_id = (int) ($entry['created_by'] ?? 0) ?: get_current_user_id();
    $company_id = xfusion_entry_company_for_user((int) $user_id);
    if ($company_id < 1) {
        return; // no company (for example an administrator): nothing to stamp
    }

    gform_update_meta((int) $entry['id'], XFUSION_ENTRY_COMPANY_META, (string) $company_id, (int) ($form['id'] ?? 0));
}, 5, 2);
