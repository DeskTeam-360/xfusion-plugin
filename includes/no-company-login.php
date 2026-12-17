<?php
/**
 * People who belong to no company cannot sign in. Super Admins (WordPress administrators) always can.
 *
 * Two hooks: `authenticate` refuses the password login with a message, and `init` ends a session
 * that exists anyway (signed in before this rule, removed from their company later, or signed in by
 * something that sets the cookie itself, such as the subdomain hand-off or a password reset form).
 *
 * @package XFusion
 */

defined('ABSPATH') || exit;

const XFUSION_NO_COMPANY_MESSAGE = 'Your account is not linked to an organization, so you cannot sign in. Please contact your administrator.';

/** May this person be signed in as far as the company rule goes? */
function xfusion_login_has_company_or_is_admin(WP_User $user): bool
{
    if (user_can($user, 'manage_options')) {
        return true;
    }

    global $wpdb;
    $companyId = (int) get_user_meta($user->ID, 'company', true);
    $found = $wpdb->get_var($wpdb->prepare(
        'SELECT id FROM wp_companies WHERE id = %d OR user_id = %d LIMIT 1',
        $companyId,
        (int) $user->ID
    ));

    if ($found === null && $wpdb->last_error !== '') {
        return true; // a database error must not lock everybody out
    }

    return $found !== null;
}

// After WordPress has checked the password (20), so the message is only shown to the account's owner.
add_filter('authenticate', function ($user) {
    if ($user instanceof WP_User && ! xfusion_login_has_company_or_is_admin($user)) {
        return new WP_Error('xfusion_no_company', XFUSION_NO_COMPANY_MESSAGE);
    }

    return $user;
}, 99);

add_action('init', function () {
    if (! is_user_logged_in() || (defined('WP_CLI') && WP_CLI) || wp_doing_cron()) {
        return;
    }
    // An administrator looking at the site as this person (User Switching) stays in.
    if (function_exists('current_user_switched') && current_user_switched()) {
        return;
    }
    if (xfusion_login_has_company_or_is_admin(wp_get_current_user())) {
        return;
    }

    wp_logout();
    if (wp_doing_ajax() || (isset($_SERVER['REQUEST_URI']) && strpos((string) $_SERVER['REQUEST_URI'], '/wp-json/') !== false)) {
        return;
    }
    wp_safe_redirect(add_query_arg('xfusion_no_company', '1', wp_login_url()));
    exit;
}, 20);

// Ultimate Member's login form turns every authentication error into "Password is incorrect".
// Put our message back, and only when the password really is right.
add_action('um_submit_form_errors_hook_login', function ($args) {
    if (! function_exists('UM') || ! isset(UM()->form()->errors['user_password'])) {
        return;
    }
    $login = '';
    foreach (['username', 'user_login', 'user_email'] as $key) {
        if (! empty($args[$key]) && is_string($args[$key])) {
            $login = trim(wp_unslash($args[$key]));
            break;
        }
    }
    if ($login === '' || empty($args['user_password'])) {
        return;
    }
    $user = is_email($login) ? get_user_by('email', $login) : false;
    $user = $user ?: get_user_by('login', $login);
    if (! $user || ! wp_check_password($args['user_password'], $user->user_pass, $user->ID)) {
        return;
    }
    if (! xfusion_login_has_company_or_is_admin($user)) {
        UM()->form()->errors['user_password'] = XFUSION_NO_COMPANY_MESSAGE;
    }
}, 999);

add_filter('login_message', function ($message) {
    if (isset($_GET['xfusion_no_company'])) {
        $message .= '<div id="login_error">' . esc_html(XFUSION_NO_COMPANY_MESSAGE) . '</div>';
    }

    return $message;
});
