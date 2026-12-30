<?php
/**
 * 1.0.1 upgrade, exposure audit and reversible containment for installations that ran 1.0.0.
 * Nothing here deletes releases, approvals, events, attachments or files. Every change records
 * its prior state so it can be reverted.
 */
if (!defined('ABSPATH')) exit;

const HMPD_REMEDIATION_LOG = 'hmpd_containment_log';

/** Under 1.0.0 the desk owner could approve on a client's behalf. True for such an approval of the current version. */
function hmpd_owner_signed_current_approval(int $id): ?array {
    $GLOBALS['hpmp_internal_approval_read'] = true;
    try { $a = get_post_meta($id, '_hmpd_client_approval', true); }
    finally { unset($GLOBALS['hpmp_internal_approval_read']); }
    if (!is_array($a) || empty($a['reviewer_id']) || empty($a['version_sha256'])) return null;
    $snapshot = hmpd_review_snapshot($id);
    if (!hash_equals((string) $a['version_sha256'], hmpd_review_version($snapshot))) return null;
    if (hmpd_is_genuine_client_reviewer((int) $a['reviewer_id'], $id)) return null;
    return $a;
}

/** Public copies and attachments of media the client did not select, for one published release. */
function hmpd_excluded_public_media(int $id): array {
    $selected = hmpd_selected_media_shas($id);
    if ($selected === null) return ['files' => [], 'attachments' => [], 'meta' => []];
    $keep = array_flip($selected);
    $uploads = wp_upload_dir(null, false);
    $out = ['files' => [], 'attachments' => [], 'meta' => []];
    foreach ((array) get_post_meta($id, '_hmpd_private_assets', true) as $asset) {
        $sha = is_array($asset) ? (string) ($asset['sha256'] ?? '') : '';
        $stored = is_array($asset) ? (string) ($asset['storage_file'] ?? '') : '';
        if ($sha === '' || isset($keep[$sha]) || !preg_match('/^[a-f0-9]{64}\.(?:jpg|png|pdf)$/D', $stored)) continue;
        $public = rtrim($uploads['basedir'], '/') . '/pressroom/' . $stored;
        if (is_file($public)) $out['files'][] = ['sha256' => $sha, 'path' => $public, 'shared' => hmpd_public_file_needed_elsewhere($sha, $id)];
    }
    foreach (get_children(['post_parent' => $id, 'post_type' => 'attachment', 'post_status' => 'any', 'fields' => 'ids']) as $aid) {
        $sha = (string) get_post_meta((int) $aid, '_hpmp_sha256', true);
        if ($sha !== '' && !isset($keep[$sha]) && get_post_field('post_status', (int) $aid) !== 'private') $out['attachments'][] = (int) $aid;
    }
    foreach ((array) get_post_meta($id, '_hmpd_assets', true) as $asset) {
        $sha = is_array($asset) ? (string) ($asset['sha256'] ?? '') : '';
        if ($sha !== '' && !isset($keep[$sha])) $out['meta'][] = $sha;
    }
    return $out;
}

/** True when another public release publishes the same bytes, so the shared public copy must stay. */
function hmpd_public_file_needed_elsewhere(string $sha, int $except): bool {
    foreach (get_posts(['post_type' => 'hmpd_release', 'post_status' => 'publish', 'numberposts' => -1, 'fields' => 'ids', 'hmpd_internal' => true]) as $other) {
        if ((int) $other !== $except && hmpd_is_publishable_sha((int) $other, $sha)) return true;
    }
    return false;
}

