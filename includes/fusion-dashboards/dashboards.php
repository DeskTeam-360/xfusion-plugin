<?php
/**
 * [fusion_executive_dashboard] and [fusion_leadership_dashboard].
 *
 * Everything shown is read from what the system already records: counts and statuses, plus the AI
 * syntheses already stored by the QBR and 1-on-1 wizards (see intelligence.php). Nothing is
 * generated on page load and no sample text is shown.
 *
 * Who sees what:
 *   - Company owner and executive sub-roles can open /executive-dashboard/, /leadership-dashboard/
 *     and /lms-home-screen/.
 *   - Leadership sub-role can open /leadership-dashboard/ and /lms-home-screen/.
 *   - Individual sub-role can open /lms-home-screen/ among those three pages.
 *   - These three URLs follow the sub-role only. WordPress role does not open a dashboard.
 *   - With company subdomains on, both pages live on the company address, the same way as
 *     /annual-readiness-plan/: https://<company>.<base>/executive-dashboard/. Someone who may
 *     open a dashboard and uses the main-domain URL is signed in on that company host.
 *     On a company's subdomain the company is the one in the address.
 *     Company owner and executive can pick any leader.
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

/** Super Admin from the admin user form: WordPress administrator (manage_options). */
function xfd_is_super_admin(): bool
{
    return function_exists('xfusion_is_super_admin')
        ? xfusion_is_super_admin()
        : (is_user_logged_in() && current_user_can('manage_options'));
}

function xfd_request_dashboard_path(): string
{
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    $path = trailingslashit('/' . ltrim((string) wp_parse_url($uri, PHP_URL_PATH), '/'));
    foreach (xfd_paths() as $dashboardPath) {
        if ($path === $dashboardPath || str_ends_with($path, $dashboardPath)) {
            return $dashboardPath;
        }
    }

    return '';
}

function xfd_can_open_dashboard(string $path): bool
{
    return function_exists('xfusion_sub_role_can_open_dashboard_path')
        && xfusion_sub_role_can_open_dashboard_path($path);
}

function xfd_can_open_current_dashboard(): bool
{
    $path = xfd_request_dashboard_path();

    return $path !== '' && xfd_can_open_dashboard($path);
}

/** Dashboard paths this signed-in person may not open. */
function xfd_blocked_paths(): array
{
    $blocked = [];
    foreach (xfd_paths() as $path) {
        if (! function_exists('xfusion_sub_role_can_open_dashboard_path')
            || ! xfusion_sub_role_can_open_dashboard_path($path)) {
            $blocked[] = $path;
        }
    }

    return $blocked;
}

function xfd_request_is_dashboard(): bool
{
    return xfd_request_dashboard_path() !== '';
}

/** Valid company subdomain label for $companyId, or '' when it cannot be used as a host. */
function xfd_valid_company_slug(int $companyId): string
{
    if ($companyId < 1 || ! function_exists('xfusion_company_slug_by_id') || ! function_exists('xfusion_tenant_label_valid')) {
        return '';
    }
    $slug = (string) xfusion_company_slug_by_id($companyId);

    return $slug !== '' && xfusion_tenant_label_valid($slug) ? $slug : '';
}

/**
 * Company slug the dashboards should use: the host when already on a company subdomain, otherwise
 * ?xfd_company, the Super Admin's own company, or the first company that has a usable slug.
 */
function xfd_request_company_slug(): string
{
    if (function_exists('xfusion_tenant_on_company_host') && xfusion_tenant_on_company_host()
        && function_exists('xfusion_company_by_slug')) {
        $hostCompany = xfusion_company_by_slug((string) xfusion_tenant_slug_from_host());
        if ($hostCompany !== null) {
            return (string) $hostCompany['slug'];
        }
    }

    if (isset($_GET['xfd_company'])) {
        $fromQuery = xfd_valid_company_slug(absint($_GET['xfd_company']));
        if ($fromQuery !== '') {
            return $fromQuery;
        }
    }

    if (is_user_logged_in() && function_exists('xfusion_current_company_id')) {
        $own = xfd_valid_company_slug((int) xfusion_current_company_id(get_current_user_id()));
        if ($own !== '') {
            return $own;
        }
    }

    global $wpdb;
    $firstId = (int) $wpdb->get_var(
        "SELECT id FROM {$wpdb->prefix}companies WHERE slug IS NOT NULL AND slug <> '' ORDER BY title ASC LIMIT 1"
    );

    return xfd_valid_company_slug($firstId);
}

