<?php
/**
 * Canonical private review storage. Files live only under wp_upload_dir() in an
 * unguessable plugin directory, encrypted at rest, and are retrieved only through
 * authenticated, room-scoped WordPress routes.
 */
if (!defined('ABSPATH')) exit;

const HMPD_STORAGE_MAGIC = "HMPD1";

function hmpd_option_autoload_off(): string {
    return function_exists('wp_determine_option_autoload_value') ? 'off' : 'no';
}

/**
 * Stores $value under $name only if no row exists, then returns the value actually stored.
 * add_option() is not safe here: core writes it as INSERT ... ON DUPLICATE KEY UPDATE, so a
 * concurrent first request would overwrite the winner. INSERT IGNORE never replaces a row.
 * $wpdb->options is the current site's table, so each multisite site keeps its own value, and
 * the value is re-read from the database because a persistent object cache may be stale.
 */
function hmpd_option_init(string $name, string $value): string {
    global $wpdb;
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic insert-if-absent and authoritative read; core option APIs cannot express either
    $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)", $name, $value, hmpd_option_autoload_off()));
    $stored = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name));
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    wp_cache_delete($name, 'options');
    wp_cache_delete('notoptions', 'options');
    return is_string($stored) ? $stored : '';
}

/** The per-site storage key; '' when the stored key is unusable, which fails closed. An existing key is never replaced. */
function hmpd_storage_key(): string {
    $stored = get_option('hmpd_storage_key', null);
    if ($stored === null || $stored === false) {
        $stored = hmpd_option_init('hmpd_storage_key', bin2hex(random_bytes(32)));
    }
    return is_string($stored) && preg_match('/^[a-f0-9]{64}$/D', $stored) ? hex2bin($stored) : '';
}

function hmpd_storage_can_encrypt(): bool {
    return function_exists('openssl_encrypt') && function_exists('openssl_decrypt') && strlen(hmpd_storage_key()) === 32;
}

/**
 * Cross-request lock for the upgrade migration and rollback, acquired with the same atomic
 * insert. A lock older than $ttl seconds is taken over only if nobody else took it first.
 */
function hmpd_migration_lock(int $ttl = 900): bool {
    global $wpdb;
    $mine = time() . ':' . wp_generate_password(16, false);
    $held = hmpd_option_init('hmpd_migration_lock', $mine);
    if ($held !== $mine && (int) strtok($held, ':') < time() - $ttl) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- compare-and-swap of a stale lock; must bypass caches
        $taken = $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $mine, 'hmpd_migration_lock', $held));
        wp_cache_delete('hmpd_migration_lock', 'options');
        if ($taken === 1) $held = $mine;
    }
    if ($held !== $mine) return false;
    $GLOBALS['hmpd_migration_lock'] = $mine;
    return true;
}

function hmpd_migration_unlock(): void {
    global $wpdb;
    $mine = (string) ($GLOBALS['hmpd_migration_lock'] ?? '');
    if ($mine === '') return;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- releases only the lock this request holds
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", 'hmpd_migration_lock', $mine));
    wp_cache_delete('hmpd_migration_lock', 'options');
    unset($GLOBALS['hmpd_migration_lock']);
}

/**
 * Runs the upgrade (identifiers, storage copy, storage check) in one request at a time.
 * Returns null when another request holds the lock; that request completes the upgrade,
 * and until it does, private files stay readable from their original folder.
 *
 * @return array{types:array,files:array}|null
 */
function hmpd_run_upgrade(): ?array {
    if (!did_action('init')) {
        add_action('init', static function () { hmpd_run_upgrade(); }, 100);
        return null;
    }
    if (!hmpd_migration_lock()) return null;
    try {
        $types = hmpd_migrate_content_types();
        $files = hmpd_migrate_private_storage();
        hmpd_storage_check(true);
        update_option('hmpd_installed_version', HMPD_VERSION, false);
        delete_option('hmpd_rolled_back');
    } finally {
        hmpd_migration_unlock();
    }
    return ['types' => $types, 'files' => $files];
}

/**
 * Identifies the plugin files currently deployed. Replacing them (updater, reinstall, file copy)
 * gives the main file a new inode or change time, even when the version and contents are the same.
 */
function hmpd_deployment_id(): string {
    clearstatcache(true, HMPD_FILE);
    return HMPD_VERSION . ':' . (int) fileinode(HMPD_FILE) . ':' . (int) filectime(HMPD_FILE);
}

/**
 * After a rollback the same 1.0.2 files keep serving requests until 1.0.1 is installed; they must
 * not migrate again. Newly deployed files, activation or `upgrade migrate` upgrade normally.
 */
