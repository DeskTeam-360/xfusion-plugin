<?php
/**
 * Password hashing (portable phpass) kept from the old setup.
 *
 * Do not change without a plan for existing hashes.
 *
 * Moved here unchanged from xfusion_plugin.php.
 *
 * @package XFusion
 */

defined('ABSPATH') || exit;

add_filter("wp_hash_password", "custom_wp_hash_password", 10, 2);

function custom_wp_hash_password($password, $user_id = null)
{
    require_once ABSPATH . WPINC . "/class-phpass.php";
    $wp_hasher = new PasswordHash(8, true);
    return $wp_hasher->HashPassword(trim($password));
}

if (!function_exists("wp_hash_password")) {
    function wp_hash_password($password)
    {
        require_once ABSPATH . WPINC . "/class-phpass.php";
        $hasher = new PasswordHash(8, true); // 8 adalah strength, true untuk portable
        return $hasher->HashPassword(trim($password));
    }
}

if (!function_exists("wp_check_password")) {
    function wp_check_password($password, $hash, $user_id = "")
    {
        require_once ABSPATH . WPINC . "/class-phpass.php";
        $hasher = new PasswordHash(8, true);
        $check = $hasher->CheckPassword($password, $hash);

        return apply_filters(
            "check_password",
            $check,
            $password,
            $hash,
            $user_id
        );
    }
}
