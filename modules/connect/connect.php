<?php
/**
 * Optional ChatGPT connection through holMedia Central. Native Press Desk operation never depends on it:
 * rooms, reviewers, approvals and publication work without any account. Only rooms the owner selects here
 * are reachable from ChatGPT, and Central can only narrow that selection.
 */
if (!defined('ABSPATH')) exit;

const HMPD_REST_NS = 'holmedia-press-desk/v1';
const HMPD_CENTRAL_ORIGIN = 'https://software.hol.media';

require_once __DIR__ . '/oauth.php';
require_once __DIR__ . '/mcp.php';

function hmpd_connect_installation(): string {
    $id = (string) get_option('hmpd_installation', '');
    if (!preg_match('/^[a-f0-9]{32}$/D', $id)) {
        $id = bin2hex(random_bytes(16));
        update_option('hmpd_installation', $id, false);
    }
    return $id;
}

/** @return array{token:string,record_id:string,rooms:string[]}|null */
function hmpd_connection(): ?array {
    $c = get_option('hmpd_connection', null);
    if (!is_array($c) || !is_string($c['token'] ?? null) || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $c['token'])) return null;
    $c['rooms'] = array_values(array_filter((array) ($c['rooms'] ?? []), 'is_string'));
    return $c;
}

function hmpd_room_key(int $term_id): string { return 'client-' . $term_id; }

function hmpd_room_term(string $key): int {
    if (!preg_match('/^client-([1-9][0-9]{0,18})$/D', $key, $m)) return 0;
    $term = get_term((int) $m[1], 'hmpd_client');
    return $term instanceof WP_Term ? (int) $term->term_id : 0;
}

/** Rooms the site owner has made reachable from ChatGPT, as hmpd_client term IDs. */
function hmpd_local_room_terms(): array {
    $c = hmpd_connection();
    if (!$c) return [];
    return array_values(array_filter(array_map('hmpd_room_term', $c['rooms'])));
}

function hmpd_central_post(string $path, array $payload) {
    if (!in_array($path, ['/press/pairing/redeem', '/press/rooms', '/press/editorial/bind'], true)) return new WP_Error('hmpd_central_path', 'Unsupported Central operation.');
    $response = wp_safe_remote_post(HMPD_CENTRAL_ORIGIN . $path, [
        'timeout' => 10,
        'redirection' => 0,
        'sslverify' => true,
        'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
        'body' => wp_json_encode($payload),
    ]);
    if (is_wp_error($response)) return new WP_Error('hmpd_central_unreachable', 'holMedia Central could not be reached.');
    $code = (int) wp_remote_retrieve_response_code($response);
    $data = json_decode((string) wp_remote_retrieve_body($response), true);
    if ($code < 200 || $code > 201 || !is_array($data)) return new WP_Error(is_array($data) && is_string($data['error'] ?? null) ? $data['error'] : 'central_error', 'holMedia Central refused the request.');
    return $data;
}

function hmpd_connect_url(array $args = []): string {
    return add_query_arg($args, admin_url('edit.php?post_type=hmpd_release&page=hmpd-connect'));
}

function hmpd_connect_done(string $state): void {
    wp_safe_redirect(hmpd_connect_url(['hmpd_connect' => $state]));
    exit;
}

function hmpd_connect_posted_rooms(): array {
    $keys = [];
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- called only after check_admin_referer('hmpd_connect_rooms')
    foreach (array_map('absint', (array) wp_unslash($_POST['hmpd_rooms'] ?? [])) as $raw) {
        $id = absint($raw);
        if ($id && get_term($id, 'hmpd_client') instanceof WP_Term) $keys[] = hmpd_room_key($id);
    }
    $keys = array_values(array_unique($keys));
    sort($keys);
    return $keys;
}

add_action('admin_menu', static function () {
    add_submenu_page('edit.php?post_type=hmpd_release', __('Connect ChatGPT', 'holmedia-press-desk'), __('Connect ChatGPT', 'holmedia-press-desk'), HMPD_CAP_OWNER, 'hmpd-connect', 'hmpd_connect_render');
});

