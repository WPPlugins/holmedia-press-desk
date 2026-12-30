<?php
/**
 * Press Desk tool endpoint, reachable only through holMedia Central with a site-issued access token.
 * Every call runs as the consenting WordPress user and is confined to the intersection of the rooms
 * Central authorizes for this installation (X-HMPD-Rooms) and the rooms the owner selected on this site.
 * Client approval, published-revision commit and Central entitlements are never reachable from here.
 */
if (!defined('ABSPATH')) exit;

final class HMPD_MCP {
    const MAX_BODY = 9000000;

    static function obj($p = [], $r = []) { return ['type' => 'object', 'properties' => (object) $p, 'required' => $r, 'additionalProperties' => false]; }
    static function str($max = 512, $min = 0) { return ['type' => 'string', 'minLength' => $min, 'maxLength' => $max]; }
    static function id() { return ['type' => 'integer', 'minimum' => 1, 'maximum' => PHP_INT_MAX]; }
    static function hash() { return ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'minLength' => 64, 'maxLength' => 64]; }
    static function en($v) { return ['type' => 'string', 'enum' => $v]; }
    static function room() { return ['type' => 'string', 'pattern' => '^client-[1-9][0-9]{0,18}$', 'minLength' => 8, 'maxLength' => 26]; }
    static function date() { return ['type' => 'string', 'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}$', 'minLength' => 10, 'maxLength' => 10]; }
    static function site() { return self::str(2048, 8); }

    static function tool($n, $title, $d, $s, $scope, $read = false, $idem = false, $openWorld = false) {
        $security = [['type' => 'oauth2', 'scopes' => [$scope]]];
        return ['name' => $n, 'title' => $title, 'description' => $d, 'inputSchema' => $s, 'annotations' => ['readOnlyHint' => $read, 'destructiveHint' => false, 'idempotentHint' => $idem, 'openWorldHint' => $openWorld], 'securitySchemes' => $security, '_meta' => ['securitySchemes' => $security]];
    }

    static function tools(): array {
        $write = static fn(array $p, array $r) => self::obj(['expected_site' => self::site()] + $p, array_merge(['expected_site'], $r));
        return [
            self::tool('press_site_identity', 'Press Desk identity', 'Returns this press site, its connected client rooms visible to you, your granted operations and whether publication from ChatGPT is enabled. Call first; pass its site value as expected_site on every write.', self::obj(), 'content:read', true, true),
            self::tool('list_clients', 'List client rooms', 'Lists the client rooms (press rooms) you may work in, with their room keys.', self::obj(), 'content:read', true, true),
            self::tool('list_releases', 'List releases', 'Lists press releases in your connected client rooms, newest first. Filter by room and status.', self::obj(['room' => self::room(), 'status' => self::en(['draft', 'pending', 'publish', 'any']), 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50], 'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 10000]]), 'content:read', true, true),
            self::tool('get_release', 'Get release', 'Returns one release with its exact review version hash (review_sha256), media version hash and, when published, the revision fingerprint needed to stage a correction.', self::obj(['id' => self::id()], ['id']), 'content:read', true, true),
            self::tool('get_review_status', 'Get review status', 'Returns whether the client has approved the exact current version, publication readiness and the review history including client feedback.', self::obj(['id' => self::id()], ['id']), 'content:read', true, true),
            self::tool('create_release_draft', 'Create release draft', 'Creates a private draft release in one client room. Never public. Repeating the same external_id returns the existing draft instead of creating another.', $write(['room' => self::room(), 'external_id' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9._:-]{8,128}$', 'minLength' => 8, 'maxLength' => 128], 'title' => self::str(200, 1), 'content' => self::str(1000000, 1), 'excerpt' => self::str(500), 'release_date' => self::date(), 'topic' => self::str(120)], ['room', 'external_id', 'title', 'content']), 'content:write', false, true),
            self::tool('update_release_draft', 'Update release draft', 'Changes a draft or pending release. Requires the current review_sha256; any change invalidates an earlier client approval.', $write(['id' => self::id(), 'expected_review_sha256' => self::hash(), 'title' => self::str(200, 1), 'content' => self::str(1000000, 1), 'excerpt' => self::str(500), 'release_date' => self::date(), 'topic' => self::str(120)], ['id', 'expected_review_sha256']), 'content:write'),
            self::tool('request_client_review', 'Request client review', 'Submits a complete draft for review by the client\'s authorized reviewers. Only the client can approve; this tool cannot.', $write(['id' => self::id(), 'expected_review_sha256' => self::hash()], ['id', 'expected_review_sha256']), 'content:write', false, true),
            self::tool('stage_published_revision', 'Stage published correction', 'Stages a correction to a published release as a private WordPress revision. The site owner reviews and commits it in Press Desk; it is not live until then.', $write(['id' => self::id(), 'expected_fingerprint' => self::hash(), 'content' => self::str(1000000, 1), 'title' => self::str(120, 1), 'excerpt' => self::str(160)], ['id', 'expected_fingerprint', 'content']), 'content:write'),
            self::tool('attach_media', 'Attach private media', 'Attaches a PNG, JPEG or PDF (base64, about 6 MB maximum) to a draft or pending release as private review media. It becomes public only when the approved release is published.', $write(['id' => self::id(), 'expected_review_sha256' => self::hash(), 'filename' => self::str(200, 1), 'content_base64' => self::str(8800000, 4), 'caption' => self::str(300, 1), 'credit' => self::str(300, 1)], ['id', 'expected_review_sha256', 'filename', 'content_base64', 'caption', 'credit']), 'media:write'),
            self::tool('publish_approved_release', 'Publish approved release', 'Publishes a release whose exact current version the client approved. First call without confirm_plan_sha256 returns the publication plan; show it to the user and call again with its plan_sha256 to publish.', $write(['id' => self::id(), 'expected_review_sha256' => self::hash(), 'expected_media_sha256' => self::hash(), 'confirm_plan_sha256' => self::hash()], ['id', 'expected_review_sha256', 'expected_media_sha256']), 'release:execute', false, true, true),
        ];
    }

    static function rpc($id, $v, $error = false) { return HMPD_OAuth::response(['jsonrpc' => '2.0', 'id' => $id, ($error ? 'error' : 'result') => $v]); }

    static function valid($v, $s) {
        $type = $s['type'] ?? null;
        if ($type === 'object') {
            if (!is_array($v) || ($v && array_is_list($v))) return false;
            $p = (array) $s['properties'];
            if (array_diff(array_keys($v), array_keys($p)) || array_diff($s['required'] ?? [], array_keys($v))) return false;
            foreach ($v as $k => $a) if (!self::valid($a, $p[$k])) return false;
            return true;
        }
        if ($type === 'integer') return is_int($v) && $v >= ($s['minimum'] ?? PHP_INT_MIN) && $v <= ($s['maximum'] ?? PHP_INT_MAX);
        if ($type === 'string') return is_string($v) && strlen($v) >= ($s['minLength'] ?? 0) && strlen($v) <= ($s['maxLength'] ?? 2048) && (!isset($s['enum']) || in_array($v, $s['enum'], true)) && (!isset($s['pattern']) || preg_match('/' . $s['pattern'] . '/D', $v) === 1);
        return false;
    }

    /** Effective room scope as hmpd_client term IDs: Central's allocation intersected with the local owner selection. */
    static function scope(WP_REST_Request $r): array {
        $c = hmpd_connection();
        $installation = (string) $r->get_header('x_hmpd_installation');
        if (!$c || $installation === '' || !hash_equals(hmpd_connect_installation(), $installation)) return [];
        $header = (string) $r->get_header('x_hmpd_rooms');
        if ($header === '' || strlen($header) > 4096) return [];
        $keys = array_intersect(explode(',', $header), $c['rooms']);
        return array_values(array_unique(array_filter(array_map('hmpd_room_term', $keys))));
    }

    static function handle(WP_REST_Request $r) {
        if (!is_ssl()) return HMPD_OAuth::fail('https_required', 403);
        if (strlen((string) $r->get_body()) > self::MAX_BODY) return HMPD_OAuth::fail('request_too_large', 413);
        $grant = HMPD_OAuth::grant($r);
        if (!$grant) return HMPD_OAuth::fail('invalid_token', 401);
        $scope = self::scope($r);
        if (!$scope) return HMPD_OAuth::fail('no_connected_rooms', 403);
        $a = $r->get_json_params();
        if (!is_array($a) || array_is_list($a) || ($a['jsonrpc'] ?? null) !== '2.0' || !is_string($a['method'] ?? null) || strlen($a['method']) > 80 || (isset($a['params']) && (!is_array($a['params']) || ($a['params'] && array_is_list($a['params']))))) return self::rpc(null, ['code' => -32600, 'message' => 'Invalid request'], true);
        $id = $a['id'] ?? null;
        if (!is_null($id) && !is_int($id) && !is_string($id)) return self::rpc(null, ['code' => -32600, 'message' => 'Invalid request ID'], true);
        $method = $a['method'];
        if ($method === 'initialize') {
            $requested = $a['params']['protocolVersion'] ?? '';
            return self::rpc($id, ['protocolVersion' => in_array($requested, ['2025-11-25', '2025-06-18', '2025-03-26'], true) ? $requested : '2025-06-18', 'capabilities' => ['tools' => (object) []], 'serverInfo' => ['name' => 'holmedia-press-desk', 'version' => HMPD_VERSION]]);
        }
        if (!array_key_exists('id', $a)) return new WP_REST_Response(null, 202);
        if ($method === 'ping') return self::rpc($id, (object) []);
        if ($method === 'tools/list') return self::rpc($id, ['tools' => array_values(array_filter(self::tools(), static fn($t) => in_array($t['securitySchemes'][0]['scopes'][0], $grant['scope'], true)))]);
        if ($method !== 'tools/call') return self::rpc($id, ['code' => -32601, 'message' => 'Method not found'], true);
        $name = $a['params']['name'] ?? null;
        $args = $a['params']['arguments'] ?? [];
        $tool = null;
        foreach (self::tools() as $t) {
            if ($t['name'] === $name) { $tool = $t; break; }
        }
        if (!$tool) return self::rpc($id, ['code' => -32602, 'message' => 'Unknown tool'], true);
        if (!in_array($tool['securitySchemes'][0]['scopes'][0], $grant['scope'], true)) return HMPD_OAuth::fail('insufficient_scope', 403);
        if (!self::valid($args, $tool['inputSchema'])) return self::rpc($id, ['code' => -32602, 'message' => 'Invalid tool arguments'], true);
        if (isset($args['expected_site']) && $args['expected_site'] !== home_url('/')) return self::rpc($id, ['code' => -32602, 'message' => 'Site identity mismatch'], true);
        $previous = get_current_user_id();
        wp_set_current_user((int) $grant['user']);
        try {
            $v = HMPD_Tools::dispatch($name, $args, $grant, $scope);
        } catch (Throwable $e) {
            $v = new WP_Error('hmpd_operation_unverified', 'Operation failed or may be partial. Read current state before retrying.');
        } finally {
            wp_set_current_user($previous);
        }
        if (is_wp_error($v)) return self::rpc($id, ['isError' => true, 'content' => [['type' => 'text', 'text' => $v->get_error_code() . ': ' . $v->get_error_message()]]]);
        $j = wp_json_encode($v);
        if (!is_string($j)) return self::rpc($id, ['code' => -32603, 'message' => 'Readback encoding failed; read current state.'], true);
        return self::rpc($id, ['structuredContent' => $v, 'content' => [['type' => 'text', 'text' => $j]], 'isError' => false]);
    }
}

final class HMPD_Tools {
    const PLAN_TTL = 900;

    static function dispatch(string $n, array $a, array $g, array $scope) {
        return match ($n) {
            'press_site_identity' => self::identity($g, $scope),
            'list_clients' => self::clients($scope),
            'list_releases' => self::releases($a, $scope),
            'get_release' => self::get($a['id'], $scope),
            'get_review_status' => self::status($a['id'], $scope),
            'create_release_draft' => self::create($a, $scope),
            'update_release_draft' => self::update($a, $scope),
            'request_client_review' => self::request_review($a, $scope),
            'stage_published_revision' => self::stage($a, $scope),
            'attach_media' => self::attach($a, $scope),
            'publish_approved_release' => self::publish($a, $scope),
            default => new WP_Error('unknown_tool', 'Unknown operation.'),
        };
    }

    static function err(string $code, string $message): WP_Error { return new WP_Error($code, $message); }

    static function rooms_of(int $id): array {
        $terms = wp_get_object_terms($id, 'hmpd_client', ['fields' => 'ids']);
        return is_wp_error($terms) ? [] : array_map('intval', $terms);
    }

    /** A release is in scope only if it has rooms and every one of them is authorized. Out-of-scope and missing are indistinguishable. */
    static function release($id, array $scope) {
        $p = get_post((int) $id);
        if (!$p || $p->post_type !== 'hmpd_release' || in_array($p->post_status, ['trash', 'auto-draft', 'inherit'], true)) return self::err('not_found', 'Release not found in your connected client rooms.');
        $rooms = self::rooms_of((int) $p->ID);
        if (!$rooms || array_diff($rooms, $scope) || !hmpd_review_can_access((int) $p->ID)) return self::err('not_found', 'Release not found in your connected client rooms.');
        return $p;
    }

    static function editable($id, array $scope, string $expected) {
        $p = self::release($id, $scope);
        if (is_wp_error($p)) return $p;
        if (!in_array($p->post_status, ['draft', 'pending'], true) || get_post_meta($p->ID, '_hmpd_archival_immutable', true)) return self::err('not_editable', 'Only draft or pending releases can be changed here. Use stage_published_revision for a published release.');
        if (!current_user_can('edit_post', $p->ID)) return self::err('forbidden', 'Your WordPress account cannot edit this release.');
        if (!hash_equals(hmpd_review_version(hmpd_review_snapshot($p->ID)), $expected)) return self::err('version_conflict', 'The release changed. Read it again and retry with the current review_sha256.');
        return $p;
    }

    static function revision(int $id): string {
        $snapshot = hmpd_review_snapshot($id);
        $version = hmpd_review_version($snapshot);
        if (get_post_meta($id, '_hmpd_review_last_version', true) !== $version) {
            hmpd_review_event($id, ['type' => 'revision', 'version_sha256' => $version, 'snapshot' => $snapshot, 'origin' => 'chatgpt']);
            update_post_meta($id, '_hmpd_review_last_version', $version);
        }
        return $version;
    }

    static function safe_html(string $html) {
        $clean = wp_kses_post($html);
        if ($clean !== $html) return self::err('unsafe_markup', 'The HTML contains markup WordPress would remove. Use plain paragraphs, headings, lists and links.');
        if (trim(wp_strip_all_tags($clean)) === '') return self::err('empty_content', 'Release content is empty.');
        return $clean;
    }

    static function valid_date(string $d): bool {
        return (bool) preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $d, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    static function summary(WP_Post $p): array {
        $id = (int) $p->ID;
        $snapshot = hmpd_review_snapshot($id);
        return [
            'id' => $id, 'title' => $p->post_title, 'status' => $p->post_status,
            'rooms' => array_map('hmpd_room_key', self::rooms_of($id)),
            'release_date' => (string) get_post_meta($id, '_hmpd_release_date', true),
            'modified_gmt' => $p->post_modified_gmt,
            'review_sha256' => hmpd_review_version($snapshot),
            'client_approved' => hmpd_review_approval_valid($id, $snapshot),
        ];
    }

    static function identity(array $g, array $scope): array {
        return ['site' => home_url('/'), 'name' => get_bloginfo('name'), 'product' => 'holmedia-press-desk', 'version' => HMPD_VERSION, 'scopes' => $g['scope'], 'rooms' => array_map('hmpd_room_key', $scope), 'publication_enabled' => in_array('release:execute', $g['scope'], true)];
    }

    static function clients(array $scope): array {
        $out = [];
        foreach ($scope as $term_id) {
            $t = get_term($term_id, 'hmpd_client');
            if ($t instanceof WP_Term) $out[] = ['room' => hmpd_room_key((int) $t->term_id), 'name' => $t->name, 'slug' => $t->slug];
        }
        return ['clients' => $out];
    }

    static function releases(array $a, array $scope) {
        $terms = $scope;
        if (isset($a['room'])) {
            $t = hmpd_room_term($a['room']);
            if (!$t || !in_array($t, $scope, true)) return self::err('not_found', 'Client room not found in your connected rooms.');
            $terms = [$t];
        }
        $status = $a['status'] ?? 'any';
        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- room isolation requires filtering by the client room taxonomy
        $ids = get_posts(['post_type' => 'hmpd_release', 'post_status' => $status === 'any' ? ['draft', 'pending', 'publish', 'future'] : [$status], 'tax_query' => [['taxonomy' => 'hmpd_client', 'field' => 'term_id', 'terms' => $terms, 'include_children' => false]], 'orderby' => ['modified' => 'DESC', 'ID' => 'DESC'], 'numberposts' => 500, 'fields' => 'ids', 'suppress_filters' => false]);
        $rows = [];
        foreach ($ids as $id) {
            $p = self::release($id, $scope);
            if (!is_wp_error($p)) $rows[] = $p;
        }
        $offset = (int) ($a['offset'] ?? 0);
        $limit = (int) ($a['limit'] ?? 20);
        return ['total' => count($rows), 'releases' => array_map([self::class, 'summary'], array_slice($rows, $offset, $limit))];
    }

    static function get($id, array $scope) {
        $p = self::release($id, $scope);
        if (is_wp_error($p)) return $p;
        $id = (int) $p->ID;
        $assets = [];
        foreach ((array) get_post_meta($id, '_hmpd_private_assets', true) as $asset) {
            if (is_array($asset)) $assets[] = array_intersect_key($asset, array_flip(['filename', 'sha256', 'mime', 'bytes', 'width', 'height', 'caption', 'credit']))
                + ['publishable' => hmpd_is_publishable_sha($id, (string) ($asset['sha256'] ?? ''))];
        }
        return self::summary($p) + [
            'content' => $p->post_content, 'excerpt' => $p->post_excerpt,
            'topic' => (string) get_post_meta($id, '_hmpd_product_category', true),
            'purpose' => hmpd_review_purpose($id),
            'private_media' => $assets,
            'media_sha256' => function_exists('hpmp_effective_version') ? hpmp_effective_version($id) : '',
            'published_fingerprint' => $p->post_status === 'publish' && function_exists('hpmp_pubedit_fingerprint') ? hpmp_pubedit_fingerprint($p) : null,
            'permalink' => $p->post_status === 'publish' ? get_permalink($id) : null,
            'archival_immutable' => (bool) get_post_meta($id, '_hmpd_archival_immutable', true),
        ];
    }

    static function status($id, array $scope) {
        $p = self::release($id, $scope);
        if (is_wp_error($p)) return $p;
        $id = (int) $p->ID;
        $snapshot = hmpd_review_snapshot($id);
        $approval = get_post_meta($id, '_hmpd_client_approval', true);
        $valid = hmpd_review_approval_valid($id, $snapshot);
        $reviewer = is_array($approval) && !empty($approval['reviewer_id']) ? get_user_by('id', (int) $approval['reviewer_id']) : null;
        $events = [];
        foreach (array_slice(array_reverse((array) get_post_meta($id, '_hmpd_review_event', false)), 0, 50) as $e) {
            if (!is_array($e)) continue;
            $row = ['type' => (string) ($e['type'] ?? ''), 'at' => (string) ($e['at'] ?? ''), 'version_sha256' => (string) ($e['version_sha256'] ?? '')];
            if (($e['type'] ?? '') === 'feedback') $row += ['location' => (string) ($e['location'] ?? ''), 'feedback' => (string) ($e['feedback'] ?? '')];
            $events[] = $row;
        }
        return [
            'id' => $id, 'status' => $p->post_status, 'review_sha256' => hmpd_review_version($snapshot),
            'complete_for_review' => hmpd_review_snapshot_complete($snapshot),
            'client_approval' => ['valid_for_current_version' => $valid, 'approved_at' => $valid ? (string) ($approval['approved_at'] ?? '') : null, 'reviewer' => $valid && $reviewer ? $reviewer->display_name : null],
            'ready_to_publish' => function_exists('hpmp_workflow_publisher_ready') && hpmp_workflow_publisher_ready($id),
            'events' => $events,
        ];
    }

    static function create(array $a, array $scope) {
        $term = hmpd_room_term($a['room']);
        if (!$term || !in_array($term, $scope, true)) return self::err('not_found', 'Client room not found in your connected rooms.');
        if (!current_user_can('edit_posts')) return self::err('forbidden', 'Your WordPress account cannot create releases.');
        if (isset($a['release_date']) && !self::valid_date($a['release_date'])) return self::err('invalid_date', 'release_date must be a real calendar date.');
        $content = self::safe_html($a['content']);
        if (is_wp_error($content)) return $content;
        $lock = 'hmpd_ext_' . hash('sha256', $a['external_id']);
        if (!add_option($lock, 0, '', false)) {
            $existing = (int) get_option($lock, 0);
            if (!$existing) return self::err('in_progress', 'A draft with this external_id is being created. Retry shortly.');
            $r = self::get($existing, $scope);
            return is_wp_error($r) ? self::err('external_id_conflict', 'This external_id is already used outside your connected rooms.') : $r + ['created' => false];
        }
        $id = wp_insert_post(wp_slash(['post_type' => 'hmpd_release', 'post_status' => 'draft', 'post_title' => sanitize_text_field($a['title']), 'post_content' => $content, 'post_excerpt' => sanitize_textarea_field($a['excerpt'] ?? ''), 'post_author' => get_current_user_id()]), true);
        if (is_wp_error($id) || !$id) { delete_option($lock); return self::err('create_failed', 'The draft could not be created.'); }
        wp_set_object_terms($id, [$term], 'hmpd_client');
        update_post_meta($id, '_hmpd_external_id', $a['external_id']);
        if (isset($a['release_date'])) update_post_meta($id, '_hmpd_release_date', $a['release_date']);
        if (isset($a['topic'])) update_post_meta($id, '_hmpd_product_category', sanitize_text_field($a['topic']));
        update_option($lock, (int) $id, false);
        self::revision((int) $id);
        return self::get($id, $scope) + ['created' => true];
    }

    static function update(array $a, array $scope) {
        $p = self::editable($a['id'], $scope, $a['expected_review_sha256']);
        if (is_wp_error($p)) return $p;
        $fields = array_intersect_key($a, array_flip(['title', 'content', 'excerpt', 'release_date', 'topic']));
        if (!$fields) return self::err('no_changes', 'Provide at least one field to change.');
        if (isset($a['release_date']) && !self::valid_date($a['release_date'])) return self::err('invalid_date', 'release_date must be a real calendar date.');
        $post = ['ID' => (int) $p->ID];
        if (isset($a['title'])) $post['post_title'] = sanitize_text_field($a['title']);
        if (isset($a['excerpt'])) $post['post_excerpt'] = sanitize_textarea_field($a['excerpt']);
        if (isset($a['content'])) {
            $content = self::safe_html($a['content']);
            if (is_wp_error($content)) return $content;
            $post['post_content'] = $content;
        }
        if (count($post) > 1) {
            $r = wp_update_post(wp_slash($post), true);
            if (is_wp_error($r)) return self::err('update_failed', 'The release could not be updated.');
        }
        if (isset($a['release_date'])) update_post_meta($p->ID, '_hmpd_release_date', $a['release_date']);
        if (isset($a['topic'])) update_post_meta($p->ID, '_hmpd_product_category', sanitize_text_field($a['topic']));
        self::revision((int) $p->ID);
        return self::get($p->ID, $scope);
    }

    static function request_review(array $a, array $scope) {
        $p = self::editable($a['id'], $scope, $a['expected_review_sha256']);
        if (is_wp_error($p)) return $p;
        if (!hmpd_review_snapshot_complete(hmpd_review_snapshot($p->ID))) return self::err('incomplete', 'A release needs a client room, title, content, topic and a valid release date before review.');
        if ($p->post_status === 'draft') {
            $r = wp_update_post(['ID' => (int) $p->ID, 'post_status' => 'pending'], true);
            if (is_wp_error($r) || get_post_status($p->ID) !== 'pending') return self::err('review_request_failed', 'The release could not be submitted for review.');
            hmpd_review_event((int) $p->ID, ['type' => 'review_requested', 'version_sha256' => self::revision((int) $p->ID), 'origin' => 'chatgpt']);
        }
        return ['id' => (int) $p->ID, 'status' => 'pending', 'review_sha256' => hmpd_review_version(hmpd_review_snapshot($p->ID)), 'review_url' => home_url('/review/' . (int) $p->ID . '/'), 'note' => 'Only the client\'s authorized reviewers can approve this version, signed in at review_url.'];
    }

    static function stage(array $a, array $scope) {
        $p = self::release($a['id'], $scope);
        if (is_wp_error($p)) return $p;
        if ($p->post_status !== 'publish') return self::err('not_published', 'Only published releases take staged corrections. Use update_release_draft for drafts.');
        if (!function_exists('hpmp_pubedit_stage')) return self::err('unavailable', 'Published revision editing is unavailable.');
        $identity = isset($a['title']) || isset($a['excerpt']);
        $r = hpmp_pubedit_stage((int) $p->ID, $a['expected_fingerprint'], 'html', ['content' => $a['content'], 'edit_identity' => $identity, 'title' => $a['title'] ?? $p->post_title, 'excerpt' => $a['excerpt'] ?? $p->post_excerpt]);
        if (is_wp_error($r)) return $r;
        return $r + ['commit_url' => hpmp_pubedit_url((int) $p->ID), 'note' => 'Staged privately. The site owner must review and commit it in Press Desk before it is live.'];
    }

    static function attach(array $a, array $scope) {
        $p = self::editable($a['id'], $scope, $a['expected_review_sha256']);
        if (is_wp_error($p)) return $p;
        if (!current_user_can('upload_files')) return self::err('forbidden', 'Your WordPress account cannot upload files.');
        $bytes = base64_decode($a['content_base64'], true); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- MCP file upload payload, validated by type, size and SHA-256 below
        if ($bytes === false || $bytes === '') return self::err('invalid_file', 'content_base64 is not valid base64.');
        $tmp = hmpd_private_tempnam();
        if ($tmp === '' || !hmpd_fs()->put_contents($tmp, $bytes, 0600)) { hmpd_private_temp_release($tmp); return self::err('store_failed', 'The file could not be received.'); }
        try {
            $asset = hmpd_review_store_private_asset((int) $p->ID, $tmp, $a['filename'], sanitize_text_field($a['caption']), sanitize_text_field($a['credit']), false);
        } finally {
            hmpd_private_temp_release($tmp);
        }
        if (is_wp_error($asset)) return $asset;
        $version = self::revision((int) $p->ID);
        return ['id' => (int) $p->ID, 'asset' => array_intersect_key($asset, array_flip(['filename', 'sha256', 'mime', 'bytes', 'width', 'height', 'caption', 'credit'])), 'review_sha256' => $version, 'note' => 'Any earlier client approval no longer matches; request client review again.'];
    }

    static function publish(array $a, array $scope) {
        $p = self::release($a['id'], $scope);
        if (is_wp_error($p)) return $p;
        $id = (int) $p->ID;
        if ($p->post_status === 'publish') return ['id' => $id, 'status' => 'already_published', 'permalink' => get_permalink($id)];
        if (get_option('hmpd_gpt_publication', '0') !== '1') return self::err('publication_disabled', 'The site owner has not enabled publication from ChatGPT.');
        $review = hmpd_review_version(hmpd_review_snapshot($id));
        $media = hpmp_effective_version($id);
        if (!hash_equals($review, $a['expected_review_sha256']) || !hash_equals($media, $a['expected_media_sha256'])) return self::err('version_conflict', 'The release changed. Read it again before publishing.');
        if (!hmpd_review_approval_valid($id, hmpd_review_snapshot($id))) return self::err('client_approval_required', 'The client has not approved this exact version. Only the client can approve it.');
        if (!hpmp_workflow_publisher_ready($id)) return self::err('not_ready', 'The release is not ready for publication. Check get_review_status.');
        if (!isset($a['confirm_plan_sha256'])) {
            $nonce = bin2hex(random_bytes(16));
            $plan = hash('sha256', wp_json_encode([home_url('/'), $id, $review, $media, get_current_user_id(), $nonce]));
            set_transient('hmpd_plan_' . $plan, ['id' => $id, 'review' => $review, 'media' => $media, 'user' => get_current_user_id()], self::PLAN_TTL);
            $approval = get_post_meta($id, '_hmpd_client_approval', true);
            return ['id' => $id, 'status' => 'plan', 'plan_sha256' => $plan, 'expires_in' => self::PLAN_TTL, 'title' => $p->post_title, 'rooms' => array_map('hmpd_room_key', self::rooms_of($id)), 'client_approved_at' => (string) ($approval['approved_at'] ?? ''), 'effect' => 'Publishes this exact client-approved version publicly on ' . home_url('/') . ' and makes its approved private media public. No distribution or wire send.'];
        }
        $key = 'hmpd_plan_' . $a['confirm_plan_sha256'];
        $plan = get_transient($key);
        delete_transient($key);
        if (!is_array($plan) || $plan['id'] !== $id || $plan['review'] !== $review || $plan['media'] !== $media || $plan['user'] !== get_current_user_id()) return self::err('plan_invalid', 'The publication plan expired or no longer matches. Request a new plan.');
        $r = hpmp_workflow_publish_core($id, $review, $media);
        if (is_wp_error($r)) return self::err($r->get_error_code(), $r->get_error_message());
        return ['id' => $id] + $r;
    }
}
