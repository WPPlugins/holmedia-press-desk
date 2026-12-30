<?php
/**
 * Compatibility for identifiers written before the hmpd_ prefix.
 * New writes use the prefixed keys. Reads fall back to the legacy keys, and each
 * prefixed write is mirrored to the legacy key so Press Desk 1.0.1 can still read
 * approvals and assets after a rollback. The legacy role and shortcode stay only
 * on sites that already have them.
 */
if (!defined('ABSPATH')) exit;

const HMPD_ROLE_REVIEWER = 'hmpd_client_reviewer';
const HMPD_ROLE_REVIEWER_LEGACY = 'hm_client_reviewer';
const HMPD_CAP_REVIEW_LEGACY = 'hm_review_client';

/**
 * Press Desk keys that existed before the prefix change. Other plugins may use
 * their own _hm_ keys, so compatibility applies only to this list.
 *
 * @return list<string>
 */
function hmpd_legacy_meta_keys(): array {
    return [
        '_hm_archival_immutable', '_hm_assets', '_hm_client_approval', '_hm_editorial_approval',
        '_hm_editorial_gate', '_hm_event_date', '_hm_original_pdf_url', '_hm_pdf_url',
        '_hm_press_media_package', '_hm_private_assets', '_hm_product_category', '_hm_publication_hold',
        '_hm_release_date', '_hm_resource_links', '_hm_review_clients', '_hm_review_event',
        '_hm_review_last_version', '_hm_review_purpose', '_hm_source_url', '_hm_verification_hold',
    ];
}

function hmpd_legacy_meta_key(string $key): string {
    if (!str_starts_with($key, '_hmpd_')) return '';
    $legacy = '_hm_' . substr($key, 6);
    return in_array($legacy, hmpd_legacy_meta_keys(), true) ? $legacy : '';
}

function hmpd_prefixed_meta_key(string $key): string {
    return in_array($key, hmpd_legacy_meta_keys(), true) ? '_hmpd_' . substr($key, 4) : '';
}

/** Stored rows for one key, without the compatibility read fallback. */
function hmpd_meta_rows(string $type, int $id, string $key): array {
    $previous = $GLOBALS['hmpd_meta_compat'] ?? null;
    $GLOBALS['hmpd_meta_compat'] = true;
    try {
        $rows = get_metadata($type, $id, $key, false);
    } finally {
        if ($previous === null) unset($GLOBALS['hmpd_meta_compat']);
        else $GLOBALS['hmpd_meta_compat'] = $previous;
    }
    return is_array($rows) ? $rows : [];
}

function hmpd_meta_read_fallback($check, $object_id, $meta_key, $single, string $type) {
    if ($check !== null || !is_string($meta_key) || !empty($GLOBALS['hmpd_meta_compat'])) return $check;
    $legacy = hmpd_legacy_meta_key($meta_key);
    if ($legacy === '' || hmpd_meta_rows($type, (int) $object_id, $meta_key)) return $check;
    $rows = hmpd_meta_rows($type, (int) $object_id, $legacy);
    if (!$rows) return $check;
    // get_metadata() unwraps one level when $single is true, including when the stored value is itself an array.
    return $single ? [$rows[0]] : $rows;
}
add_filter('get_post_metadata', static fn($c, $id, $key, $single) => hmpd_meta_read_fallback($c, $id, $key, $single, 'post'), 5, 4);
add_filter('get_user_metadata', static fn($c, $id, $key, $single) => hmpd_meta_read_fallback($c, $id, $key, $single, 'user'), 5, 4);

