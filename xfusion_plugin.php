<?php

/**
 * Plugin Name: Xperience Fusion  Plugin
 * Description: Plugin for Xperience Fusion.
 * Version: 1.3.0
 * Author: Deskteam360
 * Requires at least: 6.0
 * Requires PHP: 8.0
 */

defined('ABSPATH') || exit;

/** Keep in step with the Version header above and CHANGELOG.md. */
if (!defined('XFUSION_PLUGIN_VERSION')) {
    define('XFUSION_PLUGIN_VERSION', '1.3.0');
}

if (!defined('XFUSION_PLUGIN_DIR')) {
    define('XFUSION_PLUGIN_DIR', plugin_dir_path(__FILE__));
}

require_once XFUSION_PLUGIN_DIR . 'includes/load.php';

// This file only defines the constants and loads includes/load.php. What used to be here lives in
// includes/: company-detect.php (page script), company-info.php (get_company_info AJAX),
// password-hashing.php, search-homepage.php, leadership-checkbox-shortcode.php.
