<?php
/**
 * [fusion_executive_dashboard] and [fusion_leadership_dashboard].
 *
 * Everything shown is read from what the system already records: counts and statuses, plus the AI
 * syntheses already stored by the QBR and 1-on-1 wizards (see intelligence.php). Nothing is
 * generated on page load and no sample text is shown.
 *
 * Who sees what:
 *   - Executive: WordPress administrators, and people whose user_role is Company Admin or Super Admin,
 *     for the company they are in now. Only WordPress administrators can pick another company, and
 *     only on the main domain: on a company's subdomain the company is the one in the address.
 *   - Leadership: the same people (they can pick any leader of the company), and anyone who leads a
 *     1-on-1 pair in their company (they see their own pairs only).
 *
 * @package XFusion
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/data.php';
require_once __DIR__ . '/intelligence.php';

function xfd_paths(): array
{
    return ['/executive-dashboard/', '/leadership-dashboard/'];
}

// With company subdomains on, the dashboards are company pages: they stay on <company>.<base>, and
// the main domain sends people who have a company there, same path and query (administrators exempt).
add_filter('xfusion_tenant_page_allowed', static function ($allowed, $url = '') {
    $path = trailingslashit('/' . ltrim((string) wp_parse_url((string) $url, PHP_URL_PATH), '/'));

    return $allowed || in_array($path, xfd_paths(), true);
}, 10, 2);

/** The company subdomain label this person must use for the dashboards, '' when no such rule applies. */
function xfd_required_slug(int $companyId): string
{
    if (! function_exists('xfusion_tenant_enabled') || ! xfusion_tenant_enabled()
        || ! function_exists('xfusion_sso_ready') || ! xfusion_sso_ready()
        || ! function_exists('xfusion_company_slug_by_id') || current_user_can('manage_options')) {
        return '';
    }
    $slug = (string) xfusion_company_slug_by_id($companyId);

    return $slug !== '' && xfusion_tenant_label_valid($slug) ? $slug : '';
}

// Someone signed in on another company's subdomain is sent to their own.
add_action('template_redirect', static function (): void {
    if (! is_user_logged_in() || ! function_exists('xfusion_current_company_id')) {
        return;
    }
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    if (! in_array(trailingslashit((string) wp_parse_url($uri, PHP_URL_PATH)), xfd_paths(), true)) {
        return;
    }
    $slug = xfd_required_slug((int) xfusion_current_company_id(get_current_user_id()));
    if ($slug === '' || ! xfusion_tenant_on_company_host() || xfusion_tenant_slug_from_host() === $slug) {
        return;
    }
    wp_safe_redirect(xfusion_tenant_url($slug, $uri));
    exit;
}, 1);

/**
 * @return array{error:string}|array{user:int,admin:bool,executive:bool,company:int,company_name:string,period:array}
 */
function xfd_context(): array
{
    global $wpdb;

    $uid = (int) get_current_user_id();
    if ($uid < 1) {
        return ['error' => 'Please sign in to see this dashboard.'];
    }

    $admin = current_user_can('manage_options');
    $role = trim((string) get_user_meta($uid, 'user_role', true));
    $executive = $admin || in_array($role, ['Company Admin', 'Super Admin'], true);

    $company = function_exists('xfusion_current_company_id') ? (int) xfusion_current_company_id($uid) : (int) get_user_meta($uid, 'company', true);
    $onCompanyHost = function_exists('xfusion_tenant_on_company_host') && xfusion_tenant_on_company_host();
    if ($admin && $onCompanyHost) {
        // On a company's subdomain the address decides the company; no picker, ?xfd_company is ignored.
        $hostCompany = xfusion_company_by_slug(xfusion_tenant_slug_from_host());
        $company = $hostCompany !== null ? (int) $hostCompany['id'] : 0;
    } elseif ($admin && isset($_GET['xfd_company'])) {
        $company = absint($_GET['xfd_company']);
    }
    if ($company < 1) {
        return ['error' => 'Your account is not linked to an organization yet.'];
    }

    $slug = xfd_required_slug($company);
    if ($slug !== '' && xfusion_tenant_slug_from_host() !== $slug) {
        return ['error' => "This dashboard is available on your organization's address: " . xfusion_tenant_url($slug, '/')];
    }

    $name = $wpdb->get_var($wpdb->prepare("SELECT title FROM {$wpdb->prefix}companies WHERE id = %d", $company));
    if ($name === null) {
        return ['error' => 'This organization could not be found.'];
    }

    // Only quarters with data can be shown; anything else falls back to the newest one that has some.
    $options = xfd_period_options($company);
    $asked = isset($_GET['xfd_period']) ? sanitize_text_field(wp_unslash($_GET['xfd_period'])) : '';
    $period = array_column($options, null, 'key')[$asked] ?? $options[0];

    return [
        'user' => $uid,
        'admin' => $admin,
        'picker' => $admin && ! $onCompanyHost,
        'executive' => $executive,
        'company' => $company,
        'company_name' => (string) $name,
        'period' => $period,
    ];
}

function xfd_person_name(int $userId): string
{
    $u = $userId > 0 ? get_userdata($userId) : false;
    if (! $u) {
        return 'Former user';
    }
    $full = trim($u->first_name . ' ' . $u->last_name);

    return $full !== '' ? $full : (string) $u->display_name;
}

function xfd_date(?string $value): string
{
    $t = $value ? strtotime($value) : false;

    return $t ? gmdate('M j, Y', $t) : '—';
}

function xfd_status_label(string $status): string
{
    return [
        'not_started' => 'Not started',
        'open' => 'Open',
        'in_progress' => 'In progress',
        'done' => 'Completed',
        'at_risk' => 'At risk',
    ][$status] ?? ucfirst(str_replace('_', ' ', $status));
}

require_once __DIR__ . '/view.php';
