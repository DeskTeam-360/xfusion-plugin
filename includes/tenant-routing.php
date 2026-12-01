<?php
/**
 * Subdomain model — the WordPress hooks (see tenant-host.php for the idea and
 * for how to switch it on). Every hook returns at once when
 * XFUSION_TENANT_BASE_DOMAIN is not defined, so nothing changes until then.
 *
 * What it does, in short:
 *  - a company subdomain is "the same WordPress" seen as that company;
 *  - sign-in happens on the main domain only; a one-time token (wp-sso.php)
 *    starts the session on the company subdomain — cookies are not shared;
 *  - on a company subdomain wp-admin and wp-login.php go back to the main
 *    domain (admin-ajax.php stays, the pages need it), URLs WordPress builds
 *    for the site stay on the subdomain, and pages are not cached.
 *
 * @package XFusion
 */

defined('ABSPATH') || exit;

/** True when this request is on a valid company subdomain. */
function xfusion_tenant_on_company_host(): bool
{
    return xfusion_tenant_enabled() && xfusion_tenant_slug_from_host() !== '';
}

/** Absolute URL of the current request on the current host. */
function xfusion_tenant_current_url(): string
{
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    if ($uri === '' || $uri[0] !== '/') {
        $uri = '/';
    }

    return xfusion_tenant_scheme() . '://' . xfusion_tenant_current_host() . $uri;
}

/** Where people land on their company subdomain when nothing more specific was asked. */
function xfusion_tenant_landing_path(): string
{
    return (string) apply_filters('xfusion_tenant_landing_path', '/resources/resource-menu/');
}

/**
 * The URL that signs $user in on their company subdomain and lands on the page
 * they were heading to. '' when it does not apply (model off, no secret, an
 * administrator with nothing specific requested, or no company) — the caller
 * then keeps WordPress's normal redirect.
 *
 * @param string $requested absolute URL (or path) the person asked for, '' if none
 */