/** Read-only evidence for one installation. */
function hmpd_exposure_audit(): array {
    $report = ['generated' => gmdate('c'), 'site' => home_url('/'), 'version' => HMPD_VERSION,
        'storage' => hmpd_storage_check(true), 'owner_signed_publications' => [], 'excluded_media' => [],
        'unprotected_review_attachments' => [], 'orphaned_review_attachments' => [], 'contained' => []];
    foreach (get_posts(['post_type' => 'hmpd_release', 'post_status' => 'publish', 'numberposts' => -1, 'fields' => 'ids', 'hmpd_internal' => true]) as $id) {
        $id = (int) $id;
        if (get_post_meta($id, '_hmpd_archival_immutable', true)) continue;
        $owner = hmpd_owner_signed_current_approval($id);
        if ($owner) $report['owner_signed_publications'][] = ['release' => $id, 'title' => get_the_title($id), 'approver' => (int) $owner['reviewer_id'], 'approved_at' => (string) ($owner['approved_at'] ?? '')];
        $excluded = hmpd_excluded_public_media($id);
        if ($excluded['files'] || $excluded['attachments'] || $excluded['meta']) $report['excluded_media'][] = ['release' => $id, 'title' => get_the_title($id)] + $excluded;
        if (get_post_meta($id, '_hmpd_contained', true)) $report['contained'][] = $id;
    }
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only exposure audit; must read stored status directly, uncached
    $rows = $wpdb->get_results($wpdb->prepare("SELECT p.ID, p.post_status, p.post_parent FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id=p.ID AND m.meta_key=%s WHERE p.post_type=%s", '_hpmp_private_attachment', 'attachment'));
    foreach ((array) $rows as $row) {
        if ($row->post_status !== 'private') $report['unprotected_review_attachments'][] = (int) $row->ID;
        $release = (int) get_post_meta((int) $row->ID, '_hpmp_release_id', true);
        if (!$release || get_post_type($release) !== 'hmpd_release') $report['orphaned_review_attachments'][] = (int) $row->ID;
    }
    return $report;
}

function hmpd_remediation_log(array $entry): void {
    $log = get_option(HMPD_REMEDIATION_LOG, []);
    $log = is_array($log) ? $log : [];
    $entry['id'] = wp_generate_uuid4();
    $entry['at'] = gmdate('c');
    $log[] = $entry;
    update_option(HMPD_REMEDIATION_LOG, $log, false);
}

/** Moves a public copy into private quarantine. The bytes are kept and can be restored. */
function hmpd_quarantine_file(string $path, string $sha): bool {
    if (!hmpd_private_storage_ready() || !is_file($path)) return false;
    $name = 'quarantine/' . basename($path);
    if (!wp_mkdir_p(hmpd_review_asset_dir() . '/quarantine')) return false;
    if (!hmpd_private_matches($name, $sha) && !hmpd_private_write_bytes($name, hmpd_read_local($path))) return false;
    if (!hmpd_private_matches($name, $sha)) return false;
    return hmpd_fs()->delete($path) || !file_exists($path);
}

/**
 * Contains one published release: hides it when only owner-signed, makes excluded attachments
 * private and moves unshared public copies of excluded media to private quarantine.
 *
 * @return array<int,string> actions taken (or planned when $apply is false)
 */
function hmpd_contain_release(int $id, bool $apply): array {
    $actions = [];
    if (get_post_type($id) !== 'hmpd_release' || get_post_status($id) !== 'publish') return $actions;
    if (hmpd_owner_signed_current_approval($id) && !get_post_meta($id, '_hmpd_contained', true)) {
        $actions[] = "hide release $id until its client approves it";
        if ($apply) { update_post_meta($id, '_hmpd_contained', 1); hmpd_remediation_log(['type' => 'hide', 'release' => $id]); }
    }
    $excluded = hmpd_excluded_public_media($id);
    foreach ($excluded['attachments'] as $aid) {
        $actions[] = "make attachment $aid private";
        if ($apply) {
            hmpd_remediation_log(['type' => 'attachment', 'release' => $id, 'attachment' => $aid, 'prior_status' => get_post_field('post_status', $aid), 'prior_private_flag' => (bool) get_post_meta($aid, '_hpmp_private_attachment', true)]);
            update_post_meta($aid, '_hpmp_private_attachment', 1);
            hmpd_keep_attachment_private($aid);
        }
    }
    foreach ($excluded['files'] as $file) {
        if ($file['shared']) { $actions[] = 'keep ' . basename($file['path']) . ' (another public release uses it)'; continue; }
        $actions[] = 'quarantine ' . basename($file['path']);
        if ($apply && hmpd_quarantine_file($file['path'], $file['sha256'])) hmpd_remediation_log(['type' => 'file', 'release' => $id, 'path' => $file['path'], 'sha256' => $file['sha256']]);
    }
    if ($apply) clean_post_cache($id);
    return $actions;
}

