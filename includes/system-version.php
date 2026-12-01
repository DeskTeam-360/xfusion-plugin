<?php
/**
 * The FUSION *system* version: one number an administrator sets by hand to track what is live
 * (the whole system: WordPress + Laravel + AI service), not the plugin's code version.
 *
 *   Settings → FUSION System Version    set it (e.g. "2.4" or "2.4-beta"); the date of the change is kept automatically
 *   [xfusion_system_version]            the number
 *   [xfusion_system_version prefix="v"]     "v2.4"
 *   [xfusion_system_version date="1"]       "2.4 (2026-12-02)"
 *
 * In Elementor: add a Shortcode widget, or type the shortcode into a Text Editor / Heading widget.
 * With Elementor Pro, the Dynamic Tags "Shortcode" option works as well.
 *
 * Laravel's Admin > System check reads the same two options from wp_options and shows them, so both
 * sides always show the same system version. (The plugin's own code version, XFUSION_PLUGIN_VERSION,
 * is separate and is set in xfusion_plugin.php.)
 *
 *   xfusion_system_version          the label, e.g. "2.4"
 *   xfusion_system_version_updated  unix time it was last changed
 *
 * @package XFusion
 */

defined('ABSPATH') || exit;

const XFUSION_SYSTEM_VERSION_OPTION = 'xfusion_system_version';
const XFUSION_SYSTEM_VERSION_UPDATED_OPTION = 'xfusion_system_version_updated';

/** The system version an administrator set ('' when none). */
function xfusion_system_version(): string
{
    return trim((string) get_option(XFUSION_SYSTEM_VERSION_OPTION, ''));
}

add_shortcode('xfusion_system_version', function ($atts): string {
    $atts = shortcode_atts(['prefix' => '', 'date' => ''], $atts, 'xfusion_system_version');

    $version = xfusion_system_version();
    if ($version === '') {
        return '';
    }

    $text = $atts['prefix'] . $version;
    $updated = (int) get_option(XFUSION_SYSTEM_VERSION_UPDATED_OPTION, 0);
    if ($atts['date'] !== '' && $atts['date'] !== '0' && $updated > 0) {
        $text .= ' (' . wp_date('Y-m-d', $updated) . ')';
    }

    return esc_html($text);
});

add_action('admin_init', function (): void {
    register_setting('xfusion_system_version_group', XFUSION_SYSTEM_VERSION_OPTION, [
        'type' => 'string',
        'sanitize_callback' => static fn ($value) => mb_substr(sanitize_text_field((string) $value), 0, 40),
        'default' => '',
    ]);
});

// Remember when the number changed (saved from the screen below, or by any other update of the option).
add_filter('pre_update_option_' . XFUSION_SYSTEM_VERSION_OPTION, function ($new, $old) {
    if ((string) $new !== (string) $old) {
        update_option(XFUSION_SYSTEM_VERSION_UPDATED_OPTION, time(), true);
    }

    return $new;
}, 10, 2);

add_action('admin_menu', function (): void {
    add_options_page('FUSION System Version', 'FUSION System Version', 'manage_options', 'xfusion-system-version', 'xfusion_system_version_page');
});

function xfusion_system_version_page(): void
{
    if (! current_user_can('manage_options')) {
        wp_die('Not allowed.');
    }

    $version = xfusion_system_version();
    $updated = (int) get_option(XFUSION_SYSTEM_VERSION_UPDATED_OPTION, 0);

    echo '<div class="wrap"><h1>FUSION System Version</h1>';
    echo '<p>The version of the whole FUSION system (WordPress, Laravel and the AI service) that you track by hand. '
        . 'It is not the plugin version' . (defined('XFUSION_PLUGIN_VERSION') ? ' (' . esc_html(XFUSION_PLUGIN_VERSION) . ')' : '') . '. '
        . 'Laravel\'s Admin &rsaquo; System check shows the same number.</p>';
    echo '<form method="post" action="options.php">';
    settings_fields('xfusion_system_version_group');
    echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="xfusion_system_version">System version</label></th><td>';
    echo '<input type="text" id="xfusion_system_version" name="' . esc_attr(XFUSION_SYSTEM_VERSION_OPTION) . '" value="' . esc_attr($version) . '" class="regular-text" maxlength="40" placeholder="e.g. 2.4">';
    echo '<p class="description">' . ($updated > 0 ? 'Last changed ' . esc_html(wp_date('Y-m-d H:i', $updated)) . '.' : 'Not set yet.') . '</p>';
    echo '</td></tr></table>';
    submit_button();
    echo '</form>';

    echo '<h2>Use it in Elementor</h2>';
    echo '<p>Add a <em>Shortcode</em> widget (or type it into a Text Editor / Heading widget):</p>';
    echo '<p><code>[xfusion_system_version]</code> shows <strong>' . esc_html($version !== '' ? $version : '(nothing until you set it)') . '</strong><br>';
    echo '<code>[xfusion_system_version prefix="v"]</code> shows <strong>' . esc_html($version !== '' ? 'v' . $version : '—') . '</strong><br>';
    echo '<code>[xfusion_system_version date="1"]</code> adds the date of the last change</p>';
    echo '</div>';
}