function hmpd_rollback_holds(): bool {
    return get_option('hmpd_rolled_back', '') === hmpd_deployment_id();
}

function hmpd_uploads_private_root(): string {
    $uploads = wp_upload_dir(null, false);
    return untrailingslashit((string) ($uploads['basedir'] ?? ''));
}

function hmpd_is_canonical_private_dir(string $dir): bool {
    $base = hmpd_uploads_private_root();
    $dir = wp_normalize_path(untrailingslashit($dir));
    $base = wp_normalize_path($base);
    if ($base === '' || !hmpd_path_within($dir, $base)) return false;
    $rel = ltrim(substr($dir, strlen($base)), '/');
    return (bool) preg_match('#^holmedia-press-desk-[a-z0-9]{20}/review-assets$#D', $rel);
}

/** Legacy locations that 1.0.x may have used. Read during migration only; never written. */
function hmpd_legacy_private_dirs(): array {
    $uploads = wp_upload_dir(null, false);
    $dirs = [];
    foreach (['hmpd_private_dir', 'hmpd_private_dir_legacy'] as $option) {
        $stored = (string) get_option($option, '');
        if ($stored !== '') $dirs[] = untrailingslashit($stored);
    }
    if (defined('HMPD_PRIVATE_DIR') && is_string(HMPD_PRIVATE_DIR) && HMPD_PRIVATE_DIR !== '') {
        $dirs[] = untrailingslashit(HMPD_PRIVATE_DIR);
    }
    if (!empty($uploads['basedir'])) {
        $dirs[] = untrailingslashit($uploads['basedir']) . '/hmpd-private/review-assets';
        foreach (glob(untrailingslashit($uploads['basedir']) . '/hmpd-private-*/review-assets') ?: [] as $found) {
            $dirs[] = untrailingslashit($found);
        }
    }
    foreach (hmpd_private_dir_sources() as $source) $dirs[] = $source;
    $out = [];
    foreach (array_unique($dirs) as $dir) {
        if ($dir !== '' && is_dir($dir) && !hmpd_is_canonical_private_dir($dir)) $out[] = $dir;
    }
    return $out;
}

/** Earlier folders an operator configured for migration (option or `--from`). */
function hmpd_private_dir_sources(): array {
    $out = [];
    foreach ((array) get_option('hmpd_private_dir_sources', []) as $source) {
        if (is_string($source) && $source !== '') $out[] = untrailingslashit($source);
    }
    return $out;
}

/** Reads a local file through the WordPress filesystem API; returns '' when it cannot be read. */
function hmpd_read_local(string $path): string {
    if ($path === '' || !is_file($path) || !is_readable($path)) return '';
    $bytes = hmpd_fs()->get_contents($path);
    return is_string($bytes) ? $bytes : '';
}

function hmpd_private_encrypt(string $plain): string {
    $key = hmpd_storage_key();
    if (strlen($key) !== 32) throw new RuntimeException('Private storage key is unavailable.');
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
    if (!is_string($cipher) || strlen($tag) !== 16) throw new RuntimeException('Private storage encryption failed.');
    return HMPD_STORAGE_MAGIC . $iv . $tag . $cipher;
}

function hmpd_private_decrypt(string $blob): ?string {
    if (!str_starts_with($blob, HMPD_STORAGE_MAGIC) || strlen($blob) < 33 || strlen(hmpd_storage_key()) !== 32) return null;
    $iv = substr($blob, 5, 12);
    $tag = substr($blob, 17, 16);
    $cipher = substr($blob, 33);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', hmpd_storage_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return is_string($plain) ? $plain : null;
}

function hmpd_private_is_encrypted_blob(string $blob): bool {
    return str_starts_with($blob, HMPD_STORAGE_MAGIC);
}

function hmpd_private_rel(string $name): string {
    return str_starts_with($name, 'quarantine/') ? 'quarantine/' . basename($name) : basename($name);
}

function hmpd_private_disk_path(string $name): string {
    return hmpd_private_dir() . '/' . hmpd_private_rel($name);
}

/** True until this version's storage migration has copied and verified every earlier file. */
function hmpd_private_migration_pending(): bool {
    $migrated = get_option('hmpd_storage_migrated');
    return !is_array($migrated) || ($migrated['version'] ?? '') !== HMPD_VERSION || (int) ($migrated['result']['failed'] ?? 1) > 0;
}

/**
 * Where a private file can be read: canonical storage, or, while migration is incomplete,
 * the same file in an earlier recorded folder (read only). Upgrades therefore never leave
 * a window in which existing review files are unavailable.
 */
