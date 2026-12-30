<?php
/**
 * Moves Press Desk releases and client rooms from the pre-1.0.2 identifiers to
 * hmpd_release / hmpd_client. Post IDs, term IDs, relationships, revisions, meta
 * and approval hashes are untouched; only the type and taxonomy names change.
 * Data is migrated only when it is verifiably Press Desk's, and every change is
 * recorded so it can be reversed exactly.
 */
if (!defined('ABSPATH')) exit;

const HMPD_TYPE_MIGRATION = 'hmpd_type_migration';

/** True when another active plugin or theme registers the legacy identifiers. */
function hmpd_legacy_types_foreign(): bool {
    return post_type_exists('hm_release') || taxonomy_exists('hm_client');
}

/** Press Desk, or one of the plugins it replaces, previously ran on this site. */
function hmpd_site_ran_press_desk(): bool {
    foreach (['hmpd_installed_version', 'hmpd_settings', 'hmpd_legacy_shortcode', 'hmcp_access_requests', HMPD_TYPE_MIGRATION] as $marker) {
        if (get_option($marker, null) !== null) return true;
    }
    return false;
}

/**
 * @return array{posts:int,terms:int,menu_items:int,skipped:string}
 */
function hmpd_migrate_content_types(): array {
    $result = ['posts' => 0, 'terms' => 0, 'menu_items' => 0, 'skipped' => ''];
    if (!did_action('init')) {
        add_action('init', 'hmpd_migrate_content_types', 100);
        $result['skipped'] = 'deferred';
        return $result;
    }
    if (hmpd_legacy_types_foreign()) {
        $result['skipped'] = 'Another plugin registers hm_release or hm_client; its data was left untouched.';
        update_option('hmpd_type_migration_blocked', $result['skipped'], false);
        return $result;
    }
    global $wpdb;
    $site_owned = hmpd_site_ran_press_desk();
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time, recorded and reversible identifier migration; the legacy type is unregistered, so core query APIs cannot see these rows
    if ($site_owned) {
        $post_ids = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_type = %s", 'hm_release'));
    } else {
        $post_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = %s AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND (m.meta_key IN (%s, %s, %s, %s) OR m.meta_key LIKE %s OR m.meta_key LIKE %s))",
            'hm_release', '_hm_client_approval', '_hm_review_event', '_hm_private_assets', '_hm_press_media_package', $wpdb->esc_like('_hpmp_') . '%', $wpdb->esc_like('_hmpd_') . '%'
        ));
    }
    $post_ids = array_map('intval', (array) $post_ids);
    if ($site_owned) {
        $tt_ids = (array) $wpdb->get_col($wpdb->prepare("SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s", 'hm_client'));
    } else {
        $tt_ids = [];
        foreach ($post_ids as $id) {
            $tt_ids = array_merge($tt_ids, (array) $wpdb->get_col($wpdb->prepare(
                "SELECT tt.term_taxonomy_id FROM {$wpdb->term_taxonomy} tt JOIN {$wpdb->term_relationships} r ON r.term_taxonomy_id = tt.term_taxonomy_id WHERE tt.taxonomy = %s AND r.object_id = %d",
                'hm_client', $id
            )));
        }
    }
    $tt_ids = array_values(array_unique(array_map('intval', $tt_ids)));
    $log = get_option(HMPD_TYPE_MIGRATION, []);
    $log = is_array($log) ? $log : [];
    $log += ['posts' => [], 'term_taxonomy' => [], 'menu_meta' => [], 'runs' => []];
    foreach ($post_ids as $id) {
        $wpdb->update($wpdb->posts, ['post_type' => 'hmpd_release'], ['ID' => $id, 'post_type' => 'hm_release'], ['%s'], ['%d', '%s']);
        clean_post_cache($id);
    }
    $log['posts'] = array_values(array_unique(array_merge($log['posts'], $post_ids)));
    $term_ids = [];
    foreach ($tt_ids as $tt) {
        $term_ids[] = (int) $wpdb->get_var($wpdb->prepare("SELECT term_id FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = %d", $tt));
        $wpdb->update($wpdb->term_taxonomy, ['taxonomy' => 'hmpd_client'], ['term_taxonomy_id' => $tt, 'taxonomy' => 'hm_client'], ['%s'], ['%d', '%s']);
    }
    if ($term_ids) {
        clean_term_cache($term_ids, 'hmpd_client');
        clean_term_cache($term_ids, 'hm_client');
    }
    $log['term_taxonomy'] = array_values(array_unique(array_merge($log['term_taxonomy'], $tt_ids)));
    $menu = (array) $wpdb->get_results($wpdb->prepare("SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value IN (%s, %s)", '_menu_item_object', 'hm_release', 'hm_client'));
    foreach ($menu as $row) {
        $new = $row->meta_value === 'hm_release' ? 'hmpd_release' : 'hmpd_client';
        $wpdb->update($wpdb->postmeta, ['meta_value' => $new], ['meta_id' => (int) $row->meta_id], ['%s'], ['%d']); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- single-row update by primary key
        $log['menu_meta'][] = ['meta_id' => (int) $row->meta_id, 'from' => $row->meta_value];
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    $result['posts'] = count($post_ids);
    $result['terms'] = count($tt_ids);
    $result['menu_items'] = count($menu);
    $log['runs'][] = ['at' => gmdate('c'), 'result' => $result];
    update_option(HMPD_TYPE_MIGRATION, $log, false);
    delete_option('hmpd_type_migration_blocked');
    if ($post_ids || $tt_ids) {
        wp_cache_flush();
        update_option('hmpd_flush_rewrite', 1, false);
    }
    return $result;
}

