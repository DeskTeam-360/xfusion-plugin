<?php
/**
 * Company sub-role from user meta `sub_role`.
 *
 * Seeing ARP, QBR, 1-on-1, IRR and ARR is open to every signed-in company
 * user. Adding or editing those records is limited to the company_owner
 * sub-role (and Super Admin, who already works across companies).
 * Dashboard pages follow the sub-role only:
 * company owner and executive open executive, leadership and lms-home-screen;
 * leadership opens leadership and lms-home-screen;
 * individual opens lms-home-screen.
 *
 * @package XFusion
 */

defined('ABSPATH') || exit;

const XFUSION_SUB_ROLE_META = 'sub_role';

/**
 * @return list<string>
 */
function xfusion_sub_role_slugs(): array
{
    return ['company_owner', 'executive', 'leadership', 'individual'];
}

function xfusion_sub_role(?int $userId = null): string
{
    $userId = $userId ?? get_current_user_id();
    if ($userId < 1) {
        return 'individual';
    }

    $raw = strtolower(trim((string) get_user_meta($userId, XFUSION_SUB_ROLE_META, true)));
    $raw = str_replace([' ', '-'], '_', $raw);
    $aliases = [
        'companyowner' => 'company_owner',
        'company_owner' => 'company_owner',
        'executive' => 'executive',
        'leadership' => 'leadership',
        'individual' => 'individual',
    ];

    return $aliases[$raw] ?? 'individual';
}

function xfusion_is_super_admin(?int $userId = null): bool
{
    if ($userId === null || $userId === get_current_user_id()) {
        return is_user_logged_in() && current_user_can('manage_options');
    }

    $user = get_userdata($userId);

    return $user instanceof WP_User && user_can($user, 'manage_options');
}

/** Company owner sub-role, or Super Admin. */
function xfusion_sub_role_can_edit_modules(?int $userId = null): bool
{
    if (xfusion_is_super_admin($userId)) {
        return true;
    }

    return xfusion_sub_role($userId) === 'company_owner';
}

function xfusion_sub_role_can_open_executive_dashboard(?int $userId = null): bool
{
    return in_array(xfusion_sub_role($userId), ['company_owner', 'executive'], true);
}

function xfusion_sub_role_can_open_leadership_dashboard(?int $userId = null): bool
{
    if (xfusion_sub_role_can_open_executive_dashboard($userId)) {
        return true;
    }

    return xfusion_sub_role($userId) === 'leadership';
}

function xfusion_sub_role_can_open_dashboard_path(string $path, ?int $userId = null): bool
{
    $path = trailingslashit('/' . ltrim($path, '/'));
    if ($path === '/executive-dashboard/') {
        return xfusion_sub_role_can_open_executive_dashboard($userId);
    }
    if ($path === '/leadership-dashboard/') {
        return xfusion_sub_role_can_open_leadership_dashboard($userId);
    }

    return false;
}

/**
 * Module writes that only the company owner (or Super Admin) may run.
 * 1-on-1 participant saves stay open: Laravel still limits those to the pair.
 *
 * @return list<string>
 */
function xfusion_sub_role_owner_write_actions(): array
{
    return [
        'xfarp_picker_create',
        'xfarp_plan_save',
        'xfarp_readiness_save',
        'xfarp_kpi_save',
        'xfarp_strategic_save',
        'xfarp_ai_review_generate',
        'xfarp_ai_review_save_context',
        'xfarp_publish_now',
        'xfarp_unpublish',
        'xfarp_publish_archive',
        'xfarp_refresh',
        'xfqbr_picker_create',
        'xfqbr_commitments_save',
        'xfqbr_discussion_notes_save',
        'xfqbr_decisions_save',
        'xfqbr_kpis_save',
        'xfqbr_evidence_generate',
        'xfqbr_assessment_generate',
        'xfqbr_assessment_save_context',
        'xfqbr_synthesis_generate',
        'xfqbr_publish_now',
        'xfqbr_archive_now',
        'xfqbr_refresh',
        'xfarr_picker_create',
        'xfarr_reflection_save',
        'xfarr_recommendations_save',
        'xfarr_assessment_generate',
        'xfarr_assessment_save_agreement',
        'xfarr_assessment_save_context',
        'xfarr_evidence_generate',
        'xfarr_synthesis_generate',
        'xfarr_publish',
        'xfarr_archive',
        'xfarr_refresh',
        'xfirr_picker_create',
        'xfirr_commitments_save',
        'xfirr_evidence_generate',
        'xfirr_assessment_generate',
        'xfirr_synthesis_generate',
        'xfirr_publish_now',
        'xfirr_refresh',
        'xfusion_oo_schedule',
        'xfusion_oo_schedule_for_employee',
        'xfusion_oo_delete_conversation',
    ];
}

add_action('admin_init', static function (): void {
    if (! wp_doing_ajax()) {
        return;
    }

    $action = isset($_REQUEST['action']) ? sanitize_key(wp_unslash((string) $_REQUEST['action'])) : '';
    if ($action === '' || ! in_array($action, xfusion_sub_role_owner_write_actions(), true)) {
        return;
    }

    if (! is_user_logged_in()) {
        return;
    }

    if (xfusion_sub_role_can_edit_modules()) {
        return;
    }

    wp_send_json([
        'success' => false,
        'message' => 'Only the company owner can add or edit this data.',
    ], 403);
}, 0);