/** Stored rows for one key, in meta_id order, without the compatibility read fallback. */
function hmpd_meta_raw_rows(string $type, int $id, string $key): array {
    global $wpdb;
    if ($type === 'user') {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- mirror must keep the legacy row ids so rollback metadata order stays identical
        return $wpdb->get_results($wpdb->prepare("SELECT umeta_id AS meta_id, meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s ORDER BY umeta_id", $id, $key));
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- mirror must keep the legacy row ids so rollback metadata order stays identical
    return $wpdb->get_results($wpdb->prepare("SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id", $id, $key));
}

/** Copies the prefixed rows onto the legacy key without re-entering these filters. Existing legacy rows are updated in place so their position is unchanged. */
function hmpd_meta_mirror(string $type, int $id, string $key): void {
    global $wpdb;
    $legacy = hmpd_legacy_meta_key($key);
    if ($legacy === '' || !empty($GLOBALS['hmpd_meta_compat'])) return;
    $GLOBALS['hmpd_meta_compat'] = true;
    try {
        $source = hmpd_meta_raw_rows($type, $id, $key);
        $target = hmpd_meta_raw_rows($type, $id, $legacy);
        $table = $type === 'user' ? $wpdb->usermeta : $wpdb->postmeta;
        $idcol = $type === 'user' ? 'umeta_id' : 'meta_id';
        $keep = min(count($source), count($target));
        for ($i = 0; $i < $keep; $i++) {
            if ($target[$i]->meta_value === $source[$i]->meta_value) continue;
            $wpdb->update($table, ['meta_value' => $source[$i]->meta_value], [$idcol => (int) $target[$i]->meta_id]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- single-row update by primary key; keeps the legacy row id
        }
        for ($i = $keep; $i < count($source); $i++) {
            // add_metadata() unslashes its input; stored values must be slashed again or backslashes are lost.
            add_metadata($type, $id, $legacy, wp_slash(maybe_unserialize($source[$i]->meta_value)));
        }
        for ($i = $keep; $i < count($target); $i++) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- removes only a surplus legacy mirror row
            $wpdb->delete($table, [$idcol => (int) $target[$i]->meta_id]);
        }
        wp_cache_delete($id, $type === 'user' ? 'user_meta' : 'post_meta');
    } finally {
        unset($GLOBALS['hmpd_meta_compat']);
    }
}

function hmpd_meta_written($meta_id, $object_id, $meta_key, string $type): void {
    if (is_string($meta_key)) hmpd_meta_mirror($type, (int) $object_id, $meta_key);
}
add_action('added_post_meta', static fn($mid, $id, $key) => hmpd_meta_written($mid, $id, $key, 'post'), 5, 3);
add_action('updated_post_meta', static fn($mid, $id, $key) => hmpd_meta_written($mid, $id, $key, 'post'), 5, 3);
add_action('deleted_post_meta', static fn($mid, $id, $key) => hmpd_meta_written($mid, $id, $key, 'post'), 5, 3);
add_action('added_user_meta', static fn($mid, $id, $key) => hmpd_meta_written($mid, $id, $key, 'user'), 5, 3);
add_action('updated_user_meta', static fn($mid, $id, $key) => hmpd_meta_written($mid, $id, $key, 'user'), 5, 3);
add_action('deleted_user_meta', static fn($mid, $id, $key) => hmpd_meta_written($mid, $id, $key, 'user'), 5, 3);

/** A caller that still writes the legacy key updates the prefixed key, which then mirrors back. */
function hmpd_meta_redirect_write($check, $object_id, $meta_key, $meta_value, $prev, string $type) {
    if ($check !== null || !is_string($meta_key) || !empty($GLOBALS['hmpd_meta_compat'])) return $check;
    $prefixed = hmpd_prefixed_meta_key($meta_key);
    if ($prefixed === '') return $check;
    $GLOBALS['hmpd_meta_compat'] = true;
    try {
        update_metadata($type, (int) $object_id, $prefixed, $meta_value, $prev);
    } finally {
        unset($GLOBALS['hmpd_meta_compat']);
    }
    hmpd_meta_mirror($type, (int) $object_id, $prefixed);
    return true;
}
add_filter('update_post_metadata', static fn($c, $id, $key, $value, $prev) => hmpd_meta_redirect_write($c, $id, $key, $value, $prev, 'post'), 5, 5);
add_filter('update_user_metadata', static fn($c, $id, $key, $value, $prev) => hmpd_meta_redirect_write($c, $id, $key, $value, $prev, 'user'), 5, 5);

function hmpd_meta_redirect_add($check, $object_id, $meta_key, $meta_value, $unique, string $type) {
    if ($check !== null || !is_string($meta_key) || !empty($GLOBALS['hmpd_meta_compat'])) return $check;
    $prefixed = hmpd_prefixed_meta_key($meta_key);
    if ($prefixed === '') return $check;
    $GLOBALS['hmpd_meta_compat'] = true;
    try {
        add_metadata($type, (int) $object_id, $prefixed, $meta_value, $unique);
    } finally {
        unset($GLOBALS['hmpd_meta_compat']);
    }
    hmpd_meta_mirror($type, (int) $object_id, $prefixed);
    return true;
}
add_filter('add_post_metadata', static fn($c, $id, $key, $value, $unique) => hmpd_meta_redirect_add($c, $id, $key, $value, $unique, 'post'), 5, 5);
add_filter('add_user_metadata', static fn($c, $id, $key, $value, $unique) => hmpd_meta_redirect_add($c, $id, $key, $value, $unique, 'user'), 5, 5);

function hmpd_meta_redirect_delete($check, $object_id, $meta_key, $meta_value, $delete_all, string $type) {
    if ($check !== null || !is_string($meta_key) || !empty($GLOBALS['hmpd_meta_compat'])) return $check;
    $prefixed = hmpd_prefixed_meta_key($meta_key);
    if ($prefixed === '') return $check;
    $GLOBALS['hmpd_meta_compat'] = true;
    try {
        delete_metadata($type, (int) $object_id, $prefixed, $meta_value, $delete_all);
        delete_metadata($type, (int) $object_id, $meta_key, $meta_value, $delete_all);
    } finally {
        unset($GLOBALS['hmpd_meta_compat']);
    }
    return true;
}
add_filter('delete_post_metadata', static fn($c, $id, $key, $value, $all) => hmpd_meta_redirect_delete($c, $id, $key, $value, $all, 'post'), 5, 5);
add_filter('delete_user_metadata', static fn($c, $id, $key, $value, $all) => hmpd_meta_redirect_delete($c, $id, $key, $value, $all, 'user'), 5, 5);

function hmpd_user_can_review($user): bool {
    $user = $user instanceof WP_User ? $user : get_userdata((int) $user);
    return $user instanceof WP_User && ($user->has_cap(HMPD_CAP_REVIEW) || $user->has_cap(HMPD_CAP_REVIEW_LEGACY));
}

/** Role assigned to new client reviewers. */
function hmpd_reviewer_role(): string {
    return HMPD_ROLE_REVIEWER;
}

/**
 * Registers the prefixed reviewer role. The legacy role is left in place, with the
 * prefixed capability added, only when this site already has that role.
 */
function hmpd_ensure_reviewer_roles(): void {
    if (!get_role(HMPD_ROLE_REVIEWER)) add_role(HMPD_ROLE_REVIEWER, 'Client Reviewer', ['read' => true, HMPD_CAP_REVIEW => true]);
    $current = get_role(HMPD_ROLE_REVIEWER);
    if ($current && !$current->has_cap(HMPD_CAP_REVIEW)) $current->add_cap(HMPD_CAP_REVIEW);
    $legacy = get_role(HMPD_ROLE_REVIEWER_LEGACY);
    if ($legacy && !$legacy->has_cap(HMPD_CAP_REVIEW)) $legacy->add_cap(HMPD_CAP_REVIEW);
    $editor = get_role('hmcp_org_editor');
    if ($editor && !$editor->has_cap(HMPD_CAP_REVIEW)) $editor->add_cap(HMPD_CAP_REVIEW);
}
add_action('init', 'hmpd_ensure_reviewer_roles', 1);

/**
 * Rollback to 1.0.1: keep the legacy keys, which already hold the current values,
 * and remove the prefixed copies so 1.0.1 sees the meta it wrote.
 */
function hmpd_rollback_prefixed_meta(): void {
    global $wpdb;
    $previous = $GLOBALS['hmpd_meta_compat'] ?? null;
    $GLOBALS['hmpd_meta_compat'] = true;
    try {
        foreach (hmpd_legacy_meta_keys() as $legacy) {
            $prefixed = '_hmpd_' . substr($legacy, 4);
            if ($legacy === '_hm_review_clients') {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- operator rollback lists the users that hold either copy of this key
                $ids = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s OR meta_key = %s", $prefixed, $legacy));
                $type = 'user';
            } else {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- operator rollback lists the posts that hold either copy of this key
                $ids = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s OR meta_key = %s", $prefixed, $legacy));
                $type = 'post';
            }
            foreach ($ids as $id) {
                $id = (int) $id;
                $legacy_rows = hmpd_meta_rows($type, $id, $legacy);
                $prefixed_rows = hmpd_meta_rows($type, $id, $prefixed);
                if (!$legacy_rows && $prefixed_rows) {
                    foreach ($prefixed_rows as $value) add_metadata($type, $id, $legacy, wp_slash($value));
                }
                if ($prefixed_rows) delete_metadata($type, $id, $prefixed);
            }
        }
    } finally {
        if ($previous === null) unset($GLOBALS['hmpd_meta_compat']);
        else $GLOBALS['hmpd_meta_compat'] = $previous;
    }
}

