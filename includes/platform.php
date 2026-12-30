<?php
if (!defined('ABSPATH')) exit;

/** Operates the desk: drafts, client assignment, publication, organizations. Granted to administrators. */
const HMPD_CAP_OPERATE = 'hmpd_operate';
/** Final authority for owner approval and permanent published-release edits. Granted per user. */
const HMPD_CAP_OWNER = 'hmpd_owner';
/** Client reviewer capability. The earlier hm_review_client capability is still accepted on upgraded sites. */
const HMPD_CAP_REVIEW = 'hmpd_review_client';

function hmpd_asset_url(string $path): string {
    return plugins_url('assets/' . ltrim($path, '/'), HMPD_FILE);
}

/** Private pages are standalone documents without the theme; print only the named Press Desk asset. */
function hmpd_print_style(string $handle, string $path): void {
    wp_enqueue_style($handle, hmpd_asset_url($path), [], HMPD_VERSION);
    wp_print_styles([$handle]);
}

function hmpd_print_script(string $handle, string $path): void {
    wp_enqueue_script($handle, hmpd_asset_url($path), [], HMPD_VERSION, ['strategy' => 'defer']);
    wp_print_scripts([$handle]);
}

/** Records an operational failure in the PHP error log when WP_DEBUG is enabled. */
function hmpd_log(string $message): void {
    if (defined('WP_DEBUG') && WP_DEBUG) {
        error_log('[Press Desk] ' . $message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug-only diagnostics
    }
}

/** Sanitized request method, URI and site-relative path for routing private pages. */
function hmpd_request_method(): string {
    $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD']))) : '';
    return $method !== '' ? $method : 'GET';
}

function hmpd_request_uri(): string {
    return isset($_SERVER['REQUEST_URI']) ? sanitize_url(wp_unslash($_SERVER['REQUEST_URI'])) : '';
}

function hmpd_request_path(): string {
    return trim((string) wp_parse_url(hmpd_request_uri(), PHP_URL_PATH), '/');
}

/**
 * Filter the rendered page for templates that bypass the_content. The buffer is
 * closed explicitly on shutdown, before core flushes remaining buffers.
 */
function hmpd_start_response_filter(callable $filter): void {
    if (!ob_start($filter)) return;
    $level = ob_get_level();
    add_action('shutdown', static function() use ($level) {
        while (ob_get_level() >= $level && ob_get_level() > 0) {
            ob_end_flush();
        }
    }, 0);
}

/** Local-disk WordPress filesystem for private review storage. Never prompts for FTP credentials. */
function hmpd_fs(): WP_Filesystem_Base {
    static $fs = null;
    if ($fs === null) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
        $fs = new WP_Filesystem_Direct(null);
    }
    return $fs;
}

/**
 * Allowed markup for Press Desk review panels: post HTML plus the form controls those panels render.
 * Controls keep the styling, labelling and accessibility hooks core allows on post HTML; event
 * handlers, inline style and form-overriding attributes (formaction and similar) stay stripped.
 */
function hmpd_kses_panel(): array {
    static $allowed = null;
    if ($allowed !== null) return $allowed;
    $global = ['class' => true, 'id' => true, 'title' => true, 'role' => true, 'hidden' => true, 'lang' => true, 'dir' => true, 'data-*' => true,
        'aria-label' => true, 'aria-labelledby' => true, 'aria-describedby' => true, 'aria-details' => true, 'aria-hidden' => true,
        'aria-controls' => true, 'aria-expanded' => true, 'aria-current' => true, 'aria-live' => true, 'aria-invalid' => true,
        'aria-required' => true, 'aria-pressed' => true, 'aria-disabled' => true];
    $field = ['type' => true, 'name' => true, 'value' => true, 'checked' => true, 'selected' => true, 'required' => true, 'disabled' => true,
        'readonly' => true, 'placeholder' => true, 'min' => true, 'max' => true, 'step' => true, 'accept' => true, 'multiple' => true,
        'form' => true, 'rows' => true, 'cols' => true, 'maxlength' => true, 'pattern' => true, 'autocomplete' => true, 'for' => true, 'label' => true];
    $allowed = wp_kses_allowed_html('post');
    $allowed['form'] = $global + ['action' => true, 'method' => true, 'enctype' => true, 'target' => true, 'novalidate' => true, 'name' => true, 'accept-charset' => true];
    foreach (['input', 'select', 'option', 'optgroup', 'textarea', 'button', 'label', 'fieldset', 'legend', 'output'] as $tag) $allowed[$tag] = $global + $field;
    foreach (['details', 'summary', 'template', 'progress'] as $tag) $allowed[$tag] = $global + ['open' => true, 'value' => true, 'max' => true];
    return $allowed;
}