/**
 * With company subdomains on, someone who may open /executive-dashboard/ or
 * /leadership-dashboard/ and uses the main domain is handed over to the company address, same
 * path and query, the same way /annual-readiness-plan/ already works for company pages.
 */
function xfd_maybe_redirect_to_company_host(): void
{
    if (! function_exists('xfusion_tenant_enabled') || ! xfusion_tenant_enabled()
        || ! function_exists('xfusion_sso_ready') || ! xfusion_sso_ready()
        || ! function_exists('xfusion_tenant_on_company_host')
        || xfusion_tenant_on_company_host()
        || ! function_exists('xfusion_tenant_url')) {
        return;
    }

    $slug = xfd_request_company_slug();
    if ($slug === '') {
        return;
    }

    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    $path = trailingslashit('/' . ltrim((string) wp_parse_url($uri, PHP_URL_PATH), '/'));
    $query = [];
    $rawQuery = (string) wp_parse_url($uri, PHP_URL_QUERY);
    if ($rawQuery !== '') {
        parse_str($rawQuery, $query);
        unset($query['xfd_company']);
    }
    $target = xfusion_tenant_url($slug, $path . ($query !== [] ? '?' . http_build_query($query) : ''));

    $handoff = '';
    if (function_exists('xfusion_tenant_login_target') && is_user_logged_in()) {
        $handoff = xfusion_tenant_login_target(wp_get_current_user(), $target);
    }

    wp_safe_redirect($handoff !== '' ? $handoff : $target, 302);
    exit;
}

add_action('template_redirect', static function (): void {
    if (! xfd_request_is_dashboard()) {
        return;
    }
    if (! defined('DONOTCACHEPAGE')) {
        define('DONOTCACHEPAGE', true);
    }
    nocache_headers();
    do_action('litespeed_control_set_nocache', 'fusion dashboard access');

    if (! is_user_logged_in()) {
        $back = function_exists('xfusion_tenant_on_company_host') && xfusion_tenant_on_company_host() && function_exists('xfusion_tenant_current_url')
            ? xfusion_tenant_current_url()
            : home_url(add_query_arg([]));
        wp_safe_redirect(wp_login_url($back));
        exit;
    }

    if (xfd_can_open_current_dashboard()) {
        xfd_maybe_redirect_to_company_host();

        return;
    }

    wp_die(
        'This dashboard is not available for your sub-role.',
        'Dashboard unavailable',
        ['response' => 403]
    );
}, 0);

/**
 * Menu path for a nav item, with a trailing slash, or '' when it has no URL.
 */
function xfd_menu_item_path(object $item): string
{
    $url = (string) ($item->url ?? '');
    if ($url === '' || $url === '#') {
        return '';
    }
    $path = wp_parse_url($url, PHP_URL_PATH);

    return is_string($path) ? trailingslashit('/' . ltrim($path, '/')) : '';
}

/** Dashboard path this menu item points at, or '' when it is not a dashboard link. */
function xfd_menu_item_dashboard_path(object $item): string
{
    $path = xfd_menu_item_path($item);
    $url = strtolower((string) ($item->url ?? ''));
    $title = strtolower(trim(wp_strip_all_tags((string) ($item->title ?? ''))));

    foreach (xfd_paths() as $dashboardPath) {
        $slug = trim($dashboardPath, '/');
        if ($path === $dashboardPath || str_ends_with($path, $dashboardPath) || str_contains($url, $slug)) {
            return $dashboardPath;
        }
    }

    if (str_contains($title, 'executive dashboard')) {
        return '/executive-dashboard/';
    }
    if (str_contains($title, 'leadership dashboard')) {
        return '/leadership-dashboard/';
    }

    return '';
}

