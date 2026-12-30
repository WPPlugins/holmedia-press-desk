<?php
/**
 * Moves the files behind exported releases between Press Desk sites. The native WordPress exporter moves
 * releases, rooms and metadata; private review files and published release media live outside the
 * media library and move with this command. Every file is verified by SHA-256.
 */
if (!defined('ABSPATH')) exit;
if (!defined('WP_CLI') || !WP_CLI) return;

final class HMPD_Media_Command {
    const SCHEMA = 'holmedia-press-desk.media.v1';
    const NAME = '(?:thumb-)?[a-f0-9]{64}\.(?:png|jpg|jpeg|pdf|gif|webp)';

    private static function public_dir(): array {
        $u = wp_upload_dir(null, false);
        return [rtrim($u['basedir'], '/') . '/pressroom', rtrim($u['baseurl'], '/') . '/pressroom'];
    }

    public static function names_for(array $ids): array {
        $names = [];
        foreach ($ids as $id) {
            foreach (get_post_meta((int) $id) as $values) {
                foreach ($values as $raw) if (preg_match_all('/' . self::NAME . '/', (string) $raw, $m)) $names = array_merge($names, $m[0]);
            }
        }
        $names = array_values(array_unique($names));
        sort($names);
        return $names;
    }

    private static function copy_verified(string $from, string $to, string $sha, int $mode): void {
        if (file_exists($to)) {
            if (!hash_equals($sha, hash_file('sha256', $to))) WP_CLI::error('Refusing to overwrite different bytes at ' . basename($to));
            return;
        }
        if (!wp_mkdir_p(dirname($to)) || !hmpd_fs()->copy($from, $to, false, $mode) || !hash_equals($sha, hash_file('sha256', $to))) {
            if (file_exists($to)) wp_delete_file($to);
            WP_CLI::error('Could not store ' . basename($to));
        }
        hmpd_chmod($to, $mode);
    }

