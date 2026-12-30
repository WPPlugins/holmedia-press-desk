<?php
/**
 * Plugin Name: holMedia Press Desk
 * Description: Create professional press rooms, manage press releases and client approvals, and connect your WordPress newsroom to ChatGPT.
 * Version: 1.0.2
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Author: holMedia
 * Author URI: https://hol.media/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: holmedia-press-desk
 */
if (!defined('ABSPATH')) exit;

const HMPD_VERSION = '1.0.2';
define('HMPD_FILE', __FILE__);
define('HMPD_DIR', plugin_dir_path(__FILE__));

/** Press Desk replaces these plugins and reuses their data; they must never run together. */
const HMPD_LEGACY_PLUGINS = [
    'holmedia-pressroom/holmedia-pressroom.php',
    'holmedia-press-center-experience/holmedia-press-center-experience.php',
    'holpress-media-package/holpress-media-package.php',
];

function hmpd_active_legacy_plugins(): array {
    $active = (array) get_option('active_plugins', []);
    if (is_multisite()) $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
    return array_values(array_intersect(HMPD_LEGACY_PLUGINS, $active));
}

register_activation_hook(__FILE__, static function () {
    if (hmpd_active_legacy_plugins()) {
        wp_die(
            esc_html__('Deactivate holMedia Press Room, holMedia Press Center Experience and holPress Media Package before activating holMedia Press Desk. Press Desk uses their existing releases, approvals and media without migration.', 'holmedia-press-desk'),
            esc_html__('Press Desk activation stopped', 'holmedia-press-desk'),
            ['back_link' => true]
        );
    }
    require_once HMPD_DIR . 'includes/platform.php';
    require_once HMPD_DIR . 'includes/legacy-compat.php';
    require_once HMPD_DIR . 'includes/publication-policy.php';
    require_once HMPD_DIR . 'includes/private-storage.php';
    require_once HMPD_DIR . 'includes/content-migration.php';
    hmpd_activate();
});

if (hmpd_active_legacy_plugins()) {
    add_action('admin_notices', static function () {
        if (!current_user_can('activate_plugins')) return;
        echo '<div class="notice notice-error"><p>' . esc_html__('holMedia Press Desk is paused because one of the plugins it replaces is still active. Deactivate holMedia Press Room, holMedia Press Center Experience and holPress Media Package. No data is changed.', 'holmedia-press-desk') . '</p></div>';
    });
    return;
}

require_once HMPD_DIR . 'includes/platform.php';
require_once HMPD_DIR . 'includes/legacy-compat.php';
require_once HMPD_DIR . 'includes/publication-policy.php';
require_once HMPD_DIR . 'includes/private-storage.php';
require_once HMPD_DIR . 'includes/content-migration.php';
require_once HMPD_DIR . 'includes/remediation.php';
require_once HMPD_DIR . 'includes/settings.php';
require_once HMPD_DIR . 'modules/core/press-room.php';
require_once HMPD_DIR . 'modules/core/editorial-review.php';
require_once HMPD_DIR . 'modules/core/newsroom.php';
require_once HMPD_DIR . 'modules/experience/press-center.php';
require_once HMPD_DIR . 'modules/media/media-package.php';
require_once HMPD_DIR . 'includes/public-templates.php';
require_once HMPD_DIR . 'includes/room-branding.php';
require_once HMPD_DIR . 'modules/connect/connect.php';
require_once HMPD_DIR . 'includes/cli.php';