function hmpd_private_read_path(string $name): string {
    $path = hmpd_private_disk_path($name);
    if (is_file($path) && is_readable($path)) return $path;
    if (!hmpd_private_migration_pending()) return '';
    foreach (hmpd_legacy_private_dirs() as $dir) {
        $legacy = $dir . '/' . hmpd_private_rel($name);
        if (is_file($legacy) && is_readable($legacy)) return $legacy;
    }
    return '';
}

function hmpd_private_exists(string $name): bool {
    return hmpd_private_read_path($name) !== '';
}

/** True only for a file in canonical encrypted storage. */
function hmpd_private_stored(string $name): bool {
    $path = hmpd_private_disk_path($name);
    return is_file($path) && is_readable($path);
}

function hmpd_private_bytes(string $name): ?string {
    $path = hmpd_private_read_path($name);
    if ($path === '' || !hmpd_storage_can_encrypt()) return null;
    $blob = hmpd_read_local($path);
    if (hmpd_private_is_encrypted_blob($blob)) return hmpd_private_decrypt($blob);
    // Unmigrated plaintext in an earlier folder is readable only until migration completes.
    return $blob !== '' ? $blob : null;
}

function hmpd_private_sha256(string $name): string {
    $bytes = hmpd_private_bytes($name);
    return is_string($bytes) ? hash('sha256', $bytes) : '';
}

function hmpd_private_matches(string $name, string $sha): bool {
    return preg_match('/^[a-f0-9]{64}$/D', $sha) && hash_equals($sha, hmpd_private_sha256($name));
}

function hmpd_private_write_bytes(string $name, string $plain): bool {
    if (!hmpd_storage_can_encrypt()) return false;
    $dir = hmpd_private_dir();
    if (!hmpd_is_canonical_private_dir($dir) || (!is_dir($dir) && !wp_mkdir_p($dir))) return false;
    hmpd_protect_private_dir($dir);
    $path = hmpd_private_disk_path($name);
    if (!wp_mkdir_p(dirname($path))) return false;
    return hmpd_private_write_bytes_at($path, $plain);
}

function hmpd_private_store_upload(string $tmp, string $name): bool {
    if (!is_uploaded_file($tmp) && !is_file($tmp)) return false;
    $plain = hmpd_read_local($tmp);
    return $plain !== '' && hmpd_private_write_bytes($name, $plain);
}

function hmpd_private_export(string $name, string $dest): bool {
    $plain = hmpd_private_bytes($name);
    if (!is_string($plain)) return false;
    if (!wp_mkdir_p(dirname($dest))) return false;
    return (bool) hmpd_fs()->put_contents($dest, $plain, 0644);
}

/**
 * Directory for short-lived decrypted copies: the system temp directory only. Never the
 * uploads tree, and never wp-content, which is get_temp_dir()'s last-resort fallback.
 * '' when no such directory is writable; callers then fail closed.
 */
function hmpd_private_temp_dir(): string {
    $dir = untrailingslashit(wp_normalize_path((string) sys_get_temp_dir()));
    if ($dir === '' || !is_dir($dir) || !wp_is_writable($dir)) return '';
    $uploads = wp_normalize_path(hmpd_uploads_private_root());
    if ($uploads !== '' && hmpd_path_within($dir, dirname($uploads))) return '';
    return $dir;
}

/** A unique temp path, registered before creation so it is removed at shutdown even after wp_die() or a fatal error. */
function hmpd_private_tempnam(string $suffix = ''): string {
    $dir = hmpd_private_temp_dir();
    if ($dir === '') return '';
    $path = $dir . '/hmpd-' . wp_generate_uuid4() . preg_replace('/[^a-z0-9.]/', '', strtolower($suffix));
    $GLOBALS['hmpd_private_temps'][] = $path;
    return $path;
}

function hmpd_private_temp_release(string $path): void {
    if ($path !== '' && is_file($path)) hmpd_fs()->delete($path);
}

function hmpd_private_temp(string $name): string {
    $plain = hmpd_private_bytes($name);
    if (!is_string($plain)) return '';
    $ext = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
    $tmp = hmpd_private_tempnam($ext !== '' ? '.' . $ext : '');
    if ($tmp === '') return '';
    if (!hmpd_fs()->put_contents($tmp, $plain, 0600)) {
        hmpd_private_temp_release($tmp);
        return '';
    }
    return $tmp;
}

function hmpd_private_send(string $name): void {
    $plain = hmpd_private_bytes($name);
    if (!is_string($plain)) return;
    header('Content-Length: ' . strlen($plain));
    echo $plain; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary asset body
}

add_action('shutdown', static function () {
    foreach ((array) ($GLOBALS['hmpd_private_temps'] ?? []) as $tmp) {
        if (is_string($tmp)) hmpd_private_temp_release($tmp);
    }
    $GLOBALS['hmpd_private_temps'] = [];
}, PHP_INT_MAX);