function xfusion_tenant_login_target($user, string $requested): string
{
    if (! xfusion_tenant_enabled() || ! xfusion_sso_ready() || ! ($user instanceof WP_User) || ! $user->exists()) {
        return '';
    }

    $parts = $requested !== '' ? wp_parse_url($requested) : [];
    $parts = is_array($parts) ? $parts : [];
    $reqHost = strtolower((string) ($parts['host'] ?? ''));
    $reqPath = '/' . ltrim((string) ($parts['path'] ?? ''), '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    $isAdmin = user_can($user, 'manage_options');

    // 1. They were heading to a company subdomain: take them there if they may.
    $slug = $reqHost !== '' ? xfusion_tenant_slug_from_host($reqHost) : '';
    $path = $reqPath;
    if ($slug !== '') {
        $company = xfusion_company_by_slug($slug);
        if ($company === null || ! ($isAdmin || xfusion_user_belongs_to_company((int) $user->ID, $company['id']))) {
            $slug = '';
        }
    }

    // 2. Otherwise their own company (administrators keep WordPress's normal redirect).
    if ($slug === '') {
        if ($isAdmin) {
            return '';
        }
        $slug = xfusion_company_slug_by_id(xfusion_wp_user_linked_company_id((int) $user->ID));
        if ($slug === '' || ! xfusion_tenant_label_valid($slug)) {
            return '';
        }

        // A page of the main site (not admin/login/files) keeps its path; anything else lands on the menu.
        $onMain = $reqHost === '' || $reqHost === xfusion_tenant_main_host();
        $keep = $onMain && ! preg_match('#^/(?:wp-admin|wp-login\.php|wp-json|wp-content|wp-includes)(?:/|$|\?)#', $reqPath) && $reqPath !== '/';
        $path = $keep ? $reqPath : xfusion_tenant_landing_path();
    }

    $token = xfusion_sso_make_token((int) $user->ID, $path);
    if ($token === '') {
        return '';
    }

    return xfusion_tenant_url($slug, '/') . '?xf_sso=' . rawurlencode($token);
}

// ---- Sign-in redirects (WordPress login and Ultimate Member) ----

add_filter('login_redirect', function ($redirectTo, $requested, $user) {
    $target = xfusion_tenant_login_target($user, (string) $requested);

    return $target !== '' ? $target : $redirectTo;
}, 20, 3);

// Ultimate Member computes its own redirect: apply_filters('um_login_redirect_url', $url, $user_id).
// It does not hand us the page that was asked for, but the login form posts back to the URL that
// still carries ?redirect_to=<company subdomain URL>, so read it from the request. Without this a
// successful login ended on UM's own page (wp-admin for administrators) instead of the subdomain.
add_filter('um_login_redirect_url', function ($url, $userId = 0) {
    $requested = isset($_REQUEST['redirect_to']) ? esc_url_raw(wp_unslash((string) $_REQUEST['redirect_to'])) : '';
    $target = xfusion_tenant_login_target(get_userdata((int) $userId), $requested);

    return $target !== '' ? $target : $url;
}, 20, 2);

// Someone already signed in on the main domain opens a login page with
// ?redirect_to=<company subdomain URL> (a company page found nobody signed in there, or "Open in
// WordPress" from the Laravel admin): hand the session over straight away instead of showing the
// form. Two entry points: wp-login.php (login_init) and any front-end page, which covers the
// Ultimate Member login page (/login/) — UM would otherwise bounce a signed-in visitor elsewhere.
function xfusion_tenant_maybe_handoff(): void
{
    if (! xfusion_tenant_enabled() || xfusion_tenant_on_company_host() || ! is_user_logged_in()) {
        return;
    }
    if (isset($_REQUEST['action']) && $_REQUEST['action'] !== 'login') {
        return; // logout, lostpassword, ...
    }

    $requested = isset($_GET['redirect_to']) ? esc_url_raw(wp_unslash((string) $_GET['redirect_to'])) : '';
    $host = (string) wp_parse_url($requested, PHP_URL_HOST);
    if ($requested === '' || xfusion_tenant_slug_from_host($host) === '') {
        return;
    }

    $target = xfusion_tenant_login_target(wp_get_current_user(), $requested);
    if ($target !== '') {
        wp_safe_redirect($target);
        exit;
    }
}
add_action('login_init', 'xfusion_tenant_maybe_handoff', 1);
add_action('template_redirect', 'xfusion_tenant_maybe_handoff', 0);

// wp_safe_redirect() only goes to allowed hosts. WordPress treats the host of home_url() as "this
// site" — and on a company subdomain our home_url filter makes that the subdomain, so the MAIN
// host (central login, wp-login.php) would count as foreign and every redirect to it would be
// swapped for wp-admin. Allow the main host explicitly, and every valid company subdomain.
add_filter('allowed_redirect_hosts', function ($hosts, $host = '') {
    if (! xfusion_tenant_enabled()) {
        return $hosts;
    }

    $main = xfusion_tenant_main_host();
    if ($main !== '') {
        $hosts[] = $main;
    }
    if (xfusion_tenant_slug_from_host((string) $host) !== '') {
        $hosts[] = (string) $host;
    }

    return $hosts;
}, 10, 2);

// ---- Keep the site on the subdomain it was opened on ----

// URLs WordPress builds for the site (menus, permalinks, our own links) stay on the company host.
add_filter('home_url', function ($url) {
    if (! xfusion_tenant_on_company_host()) {
        return $url;
    }
    $host = wp_parse_url((string) $url, PHP_URL_HOST);

    return (is_string($host) && strtolower($host) === xfusion_tenant_main_host())
        ? xfusion_tenant_replace_host((string) $url, xfusion_tenant_current_host())
        : $url;
}, 10, 1);

// The pages call admin-ajax.php: same origin, so the company session cookie is sent.
add_filter('admin_url', function ($url, $path = '') {
    if (! xfusion_tenant_on_company_host() || ! preg_match('#^(?:admin-ajax|admin-post)\.php#', (string) $path)) {
        return $url;
    }

    return xfusion_tenant_replace_host((string) $url, xfusion_tenant_current_host());
}, 10, 2);

// Logging out on a company host ends the session of that host, then returns to the main login.
add_filter('logout_url', function ($url) {
    return xfusion_tenant_on_company_host() ? xfusion_tenant_replace_host((string) $url, xfusion_tenant_current_host()) : $url;
}, 10, 1);

add_filter('logout_redirect', function ($redirectTo, $requested = '') {
    if (! xfusion_tenant_on_company_host()) {
        return $redirectTo;
    }

    return add_query_arg('loggedout', 'true', xfusion_main_url('/wp-login.php'));
}, 10, 2);

// wp-login.php and wp-admin live on the main domain only (administrators never hold a session here).
add_action('init', function (): void {
    if (! xfusion_tenant_on_company_host()) {
        return;
    }

    global $pagenow;
    $isLogout = $pagenow === 'wp-login.php' && ($_REQUEST['action'] ?? '') === 'logout';
    $isAjax = (function_exists('wp_doing_ajax') && wp_doing_ajax()) || in_array($pagenow, ['admin-ajax.php', 'admin-post.php'], true);

    if (($pagenow === 'wp-login.php' && ! $isLogout) || (is_admin() && ! $isAjax)) {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        wp_redirect(esc_url_raw(xfusion_main_url($uri)), 302);
        exit;
    }
}, 0);

// WordPress "corrects" any host that is not the site's own back to it — not for company hosts.
add_filter('redirect_canonical', function ($redirect) {
    return xfusion_tenant_on_company_host() ? false : $redirect;
}, 5, 1);

// Company pages show per-person data: never let a page cache store them.
add_action('send_headers', function (): void {
    if (xfusion_tenant_on_company_host()) {
        if (! defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        nocache_headers();
        header('Vary: Host', false);
    }
});

// ---- Which pages belong on a company subdomain ----

/**
 * Pages that always stay on a company subdomain although they are not rows in
 * wp_course_lists: the paths get_company_info() (xfusion_plugin.php) already
 * brands with the company logo. Keep in step with $arrayLinks there.
 *
 * @return list<string>
 */
function xfusion_tenant_static_paths(): array
{
    $paths = [
        '/lms-home-screen/',
        '/topics/dependability/',
        '/account/',
        '/resources/resource-menu/',
        '/start-here/',
        '/individual-contributor/',
        '/leader/',
    ];

    $user = wp_get_current_user();
    if ($user instanceof WP_User && $user->exists()) {
        $paths[] = '/user/' . str_replace(' ', '+', strtolower((string) $user->user_login)) . '/';
    }

    return $paths;
}

/** Is this URL (without query) a row of the course list (wp_course_lists.url)? Fails open if the table cannot be read. */
function xfusion_tenant_url_in_course_list(string $url): bool
{
    global $wpdb;

    $candidates = function_exists('xfusion_course_list_url_candidates') ? xfusion_course_list_url_candidates($url) : [$url];
    foreach ($candidates as $candidate) {
        // Stored with or without the trailing slash.
        $candidates[] = rtrim($candidate, '/');
        $candidates[] = rtrim($candidate, '/') . '/';
    }
    $candidates = array_values(array_unique($candidates));

    $placeholders = implode(',', array_fill(0, count($candidates), '%s'));
    $table = $wpdb->prefix . 'course_lists';
    $suppress = $wpdb->suppress_errors(true);
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table from $wpdb->prefix, placeholders from count().
    $count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE url IN ({$placeholders})", ...$candidates));
    $failed = (string) $wpdb->last_error !== '';
    $wpdb->suppress_errors($suppress);

    return $failed ? true : (int) $count > 0;
}

/**
 * Is the page being requested one of the "company pages" — a row of the course list,
 * a FUSION module page, or one of the branded paths? Works on any host.
 *
 * @param string $path request path starting with "/"
 * @param string $url  same page as an absolute URL without query (used for the course-list lookup)
 */
function xfusion_tenant_is_company_page(string $path, string $url): bool
{
    $isCompanyPage = in_array($path, xfusion_tenant_static_paths(), true);

    if (! $isCompanyPage && is_page() && function_exists('xfusion_company_route_modules')) {
        $page = get_queried_object();
        $isCompanyPage = $page instanceof WP_Post && in_array($page->post_name, array_values(xfusion_company_route_modules()), true);
    }

    if (! $isCompanyPage) {
        $isCompanyPage = xfusion_tenant_url_in_course_list($url);
    }

    return (bool) apply_filters('xfusion_tenant_page_allowed', $isCompanyPage, $url);
}

/**
 * On a company subdomain only company pages stay; everything else — blog,
 * marketing, unlisted pages — goes back to the main domain. Always true off a
 * company host.
 */
function xfusion_tenant_page_allowed_on_company_host(): bool
{
    if (! xfusion_tenant_on_company_host()) {
        return true;
    }

    $path = '/' . ltrim((string) wp_parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH), '/');

    return xfusion_tenant_is_company_page($path, xfusion_tenant_scheme() . '://' . xfusion_tenant_current_host() . $path);
}

/**
 * The other half of the rule: a company page opened on the MAIN domain by someone
 * who has a company goes to that company's subdomain (signed in there by the
 * one-time token), same path and query. Administrators are exempt — they browse
 * every company from the main domain. Returns '' when it does not apply.
 */
function xfusion_tenant_main_domain_redirect(): string
{
    if (! xfusion_tenant_enabled() || xfusion_tenant_on_company_host() || ! is_user_logged_in() || current_user_can('manage_options')) {
        return '';
    }

    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    $path = '/' . ltrim((string) wp_parse_url($uri, PHP_URL_PATH), '/');
    if ($path === '/' || ! xfusion_tenant_is_company_page($path, xfusion_main_url($path))) {
        return '';
    }

    return xfusion_tenant_login_target(wp_get_current_user(), xfusion_main_url($uri));
}

// ---- Status panel (Tools → FUSION Schema Check) ----

/** What the subdomain model needs, and whether it is there. Read-only HTML for wp-admin. */
function xfusion_tenant_status_html(): string
{
    global $wpdb;

    $on = xfusion_tenant_enabled();
    $secret = xfusion_sso_ready();
    $currentHost = xfusion_tenant_current_host();
    $hostSlug = $on ? xfusion_tenant_slug_from_host($currentHost) : '';
    $company = $hostSlug !== '' && function_exists('xfusion_company_by_slug') ? xfusion_company_by_slug($hostSlug) : null;
    $user = wp_get_current_user();
    $isAdmin = $user instanceof WP_User && user_can($user, 'manage_options');

    $suppress = $wpdb->suppress_errors(true);
    $listCount = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}course_lists");
    $wpdb->suppress_errors($suppress);

    $yes = static fn (string $t): string => '<span style="color:#067647;font-weight:600">' . esc_html($t) . '</span>';
    $no = static fn (string $t): string => '<span style="color:#b42318;font-weight:600">' . esc_html($t) . '</span>';

    $rows = [
        ['Company subdomains', $on ? $yes('ON') : $no('OFF') . ' — define XFUSION_TENANT_BASE_DOMAIN in wp-config.php'],
        ['Base domain', $on ? '<code>' . esc_html(xfusion_tenant_base_domain()) . '</code>' : '—'],
        ['Main site host', '<code>' . esc_html(xfusion_tenant_main_host()) . '</code>'],
        ['One-time sign-in secret (XFUSION_SSO_SECRET)', $secret ? $yes('set') : $no('MISSING') . ($on ? ' — without it nobody is handed over to a company subdomain' : '')],
        ['COOKIE_DOMAIN', defined('COOKIE_DOMAIN') && COOKIE_DOMAIN ? $no('defined: ' . (string) COOKIE_DOMAIN) . ' — remove it; sessions must stay per host' : $yes('not defined (correct)')],
        ['This request', '<code>' . esc_html($currentHost) . '</code> — ' . ($hostSlug !== '' ? ($company ? 'company host of <strong>' . esc_html($company['title']) . '</strong>' : $no('company host, but no company has that custom URL')) : 'main site')],
        ['You', $isAdmin ? 'WordPress administrator — exempt from the main-domain → subdomain redirect, may open every company' : 'regular user'],
        ['Pages kept on the subdomain', count(xfusion_tenant_static_paths()) . ' branded paths + the 5 FUSION module pages + ' . ($listCount === null ? $no('course list unreadable') : (int) $listCount . ' course list rows')],
    ];

    $html = '<h2>Company subdomains</h2><table class="widefat striped" style="max-width:1000px"><tbody>';
    foreach ($rows as $row) {
        $html .= '<tr><th style="width:36%">' . esc_html($row[0]) . '</th><td>' . $row[1] . '</td></tr>';
    }
    $html .= '</tbody></table>';

    if ($on && ! $secret) {
        $html .= '<div class="notice notice-error inline"><p><strong>Company subdomains are on but the sign-in secret is missing.</strong> '
            . 'People are not redirected between the main domain and company subdomains until XFUSION_SSO_SECRET '
            . '(same value as WP_SSO_SECRET in Laravel) is defined in wp-config.php.</p></div>';
    }

    return $html;
}