/** Reverts every logged containment action for a release, newest first. */
function hmpd_revert_release(int $id): int {
    $log = get_option(HMPD_REMEDIATION_LOG, []);
    if (!is_array($log)) return 0;
    $reverted = 0;
    foreach (array_reverse($log, true) as $key => $entry) {
        if ((int) ($entry['release'] ?? 0) !== $id || !empty($entry['reverted'])) continue;
        $ok = false;
        if ($entry['type'] === 'hide') { delete_post_meta($id, '_hmpd_contained'); $ok = true; }
        elseif ($entry['type'] === 'attachment') {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- restores the exact logged status during an operator-initiated revert
            $wpdb->update($wpdb->posts, ['post_status' => (string) $entry['prior_status']], ['ID' => (int) $entry['attachment']], ['%s'], ['%d']);
            if (empty($entry['prior_private_flag'])) delete_post_meta((int) $entry['attachment'], '_hpmp_private_attachment');
            clean_post_cache((int) $entry['attachment']);
            $ok = true;
        } elseif ($entry['type'] === 'file') {
            $from = 'quarantine/' . basename((string) $entry['path']);
            $ok = hmpd_private_exists($from) && (is_file($entry['path']) || hmpd_private_export($from, (string) $entry['path'])) && hash_equals((string) $entry['sha256'], (string) hash_file('sha256', (string) $entry['path']));
            if ($ok) hmpd_chmod((string) $entry['path'], 0644);
        }
        if ($ok) { $log[$key]['reverted'] = gmdate('c'); $reverted++; }
    }
    update_option(HMPD_REMEDIATION_LOG, $log, false);
    clean_post_cache($id);
    return $reverted;
}

/**
 * One-time 1.0.1 upgrade. Records owner-signed publications so they stay visible (no silent
 * takedown) and protects existing review attachments. Prior statuses are stored for rollback.
 */
function hmpd_upgrade_101(): void {
    if (get_option('hmpd_upgrade_101')) return;
    if (!function_exists('hmpd_review_snapshot')) return;
    if (hmpd_has_existing_releases()) update_option('hmpd_legacy_shortcode', 1, false);
    $marked = [];
    foreach (get_posts(['post_type' => 'hmpd_release', 'post_status' => 'publish', 'numberposts' => -1, 'fields' => 'ids', 'hmpd_internal' => true]) as $id) {
        $id = (int) $id;
        if (get_post_meta($id, '_hmpd_archival_immutable', true) || get_post_meta($id, '_hmpd_legacy_publication', true)) continue;
        $owner = hmpd_owner_signed_current_approval($id);
        if (!$owner) continue;
        update_post_meta($id, '_hmpd_legacy_publication', ['version_sha256' => (string) $owner['version_sha256'], 'approver' => (int) $owner['reviewer_id'], 'recorded_at' => gmdate('c'), 'reason' => 'owner_signed_before_1.0.1']);
        $marked[] = $id;
    }
    global $wpdb;
    $protected = [];
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time upgrade scan of stored attachment status, uncached
    $rows = $wpdb->get_results($wpdb->prepare("SELECT p.ID, p.post_status FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id=p.ID AND m.meta_key=%s WHERE p.post_type=%s AND p.post_status<>%s", '_hpmp_private_attachment', 'attachment', 'private'));
    foreach ((array) $rows as $row) {
        update_post_meta((int) $row->ID, '_hmpd_prior_status', (string) $row->post_status);
        hmpd_keep_attachment_private((int) $row->ID);
        $protected[] = (int) $row->ID;
    }
    update_option('hmpd_upgrade_101', ['at' => gmdate('c'), 'legacy_publications' => $marked, 'protected_attachments' => $protected], false);
}
// Runs only after the locked upgrade (init 100) has finished, so 1.0.0 releases are already hmpd_release.
add_action('init', static function () {
    if (get_option('hmpd_installed_version') === HMPD_VERSION && !get_option('hmpd_upgrade_101')) hmpd_upgrade_101();
}, 110);
