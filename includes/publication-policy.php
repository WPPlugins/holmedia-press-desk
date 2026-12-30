<?php
/**
 * Publication policy shared by every Press Desk path: who may approve, which media may become
 * public, when a publication is allowed, and how private review media stays private.
 */
if (!defined('ABSPATH')) exit;

/**
 * A genuine client reviewer is a member of every client room on the release and holds no
 * desk, publishing or administrative authority. Desk owners and operators cannot approve
 * on a client's behalf.
 */
function hmpd_is_genuine_client_reviewer(int $user_id, int $release_id): bool {
    $user = $user_id > 0 ? get_userdata($user_id) : false;
    if (!$user || !$user->exists()) return false;
    if (!hmpd_user_can_review($user)) return false;
    foreach ([HMPD_CAP_OPERATE, HMPD_CAP_OWNER, 'publish_posts', 'edit_others_posts', 'manage_options'] as $authority) {
        if (user_can($user, $authority)) return false;
    }
    $terms = wp_get_object_terms($release_id, 'hmpd_client', ['fields' => 'ids']);
    if (is_wp_error($terms) || !$terms) return false;
    $rooms = array_map('intval', (array) get_user_meta($user_id, '_hmpd_review_clients', true));
    return count(array_diff(array_map('intval', $terms), $rooms)) === 0;
}

/** Sha256 identities the client selected for publication, or null when the release has no media package. */
function hmpd_selected_media_shas(int $release_id): ?array {
    $package = get_post_meta($release_id, '_hmpd_press_media_package', true);
    if (!is_array($package) || !$package) return null;
    $shas = [];
    foreach ((array) ($package['selected_assets'] ?? []) as $item) {
        $sha = is_array($item) ? (string) ($item['sha256'] ?? '') : '';
        if (preg_match('/^[a-f0-9]{64}$/D', $sha)) $shas[$sha] = true;
    }
    return array_keys($shas);
}

/**
 * The single authoritative list of private assets that may become public with the release.
 * With a media package: exactly the selected assets. Without one: every reviewed asset, because
 * the client reviewed and approved all of them on the review page.
 */
function hmpd_publishable_assets(int $release_id): array {
    $assets = get_post_meta($release_id, '_hmpd_private_assets', true);
    if (!is_array($assets)) return [];
    $selected = hmpd_selected_media_shas($release_id);
    if ($selected === null) return array_values(array_filter($assets, 'is_array'));
    $keep = array_flip($selected);
    return array_values(array_filter($assets, static function ($asset) use ($keep) {
        return is_array($asset) && isset($keep[(string) ($asset['sha256'] ?? '')]);
    }));
}

function hmpd_is_publishable_sha(int $release_id, string $sha): bool {
    foreach (hmpd_publishable_assets($release_id) as $asset) {
        if (hash_equals((string) ($asset['sha256'] ?? ''), $sha)) return true;
    }
    return false;
}

/**
 * Public media of a published release, filtered by the same selection. Releases published before
 * 1.0.1 may still carry excluded media in _hm_assets; it is not shown or linked.
 *
 * @return array{assets:array,pdf:string}
 */
function hmpd_public_media(int $release_id): array {
    $assets = get_post_meta($release_id, '_hmpd_assets', true);
    $assets = is_array($assets) ? $assets : [];
    $pdf = (string) (get_post_meta($release_id, '_hmpd_original_pdf_url', true) ?: get_post_meta($release_id, '_hmpd_pdf_url', true));
    $selected = hmpd_selected_media_shas($release_id);
    if ($selected === null) return ['assets' => $assets, 'pdf' => $pdf];
    $keep = array_flip($selected);
    $assets = array_values(array_filter($assets, static function ($asset) use ($keep) {
        return is_array($asset) && (empty($asset['sha256']) || isset($keep[(string) $asset['sha256']]));
    }));
    if (preg_match('~/pressroom/([a-f0-9]{64})\.pdf$~', (string) wp_parse_url($pdf, PHP_URL_PATH), $m) && !isset($keep[$m[1]])) $pdf = '';
    return ['assets' => $assets, 'pdf' => $pdf];
}