/** Records the folder 1.0.1 read from, once, so rollback can point 1.0.1 back at it. */
function hmpd_record_legacy_pointer(string $dir): void {
    if ($dir === '' || !is_dir($dir) || hmpd_is_canonical_private_dir($dir)) return;
    if (get_option('hmpd_private_dir_legacy', null) === null) update_option('hmpd_private_dir_legacy', untrailingslashit($dir), false);
}

/**
 * Copies verified legacy files into canonical encrypted storage. Idempotent.
 * Originals stay in place until a later operator cleanup so rollback can restore 1.0.1 reads.
 *
 * @return array{copied:int,skipped:int,failed:int,from:array<int,string>}
 */
function hmpd_migrate_private_storage(): array {
    $result = ['copied' => 0, 'skipped' => 0, 'failed' => 0, 'from' => []];
    if (!hmpd_storage_can_encrypt()) {
        $result['failed']++;
        return $result;
    }
    $dest = hmpd_private_dir();
    if (!hmpd_is_canonical_private_dir($dest) || !wp_mkdir_p($dest)) {
        $result['failed']++;
        return $result;
    }
    hmpd_protect_private_dir($dest);
    $failedIn = [];
    foreach (hmpd_legacy_private_dirs() as $legacy) {
        $result['from'][] = $legacy;
        $failedIn[$legacy] = 0;
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($legacy, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file->isFile()) continue;
            $rel = ltrim(substr(wp_normalize_path($file->getPathname()), strlen(wp_normalize_path($legacy))), '/');
            if ($rel === '' || str_contains($rel, '..') || preg_match('#(^|/)(\.htaccess|index\.php)$#', $rel)) continue;
            if (!preg_match('#^(?:quarantine/)?(?:thumb-)?[a-f0-9]{64}\.(?:png|jpg|jpeg|pdf|gif|webp)$#D', $rel) && !str_starts_with($rel, 'quarantine/')) continue;
            $target = $dest . '/' . $rel;
            $plain = hmpd_read_local($file->getPathname());
            if ($plain !== '' && hmpd_private_is_encrypted_blob($plain)) {
                $decoded = hmpd_private_decrypt($plain);
                $plain = is_string($decoded) ? $decoded : '';
            }
            if ($plain === '') { $result['failed']++; $failedIn[$legacy]++; continue; }
            if (is_file($target) && hash_equals(hash('sha256', $plain), hmpd_private_sha256_at($target))) {
                $result['skipped']++;
                continue;
            }
            if (!wp_mkdir_p(dirname($target)) || !hmpd_private_write_bytes_at($target, $plain)) {
                $result['failed']++;
                $failedIn[$legacy]++;
                continue;
            }
            $result['copied']++;
        }
    }
    foreach (hmpd_private_dir_sources() as $source) {
        if (($failedIn[$source] ?? 1) === 0) { hmpd_record_legacy_pointer($source); break; }
    }
    update_option('hmpd_storage_migrated', ['at' => time(), 'version' => HMPD_VERSION, 'result' => $result], false);
    return $result;
}

function hmpd_private_sha256_at(string $path): string {
    if (!is_file($path)) return '';
    $blob = hmpd_read_local($path);
    $plain = hmpd_private_is_encrypted_blob($blob) ? hmpd_private_decrypt($blob) : $blob;
    return is_string($plain) ? hash('sha256', $plain) : '';
}

function hmpd_private_write_bytes_at(string $path, string $plain): bool {
    $tmp = $path . '.tmp-' . wp_generate_password(8, false);
    if (!hmpd_fs()->put_contents($tmp, hmpd_private_encrypt($plain), 0600)) return false;
    if (!hmpd_fs()->move($tmp, $path, true)) {
        hmpd_fs()->delete($tmp);
        return false;
    }
    hmpd_chmod($path, 0600);
    return hash_equals(hash('sha256', $plain), hmpd_private_sha256_at($path));
}

/**
 * Points storage back at the folder 1.0.1 used. Canonical encrypted files and the originals
 * are both kept. Without a recorded folder the pointer is removed, so 1.0.1 resolves its
 * folder exactly as it did before the upgrade. Returns true when a recorded folder was restored.
 */
function hmpd_rollback_private_storage(): bool {
    delete_option('hmpd_storage_check');
    update_option('hmpd_rolled_back', hmpd_deployment_id(), false);
    update_option('hmpd_installed_version', '1.0.1', false);
    $prior = get_option('hmpd_private_dir_legacy', '');
    if (is_string($prior) && $prior !== '' && is_dir($prior)) {
        update_option('hmpd_private_dir', $prior, false);
        return true;
    }
    delete_option('hmpd_private_dir');
    return false;
}
