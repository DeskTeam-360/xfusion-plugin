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

/** Is the membership history table there? (Created by Laravel's database/sql/wp_xfusion_company_memberships.sql.) */
function xfusion_memberships_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        global $wpdb;
        $table = $wpdb->prefix . 'xfusion_company_memberships';
        $ready = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table;
    }

    return $ready;
}

/** The company a person is in now: their open stay in the history, else their company today; 0 = none. */
function xfusion_current_company_id(int $user_id): int
{
    if ($user_id < 1) {
        return 0;
    }
    if (xfusion_memberships_ready()) {
        global $wpdb;
        $id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT company_id FROM {$wpdb->prefix}xfusion_company_memberships WHERE user_id = %d AND left_at IS NULL ORDER BY joined_at DESC LIMIT 1",
            $user_id
        ));
        if ($id > 0) {
            return $id;
        }
    }

    return xfusion_entry_company_for_user($user_id);
}

/**
 * SQL condition that keeps only the entries of the company the person is in now, for a query on
 * wp_gf_entry (named $alias in that query). A person who moved company starts afresh there: their
 * entries from the old company stay with it and no longer count as "done" here.
 * Returns '1=1' (no limit) without the history table or for a person in no company.
 */
function xfusion_entry_current_company_sql(string $alias, int $user_id): string
{
    $company_id = xfusion_memberships_ready() ? xfusion_current_company_id($user_id) : 0;
    if ($company_id < 1) {
        return '1=1';
    }

    global $wpdb;
    $p = $wpdb->prefix;

    return $wpdb->prepare(
        "( EXISTS (SELECT 1 FROM {$p}gf_entry_meta xcm WHERE xcm.entry_id = {$alias}.id AND xcm.meta_key = %s AND xcm.meta_value = %s)
           OR ( NOT EXISTS (SELECT 1 FROM {$p}gf_entry_meta xcm2 WHERE xcm2.entry_id = {$alias}.id AND xcm2.meta_key = %s)
                AND EXISTS (SELECT 1 FROM {$p}xfusion_company_memberships xm
                            WHERE xm.user_id = {$alias}.created_by AND xm.company_id = %d
                              AND {$alias}.date_created >= xm.joined_at
                              AND (xm.left_at IS NULL OR {$alias}.date_created < xm.left_at)) ) )",
        XFUSION_ENTRY_COMPANY_META,
        (string) $company_id,
        XFUSION_ENTRY_COMPANY_META,
        $company_id
    );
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