/* ---------------------------------------------------------------------------------------------
 * Publication gate: every transition into "publish" (Press Desk, wp-admin, REST, XML-RPC,
 * scheduled cron via wp_publish_post) is re-checked at the moment it happens.
 * ------------------------------------------------------------------------------------------- */

/** True when any client room of the release belongs to a paused workspace. */
function hmpd_release_workspace_paused(int $release_id): bool {
    if (!function_exists('hmcp_workspace_account_status')) return false;
    $rooms = wp_get_object_terms($release_id, 'hmpd_client', ['fields' => 'ids']);
    foreach (is_wp_error($rooms) ? [] : $rooms as $room) {
        if (hmcp_workspace_account_status((int) $room) === 'paused') return true;
    }
    return false;
}

/** Why the release may not be published now, or '' when it may. */
function hmpd_publication_block_reason(int $release_id): string {
    if (get_post_type($release_id) !== 'hmpd_release') return '';
    if (get_post_meta($release_id, '_hmpd_archival_immutable', true)) return '';
    if (function_exists('hmpd_review_purpose') && hmpd_review_purpose($release_id) !== 'release') return 'planning_only';
    if (function_exists('hmpd_newsroom_publication_hold') && hmpd_newsroom_publication_hold($release_id)) return 'publication_hold';
    if (hmpd_release_workspace_paused($release_id)) return 'workspace_paused';
    if (!function_exists('hmpd_review_approval_valid') || !hmpd_review_approval_valid($release_id, hmpd_review_snapshot($release_id))) return 'client_approval_invalid';
    return '';
}

/** Runs before every other publish hook. A blocked publication is returned to Pending Review in place. */
function hmpd_guard_publication_transition($new, $old, $post): void {
    if (!($post instanceof WP_Post) || $post->post_type !== 'hmpd_release' || $new !== 'publish' || $old === 'publish') return;
    $reason = hmpd_publication_block_reason((int) $post->ID);
    if ($reason === '') return;
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- reverts an unapproved publication inside transition_post_status without re-entering the post save hooks
    $wpdb->update($wpdb->posts, ['post_status' => 'pending'], ['ID' => (int) $post->ID, 'post_status' => 'publish'], ['%s'], ['%d', '%s']);
    clean_post_cache((int) $post->ID);
    $post->post_status = 'pending';
    $GLOBALS['hmpd_publication_blocked'][(int) $post->ID] = $reason;
    if (function_exists('hmpd_review_event')) {
        try {
            hmpd_review_event((int) $post->ID, ['type' => 'publication_blocked', 'version_sha256' => hmpd_review_version(hmpd_review_snapshot((int) $post->ID)), 'reason' => $reason, 'previous_status' => (string) $old]);
        } catch (Throwable $e) {
            // The status rollback above is authoritative; the audit entry is best effort.
        }
    }
}
add_action('transition_post_status', 'hmpd_guard_publication_transition', -1000, 3);

function hmpd_publication_was_blocked(int $release_id): bool {
    return !empty($GLOBALS['hmpd_publication_blocked'][$release_id]) || get_post_status($release_id) !== 'publish';
}

/* ---------------------------------------------------------------------------------------------
 * Releases published before 1.0.1 under owner approval stay visible as recorded legacy
 * publications until an operator re-routes them through client approval or contains them.
 * ------------------------------------------------------------------------------------------- */

function hmpd_legacy_publication(int $release_id): ?array {
    $marker = get_post_meta($release_id, '_hmpd_legacy_publication', true);
    if (!is_array($marker) || empty($marker['version_sha256'])) return null;
    if (get_post_meta($release_id, '_hmpd_contained', true)) return null;
    if (!function_exists('hmpd_review_version') || !hash_equals((string) $marker['version_sha256'], hmpd_review_version(hmpd_review_snapshot($release_id)))) return null;
    return $marker;
}

/* ---------------------------------------------------------------------------------------------
 * Private review attachments: stored with post status "private" so their metadata is never
 * public, whatever happens to the parent release. Only publishable media becomes "inherit".
 * ------------------------------------------------------------------------------------------- */

function hmpd_is_private_review_attachment(int $attachment_id): bool {
    return $attachment_id > 0 && get_post_type($attachment_id) === 'attachment' && (bool) get_post_meta($attachment_id, '_hpmp_private_attachment', true);
}

