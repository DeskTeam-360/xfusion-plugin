<?php
/**
 * Lets Laravel know which plugin version is installed on this WordPress site.
 *
 * The version only exists in this plugin's PHP; Laravel's Admin > System check reads the two options
 * below from the shared database (wp_options) and compares them with the version it expects.
 * Written only when the version changes (an update, a rollback), so it costs one cached option read.
 *
 *   xfusion_plugin_version        e.g. "1.3.0"
 *   xfusion_plugin_version_since  unix time the current version was first seen
 *
 * @package XFusion
 */

defined('ABSPATH') || exit;

add_action('init', function (): void {
    if (! defined('XFUSION_PLUGIN_VERSION')) {
        return;
    }

    if (get_option('xfusion_plugin_version', '') !== XFUSION_PLUGIN_VERSION) {
        update_option('xfusion_plugin_version', XFUSION_PLUGIN_VERSION, true);
        update_option('xfusion_plugin_version_since', time(), true);
    }
}, 1);
