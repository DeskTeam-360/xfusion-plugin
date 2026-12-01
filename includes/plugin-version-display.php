<?php
/**
 * A version label an administrator can set, and a shortcode to show it anywhere (Elementor included).
 *
 *   Settings → FUSION Version       set the label (e.g. "2.4" or "2.4 beta"); empty = use the plugin version
 *   [xfusion_version]               the label (falls back to the plugin version)
 *   [xfusion_version source="plugin"]   always the plugin's own version (the code release, e.g. 1.3.0)
 *   [xfusion_version prefix="v"]    "v2.4"  (default prefix: none)
 *
 * In Elementor: add a Shortcode widget, or type the shortcode into a Text Editor / Heading widget.
 * With Elementor Pro, the Dynamic Tags "Shortcode" option works as well.
 *
 * The label is only for display. The plugin's real version (XFUSION_PLUGIN_VERSION) is set in
 * xfusion_plugin.php with each release and is what Laravel's System check compares; it cannot be
 * changed from the screen, so that check keeps telling the truth.
 *
 * @package XFusion
 */

defined('ABSPATH') || exit;

const XFUSION_DISPLAY_VERSION_OPTION = 'xfusion_display_version';

/** The label shown to visitors: the one an administrator set, else the plugin version. */
function xfusion_display_version(): string
{
    $label = trim((string) get_option(XFUSION_DISPLAY_VERSION_OPTION, ''));

    return $label !== '' ? $label : (defined('XFUSION_PLUGIN_VERSION') ? XFUSION_PLUGIN_VERSION : '');
}

add_shortcode('xfusion_version', function ($atts): string {
    $atts = shortcode_atts(['source' => 'label', 'prefix' => ''], $atts, 'xfusion_version');

    $version = $atts['source'] === 'plugin'
        ? (defined('XFUSION_PLUGIN_VERSION') ? XFUSION_PLUGIN_VERSION : '')
        : xfusion_display_version();

    return $version === '' ? '' : esc_html($atts['prefix'] . $version);
});

add_action('admin_init', function (): void {
    register_setting('xfusion_version_group', XFUSION_DISPLAY_VERSION_OPTION, [
        'type' => 'string',
        'sanitize_callback' => static fn ($value) => mb_substr(sanitize_text_field((string) $value), 0, 40),
        'default' => '',
    ]);
});

add_action('admin_menu', function (): void {
    add_options_page('FUSION Version', 'FUSION Version', 'manage_options', 'xfusion-version', 'xfusion_display_version_page');
});

function xfusion_display_version_page(): void
{
    if (! current_user_can('manage_options')) {
        wp_die('Not allowed.');
    }

    $plugin = defined('XFUSION_PLUGIN_VERSION') ? XFUSION_PLUGIN_VERSION : 'unknown';
    $label = (string) get_option(XFUSION_DISPLAY_VERSION_OPTION, '');

    echo '<div class="wrap"><h1>FUSION Version</h1>';
    echo '<p>Plugin version (the code release, set in <code>xfusion_plugin.php</code>): <strong>' . esc_html($plugin) . '</strong></p>';
    echo '<form method="post" action="options.php">';
    settings_fields('xfusion_version_group');
    echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="xfusion_display_version">Version label</label></th><td>';
    echo '<input type="text" id="xfusion_display_version" name="' . esc_attr(XFUSION_DISPLAY_VERSION_OPTION) . '" value="' . esc_attr($label) . '" class="regular-text" maxlength="40" placeholder="' . esc_attr($plugin) . '">';
    echo '<p class="description">Shown by the shortcode below. Leave empty to show the plugin version.</p>';
    echo '</td></tr></table>';
    submit_button();
    echo '</form>';

    echo '<h2>Use it in Elementor</h2>';
    echo '<p>Add a <em>Shortcode</em> widget (or type it into a Text Editor / Heading widget):</p>';
    echo '<p><code>[xfusion_version]</code> shows <strong>' . esc_html(xfusion_display_version()) . '</strong><br>';
    echo '<code>[xfusion_version prefix="v"]</code> shows <strong>v' . esc_html(xfusion_display_version()) . '</strong><br>';
    echo '<code>[xfusion_version source="plugin"]</code> always shows the plugin version, <strong>' . esc_html($plugin) . '</strong></p>';
    echo '</div>';
}