/** Only desk operators and members of the release's rooms may read or edit private review attachments. */
function hmpd_private_attachment_caps($caps, $cap, $user_id, $args) {
    if (!in_array($cap, ['read_post', 'edit_post', 'delete_post'], true) || empty($args[0])) return $caps;
    $attachment = (int) $args[0];
    if (!hmpd_is_private_review_attachment($attachment)) return $caps;
    $release = (int) get_post_meta($attachment, '_hpmp_release_id', true);
    if ($cap === 'read_post') {
        if (user_can((int) $user_id, HMPD_CAP_OPERATE)) return $caps;
        return ($release && function_exists('hmpd_review_can_access') && hmpd_review_can_access($release, (int) $user_id)) ? ['read'] : ['do_not_allow'];
    }
    return user_can((int) $user_id, HMPD_CAP_OPERATE) ? $caps : ['do_not_allow'];
}
add_filter('map_meta_cap', 'hmpd_private_attachment_caps', 10, 4);

/** The Media Library grid and list never show other rooms' private review media to non-operators. */
function hmpd_hide_private_attachments_query(array $query): array {
    if (current_user_can(HMPD_CAP_OPERATE)) return $query;
    // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- hides private review files from attachment queries; required for confidentiality
    $query['meta_query'] = array_merge((array) ($query['meta_query'] ?? []), [[
        'key' => '_hpmp_private_attachment', 'compare' => 'NOT EXISTS',
    ]]);
    return $query;
}
add_filter('ajax_query_attachments_args', 'hmpd_hide_private_attachments_query');
add_filter('rest_attachment_query', static function ($args) { return hmpd_hide_private_attachments_query((array) $args); });
add_action('pre_get_posts', static function ($query) {
    if (!is_admin() || !($query instanceof WP_Query) || !$query->is_main_query() || ($GLOBALS['pagenow'] ?? '') !== 'upload.php') return;
    if (current_user_can(HMPD_CAP_OPERATE)) return;
    // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- hides private review files from the Media Library; required for confidentiality
    $query->set('meta_query', hmpd_hide_private_attachments_query(['meta_query' => (array) $query->get('meta_query')])['meta_query']);
});

/** Keeps private review attachments private when their release is deleted or reassigned. */
function hmpd_keep_attachment_private(int $attachment_id): void {
    if (!hmpd_is_private_review_attachment($attachment_id)) return;
    if (get_post_field('post_status', $attachment_id) !== 'private') {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- keeps a review file private without firing attachment save hooks that would recurse
        $wpdb->update($wpdb->posts, ['post_status' => 'private'], ['ID' => $attachment_id], ['%s'], ['%d']);
        clean_post_cache($attachment_id);
    }
}
add_action('before_delete_post', static function ($post_id) {
    if (get_post_type((int) $post_id) !== 'hmpd_release') return;
    foreach (get_children(['post_parent' => (int) $post_id, 'post_type' => 'attachment', 'post_status' => 'any', 'fields' => 'ids']) as $attachment) {
        hmpd_keep_attachment_private((int) $attachment);
    }
});

/** When a release stops being public, its review attachments return to private. Public copies are not deleted. */
add_action('transition_post_status', static function ($new, $old, $post) {
    if (!($post instanceof WP_Post) || $post->post_type !== 'hmpd_release' || $old !== 'publish' || $new === 'publish') return;
    foreach (get_children(['post_parent' => (int) $post->ID, 'post_type' => 'attachment', 'post_status' => 'any', 'fields' => 'ids']) as $attachment) {
        if (get_post_meta((int) $attachment, '_hpmp_release_id', true)) {
            update_post_meta((int) $attachment, '_hpmp_private_attachment', 1);
            hmpd_keep_attachment_private((int) $attachment);
        }
    }
}, 95, 3);

/* ---------------------------------------------------------------------------------------------
 * Private storage confidentiality. New private files are accepted only when the storage
 * directory is demonstrably not web-readable.
 * ------------------------------------------------------------------------------------------- */

function hmpd_path_within(string $path, string $base): bool {
    $path = wp_normalize_path(untrailingslashit($path));
    $base = wp_normalize_path(untrailingslashit($base));
    return $base !== '' && ($path === $base || strpos($path . '/', $base . '/') === 0);
}