add_action('rest_api_init', static function () {
    register_rest_route(HMPD_REST_NS, '/oauth/token', ['methods' => 'POST', 'callback' => ['HMPD_OAuth', 'token'], 'permission_callback' => '__return_true']);
    register_rest_route(HMPD_REST_NS, '/mcp', ['methods' => 'POST', 'callback' => ['HMPD_MCP', 'handle'], 'permission_callback' => '__return_true']);
});

add_action('hmpd_oauth_cleanup', ['HMPD_OAuth', 'cleanup']);
add_action('init', static function () {
    if (!wp_next_scheduled('hmpd_oauth_cleanup')) wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'hmpd_oauth_cleanup');
});

function hmpd_connect_render(): void {
    if (!hmpd_is_owner()) wp_die(esc_html__('Only the Press Desk owner can manage the ChatGPT connection.', 'holmedia-press-desk'), '', ['response' => 403]);
    $c = hmpd_connection();
    $selected = $c ? $c['rooms'] : [];
    $terms = get_terms(['taxonomy' => 'hmpd_client', 'hide_empty' => false]);
    $state = sanitize_key(wp_unslash((string) ($_GET['hmpd_connect'] ?? ''))); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display state; no data changes
    $messages = [
        'connected' => __('Connected. The selected client rooms are now reachable from ChatGPT.', 'holmedia-press-desk'),
        'rooms_saved' => __('Connected client rooms updated.', 'holmedia-press-desk'),
        'consented' => __('ChatGPT access approved for the selected operations.', 'holmedia-press-desk'),
        'disconnected' => __('Disconnected. Every ChatGPT token for this site is revoked. Your releases and rooms are unchanged.', 'holmedia-press-desk'),
        'publication_saved' => __('Publication setting saved.', 'holmedia-press-desk'),
        'room_limit_reached' => __('Your plan does not include that many connected client rooms. Select fewer rooms or change your plan.', 'holmedia-press-desk'),
        'installation_limit_reached' => __('Your plan does not include another connected installation.', 'holmedia-press-desk'),
        'rejected' => __('holMedia Central refused the request. Check the code and try again.', 'holmedia-press-desk'),
        'no_rooms' => __('Select at least one client room to connect.', 'holmedia-press-desk'),
        'no_scope' => __('None of the requested operations are available to your WordPress account.', 'holmedia-press-desk'),
    ];
    echo '<div class="wrap"><h1>' . esc_html__('Connect ChatGPT', 'holmedia-press-desk') . '</h1>';
    if (isset($messages[$state])) echo '<div class="notice notice-info"><p>' . esc_html($messages[$state]) . '</p></div>';
    echo '<p>' . esc_html__('Press Desk works fully without this connection. Connecting lets ChatGPT draft releases, request client review and, if you allow it, publish client-approved releases in the rooms you select. ChatGPT can never approve on behalf of a client. Connect Press Desk to ChatGPT through holMedia Central. Complimentary access is currently available. A holMedia account is required.', 'holmedia-press-desk') . '</p>';
    $account = HMPD_CENTRAL_ORIGIN . '/account?view=press-desk';
    echo '<ol><li>' . esc_html__('Sign in to your holMedia account, or create one, and generate a pairing code:', 'holmedia-press-desk') . ' <a href="' . esc_url($account) . '" target="_blank" rel="noopener">' . esc_html($account) . '</a></li>';
    echo '<li>' . esc_html__('Select the client rooms ChatGPT may reach, paste the pairing code and click Connect.', 'holmedia-press-desk') . '</li>';
    echo '<li>' . esc_html__('Generate a consent code in the same account page and approve the operations ChatGPT may use.', 'holmedia-press-desk') . '</li></ol>';
    echo '<p>' . esc_html__('Site', 'holmedia-press-desk') . ': <code>' . esc_html(site_url()) . '</code> · ' . esc_html__('Installation ID', 'holmedia-press-desk') . ': <code>' . esc_html(hmpd_connect_installation()) . '</code></p>';

    echo '<h2>' . esc_html__('Client rooms reachable from ChatGPT', 'holmedia-press-desk') . '</h2><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
    wp_nonce_field('hmpd_connect_rooms');
    echo '<input type="hidden" name="action" value="hmpd_connect_rooms">';
    if (is_wp_error($terms) || !$terms) echo '<p>' . esc_html__('Create a client room first.', 'holmedia-press-desk') . '</p>';
    else foreach ($terms as $term) echo '<p><label><input type="checkbox" name="hmpd_rooms[]" value="' . esc_attr((string) $term->term_id) . '"' . checked(in_array(hmpd_room_key((int) $term->term_id), $selected, true), true, false) . '> ' . esc_html($term->name) . '</label></p>';
    if (!$c) echo '<p><label>' . esc_html__('Pairing code from your holMedia account', 'holmedia-press-desk') . '<br><input type="password" name="hmpd_pairing_code" autocomplete="off" class="regular-text"></label></p>';
    submit_button($c ? __('Update connected rooms', 'holmedia-press-desk') : __('Connect', 'holmedia-press-desk'));
    echo '</form>';

    if ($c) {
        echo '<h2>' . esc_html__('Approve ChatGPT access', 'holmedia-press-desk') . '</h2><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('hmpd_connect_consent');
        echo '<input type="hidden" name="action" value="hmpd_connect_consent">';
        $labels = ['content:read' => __('Read releases and review status', 'holmedia-press-desk'), 'content:write' => __('Create and update drafts, request client review, stage revisions', 'holmedia-press-desk'), 'media:write' => __('Attach private review media', 'holmedia-press-desk'), 'release:execute' => __('Publish client-approved releases (also requires the setting below)', 'holmedia-press-desk')];
        foreach ($labels as $scope => $label) echo '<p><label><input type="checkbox" name="hmpd_scopes[]" value="' . esc_attr($scope) . '"' . checked($scope !== 'release:execute', true, false) . '> ' . esc_html($label) . '</label></p>';
        echo '<p><label>' . esc_html__('Consent code from your holMedia account', 'holmedia-press-desk') . '<br><input type="password" name="hmpd_consent_code" autocomplete="off" class="regular-text"></label></p>';
        submit_button(__('Approve access', 'holmedia-press-desk'));
        echo '</form>';

        echo '<h2>' . esc_html__('Publication from ChatGPT', 'holmedia-press-desk') . '</h2><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('hmpd_connect_publication');
        echo '<input type="hidden" name="action" value="hmpd_connect_publication"><p><label><input type="checkbox" name="hmpd_gpt_publication" value="1"' . checked(get_option('hmpd_gpt_publication', '0'), '1', false) . '> ' . esc_html__('Allow ChatGPT to publish releases that the client has already approved, after it shows you the exact publication plan.', 'holmedia-press-desk') . '</label></p>';
        submit_button(__('Save', 'holmedia-press-desk'), 'secondary');
        echo '</form>';

        echo '<h2>' . esc_html__('Disconnect', 'holmedia-press-desk') . '</h2><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('hmpd_connect_disconnect');
        echo '<input type="hidden" name="action" value="hmpd_connect_disconnect"><p>' . esc_html__('Revokes every ChatGPT token immediately. No release, room or approval is changed. Release the installation slot from your holMedia account.', 'holmedia-press-desk') . '</p>';
        submit_button(__('Disconnect', 'holmedia-press-desk'), 'delete');
        echo '</form>';
    }
    echo '</div>';
}