function hmpd_chmod(string $path, int $mode): bool {
    return file_exists($path) && hmpd_fs()->chmod($path, $mode);
}


/** Streams a private file in bounded chunks; exports can exceed memory limits. */
function hmpd_send_file(string $path): void {
    $h = fopen($path, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a verified private file
    if (!$h) return;
    while (!feof($h)) {
        echo fread($h, 1048576); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.AlternativeFunctions.file_system_operations_fread -- binary file body
    }
    fclose($h); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the stream opened above
}

/** Site profiles may switch the product off for a given request; default on once activated. */
function hmpd_enabled(): bool {
    return (bool) apply_filters('hmpd_enabled', true);
}

function hmpd_brand(): string {
    return (string) hmpd_setting('organization_name');
}

function hmpd_contact_email(): string {
    return (string) hmpd_setting('contact_email');
}

function hmpd_is_owner(int $user_id = 0): bool {
    $user_id = $user_id ?: get_current_user_id();
    return $user_id > 0 && user_can($user_id, HMPD_CAP_OWNER) && user_can($user_id, HMPD_CAP_OPERATE);
}

/**
 * Canonical private review storage: an unguessable directory resolved at runtime
 * with wp_upload_dir(). Earlier storage locations are read only during migration and
 * are never used for new writes.
 */
function hmpd_private_dir(): string {
    $uploads = wp_upload_dir(null, false);
    $base = untrailingslashit((string) ($uploads['basedir'] ?? ''));
    $stored = (string) get_option('hmpd_private_dir', '');
    if ($stored !== '' && function_exists('hmpd_is_canonical_private_dir') && hmpd_is_canonical_private_dir($stored)) {
        return $stored;
    }
    if ($stored !== '' && get_option('hmpd_private_dir_legacy', null) === null) {
        update_option('hmpd_private_dir_legacy', $stored, false);
    }
    $token = (string) get_option('hmpd_storage_token', '');
    if (!preg_match('/^[a-z0-9]{20}$/D', $token)) {
        // Concurrent first requests must agree on one folder, or files written to the loser's folder are orphaned.
        $token = hmpd_option_init('hmpd_storage_token', strtolower(wp_generate_password(20, false)));
        if (!preg_match('/^[a-z0-9]{20}$/D', $token)) {
            $token = strtolower(wp_generate_password(20, false));
            update_option('hmpd_storage_token', $token, false);
        }
    }
    $dir = $base . '/holmedia-press-desk-' . $token . '/review-assets';
    update_option('hmpd_private_dir', $dir, false);
    return $dir;
}

function hmpd_activate(): void {
    $admin = get_role('administrator');
    if ($admin && !$admin->has_cap(HMPD_CAP_OPERATE)) $admin->add_cap(HMPD_CAP_OPERATE);

    hmpd_ensure_reviewer_roles();

    $owners = get_users(['capability' => HMPD_CAP_OWNER, 'fields' => 'ID', 'number' => 1]);
    if (!$owners) {
        $current = wp_get_current_user();
        if ($current && $current->exists() && $current->has_cap('manage_options')) $current->add_cap(HMPD_CAP_OWNER);
        // Existing installations designated user 1 as the Press Desk owner; keep that authority.
        $legacy = get_userdata(1);
        if ($legacy && $legacy->has_cap('manage_options') && hmpd_has_existing_releases()) $legacy->add_cap(HMPD_CAP_OWNER);
    }

    hmpd_run_upgrade();

    if (function_exists('hmpd_pressroom_register')) hmpd_pressroom_register();
    flush_rewrite_rules();
}

function hmpd_has_existing_releases(): bool {
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time upgrade probe; must see releases in every status, uncached
    return (bool) $wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_type IN (%s,%s) LIMIT 1", 'hmpd_release', 'hm_release'));
}

// Upgrades run at init 100, after every post type is registered, so a legacy type owned by another plugin is detected.
add_action('plugins_loaded', static function () {
    if (get_option('hmpd_installed_version') === HMPD_VERSION || hmpd_rollback_holds()) return;
    hmpd_run_upgrade();
}, 5);

register_deactivation_hook(HMPD_FILE, static function () { flush_rewrite_rules(); });