// ---- Assets (CSS, JS, fonts, uploads) come from the host the page was opened on ----

/**
 * WordPress builds asset URLs from the site's own address (the main domain). On a company
 * subdomain that makes every stylesheet, script and font a cross-origin request, and browsers
 * refuse cross-origin fonts unless the server sends an Access-Control-Allow-Origin header. The
 * files are the same ones (every subdomain points at this WordPress folder), so serve them from
 * the current host instead: same origin, no header needed, and the fonts a stylesheet refers to
 * follow it automatically.
 */
function xfusion_tenant_localize_asset_url($url)
{
    if (! is_string($url) || $url === '' || ! xfusion_tenant_on_company_host()) {
        return $url;
    }

    $host = wp_parse_url($url, PHP_URL_HOST);
    if (! is_string($host) || strtolower($host) !== xfusion_tenant_main_host()) {
        return $url;
    }

    return xfusion_tenant_replace_host($url, xfusion_tenant_current_host());
}

foreach (['style_loader_src', 'script_loader_src', 'content_url', 'plugins_url', 'includes_url', 'theme_root_uri', 'template_directory_uri', 'stylesheet_directory_uri'] as $xfusionAssetFilter) {
    add_filter($xfusionAssetFilter, 'xfusion_tenant_localize_asset_url', 20, 1);
}
unset($xfusionAssetFilter);

// Uploads (Elementor's generated CSS, media): wp_upload_dir() carries the base address.
add_filter('upload_dir', function ($dirs) {
    if (is_array($dirs)) {
        foreach (['url', 'baseurl'] as $key) {
            if (isset($dirs[$key])) {
                $dirs[$key] = xfusion_tenant_localize_asset_url($dirs[$key]);
            }
        }
    }

    return $dirs;
}, 20, 1);

/**
 * No WordPress admin bar (the black bar at the top) on a company's subdomain: visitors and company
 * people should see the company's site, not WordPress tooling. Administrators still have it on the
 * main domain. Show it on subdomains too with add_filter('xfusion_show_admin_bar_on_company_host', '__return_true').
 */
add_filter('show_admin_bar', static function ($show) {
    if (function_exists('xfusion_tenant_on_company_host') && xfusion_tenant_on_company_host()
        && ! apply_filters('xfusion_show_admin_bar_on_company_host', false)) {
        return false;
    }

    return $show;
}, 99);