add_action('admin_post_hmpd_connect_rooms', static function () {
    if (!hmpd_is_owner()) wp_die('', '', ['response' => 403]);
    check_admin_referer('hmpd_connect_rooms');
    $rooms = hmpd_connect_posted_rooms();
    if (!$rooms) hmpd_connect_done('no_rooms');
    $base = ['installation' => hmpd_connect_installation(), 'site' => site_url(), 'rooms' => $rooms];
    $c = hmpd_connection();
    if (!$c) {
        $code = trim(sanitize_text_field(wp_unslash($_POST['hmpd_pairing_code'] ?? '')));
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/D', $code)) hmpd_connect_done('rejected');
        $r = hmpd_central_post('/press/pairing/redeem', $base + ['pairing_code' => $code]);
        if (is_wp_error($r)) hmpd_connect_done(in_array($r->get_error_code(), ['room_limit_reached', 'installation_limit_reached'], true) ? $r->get_error_code() : 'rejected');
        if (($r['installation'] ?? null) !== $base['installation'] || ($r['site'] ?? null) !== $base['site'] || !is_string($r['token'] ?? null) || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $r['token']) || !is_array($r['rooms'] ?? null)) hmpd_connect_done('rejected');
        update_option('hmpd_connection', ['token' => $r['token'], 'record_id' => (string) ($r['record_id'] ?? ''), 'rooms' => array_values(array_intersect($rooms, $r['rooms']))], false);
        hmpd_connect_done('connected');
    }
    $r = hmpd_central_post('/press/rooms', $base + ['token' => $c['token']]);
    if (is_wp_error($r)) hmpd_connect_done($r->get_error_code() === 'room_limit_reached' ? 'room_limit_reached' : 'rejected');
    if (($r['rooms'] ?? null) !== $rooms) hmpd_connect_done('rejected');
    $c['rooms'] = $rooms;
    update_option('hmpd_connection', $c, false);
    hmpd_connect_done('rooms_saved');
});