// Late, so this runs after the menu widget marks parents as having children.
add_filter('wp_nav_menu_objects', static function ($items) {
    if (! is_array($items)) {
        return $items;
    }
    $blocked = xfd_blocked_paths();
    if ($blocked === []) {
        return $items;
    }
    $kept = [];
    foreach ($items as $item) {
        $dashboardPath = xfd_menu_item_dashboard_path($item);
        if ($dashboardPath !== '' && in_array($dashboardPath, $blocked, true)) {
            continue;
        }
        $kept[] = $item;
    }

    $parentsWithChildren = [];
    foreach ($kept as $item) {
        $parent = (int) ($item->menu_item_parent ?? 0);
        if ($parent > 0) {
            $parentsWithChildren[$parent] = true;
        }
    }
    foreach ($kept as $item) {
        if (! empty($parentsWithChildren[(int) $item->ID])) {
            continue;
        }
        // No submenu left (the dashboards were the only children): drop the dropdown marker
        // Elementor uses to print the .sub-arrow icon.
        $item->classes = array_values(array_diff((array) ($item->classes ?? []), ['menu-item-has-children']));
    }

    return $kept;
}, 100);

// Dashboard menu items point at the company address, not the main domain.
add_filter('wp_nav_menu_objects', static function ($items) {
    if (! is_array($items)
        || ! function_exists('xfusion_tenant_enabled') || ! xfusion_tenant_enabled()
        || ! function_exists('xfusion_tenant_url')) {
        return $items;
    }
    $slug = xfd_request_company_slug();
    if ($slug === '') {
        return $items;
    }
    foreach ($items as $item) {
        $dashboardPath = xfd_menu_item_dashboard_path($item);
        if ($dashboardPath !== '' && xfd_can_open_dashboard($dashboardPath)) {
            $item->url = xfusion_tenant_url($slug, $dashboardPath);
        }
    }

    return $items;
}, 101);

add_action('wp_head', static function (): void {
    $blocked = xfd_blocked_paths();
    if ($blocked === []) {
        return;
    }
    $css = 'li.menu-item:not(:has(ul>li))>.sub-arrow,li.menu-item:not(:has(ul>li))>a>.sub-arrow{display:none!important}';
    foreach ($blocked as $path) {
        $slug = trim($path, '/');
        $css .= 'li:has(> a[href*="' . esc_attr($slug) . '"]){display:none!important}';
    }
    // Elementor SmartMenus injects .sub-arrow on any item it still treats as a dropdown.
    echo '<style id="xfd-hide-empty-sub-arrow">' . $css . '</style>';
}, 100);

// Logged-in menus differ by sub-role, so a cached page must not reuse another person's menu.
add_action('template_redirect', static function (): void {
    if (! is_user_logged_in() || is_admin()) {
        return;
    }
    if (! defined('DONOTCACHEPAGE')) {
        define('DONOTCACHEPAGE', true);
    }
    nocache_headers();
}, 0);