    /**
     * Exports the files referenced by the given releases.
     *
     * ## OPTIONS
     *
     * <dir>
     * : Empty or new directory for the media bundle.
     *
     * --posts=<ids>
     * : Comma-separated release IDs, the same as passed to `wp export --post__in`.
     *
     * @subcommand export
     */
    public function export($args, $assoc) {
        [$dir] = $args;
        $ids = array_values(array_filter(array_map('absint', explode(',', (string) ($assoc['posts'] ?? '')))));
        if (!$ids) WP_CLI::error('Pass --posts=<ids>.');
        foreach ($ids as $id) if (get_post_type($id) !== 'hmpd_release') WP_CLI::error("Post $id is not a release.");
        [$publicDir, $publicUrl] = self::public_dir();
        $files = [];
        foreach (self::names_for($ids) as $name) {
            if (hmpd_private_exists($name)) {
                $plain = hmpd_private_bytes($name);
                if (!is_string($plain)) WP_CLI::error("Private file $name could not be decrypted; export stopped.");
                $sha = hash('sha256', $plain);
                if (!str_starts_with($name, 'thumb-') && !str_starts_with($name, $sha)) WP_CLI::error("Stored bytes for $name do not match its name; export stopped.");
                if (!wp_mkdir_p("$dir/private") || !hmpd_fs()->put_contents("$dir/private/$name", $plain, 0600)) WP_CLI::error("Could not write $name.");
                $files[] = ['area' => 'private', 'name' => $name, 'sha256' => $sha, 'bytes' => strlen($plain)];
            }
            $path = $publicDir . '/' . $name;
            if (is_file($path)) {
                $sha = hash_file('sha256', $path);
                if (!str_starts_with($name, 'thumb-') && !str_starts_with($name, $sha)) WP_CLI::error("Stored bytes for $name do not match its name; export stopped.");
                self::copy_verified($path, "$dir/public/$name", $sha, 0600);
                $files[] = ['area' => 'public', 'name' => $name, 'sha256' => $sha, 'bytes' => filesize($path)];
            }
        }
        $manifest = ['schema' => self::SCHEMA, 'source_site' => home_url('/'), 'source_public_url' => $publicUrl, 'releases' => $ids, 'files' => $files];
        wp_mkdir_p($dir);
        if (!hmpd_fs()->put_contents("$dir/manifest.json", wp_json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), 0600)) WP_CLI::error('Could not write the manifest.');
        WP_CLI::success(sprintf('%d files exported for %d releases.', count($files), count($ids)));
    }

    /**
     * Imports a media bundle after the releases were imported, and points published media at this site.
     *
     * ## OPTIONS
     *
     * <dir>
     * : Directory written by `wp press-desk media export`.
     *
     * @subcommand import
     */
    public function import($args) {
        [$dir] = $args;
        $manifest = json_decode((string) hmpd_fs()->get_contents("$dir/manifest.json"), true);
        if (!is_array($manifest) || ($manifest['schema'] ?? null) !== self::SCHEMA || !is_array($manifest['files'] ?? null)) WP_CLI::error('Not a Press Desk media bundle.');
        foreach ($manifest['files'] as $f) {
            if (!in_array($f['area'] ?? '', ['private', 'public'], true) || !preg_match('/^' . self::NAME . '$/D', (string) ($f['name'] ?? ''))) WP_CLI::error('Invalid manifest entry.');
            $src = "$dir/{$f['area']}/{$f['name']}";
            if (!is_file($src) || !hash_equals((string) $f['sha256'], hash_file('sha256', $src))) WP_CLI::error("{$f['name']} failed verification; nothing was imported.");
        }
        [$publicDir, $publicUrl] = self::public_dir();
        if (!hmpd_private_storage_ready()) WP_CLI::error(hmpd_private_storage_error()->get_error_message());
        foreach ($manifest['files'] as $f) {
            $src = "$dir/{$f['area']}/{$f['name']}";
            if ($f['area'] === 'private') {
                if (hmpd_private_stored($f['name'])) {
                    if (!hmpd_private_matches($f['name'], (string) $f['sha256'])) WP_CLI::error('Refusing to overwrite different bytes at ' . $f['name']);
                    continue;
                }
                if (!hmpd_private_write_bytes($f['name'], (string) hmpd_fs()->get_contents($src))) WP_CLI::error('Could not store ' . $f['name']);
                continue;
            }
            self::copy_verified($src, $publicDir . '/' . $f['name'], $f['sha256'], 0644);
        }
        $from = (string) ($manifest['source_public_url'] ?? '');
        $rewritten = 0;
        if ($from !== '' && $from !== $publicUrl) {
            $names = array_column(array_filter($manifest['files'], static fn($f) => $f['area'] === 'public'), 'name');
            $swap = static function ($v) use (&$swap, $from, $publicUrl, $names) {
                if (is_array($v)) return array_map($swap, $v);
                if (is_string($v) && str_starts_with($v, $from . '/') && in_array(substr($v, strlen($from) + 1), $names, true)) return $publicUrl . substr($v, strlen($from));
                return $v;
            };
            foreach (get_posts(['post_type' => 'hmpd_release', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids']) as $id) {
                foreach (get_post_meta($id) as $key => $values) {
                    if (count($values) !== 1) continue;
                    $old = maybe_unserialize($values[0]);
                    $new = $swap($old);
                    if ($new !== $old) { update_post_meta($id, $key, wp_slash($new)); $rewritten++; }
                }
            }
        }
        WP_CLI::success(sprintf('%d files verified and stored; %d published media references now point at this site.', count($manifest['files']), $rewritten));
    }
}

WP_CLI::add_command('press-desk media', 'HMPD_Media_Command');

/**
 * 1.0.2 upgrade steps, run automatically on upgrade and available here for operators.
 */
final class HMPD_Upgrade_Command {
    /**
     * Copies legacy private files into encrypted uploads storage and moves releases and rooms to the prefixed identifiers.
     *
     * ## OPTIONS
     *
     * [--from=<dir>]
     * : An earlier private review directory to migrate from, for installs whose location was never recorded in the database. Read only.
     *
     * @subcommand migrate
     */
    public function migrate($args, $assoc) {
        if (!empty($assoc['from'])) {
            $from = untrailingslashit((string) $assoc['from']);
            if (!is_dir($from) || !is_readable($from)) WP_CLI::error('The --from directory does not exist or is not readable.');
            if (hmpd_is_canonical_private_dir($from)) WP_CLI::error('The --from directory is the current encrypted storage, not an earlier folder.');
            $sources = hmpd_private_dir_sources();
            if (!in_array($from, $sources, true)) update_option('hmpd_private_dir_sources', array_values(array_merge($sources, [$from])), false);
        }
        $run = hmpd_run_upgrade();
        if ($run === null) WP_CLI::error('Another request is running the Press Desk migration. Nothing was changed by this command; retry when it finishes.');
        $pointer = (string) get_option('hmpd_private_dir_legacy', '');
        WP_CLI::line(wp_json_encode($run + ['rollback_folder' => $pointer], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        if ($run['files']['failed'] > 0) WP_CLI::error('Some private files could not be migrated. Originals were left in place and are still read from their original folder.');
        if (!empty($from) && $pointer === '') WP_CLI::error('The --from folder migrated, but it could not be recorded for rollback.');
        WP_CLI::success('Migration complete.');
    }

    /**
     * Reverses the identifier migration and points storage back at the folder 1.0.1 used. Originals and encrypted copies are kept.
     *
     * ## OPTIONS
     *
     * [--force]
     * : Roll back even though some files of restored releases were added under 1.0.2 and exist only encrypted.
     *
     * @subcommand rollback
     */
    public function rollback($args, $assoc) {
        if (!hmpd_migration_lock()) WP_CLI::error('A Press Desk migration is running. Nothing was changed; retry when it finishes.');
        try {
            $log = get_option(HMPD_TYPE_MIGRATION, []);
            $ids = is_array($log) ? array_map('intval', (array) ($log['posts'] ?? [])) : [];
            $folder = (string) get_option('hmpd_private_dir_legacy', '');
            $encryptedOnly = [];
            if ($folder !== '' && is_dir($folder)) {
                foreach (HMPD_Media_Command::names_for($ids) as $name) {
                    if (!str_starts_with($name, 'thumb-') && hmpd_private_stored($name) && !is_file("$folder/$name")) $encryptedOnly[] = $name;
                }
            }
            $refused = $encryptedOnly && empty($assoc['force']);
            if (!$refused) {
                $types = hmpd_rollback_content_types();
                hmpd_rollback_prefixed_meta();
                $restored = hmpd_rollback_private_storage();
            }
        } finally {
            hmpd_migration_unlock();
        }
        if ($refused) WP_CLI::error(count($encryptedOnly) . ' files of restored releases exist only in 1.0.2 encrypted storage (' . implode(', ', array_slice($encryptedOnly, 0, 5)) . '). Nothing was changed. Export them first with `wp press-desk media export`, or pass --force.');
        WP_CLI::line(wp_json_encode(['types' => $types, 'folder' => $restored ? $folder : 'not recorded; 1.0.1 resolves its own folder', 'encrypted_only' => $encryptedOnly], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        WP_CLI::success('Rollback complete. Install Press Desk 1.0.1 to read the restored identifiers.');
    }
}
WP_CLI::add_command('press-desk upgrade', 'HMPD_Upgrade_Command');

/**
 * Audits installations that ran Press Desk 1.0.0 and applies reversible containment. Nothing is deleted.
 */
final class HMPD_Exposure_Command {
    /**
     * Read-only report: owner-signed publications, publicly copied excluded media, review
     * attachments that are not private, orphaned attachments and private storage status.
     *
     * [--format=<format>]
     * : json or summary. Default: summary.
     *
     * @subcommand audit
     */
    public function audit($args, $assoc) {
        $report = hmpd_exposure_audit();
        if (($assoc['format'] ?? 'summary') === 'json') { WP_CLI::line(wp_json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)); return; }
        WP_CLI::line('Private storage: ' . $report['storage']['state'] . ' — ' . $report['storage']['reason']);
        WP_CLI::line('Owner-signed publications: ' . count($report['owner_signed_publications']));
        WP_CLI::line('Releases with excluded media made public: ' . count($report['excluded_media']));
        WP_CLI::line('Review attachments not private: ' . count($report['unprotected_review_attachments']));
        WP_CLI::line('Orphaned review attachments: ' . count($report['orphaned_review_attachments']));
        WP_CLI::line('Contained releases: ' . count($report['contained']));
    }

    /**
     * Plans or applies containment for one release or all affected releases.
     *
     * [--release=<id>]
     * : One release ID.
     *
     * [--all]
     * : Every published release.
     *
     * [--apply]
     * : Make the changes. Without it, only the plan is printed.
     *
     * @subcommand contain
     */
    public function contain($args, $assoc) {
        $ids = !empty($assoc['all'])
            ? get_posts(['post_type' => 'hmpd_release', 'post_status' => 'publish', 'numberposts' => -1, 'fields' => 'ids', 'hmpd_internal' => true])
            : array_filter([absint($assoc['release'] ?? 0)]);
        if (!$ids) WP_CLI::error('Pass --release=<id> or --all.');
        $apply = !empty($assoc['apply']);
        foreach ($ids as $id) foreach (hmpd_contain_release((int) $id, $apply) as $action) WP_CLI::line(($apply ? 'done: ' : 'plan: ') . $action);
        WP_CLI::success($apply ? 'Containment applied. Revert with `wp press-desk exposure revert --release=<id>`.' : 'Plan only. Re-run with --apply to make these changes.');
    }

    /**
     * Reverts every logged containment action for a release.
     *
     * --release=<id>
     * : Release ID.
     *
     * @subcommand revert
     */
    public function revert($args, $assoc) {
        $id = absint($assoc['release'] ?? 0);
        if (!$id) WP_CLI::error('Pass --release=<id>.');
        WP_CLI::success(sprintf('%d containment actions reverted.', hmpd_revert_release($id)));
    }

    /**
     * Re-checks whether private storage is protected from web access.
     *
     * @subcommand storage-check
     */
    public function storage_check() {
        $check = hmpd_storage_check(true);
        $check['state'] === 'protected' ? WP_CLI::success($check['reason']) : WP_CLI::error($check['reason']);
    }
}

WP_CLI::add_command('press-desk exposure', 'HMPD_Exposure_Command');
