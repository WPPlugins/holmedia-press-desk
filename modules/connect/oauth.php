<?php
/**
 * Site-local token service for the holMedia Central connection. Central receives one refresh token at
 * explicit owner consent and exchanges it for short-lived access tokens. There is no public client
 * registration or browser authorization endpoint. Tokens are opaque and stored only as SHA-256 keys.
 */
if (!defined('ABSPATH')) exit;

final class HMPD_OAuth {
    const SCOPES = ['content:read', 'content:write', 'media:write', 'release:execute'];

    static function resource(): string { return rest_url(HMPD_REST_NS . '/mcp'); }
    static function random(): string { return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='); } // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe random token, not code
    static function epoch(): string { return (string) get_option('hmpd_grant_epoch', '1'); }
    static function key(string $kind, string $value): string { return 'hmpd_o_' . $kind . '_' . hash('sha256', $value); }

    static function put(string $kind, string $value, array $record): bool {
        return add_option(self::key($kind, $value), $record, '', false);
    }

    static function get(string $kind, $value): ?array {
        if (!is_string($value) || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $value)) return null;
        $r = get_option(self::key($kind, $value), null);
        if (!is_array($r) || ($r['expires'] ?? 0) <= time() || !hash_equals(self::epoch(), (string) ($r['epoch'] ?? ''))) return null;
        return $r;
    }

    static function consume(string $kind, $value): ?array {
        $r = self::get($kind, $value);
        if (!$r || !delete_option(self::key($kind, (string) $value))) return null;
        return $r;
    }

    /** Scopes never exceed the consenting user's current WordPress authority. */
    static function effective_scopes(array $requested, $user): array {
        $user = $user instanceof WP_User ? $user : get_user_by('id', (int) $user);
        if (!$user || !user_can($user, HMPD_CAP_OPERATE)) return [];
        $out = [];
        foreach (array_unique($requested) as $scope) {
            $ok = match ($scope) {
                'content:read' => true,
                'content:write' => user_can($user, 'edit_posts'),
                'media:write' => user_can($user, 'upload_files') && user_can($user, 'edit_posts'),
                'release:execute' => user_can($user, 'publish_posts') && get_option('hmpd_gpt_publication', '0') === '1',
                default => false,
            };
            if ($ok) $out[] = $scope;
        }
        sort($out);
        return $out;
    }

    static function issue_refresh(int $user, array $scopes, string $client): ?string {
        $refresh = self::random();
        $record = ['client_id' => $client, 'resource' => self::resource(), 'user' => $user, 'scope' => $scopes, 'epoch' => self::epoch(), 'expires' => time() + 30 * DAY_IN_SECONDS];
        return self::put('refresh', $refresh, $record) ? $refresh : null;
    }

    /** Invalidates every outstanding Central token at once. Random, so a reinstall can never reach an old epoch. */
    static function revoke_all(): void {
        update_option('hmpd_grant_epoch', self::random(), false);
    }

    static function response($body, int $status = 200): WP_REST_Response {
        $r = new WP_REST_Response($body, $status);
        $r->header('Cache-Control', 'no-store');
        $r->header('Pragma', 'no-cache');
        return $r;
    }

    static function fail(string $error, int $status = 400): WP_REST_Response { return self::response(['error' => $error], $status); }

    private static function limited(string $kind, int $max): bool {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) filter_var(wp_unslash($_SERVER['REMOTE_ADDR']), FILTER_VALIDATE_IP) : '';
        $key = 'hmpd_rate_' . $kind . '_' . hash('sha256', $ip);
        $n = (int) get_transient($key);
        if ($n >= $max) return true;
        set_transient($key, $n + 1, MINUTE_IN_SECONDS);
        return false;
    }

    static function token(WP_REST_Request $r): WP_REST_Response {
        if (!is_ssl()) return self::fail('https_required', 403);
        if (strlen((string) $r->get_body()) > 16384) return self::fail('invalid_request');
        if (self::limited('token', 120)) return self::fail('temporarily_unavailable', 429);
        $a = $r->get_body_params() ?: (array) $r->get_json_params();
        $client = (string) get_option('hmpd_central_client', '');
        if ($client === '' || !hash_equals($client, (string) ($a['client_id'] ?? '')) || ($a['resource'] ?? null) !== self::resource()) return self::fail('invalid_client', 401);
        if (($a['grant_type'] ?? null) !== 'refresh_token') return self::fail('unsupported_grant_type');
        $g = self::consume('refresh', $a['refresh_token'] ?? null);
        if (!$g || $g['client_id'] !== $client || $g['resource'] !== self::resource() || !get_user_by('id', (int) $g['user'])) return self::fail('invalid_grant');
        $scopes = array_values(array_intersect($g['scope'], self::effective_scopes($g['scope'], (int) $g['user'])));
        if (!$scopes) return self::fail('invalid_grant');
        $record = ['client_id' => $client, 'resource' => self::resource(), 'user' => (int) $g['user'], 'scope' => $scopes, 'epoch' => self::epoch(), 'expires' => time() + HOUR_IN_SECONDS];
        $access = self::random();
        if (!self::put('access', $access, $record)) return self::fail('server_error', 500);
        $refresh = self::issue_refresh((int) $g['user'], $scopes, $client);
        if ($refresh === null) { delete_option(self::key('access', $access)); return self::fail('server_error', 500); }
        return self::response(['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => HOUR_IN_SECONDS, 'refresh_token' => $refresh, 'scope' => implode(' ', $scopes)]);
    }

    static function grant(WP_REST_Request $r): ?array {
        $h = $r->get_header('authorization');
        if (!is_string($h) || !preg_match('/^Bearer ([A-Za-z0-9_-]{43})$/D', $h, $m)) return null;
        $g = self::get('access', $m[1]);
        if (!$g || $g['resource'] !== self::resource() || !get_user_by('id', (int) $g['user'])) return null;
        $g['scope'] = array_values(array_intersect($g['scope'], self::effective_scopes($g['scope'], (int) $g['user'])));
        return $g['scope'] ? $g : null;
    }

    static function cleanup(): void {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- expires short-lived OAuth records by prefix; no core API lists options by prefix
        $rows = $wpdb->get_results($wpdb->prepare("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 1000", $wpdb->esc_like('hmpd_o_') . '%'));
        foreach ((array) $rows as $row) {
            $v = maybe_unserialize($row->option_value);
            if (!is_array($v) || ($v['expires'] ?? 0) <= time() || !hash_equals(self::epoch(), (string) ($v['epoch'] ?? ''))) delete_option($row->option_name);
        }
    }
}