/** Reverses exactly the recorded migration. */
function hmpd_rollback_content_types(): array {
    $log = get_option(HMPD_TYPE_MIGRATION, []);
    $out = ['posts' => 0, 'terms' => 0, 'menu_items' => 0];
    if (!is_array($log)) return $out;
    global $wpdb;
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- operator-initiated reversal of the recorded migration
    foreach (array_map('intval', (array) ($log['posts'] ?? [])) as $id) {
        $out['posts'] += (int) $wpdb->update($wpdb->posts, ['post_type' => 'hm_release'], ['ID' => $id, 'post_type' => 'hmpd_release'], ['%s'], ['%d', '%s']);
        clean_post_cache($id);
    }
    foreach (array_map('intval', (array) ($log['term_taxonomy'] ?? [])) as $tt) {
        $out['terms'] += (int) $wpdb->update($wpdb->term_taxonomy, ['taxonomy' => 'hm_client'], ['term_taxonomy_id' => $tt, 'taxonomy' => 'hmpd_client'], ['%s'], ['%d', '%s']);
    }
    foreach ((array) ($log['menu_meta'] ?? []) as $row) {
        $out['menu_items'] += (int) $wpdb->update($wpdb->postmeta, ['meta_value' => (string) $row['from']], ['meta_id' => (int) $row['meta_id']], ['%s'], ['%d']); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- single-row update by primary key
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    delete_option(HMPD_TYPE_MIGRATION);
    wp_cache_flush();
    update_option('hmpd_flush_rewrite', 1, false);
    return $out;
}

add_action('init', static function () {
    if (!get_option('hmpd_flush_rewrite')) return;
    delete_option('hmpd_flush_rewrite');
    flush_rewrite_rules(false);
}, 999);

/** Plain-permalink URLs that named the legacy identifiers keep resolving. */
add_action('template_redirect', static function () {
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only redirect of public URLs
    $target = '';
    if (isset($_GET['hm_release'])) {
        $post = get_page_by_path(sanitize_title(wp_unslash($_GET['hm_release'])), OBJECT, 'hmpd_release');
        if ($post && $post->post_status === 'publish') $target = (string) get_permalink($post);
    } elseif (isset($_GET['post_type'], $_GET['p']) && sanitize_key(wp_unslash($_GET['post_type'])) === 'hm_release') {
        $id = absint($_GET['p']);
        if ($id && get_post_type($id) === 'hmpd_release' && get_post_status($id) === 'publish') $target = (string) get_permalink($id);
    } elseif (isset($_GET['post_type']) && sanitize_key(wp_unslash($_GET['post_type'])) === 'hm_release') {
        $target = (string) get_post_type_archive_link('hmpd_release');
    } elseif (isset($_GET['hm_client'])) {
        $term = get_term_by('slug', sanitize_title(wp_unslash($_GET['hm_client'])), 'hmpd_client');
        if ($term) { $link = get_term_link($term); $target = is_wp_error($link) ? '' : $link; }
    }
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
    if ($target !== '') { wp_safe_redirect($target, 301); exit; }
}, 1);
