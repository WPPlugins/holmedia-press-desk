<?php
if (!defined('ABSPATH')) exit;

function hmpd_setting_defaults(): array {
    return [
        'organization_name' => get_bloginfo('name'),
        /* translators: %s: site name */
        'newsroom_name'     => sprintf(__('%s Newsroom', 'holmedia-press-desk'), get_bloginfo('name')),
        'tagline'           => get_bloginfo('description'),
        'description'       => __('Official announcements, release text and media assets for journalists.', 'holmedia-press-desk'),
        'contact_email'     => get_option('admin_email'),
        'logo_url'          => '',
        'accent_color'      => '#1f4fd1',
        'newsroom_home'     => 0,
        'public_newsroom'   => 1,
    ];
}

/** Site profiles can pin values with the hmpd_settings filter. */
function hmpd_settings(): array {
    $saved = get_option('hmpd_settings', []);
    return (array) apply_filters('hmpd_settings', array_merge(hmpd_setting_defaults(), is_array($saved) ? $saved : []));
}

function hmpd_setting(string $key) {
    $settings = hmpd_settings();
    return $settings[$key] ?? null;
}

function hmpd_sanitize_settings($input): array {
    $input = is_array($input) ? $input : [];
    $d = hmpd_setting_defaults();
    $color = sanitize_hex_color($input['accent_color'] ?? '') ?: $d['accent_color'];
    $email = sanitize_email($input['contact_email'] ?? '');
    return [
        'organization_name' => sanitize_text_field($input['organization_name'] ?? $d['organization_name']),
        'newsroom_name'     => sanitize_text_field($input['newsroom_name'] ?? $d['newsroom_name']),
        'tagline'           => sanitize_text_field($input['tagline'] ?? ''),
        'description'       => sanitize_textarea_field($input['description'] ?? ''),
        'contact_email'     => is_email($email) ? $email : $d['contact_email'],
        'logo_url'          => esc_url_raw($input['logo_url'] ?? ''),
        'accent_color'      => $color,
        'newsroom_home'     => empty($input['newsroom_home']) ? 0 : 1,
        'public_newsroom'   => empty($input['public_newsroom']) ? 0 : 1,
    ];
}

add_action('admin_init', static function () {
    register_setting('hmpd_settings', 'hmpd_settings', ['type' => 'array', 'sanitize_callback' => 'hmpd_sanitize_settings', 'default' => []]);
});

add_filter('option_page_capability_hmpd_settings', static fn() => HMPD_CAP_OPERATE);

add_action('update_option_hmpd_settings', static function () { flush_rewrite_rules(false); });

add_action('admin_menu', static function () {
    add_submenu_page('edit.php?post_type=hmpd_release', __('Press Desk settings', 'holmedia-press-desk'), __('Settings', 'holmedia-press-desk'), HMPD_CAP_OPERATE, 'hmpd-settings', 'hmpd_render_settings');
});

function hmpd_render_settings(): void {
    if (!current_user_can(HMPD_CAP_OPERATE)) wp_die(esc_html__('You do not have permission to manage Press Desk.', 'holmedia-press-desk'));
    $s = hmpd_settings();
    $field = static function (string $key, string $label, string $type = 'text') use ($s) {
        $id = 'hmpd_' . $key;
        echo '<tr><th scope="row"><label for="' . esc_attr($id) . '">' . esc_html($label) . '</label></th><td>';
        if ($type === 'textarea') {
            echo '<textarea class="large-text" rows="3" id="' . esc_attr($id) . '" name="hmpd_settings[' . esc_attr($key) . ']">' . esc_textarea((string) $s[$key]) . '</textarea>';
        } elseif ($type === 'checkbox') {
            echo '<input type="checkbox" id="' . esc_attr($id) . '" name="hmpd_settings[' . esc_attr($key) . ']" value="1"' . checked(!empty($s[$key]), true, false) . '>';
        } else {
            echo '<input class="regular-text" type="' . esc_attr($type) . '" id="' . esc_attr($id) . '" name="hmpd_settings[' . esc_attr($key) . ']" value="' . esc_attr((string) $s[$key]) . '">';
        }
        echo '</td></tr>';
    };
    echo '<div class="wrap"><h1>' . esc_html__('Press Desk settings', 'holmedia-press-desk') . '</h1>';
    echo '<div class="card" style="max-width:none"><h2>' . esc_html__('Get started', 'holmedia-press-desk') . '</h2><ol>';
    echo '<li><strong>' . esc_html__('Install.', 'holmedia-press-desk') . '</strong> ' . esc_html__('Done. Fill in your newsroom details below.', 'holmedia-press-desk') . '</li>';
    echo '<li><strong>' . esc_html__('Connect your clients.', 'holmedia-press-desk') . '</strong> <a href="' . esc_url(admin_url('edit-tags.php?taxonomy=hmpd_client&post_type=hmpd_release')) . '">' . esc_html__('Create a press room for each client', 'holmedia-press-desk') . '</a> ' . esc_html__('and add their reviewers with the Client Reviewer role.', 'holmedia-press-desk');
    if (hmpd_is_owner()) echo ' ' . esc_html__('Optional:', 'holmedia-press-desk') . ' <a href="' . esc_url(admin_url('edit.php?post_type=hmpd_release&page=hmpd-connect')) . '">' . esc_html__('connect ChatGPT', 'holmedia-press-desk') . '</a>.';
    echo '</li><li><strong>' . esc_html__('Publish.', 'holmedia-press-desk') . '</strong> <a href="' . esc_url(admin_url('post-new.php?post_type=hmpd_release')) . '">' . esc_html__('Write a release', 'holmedia-press-desk') . '</a> ' . esc_html__('and send it for client review. Once the client approves, publish it to your newsroom.', 'holmedia-press-desk') . '</li></ol></div>';
    echo '<form method="post" action="options.php">';
    settings_fields('hmpd_settings');
    echo '<table class="form-table" role="presentation">';
    $field('organization_name', __('Organization running this desk', 'holmedia-press-desk'));
    $field('newsroom_name', __('Public newsroom name', 'holmedia-press-desk'));
    $field('tagline', __('Newsroom tagline', 'holmedia-press-desk'));
    $field('description', __('Newsroom description', 'holmedia-press-desk'), 'textarea');
    $field('contact_email', __('Media contact email', 'holmedia-press-desk'), 'email');
    $field('logo_url', __('Logo URL', 'holmedia-press-desk'), 'url');
    $field('accent_color', __('Accent color', 'holmedia-press-desk'));
    $field('public_newsroom', __('Serve the public newsroom pages', 'holmedia-press-desk'), 'checkbox');
    $field('newsroom_home', __('Use the newsroom as the site home page', 'holmedia-press-desk'), 'checkbox');
    echo '</table>';
    submit_button();
    echo '</form></div>';
}