add_action('wp_footer', static function (): void {
    $blocked = xfd_blocked_paths();
    if ($blocked === []) {
        return;
    }
    $blockedJson = wp_json_encode(array_fill_keys($blocked, 1));
    echo '<script id="xfd-hide-empty-sub-arrow">';
    echo '(function () {';
    echo 'var blocked = ' . $blockedJson . ';';
    echo <<<'JS'
  function pathOf(href) {
    try {
      var path = new URL(href, window.location.origin).pathname;
      if (path.charAt(0) !== "/") path = "/" + path;
      if (path.slice(-1) !== "/") path += "/";
      return path;
    } catch (e) {
      return "";
    }
  }
  function isBlocked(path) {
    if (blocked[path]) return true;
    for (var key in blocked) {
      if (path.length > key.length && path.slice(-key.length) === key) return true;
    }
    return false;
  }
  function clean() {
    document.querySelectorAll("a[href]").forEach(function (link) {
      var path = pathOf(link.href);
      var text = (link.textContent || "").toLowerCase();
      var blockedLink = isBlocked(path)
        || (blocked["/executive-dashboard/"] && text.indexOf("executive dashboard") !== -1)
        || (blocked["/leadership-dashboard/"] && text.indexOf("leadership dashboard") !== -1);
      if (!blockedLink) return;
      var item = link.closest("li") || link;
      item.remove();
    });
    document.querySelectorAll(".sub-arrow").forEach(function (arrow) {
      var item = arrow.closest("li");
      if (!item || item.querySelector("ul li")) return;
      arrow.remove();
      item.classList.remove("menu-item-has-children");
      item.querySelectorAll(":scope > ul").forEach(function (list) {
        if (!list.querySelector("li")) list.remove();
      });
    });
  }
  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", clean);
  } else {
    clean();
  }
  window.addEventListener("load", clean);
})();
JS;
    echo '</script>';
}, 100);

// With company subdomains on, the dashboards are company pages: they stay on <company>.<base>.
// People who may open a dashboard are handed over from the main domain by xfd_maybe_redirect_to_company_host().
add_filter('xfusion_tenant_page_allowed', static function ($allowed, $url = '') {
    $path = trailingslashit('/' . ltrim((string) wp_parse_url((string) $url, PHP_URL_PATH), '/'));
    foreach (xfd_paths() as $dashboardPath) {
        if ($path === $dashboardPath || str_ends_with($path, $dashboardPath)) {
            return true;
        }
    }

    return $allowed;
}, 10, 2);

/** The company subdomain label this person must use for the dashboards, '' when no such rule applies. */
function xfd_required_slug(int $companyId): string
{
    if (! function_exists('xfusion_tenant_enabled') || ! xfusion_tenant_enabled()
        || ! function_exists('xfusion_sso_ready') || ! xfusion_sso_ready()
        || ! function_exists('xfusion_company_slug_by_id')) {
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
    if (! xfd_request_is_dashboard()) {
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
function xfd_context(string $dashboardPath = ''): array
{
    global $wpdb;

    $uid = (int) get_current_user_id();
    $path = $dashboardPath !== '' ? trailingslashit('/' . ltrim($dashboardPath, '/')) : xfd_request_dashboard_path();
    if ($path === '' || ! xfd_can_open_dashboard($path)) {
        return ['error' => 'This dashboard is not available for your sub-role.'];
    }

    $isAdmin = xfd_is_super_admin();
    $company = function_exists('xfusion_current_company_id') ? (int) xfusion_current_company_id($uid) : (int) get_user_meta($uid, 'company', true);
    $onCompanyHost = function_exists('xfusion_tenant_on_company_host') && xfusion_tenant_on_company_host();
    if ($onCompanyHost) {
        // On a company's subdomain the address decides the company; ?xfd_company is ignored.
        // The Super Admin picker still shows, and changing it opens that company's subdomain.
        $hostCompany = xfusion_company_by_slug(xfusion_tenant_slug_from_host());
        $company = $hostCompany !== null ? (int) $hostCompany['id'] : 0;
    } elseif ($isAdmin && isset($_GET['xfd_company'])) {
        $company = absint($_GET['xfd_company']);
    }
    // A Super Admin does not have to belong to a company. Open the first one so the picker can switch.
    if ($company < 1 && $isAdmin && ! $onCompanyHost) {
        $company = (int) $wpdb->get_var("SELECT id FROM {$wpdb->prefix}companies ORDER BY title ASC LIMIT 1");
    }
    if ($company < 1) {
        return ['error' => 'No organization is available yet.'];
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

    $subRole = function_exists('xfusion_sub_role') ? xfusion_sub_role($uid) : 'individual';

    return [
        'user' => $uid,
        'admin' => $isAdmin,
        'picker' => $isAdmin,
        'executive' => in_array($subRole, ['company_owner', 'executive'], true),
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