/** Writes deny rules and empty index files; used for any private directory inside a web root. */
function hmpd_protect_private_dir(string $dir): void {
    if (!wp_mkdir_p($dir)) return;
    $fs = hmpd_fs();
    foreach ([dirname($dir), $dir] as $path) {
        if (!$fs->exists($path . '/index.php')) $fs->put_contents($path . '/index.php', "<?php\n// Silence is golden.\n", 0644);
        if (!$fs->exists($path . '/.htaccess')) $fs->put_contents($path . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n", 0644);
    }
}

/**
 * Verifies confidentiality of private storage. Protection is the canonical uploads
 * location plus encryption at rest and authenticated retrieval. An HTTP 404, a CDN
 * miss, or an Apache deny rule is not treated as proof of origin protection.
 *
 * @return array{state:string,reason:string,checked:int,dir:string}
 */
function hmpd_storage_check(bool $force = false): array {
    $dir = hmpd_private_dir();
    $cached = get_option('hmpd_storage_check');
    if (!$force && is_array($cached) && ($cached['dir'] ?? '') === $dir && (int) ($cached['checked'] ?? 0) > time() - 12 * HOUR_IN_SECONDS) return $cached;
    $result = ['state' => 'unprotected', 'reason' => '', 'checked' => time(), 'dir' => $dir];
    if (!function_exists('hmpd_storage_can_encrypt') || !hmpd_storage_can_encrypt()) {
        $result['reason'] = 'Private storage requires OpenSSL encryption. New review files are refused.';
    } elseif (!function_exists('hmpd_is_canonical_private_dir') || !hmpd_is_canonical_private_dir($dir)) {
        $result['reason'] = 'Private storage is not the canonical uploads directory.';
    } elseif (!wp_mkdir_p($dir)) {
        $result['reason'] = 'The private storage directory cannot be created.';
    } else {
        hmpd_protect_private_dir($dir);
        $token = wp_generate_password(32, false);
        $name = 'hmpd-canary-' . strtolower(wp_generate_password(12, false)) . '.txt';
        $path = $dir . '/' . $name;
        $written = hmpd_private_write_bytes($name, $token);
        $atRest = $written ? hmpd_read_local($path) : '';
        $roundTrip = $written && hmpd_private_bytes($name) === $token;
        hmpd_fs()->delete($path);
        if (!$roundTrip || !hmpd_private_is_encrypted_blob($atRest) || strpos($atRest, $token) !== false) {
            $result['reason'] = 'Private storage could not encrypt and verify a test file.';
        } else {
            $result['state'] = 'protected';
            $result['reason'] = 'Private files are encrypted in the canonical uploads directory and served only through authenticated review routes.';
        }
    }
    update_option('hmpd_storage_check', $result, false);
    return $result;
}

/** Every write of a private review file calls this first; it fails closed. */
function hmpd_private_storage_ready(): bool {
    return hmpd_storage_check()['state'] === 'protected';
}

function hmpd_private_storage_error(): WP_Error {
    return new WP_Error('hmpd_storage_unprotected', 'Private review files cannot be stored: ' . hmpd_storage_check()['reason']);
}

add_action('admin_notices', static function () {
    if (!current_user_can(HMPD_CAP_OPERATE)) return;
    $migrated = get_option('hmpd_storage_migrated');
    $failed = is_array($migrated) ? (int) ($migrated['result']['failed'] ?? 0) : 0;
    if ($failed > 0) {
        /* translators: %d: number of private files */
        echo '<div class="notice notice-warning"><p>' . esc_html(sprintf(_n('%d earlier private file could not be copied into encrypted storage. It is still read from its original folder; run wp press-desk upgrade migrate after fixing access.', '%d earlier private files could not be copied into encrypted storage. They are still read from their original folder; run wp press-desk upgrade migrate after fixing access.', $failed, 'holmedia-press-desk'), $failed)) . '</p></div>';
    }
    $check = hmpd_storage_check();
    if ($check['state'] === 'protected') return;
    echo '<div class="notice notice-error"><p><strong>' . esc_html__('Press Desk private storage is not protected.', 'holmedia-press-desk') . '</strong> ' . esc_html($check['reason']) . ' ' . esc_html__('New review files are refused until this is fixed.', 'holmedia-press-desk') . '</p></div>';
});