add_action('admin_post_hmpd_connect_consent', static function () {
    if (!hmpd_is_owner() || !hmpd_connection()) wp_die('', '', ['response' => 403]);
    check_admin_referer('hmpd_connect_consent');
    $code = trim(sanitize_text_field(wp_unslash($_POST['hmpd_consent_code'] ?? '')));
    if (!preg_match('/^[A-Za-z0-9_-]{43}$/D', $code)) hmpd_connect_done('rejected');
    $requested = array_values(array_intersect(array_map('sanitize_text_field', (array) wp_unslash($_POST['hmpd_scopes'] ?? [])), HMPD_OAuth::SCOPES));
    $scopes = HMPD_OAuth::effective_scopes($requested, get_current_user_id());
    if (!$scopes) hmpd_connect_done('no_scope');
    $client = (string) get_option('hmpd_central_client', '');
    if (!preg_match('/^[A-Za-z0-9_-]{43}$/D', $client)) {
        $client = HMPD_OAuth::random();
        update_option('hmpd_central_client', $client, false);
    }
    $refresh = HMPD_OAuth::issue_refresh(get_current_user_id(), $scopes, $client);
    if ($refresh === null) wp_die('', '', ['response' => 500]);
    $r = hmpd_central_post('/press/editorial/bind', ['consent_code' => $code, 'installation' => hmpd_connect_installation(), 'site' => site_url(), 'client_id' => $client, 'refresh_token' => $refresh, 'scopes' => $scopes]);
    if (is_wp_error($r) || ($r['scopes'] ?? null) !== $scopes) {
        HMPD_OAuth::consume('refresh', $refresh);
        hmpd_connect_done('rejected');
    }
    hmpd_connect_done('consented');
});

add_action('admin_post_hmpd_connect_publication', static function () {
    if (!hmpd_is_owner()) wp_die('', '', ['response' => 403]);
    check_admin_referer('hmpd_connect_publication');
    update_option('hmpd_gpt_publication', sanitize_key(wp_unslash($_POST['hmpd_gpt_publication'] ?? '')) === '1' ? '1' : '0', false);
    hmpd_connect_done('publication_saved');
});

add_action('admin_post_hmpd_connect_disconnect', static function () {
    if (!hmpd_is_owner()) wp_die('', '', ['response' => 403]);
    check_admin_referer('hmpd_connect_disconnect');
    HMPD_OAuth::revoke_all();
    delete_option('hmpd_connection');
    hmpd_connect_done('disconnected');
});
