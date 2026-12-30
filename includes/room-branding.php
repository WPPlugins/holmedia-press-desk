<?php
/** Optional per-room public identity. Empty fields inherit the site settings. */
if (!defined('ABSPATH')) exit;

const HMPD_ROOM_BRAND_META = '_hmpd_room_brand';

function hmpd_room_brand_raw(int $term_id): array {
    $raw = get_term_meta($term_id, HMPD_ROOM_BRAND_META, true);
    return is_array($raw) ? $raw : [];
}

function hmpd_room_brand_sanitize(array $in): array {
    $out = [
        'name'   => sanitize_text_field(wp_unslash((string) ($in['name'] ?? ''))),
        'logo'   => esc_url_raw(trim(wp_unslash((string) ($in['logo'] ?? ''))), ['https', 'http']),
        'accent' => (string) sanitize_hex_color(trim((string) ($in['accent'] ?? ''))),
        'email'  => sanitize_email(wp_unslash((string) ($in['email'] ?? ''))),
    ];
    return array_filter($out, static fn($v) => $v !== '');
}

/** Effective identity for a room, or for the site when no room applies. */
function hmpd_room_brand($term = null): array {
    $site = [
        'name'   => hmpd_brand(),
        'logo'   => (string) hmpd_setting('logo_url'),
        'accent' => sanitize_hex_color((string) hmpd_setting('accent_color')) ?: '#1f4fd1',
        'email'  => hmpd_contact_email(),
        'room'   => false,
    ];
    if (!$term instanceof WP_Term || $term->taxonomy !== 'hmpd_client') return $site;
    $own = hmpd_room_brand_raw((int) $term->term_id);
    $brand = array_merge($site, ['name' => $term->name, 'room' => true], $own);
    $brand = (array) apply_filters('hmpd_room_brand', $brand, $term);
    $brand['accent'] = sanitize_hex_color((string) ($brand['accent'] ?? '')) ?: $site['accent'];
    return $brand;
}

function hmpd_public_room(): ?WP_Term {
    $view = hmpd_public_view();
    if ($view === 'client') {
        $term = get_queried_object();
        return $term instanceof WP_Term ? $term : null;
    }
    if ($view === 'release' && function_exists('hmpd_newsroom_primary_term')) {
        $term = hmpd_newsroom_primary_term((int) get_queried_object_id());
        return $term instanceof WP_Term ? $term : null;
    }
    return null;
}

function hmpd_room_brand_fields(array $values, bool $table): void {
    wp_nonce_field('hmpd_room_brand', 'hmpd_room_brand_nonce');
    $fields = [
        'name'   => [__('Public organization name', 'holmedia-press-desk'), 'text', __('Defaults to the room name.', 'holmedia-press-desk')],
        'logo'   => [__('Logo URL', 'holmedia-press-desk'), 'url', __('Defaults to the site logo.', 'holmedia-press-desk')],
        'accent' => [__('Accent color', 'holmedia-press-desk'), 'text', __('Hex color, for example #0a7d5a. Defaults to the site accent.', 'holmedia-press-desk')],
        'email'  => [__('Media contact email', 'holmedia-press-desk'), 'email', __('Defaults to the site media contact.', 'holmedia-press-desk')],
    ];
    foreach ($fields as $key => [$label, $type, $help]) {
        $id = 'hmpd-room-brand-' . $key;
        $value = (string) ($values[$key] ?? '');
        if ($table) {
            printf('<tr class="form-field"><th scope="row"><label for="%1$s">%5$s</label></th><td><input id="%1$s" name="hmpd_room_brand[%2$s]" type="%3$s" value="%4$s" class="regular-text"><p class="description">%6$s</p></td></tr>', esc_attr($id), esc_attr($key), esc_attr($type), esc_attr($value), esc_html($label), esc_html($help));
        } else {
            printf('<div class="form-field"><label for="%1$s">%5$s</label><input id="%1$s" name="hmpd_room_brand[%2$s]" type="%3$s" value="%4$s" class="regular-text"><p>%6$s</p></div>', esc_attr($id), esc_attr($key), esc_attr($type), esc_attr($value), esc_html($label), esc_html($help));
        }
    }
}

add_action('hmpd_client_add_form_fields', static function () {
    if (current_user_can(HMPD_CAP_OPERATE)) hmpd_room_brand_fields([], false);
});
add_action('hmpd_client_edit_form_fields', static function ($term) {
    if (current_user_can(HMPD_CAP_OPERATE)) hmpd_room_brand_fields(hmpd_room_brand_raw((int) $term->term_id), true);
});

function hmpd_room_brand_save(int $term_id): void {
    if (!isset($_POST['hmpd_room_brand'], $_POST['hmpd_room_brand_nonce']) || !current_user_can(HMPD_CAP_OPERATE)) return;
    if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hmpd_room_brand_nonce'])), 'hmpd_room_brand')) return;
    $clean = hmpd_room_brand_sanitize((array) wp_unslash($_POST['hmpd_room_brand'])); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every field is sanitized by hmpd_room_brand_sanitize()
    $clean ? update_term_meta($term_id, HMPD_ROOM_BRAND_META, $clean) : delete_term_meta($term_id, HMPD_ROOM_BRAND_META);
}
add_action('created_hmpd_client', 'hmpd_room_brand_save');
add_action('edited_hmpd_client', 'hmpd_room_brand_save');
