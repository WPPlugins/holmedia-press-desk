<?php
/**
 * Retires the optional ChatGPT connection credentials. Every release, client room, reviewer, approval,
 * event history, private file, media package and setting is preserved.
 */
if (!defined('WP_UNINSTALL_PLUGIN') || !defined('ABSPATH')) {
    exit;
}

$hmpd_retire_site = static function (): void {
    global $wpdb;
    // A random retirement epoch stays behind so credentials issued before uninstall never validate again.
    update_option('hmpd_grant_epoch', rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='), false); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe random retirement epoch, not code
    $cursor = 0;
    $prefix = $wpdb->esc_like('hmpd_o_') . '%';
    do {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded one-time credential cleanup
        $rows = $wpdb->get_results($wpdb->prepare("SELECT option_id, option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_id > %d ORDER BY option_id ASC LIMIT 1000", $prefix, $cursor));
        if (!is_array($rows)) break;
        foreach ($rows as $row) {
            $cursor = (int) $row->option_id;
            delete_option($row->option_name);
        }
    } while (count($rows) === 1000);
    delete_option('hmpd_connection');
    delete_option('hmpd_central_client');
    wp_clear_scheduled_hook('hmpd_oauth_cleanup');
};

if (is_multisite()) {
    $hmpd_offset = 0;
    do {
        $hmpd_sites = get_sites(['fields' => 'ids', 'number' => 100, 'offset' => $hmpd_offset]);
        foreach ($hmpd_sites as $hmpd_site_id) {
            switch_to_blog((int) $hmpd_site_id);
            try {
                $hmpd_retire_site();
            } finally {
                restore_current_blog();
            }
        }
        $hmpd_offset += count($hmpd_sites);
    } while (count($hmpd_sites) === 100);
} else {
    $hmpd_retire_site();
}
