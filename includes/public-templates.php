<?php
if (!defined('ABSPATH')) exit;

function hmpd_newsroom_home_url(): string {
    if (hmpd_setting('newsroom_home')) return home_url('/');
    $archive = get_post_type_archive_link('hmpd_release');
    return $archive ?: home_url('/');
}

function hmpd_public_view(): string {
    if (!hmpd_enabled() || !hmpd_setting('public_newsroom')) return '';
    if (is_singular('hmpd_release')) return 'release';
    if (is_tax('hmpd_client')) return 'client';
    if (is_post_type_archive('hmpd_release')) return 'archive';
    if (is_front_page() && hmpd_setting('newsroom_home')) return 'home';
    return '';
}

/** Site profiles that ship their own public templates return false. */
function hmpd_use_generic_templates(): bool {
    return (bool) apply_filters('hmpd_use_generic_templates', true);
}

add_filter('template_include', static function ($template) {
    if (!hmpd_use_generic_templates()) return $template;
    $view = hmpd_public_view();
    if ($view === '') return $template;
    $ours = HMPD_DIR . 'templates/newsroom.php';
    return is_readable($ours) ? $ours : $template;
}, 20);

add_action('wp_enqueue_scripts', static function () {
    if (!hmpd_use_generic_templates() || hmpd_public_view() === '') return;
    wp_enqueue_style('hmpd-pressroom', hmpd_asset_url('core/pressroom.css'), [], HMPD_VERSION);
    $accent = sanitize_hex_color((string) (hmpd_room_brand(hmpd_public_room())['accent'] ?? '')) ?: '#1f4fd1';
    wp_add_inline_style('hmpd-pressroom', ':root{--hmpd-accent:' . $accent . '}.hm-button,.hm-kicker{--accent:' . $accent . '}.hm-button{background:' . $accent . ';border-color:' . $accent . '}.hm-kicker{color:' . $accent . '}');
});

add_action('wp_head', static function () {
    if (!hmpd_use_generic_templates()) return;
    $view = hmpd_public_view();
    if ($view === '') return;
    $description = $view === 'release' ? get_the_excerpt() : (string) hmpd_setting('description');
    if ($description !== '') echo '<meta name="description" content="' . esc_attr(wp_strip_all_tags($description)) . '">' . "\n";
}, 1);
