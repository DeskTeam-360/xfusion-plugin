<?php
/**
 * Switch off WordPress search on the home page only.
 *
 * Front end only; wp-admin and other pages keep their search.
 *
 * Moved here unchanged from xfusion_plugin.php.
 *
 * @package XFusion
 */

defined('ABSPATH') || exit;

// Disable WordPress search hanya di homepage frontend
function disable_wp_search_homepage($query)
{
    // Hanya jalan di frontend, bukan wp-admin
    if (
        !is_admin() &&
        $query->is_main_query() &&
        is_search() &&
        is_front_page()
    ) {
        $query->is_search = false;
        $query->set("s", false);

        // Redirect ke homepage
        wp_redirect(home_url());
        exit();
    }
}
add_action("pre_get_posts", "disable_wp_search_homepage");

// Optional: sembunyikan form search hanya di homepage
function disable_search_form_homepage($form)
{
    if (is_front_page()) {
        return "";
    }
    return $form;
}
add_filter("get_search_form", "disable_search_form_homepage");
