<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Versioned, per-blog metadata records and bounded atomic edits. */
final class Runevel_SEO_Metadata
{
    public const SCHEMA_OPTION = 'navira_seo_metadata_schema';
    public const FIELDS = array(
        'title_template', 'description_template', 'canonical',
        'canonical_external_approval',
        'social_title_template', 'social_description_template',
        'social_image_id', 'social_image_alt', 'watermark_enabled', 'indexing',
    );
    public const VARIABLES = array(
        'title', 'site_name', 'separator', 'excerpt', 'term_name', 'page_number',
        'published_date', 'modified_date', 'author_name',
    );

    /** @var array<string,bool> Readiness belongs to the current site and table prefix. */
    private static array $schema_ready = array();

    public static function register(): void
    {
        add_action('init', array(__CLASS__, 'ensure_schema'), -900);
        add_action('navira_seo_metadata_batch_changed', array(__CLASS__, 'page_cache_changed'), 10, 2);
        add_action('navira_schema_changed', array(__CLASS__, 'schema_page_cache_changed'), 10, 1);
    }

    /** Purge confirmed metadata URLs before downstream readers can refill stale HTML. */
    public static function page_cache_changed(array $changes, ?array $impact = null): void
    {
        unset($changes);
        if (!function_exists('wpsc_delete_url_cache')
            || ($impact['schema'] ?? '') !== Runevel_Impact::SCHEMA
            || ($impact['blog_id'] ?? null) !== get_current_blog_id()) {
            return;
        }
        $urls = array();
        foreach ((array) ($impact['affected'] ?? array()) as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null)
                || preg_match('/^(?:post|term):[1-9][0-9]*$/D', $row['id']) !== 1
                || !is_string($row['url'] ?? null)
                || !Runevel_SEO_Indexing::same_origin($row['url'])) {
                continue;
            }
            $urls[$row['url']] = true;
        }
        self::page_cache_urls(array_keys($urls));
    }

    /** Refresh derivative page files only; this never changes source records. */
    public static function page_cache_urls(array $urls): void
    {
        if (!function_exists('wpsc_delete_url_cache')) { return; }
        $seen = array();
        foreach ($urls as $url) {
            if (!is_string($url) || isset($seen[$url]) || !Runevel_SEO_Indexing::same_origin($url)) { continue; }
            $seen[$url] = true;
            if (untrailingslashit($url) === untrailingslashit(home_url('/'))
                && function_exists('wpsc_rebuild_files') && function_exists('get_supercache_dir')) {
                // The provider's flat-file operation preserves child directories.
                wpsc_rebuild_files(get_supercache_dir());
            } else {
                wpsc_delete_url_cache($url);
            }
        }
    }

    /** An approved site-wide output-owner transition affects every cached page. */
    public static function page_cache_site_changed(): void
    {
        if (function_exists('wp_cache_clear_cache')) {
            wp_cache_clear_cache(is_multisite() ? get_current_blog_id() : 0);
        }
    }

    /** Schema records change JSON-LD without a native post-content update. */
    public static function schema_page_cache_changed(int $post_id): void
    {
        if ($post_id > 0 && function_exists('wpsc_delete_url_cache')) {
            $post = get_post($post_id);
            if ($post instanceof WP_Post) { self::page_cache_urls(array((string) get_permalink($post))); }
        }
    }

    /** @return array{records:string,batches:string} */
    public static function tables(): array
    {
        global $wpdb;
        return array(
            'records' => Runevel_Table_Namespace::table('seo_metadata_records'),
            'batches' => Runevel_Table_Namespace::table('seo_metadata_batches'),
        );
    }

    /** @return true|WP_Error */
    public static function ensure_schema()
    {
        global $wpdb;
        $schema_key = $wpdb->prefix . ':' . get_current_blog_id();
        if (!empty(self::$schema_ready[$schema_key])) { return true; }
        $tables = self::tables();
        if (in_array(get_option(Runevel_Client_Options::name(self::SCHEMA_OPTION), ''), array('1', 1), true)) {
            return self::prepare_schema($schema_key, $tables, false);
        }
        $database = defined('DB_NAME') && is_string(DB_NAME) ? DB_NAME : '';
        $lock = 'navira:metadata:' . substr(hash('sha256', $database . '|' . $schema_key), 0, 40);
        if (Runevel_Database::get_lock($lock, 10) !== '1') { return self::error('schema', 409); }
        try {
            // Another initializer may have committed while this request waited.
            // Refresh both positive and negative option caches before deciding on DDL.
            wp_cache_delete(Runevel_Client_Options::name(self::SCHEMA_OPTION), 'options');
            wp_cache_delete('notoptions', 'options');
            wp_cache_delete('alloptions', 'options');
            $initialize = !in_array(get_option(Runevel_Client_Options::name(self::SCHEMA_OPTION), ''), array('1', 1), true);
            return self::prepare_schema($schema_key, $tables, $initialize);
        } finally {
            Runevel_Database::release_lock($lock);
        }
    }

    /** @param array{records:string,batches:string} $tables @return true|WP_Error */
    private static function prepare_schema(string $schema_key, array $tables, bool $initialize)
    {
        global $wpdb;
        if ($initialize) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            $collate = $wpdb->get_charset_collate();
            dbDelta("CREATE TABLE {$tables['records']} (
                blog_id bigint(20) unsigned NOT NULL,
                object_kind varchar(32) NOT NULL,
                object_id varchar(191) NOT NULL,
                version bigint(20) unsigned NOT NULL,
                payload longtext NOT NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (blog_id,object_kind,object_id)
            ) ENGINE=InnoDB {$collate};");
            dbDelta("CREATE TABLE {$tables['batches']} (
                batch_id char(48) NOT NULL,
                blog_id bigint(20) unsigned NOT NULL,
                actor_id bigint(20) unsigned NOT NULL,
                state varchar(16) NOT NULL,
                payload longtext NOT NULL,
                created_at datetime NOT NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (batch_id),
                KEY blog_state (blog_id,state)
            ) ENGINE=InnoDB {$collate};");
        }
        foreach ($tables as $table) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like($table)), ARRAY_A);
            if (!is_array($status) || ($status['Name'] ?? '') !== $table
                || strtoupper((string) ($status['Engine'] ?? '')) !== 'INNODB') {
                return self::error('schema', 409);
            }
        }
        if ($initialize) {
            update_option(Runevel_Client_Options::name(self::SCHEMA_OPTION), '1', false);
            if (!in_array(get_option(Runevel_Client_Options::name(self::SCHEMA_OPTION), ''), array('1', 1), true)) {
                return self::error('schema', 409);
            }
        }
        self::$schema_ready[$schema_key] = true;
        return true;
    }

    private static function error(string $code, int $status, array $context = array()): WP_Error
    {
        return new WP_Error('navira_seo_metadata_' . $code,
            Runevel_Copy::text($code === 'read' ? 'error.read_unavailable' : ($status === 403 ? 'error.forbidden' : 'seo.state.conflict')),
            array_merge($context, array('status' => $status)));
    }

    /** Explicit delegation is restricted to content operations, never WP administration. */
    private static function actor_can(?int $actor, string $capability, ...$args): bool
    {
        if ($actor === null) { return current_user_can($capability, ...$args); }
        return in_array($capability, array('runevel_read', 'runevel_plan', 'runevel_apply', 'runevel_export', 'read_post', 'edit_post', 'edit_term'), true)
            && $actor > 0 && is_user_member_of_blog($actor, get_current_blog_id())
            && user_can($actor, $capability, ...$args);
    }
    private static function actor_id(?int $actor): int
    {
        return $actor ?? get_current_user_id();
    }

    /** @return true|WP_Error */
    public static function validate_target(string $kind, string $id, ?int $actor = null)
    {
        if ($kind === 'site' && $id === '0') {
            return true;
        }
        if ($kind === 'post' && ctype_digit($id) && (int) $id > 0) {
            $post = get_post((int) $id);
            $type = $post instanceof WP_Post ? get_post_type_object($post->post_type) : null;
            return $post instanceof WP_Post && $type && $type->public
                && ($post->post_status === 'publish' || self::actor_can($actor, 'edit_post', (int) $id))
                ? true : self::error('target', 403);
        }
        if ($kind === 'term' && ctype_digit($id) && (int) $id > 0) {
            $term = get_term((int) $id);
            $taxonomy = $term instanceof WP_Term ? get_taxonomy($term->taxonomy) : null;
            return $term instanceof WP_Term && $taxonomy && $taxonomy->public
                ? true : self::error('target', 403);
        }
        if ($kind === 'post_type' && preg_match('/^[a-z0-9_-]{1,32}$/D', $id) === 1) {
            $type = get_post_type_object($id);
            return $type && $type->public ? true : self::error('target', 403);
        }
        if ($kind === 'taxonomy' && preg_match('/^[a-z0-9_-]{1,32}$/D', $id) === 1) {
            $taxonomy = get_taxonomy($id);
            return $taxonomy && $taxonomy->public ? true : self::error('target', 403);
        }
        if ($kind === 'archive' && in_array($id, array('home', 'author', 'date'), true)) {
            return true;
        }
        return self::error('target', 403);
    }

    /** @return array{version:int,payload:array<string,mixed>}|WP_Error */
    public static function read(string $kind, string $id, ?int $actor = null)
    {
        global $wpdb;
        $valid = self::validate_target($kind, $id, $actor);
        if (is_wp_error($valid)) {
            return $valid;
        }
        $ready = self::ensure_schema();
        if (is_wp_error($ready)) {
            return $ready;
        }
        $table = self::tables()['records'];
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned metadata/history rows use live version, permission, CAS and rollback readback contracts; core entity/option caches cannot supply these custom records or row locks. */ $row = $wpdb->get_row($wpdb->prepare(
            'SELECT version,payload FROM %i WHERE blog_id=%d AND object_kind=%s AND object_id=%s',
            $table, get_current_blog_id(), $kind, $id
        ), ARRAY_A);
        if ($wpdb->last_error !== '') {
            return self::error('read', 503);
        }
        if ($row === null) {
            return array('version' => 0, 'payload' => array());
        }
        $payload = json_decode((string) $row['payload'], true);
        if (!is_array($payload) || !is_int($payload['schema_version'] ?? null)
            || $payload['schema_version'] !== 1) {
            return self::error('record', 409);
        }
        unset($payload['schema_version']);
        $payload = self::validate_fields($payload);
        if (is_wp_error($payload)) {
            return self::error('record', 409);
        }
        return array('version' => (int) $row['version'], 'payload' => $payload);
    }

    /** Frozen preview data keeps its schema at every cache/history consumer. */
    public static function valid_preview($preview): bool
    {
        if (!is_array($preview) || ($preview['schema'] ?? null) !== 'navira.seo-metadata-preview.v1'
            || ($preview['blog_id'] ?? null) !== get_current_blog_id()
            || !is_int($preview['actor_id'] ?? null) || $preview['actor_id'] < 1
            || !is_int($preview['owner_map_version'] ?? null) || $preview['owner_map_version'] < 0
            || !is_array($preview['changes'] ?? null) || !array_is_list($preview['changes'])
            || count($preview['changes']) < 1 || count($preview['changes']) > 100
            || !is_array($preview['impact'] ?? null)
            || ($preview['impact']['schema'] ?? null) !== Runevel_Impact::SCHEMA
            || ($preview['impact']['blog_id'] ?? null) !== get_current_blog_id()
            || ($preview['impact']['operation'] ?? null) !== 'metadata'
            || !is_string(json_encode($preview))) { return false; }
        $seen = array();
        $render_fields = array('title', 'description', 'canonical', 'social_title',
            'social_description', 'social_image_url', 'social_image_alt');
        foreach ($preview['changes'] as $change) {
            if (!is_array($change) || !is_string($change['kind'] ?? null)
                || !in_array($change['kind'], array('site', 'post', 'term', 'post_type', 'taxonomy', 'archive'), true)
                || !is_string($change['id'] ?? null) || $change['id'] === '' || strlen($change['id']) > 191
                || !is_int($change['expected_version'] ?? null) || $change['expected_version'] < 0
                || $change['expected_version'] > PHP_INT_MAX - 2
                || !is_string($change['source_revision'] ?? null)
                || preg_match('/^[a-f0-9]{64}$/D', $change['source_revision']) !== 1) { return false; }
            $key = $change['kind'] . ':' . $change['id'];
            if (isset($seen[$key])) { return false; }
            $seen[$key] = true;
            foreach (array('before', 'after') as $snapshot) {
                if (!is_array($change[$snapshot] ?? null)
                    || array_diff(array_keys($change[$snapshot]), self::FIELDS)) { return false; }
                foreach ($change[$snapshot] as $field => $value) {
                    if ($field === 'indexing') {
                        if (is_wp_error(Runevel_SEO_Indexing::validate_policy($value))) { return false; }
                    } elseif ($field === 'social_image_id') {
                        if (!is_int($value) || $value < 0) { return false; }
                    } elseif ($field === 'watermark_enabled') {
                        if (!is_bool($value)) { return false; }
                    } elseif (!is_string($value) || strlen($value) > 4096 || preg_match('//u', $value) !== 1) {
                        return false;
                    }
                }
            }
            foreach (array('before_render', 'after_render') as $render) {
                if (!is_array($change[$render] ?? null)) { return false; }
                foreach ($render_fields as $field) {
                    if (!is_string($change[$render][$field] ?? null)
                        || preg_match('//u', $change[$render][$field]) !== 1) { return false; }
                }
            }
        }
        return true;
    }

    /** Read the durable edit batches without manufacturing audit events. */
    public static function history_page(?int $page = 1): array
    {
        global $wpdb;
        $empty = array('rows' => array(), 'page' => 1, 'pages' => 1, 'total' => 0, 'invalid_rows' => 0, 'read_available' => true);
        // Match the native metadata UI boundary, including its rollback handler.
        if (!current_user_can('runevel_manage_settings')) {
            return $empty;
        }
        $ready = self::ensure_schema();
        if (is_wp_error($ready)) {
            $empty['invalid_rows'] = 1;
            $empty['read_available'] = false;
            return $empty;
        }
        $table = self::tables()['batches'];
        $blog = get_current_blog_id();
        $all_actors = current_user_can('manage_options') ? 1 : 0;
        $actor = get_current_user_id();
        if ($page === null) {
            // Capture the export's ordered row set before concurrent writes can shift offsets.
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The export requires one live permission-filtered snapshot of the owned metadata ledger. */ $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT batch_id,blog_id,actor_id,state,payload,created_at,updated_at FROM %i WHERE blog_id=%d AND (%d=1 OR actor_id=%d) ORDER BY created_at DESC,batch_id DESC',
                $table, $blog, $all_actors, $actor
            ), ARRAY_A);
            $total = is_array($rows) ? count($rows) : 0;
            $page = 1;
            $pages = 1;
        } else {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned metadata/history rows use live version, permission, CAS and rollback readback contracts; core entity/option caches cannot supply these custom records or row locks. */ $total_value = $wpdb->get_var($wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE blog_id=%d AND (%d=1 OR actor_id=%d)',
                $table, $blog, $all_actors, $actor
            ));
            if ($wpdb->last_error !== '' || (!is_int($total_value) && !is_string($total_value)) || !ctype_digit((string) $total_value)) {
                $empty['read_available'] = false;
                return $empty;
            }
            $total = (int) $total_value;
            $pages = max(1, (int) ceil($total / 20));
            $page = min($pages, max(1, $page));
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned metadata/history rows use live version, permission, CAS and rollback readback contracts; core entity/option caches cannot supply these custom records or row locks. */ $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT batch_id,blog_id,actor_id,state,payload,created_at,updated_at FROM %i WHERE blog_id=%d AND (%d=1 OR actor_id=%d) ORDER BY created_at DESC,batch_id DESC LIMIT %d OFFSET %d',
                $table, $blog, $all_actors, $actor, 20, ($page - 1) * 20
            ), ARRAY_A);
        }
        $result = array('rows' => array(), 'page' => $page, 'pages' => $pages, 'total' => $total, 'invalid_rows' => 0, 'read_available' => $wpdb->last_error === '' && is_array($rows));
        if (!$result['read_available']) { return $result; }
        $output_keys = array_flip(array('title', 'description', 'canonical', 'social_title',
            'social_description', 'social_image_url', 'social_image_alt'));
        foreach ($rows as $row) {
            $preview = json_decode((string) $row['payload'], true);
            if ((int) $row['blog_id'] !== $blog || preg_match('/^[a-f0-9]{48}$/D', (string) $row['batch_id']) !== 1
                || !in_array($row['state'], array('applied', 'rolled_back'), true)
                || !self::valid_preview($preview) || $preview['actor_id'] !== (int) $row['actor_id']) {
                ++$result['invalid_rows'];
                continue;
            }
            $changes = array();
            $can_rollback = $row['state'] === 'applied';
            foreach ($preview['changes'] as $change) {
                if (!is_array($change) || !is_string($change['kind'] ?? null) || !is_string($change['id'] ?? null)
                    || !is_int($change['expected_version'] ?? null) || $change['expected_version'] < 0
                    || !is_array($change['before_render'] ?? null) || !is_array($change['after_render'] ?? null)
                    || !is_array($change['after'] ?? null)
                    || is_wp_error(self::validate_target($change['kind'], $change['id']))) {
                    ++$result['invalid_rows'];
                    continue 2;
                }
                $before = array_intersect_key($change['before_render'], $output_keys);
                $after = array_intersect_key($change['after_render'], $output_keys);
                if (count($before) !== count($output_keys) || count($after) !== count($output_keys)) {
                    ++$result['invalid_rows'];
                    continue 2;
                }
                foreach (array_merge(array_values($before), array_values($after)) as $value) {
                    if (!is_string($value)) {
                        ++$result['invalid_rows'];
                        continue 3;
                    }
                }
                $current = self::read($change['kind'], $change['id']);
                $can_rollback = $can_rollback && !is_wp_error($current)
                    && (int) $current['version'] === $change['expected_version'] + 1
                    && Runevel_Data_Contract::canonical_json($current['payload']) === Runevel_Data_Contract::canonical_json($change['after'])
                    && ($change['kind'] !== 'post' || current_user_can('edit_post', (int) $change['id']))
                    && ($change['kind'] !== 'term' || current_user_can('edit_term', (int) $change['id']));
                $changes[] = array('kind' => $change['kind'], 'id' => $change['id'],
                    'expected_version' => $change['expected_version'], 'before_render' => $before, 'after_render' => $after);
            }
            $result['rows'][] = array('batch_id' => (string) $row['batch_id'], 'actor_id' => (int) $row['actor_id'],
                'state' => (string) $row['state'], 'created_at' => (string) $row['created_at'],
                'updated_at' => (string) $row['updated_at'], 'changes' => $changes, 'can_rollback' => $can_rollback);
        }
        return $result;
    }

    /** Export the same permission-filtered public values shown in history. */
    public static function history_export(): array
    {
        $snapshot = self::history_page(null);
        $export = array('rows' => $snapshot['rows'], 'invalid_rows' => $snapshot['invalid_rows']);
        if (!$snapshot['read_available']) {
            $export['read_available'] = false;
        }
        return $export;
    }

    /** @param array<string,mixed> $fields @return array<string,mixed>|WP_Error */
    public static function validate_fields(array $fields)
    {
        if (array_diff(array_keys($fields), self::FIELDS) !== array()) {
            return self::error('field', 400);
        }
        $clean = array();
        foreach ($fields as $key => $value) {
            if ($key === 'indexing') {
                $policy = Runevel_SEO_Indexing::validate_policy($value);
                if (is_wp_error($policy)) {
                    return $policy;
                }
                $clean[$key] = $policy;
                continue;
            }
            if ($key === 'social_image_id') {
                if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
                    return self::error('image', 400);
                }
                $image_id = (int) $value;
                $attachment = $image_id > 0 ? get_post($image_id) : null;
                if ($image_id !== 0 && (!wp_attachment_is_image($image_id)
                    || !$attachment instanceof WP_Post || $attachment->post_type !== 'attachment'
                    || $attachment->post_status !== 'inherit'
                    || get_post_mime_type($image_id) === false)) {
                    return self::error('image', 403);
                }
                if ($image_id !== 0) {
                    $uploads = wp_upload_dir();
                    $base = realpath((string) ($uploads['basedir'] ?? ''));
                    $path = realpath((string) get_attached_file($image_id));
                    if (($uploads['error'] ?? false) || $base === false || $path === false
                        || !str_starts_with($path, rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
                        return self::error('local_image', 403);
                    }
                }
                $clean[$key] = $image_id;
                continue;
            }
            if ($key === 'watermark_enabled') {
                if (!is_bool($value)) {
                    return self::error('watermark', 400);
                }
                $clean[$key] = $value;
                continue;
            }
            if (!is_string($value) || strlen($value) > 4096) {
                return self::error('field', 400, array('field' => $key));
            }
            if ($key === 'canonical') {
                if ($value !== '' && !self::valid_canonical_url($value)) {
                    return self::error('canonical', 403);
                }
                $clean[$key] = $value;
                continue;
            }
            if ($key === 'canonical_external_approval') {
                if ($value !== '' && !self::valid_canonical_url($value)) {
                    return self::error('canonical_approval', 403);
                }
                $clean[$key] = $value;
                continue;
            }
            if ($key === 'social_image_alt') {
                $clean[$key] = trim(wp_strip_all_tags($value));
                continue;
            }
            preg_match_all('/\{([a-z_]+)\}/', $value, $matches);
            $unrecognized = preg_replace('/\{[a-z_]+\}/', '', $value);
            if (array_diff($matches[1], self::VARIABLES) !== array()
                || str_contains($unrecognized, '{') || str_contains($unrecognized, '}')) {
                return self::error('variable', 400);
            }
            $clean[$key] = trim(wp_strip_all_tags($value));
        }
        if (!empty($clean['watermark_enabled']) && empty($clean['social_image_id'])) {
            return self::error('watermark', 400);
        }
        if (!empty($clean['canonical']) && !self::same_origin($clean['canonical'])
            && ($clean['canonical_external_approval'] ?? '') !== $clean['canonical']) {
            return self::error('canonical_approval', 403);
        }
        return $clean;
    }

    private static function valid_canonical_url(string $url): bool
    {
        $parts = wp_parse_url($url);
        if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), array('http', 'https'), true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['fragment']) || preg_match('/[\x00-\x20\x7f]/', $url)) {
            return false;
        }
        return self::same_origin($url) || strtolower((string) $parts['scheme']) === 'https';
    }

    private static function internal_canonical_indexable(string $url, string $context_url): bool
    {
        if ((string) get_option('blog_public', '1') !== '1') {
            return false;
        }
        if (untrailingslashit($url) === untrailingslashit($context_url)
            || untrailingslashit($url) === untrailingslashit(home_url('/'))) {
            return true;
        }
        $post_id = url_to_postid($url);
        if ($post_id > 0) {
            $post = get_post($post_id);
            $type = $post instanceof WP_Post ? get_post_type_object($post->post_type) : null;
            return $post instanceof WP_Post && $post->post_status === 'publish' && $type && $type->public;
        }
        return false;
    }

    private static function same_origin(string $url): bool
    {
        $target = wp_parse_url($url);
        $home = wp_parse_url(home_url('/'));
        return is_array($target) && is_array($home)
            && strtolower((string) ($target['scheme'] ?? '')) === strtolower((string) ($home['scheme'] ?? ''))
            && strtolower((string) ($target['host'] ?? '')) === strtolower((string) ($home['host'] ?? ''))
            && (int) ($target['port'] ?? 0) === (int) ($home['port'] ?? 0)
            && !isset($target['user']) && !isset($target['pass']);
    }

    /** Resolve or create the derived-image directory without following plugin subdirectory links. */
    private static function watermark_directory(string $base, bool $create): ?string
    {
        $path = rtrim(wp_normalize_path($base), '/');
        foreach (array('runevel', 'social') as $component) {
            $path .= '/' . $component;
            clearstatcache(true, $path);
            if (is_link($path) || (file_exists($path) && !is_dir($path))) { return null; }
            if (!is_dir($path)) {
                if (!$create) { continue; }
                if (!wp_mkdir_p($path)) { return null; }
            }
            $actual = realpath($path);
            if (!is_string($actual) || wp_normalize_path($actual) !== $path) { return null; }
        }
        return $path;
    }

    /** A derived image is confined to this blog's local uploads tree. */
    private static function watermark_target(int $image_id)
    {
        $uploads = wp_upload_dir(null, false);
        $base = realpath((string) ($uploads['basedir'] ?? ''));
        $source = realpath((string) get_attached_file($image_id));
        if (($uploads['error'] ?? false) || $base === false || $source === false
            || !str_starts_with($source, rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
            || !is_file($source) || filesize($source) === false || filesize($source) > 20 * 1024 * 1024) {
            return self::error('local_image', 403);
        }
        $size = @getimagesize($source);
        if (!is_array($size) || !in_array((string) ($size['mime'] ?? ''),
            array('image/jpeg', 'image/png', 'image/webp'), true)
            || (int) $size[0] < 1 || (int) $size[1] < 1
            || (int) $size[0] * (int) $size[1] > 12000000) {
            return self::error('watermark_format', 400);
        }
        if (!function_exists('imagecreatefromstring') || !function_exists('imagepng')) {
            return self::error('watermark_runtime', 409);
        }
        $digest = hash_file('sha256', $source);
        if (!is_string($digest)) {
            return self::error('image_hash', 409);
        }
        $name = substr(hash('sha256', 'runevel-watermark-v1|' . $digest), 0, 48) . '.png';
        $directory = self::watermark_directory($base, false);
        $path = $directory === null ? null : $directory . '/' . $name;
        if ($path === null || is_link($path) || (file_exists($path) && !is_file($path))) {
            return self::error('watermark_directory', 409);
        }
        return array('source' => $source, 'base' => $base, 'path' => $path,
            'url' => rtrim((string) $uploads['baseurl'], '/') . '/runevel/social/' . $name,
            'width' => (int) $size[0], 'height' => (int) $size[1]);
    }

    /** @return array{path:string,created:bool}|WP_Error */
    private static function materialize_watermark(int $image_id)
    {
        $target = self::watermark_target($image_id);
        if (is_wp_error($target)) {
            return $target;
        }
        if (!function_exists('imagecreatefromstring') || !function_exists('imagepng')) {
            return self::error('watermark_runtime', 409);
        }
        $bytes = @file_get_contents($target['source']);
        $source = is_string($bytes) ? @imagecreatefromstring($bytes) : false;
        unset($bytes);
        if ($source === false) {
            return self::error('watermark_decode', 409);
        }
        $width = min(1200, $target['width']);
        $height = max(1, (int) round($target['height'] * $width / $target['width']));
        $canvas = imagecreatetruecolor($width, $height);
        if ($canvas === false) {
            unset($source);
            return self::error('watermark_canvas', 409);
        }
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        imagefill($canvas, 0, 0, $transparent);
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $width, $height,
            $target['width'], $target['height']);
        imagealphablending($canvas, true);
        $label = 'Runevel';
        $text_width = imagefontwidth(5) * strlen($label);
        $x = max(2, $width - $text_width - 14);
        $y = max(2, $height - imagefontheight(5) - 12);
        $shade = imagecolorallocatealpha($canvas, 0, 0, 0, 50);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefilledrectangle($canvas, $x - 5, $y - 4, min($width - 1, $x + $text_width + 5),
            min($height - 1, $y + imagefontheight(5) + 4), $shade);
        imagestring($canvas, 5, $x, $y, $label, $white);
        unset($source);
        $dir = self::watermark_directory($target['base'], true);
        if ($dir === null || $dir !== dirname($target['path'])) {
            unset($canvas);
            return self::error('watermark_directory', 409);
        }
        $temporary = $dir . '/.' . bin2hex(random_bytes(12)) . '.tmp';
        $encoded = imagepng($canvas, $temporary, 6);
        unset($canvas);
        if (!$encoded) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Atomic publication/cleanup of an owned temporary PNG; preserve the rename boundary and exact local target.
            @unlink($temporary);
            return self::error('watermark_encode', 409);
        }
        clearstatcache(true, $target['path']);
        if (is_link($target['path']) || file_exists($target['path'])) {
            $same = !is_link($target['path']) && is_file($target['path'])
                && hash_file('sha256', $temporary) === hash_file('sha256', $target['path']);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Atomic publication/cleanup of an owned temporary PNG; preserve the rename boundary and exact local target.
            @unlink($temporary);
            return $same ? array('path' => $target['path'], 'created' => false)
                : self::error('watermark_conflict', 409);
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic publication/cleanup of an owned temporary PNG; preserve the rename boundary and exact local target.
        if (!@rename($temporary, $target['path'])) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Atomic publication/cleanup of an owned temporary PNG; preserve the rename boundary and exact local target.
            @unlink($temporary);
            return self::error('watermark_publish', 409);
        }
        return array('path' => $target['path'], 'created' => true);
    }

    /** Resolve the same private URL for a delegated actor without a WP login. */
    public static function permalink(WP_Post $post, ?int $actor = null)
    {
        $status = get_post_status_object(get_post_status($post));
        if ($actor === null || $actor === get_current_user_id() || !$status || !$status->private) { return get_permalink($post); }
        $ids = array($post->ID);
        if ($post->post_type === 'attachment') { $ids = array_merge($ids, get_post_ancestors($post)); }
        $read = array();
        foreach ($ids as $id) { $read[(int) $id] = self::actor_can($actor, 'read_post', (int) $id); }
        $ambient = get_current_user_id();
        $blog = get_current_blog_id();
        $permission = static function (array $caps, string $capability, int $user, array $args) use ($read, $ambient, $blog): array {
            $id = (int) ($args[0] ?? 0);
            if ($capability === 'read_post' && $user === $ambient && get_current_blog_id() === $blog && array_key_exists($id, $read)) {
                return array($read[$id] ? 'exist' : 'do_not_allow');
            }
            return $caps;
        };
        add_filter('map_meta_cap', $permission, PHP_INT_MAX, 4);
        try { return get_permalink($post); }
        finally { remove_filter('map_meta_cap', $permission, PHP_INT_MAX); }
    }

    private static function plain_label(string $value): string
    {
        return trim(html_entity_decode(wp_strip_all_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** @return array<string,mixed>|WP_Error */
    public static function context(string $kind, string $id, ?int $actor = null)
    {
        $valid = self::validate_target($kind, $id, $actor);
        if (is_wp_error($valid)) {
            return $valid;
        }
        $site_name = trim(wp_strip_all_tags((string) get_bloginfo('name')));
        $title = $site_name;
        $excerpt = '';
        $term_name = '';
        $author_name = '';
        $published = '';
        $modified = '';
        $url = home_url('/');
        $fallback = null;
        $source_revision = '';
        if ($kind === 'post') {
            $post = get_post((int) $id);
            $title = trim(html_entity_decode(wp_strip_all_tags(get_the_title($post)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $excerpt = trim(wp_strip_all_tags((string) $post->post_excerpt));
            $author_name = self::plain_label((string) get_the_author_meta('display_name', (int) $post->post_author));
            $published = (string) get_the_date('Y-m-d', $post);
            $modified = (string) get_the_modified_date('Y-m-d', $post);
            $url = (string) self::permalink($post, $actor);
            $fallback = array('post_type', $post->post_type);
            $source_revision = hash('sha256', implode("\n", array(
                (string) $post->post_modified_gmt, (string) $post->post_status,
                (string) $post->post_title, (string) $post->post_excerpt,
                (string) $post->post_content,
            )));
        } elseif ($kind === 'term') {
            $term = get_term((int) $id);
            $term_name = trim(wp_strip_all_tags($term->name));
            $title = $term_name;
            $excerpt = trim(wp_strip_all_tags($term->description));
            $link = get_term_link($term);
            if (is_wp_error($link)) {
                return self::error('term_url', 409);
            }
            $url = (string) $link;
            $fallback = array('taxonomy', $term->taxonomy);
            $source_revision = hash('sha256', $term->name . "\n" . $term->description . "\n" . $term->slug);
        } elseif ($kind === 'post_type') {
            $type = get_post_type_object($id);
            $title = trim(wp_strip_all_tags((string) $type->labels->name));
            $link = get_post_type_archive_link($id);
            $url = is_string($link) && $link !== '' ? $link : home_url('/');
        } elseif ($kind === 'taxonomy') {
            $taxonomy = get_taxonomy($id);
            $title = trim(wp_strip_all_tags((string) $taxonomy->labels->name));
        } elseif ($kind === 'archive') {
            $title = $id === 'home' ? $site_name : trim(wp_strip_all_tags((string) ($id === 'author'
                ? Runevel_Copy::text('field.author') : Runevel_Copy::text('field.date'))));
            if ($id === 'home' && get_option('show_on_front') === 'page'
                && (int) get_option('page_for_posts') > 0) {
                $link = get_post_type_archive_link('post');
                if (!is_string($link) || $link === '') { return self::error('context_url', 409); }
                $url = $link;
            }
        }
        if (!self::same_origin($url)) {
            return self::error('context_url', 409);
        }
        if ($source_revision === '') {
            // Broad scopes have no post or term row. Bind their revision to the resolved context.
            $source_revision = Runevel_Impact::digest(array(get_current_blog_id(), $kind, $id, $url, $title, $site_name));
        }
        return array(
            'kind' => $kind, 'id' => $id, 'url' => $url,
            'fallback' => $fallback,
            'source_revision' => $source_revision,
            'vars' => array(
                'title' => $title, 'site_name' => $site_name, 'separator' => '|',
                'excerpt' => $excerpt, 'term_name' => $term_name,
                'page_number' => (string) max(1, (int) get_query_var('paged', 1)),
                'published_date' => $published, 'modified_date' => $modified,
                'author_name' => $author_name,
            ),
        );
    }

    /** @return array<string,mixed>|null */
    public static function current_context(): ?array
    {
        if (is_singular()) {
            $post = get_queried_object();
            if ($post instanceof WP_Post && $post->post_status === 'publish') {
                $value = self::context('post', (string) $post->ID);
                return is_wp_error($value) ? null : $value;
            }
        }
        if (is_category() || is_tag() || is_tax()) {
            $term = get_queried_object();
            if ($term instanceof WP_Term) {
                $value = self::context('term', (string) $term->term_id);
                return is_wp_error($value) ? null : $value;
            }
        }
        if (is_post_type_archive()) {
            $type = get_query_var('post_type');
            $slug = is_string($type) ? $type : (is_array($type) ? (string) reset($type) : '');
            $value = self::context('post_type', $slug);
            return is_wp_error($value) ? null : $value;
        }
        if (is_front_page()) {
            $value = self::context('site', '0');
            return is_wp_error($value) ? null : $value;
        }
        if (is_home() || is_author() || is_date()) {
            $name = is_home() ? 'home' : (is_author() ? 'author' : 'date');
            $value = self::context('archive', $name);
            return is_wp_error($value) ? null : $value;
        }
        return null;
    }

    private static function chosen(array $records, string $field)
    {
        foreach ($records as $record) {
            $value = $record[$field] ?? null;
            if ((is_string($value) && $value !== '') || (is_int($value) && $value > 0)
                || is_bool($value)) {
                return $value;
            }
        }
        return null;
    }

    private static function expand(string $template, array $vars): string
    {
        $replacements = array();
        foreach (self::VARIABLES as $variable) {
            $replacements['{' . $variable . '}'] = (string) ($vars[$variable] ?? '');
        }
        return trim(strtr(wp_strip_all_tags($template), $replacements));
    }

    /** Read text using the same precedence, independently of a canonical write gate. */
    public static function text_presence(string $kind, string $id)
    {
        $context = self::context($kind, $id); if (is_wp_error($context)) { return $context; }
        $keys = array(array($kind, $id));
        if (is_array($context['fallback'])) { $keys[] = $context['fallback']; }
        if ($kind !== 'site') { $keys[] = array('site', '0'); }
        $records = array(); foreach ($keys as $key) {
            $row = self::read($key[0], $key[1]); if (is_wp_error($row)) { return $row; } $records[] = $row['payload'];
        }
        $default = $kind === 'site' || ($kind === 'archive' && $id === 'home') ? '{site_name}' : '{title} | {site_name}';
        return array('title' => self::expand((string) (self::chosen($records, 'title_template') ?? $default), $context['vars']),
            'description' => self::expand((string) (self::chosen($records, 'description_template') ?? '{excerpt}'), $context['vars']),
            'source_order' => array_map(static fn(array $key): string => $key[0] . ':' . $key[1], $keys));
    }

    /** Resolve metadata without writing. Preview callers also receive localized diagnostics. */
    public static function resolve(string $kind, string $id, ?array $proposed = null, array $overrides = array(), ?int $actor = null, bool $include_preview = true, bool $public_request = false)
    {
        $context = self::context($kind, $id, $actor);
        if (is_wp_error($context)) {
            return $context;
        }
        if ($public_request && $kind === 'archive') {
            $archive_title = '';
            if ($id === 'author' && is_author()) {
                $author = get_queried_object();
                if ($author instanceof WP_User) {
                    $archive_title = (string) $author->display_name;
                }
            } elseif ($id === 'date' && is_date()) {
                $archive_title = (string) (is_year() ? get_the_date('Y')
                    : (is_month() ? get_the_date('F Y') : get_the_date()));
            }
            // Request details are used only for public output, never to freeze a site-wide plan.
            if ($archive_title !== '') {
                $context['vars']['title'] = self::plain_label($archive_title);
                if ($id === 'author') {
                    $context['vars']['author_name'] = $context['vars']['title'];
                }
                $request_url = Runevel_SEO_Indexing::request_url();
                if ($request_url !== '' && self::same_origin($request_url)) {
                    $context['url'] = $request_url;
                }
            }
        }
        $keys = array(array($kind, $id));
        if (is_array($context['fallback'])) {
            $keys[] = $context['fallback'];
        }
        if ($kind !== 'site') {
            $keys[] = array('site', '0');
        }
        $records = array();
        foreach ($keys as $index => $key) {
            if ($index === 0 && $proposed !== null) {
                $records[] = $proposed;
                continue;
            }
            if (array_key_exists($key[0] . ':' . $key[1], $overrides)) {
                $records[] = $overrides[$key[0] . ':' . $key[1]];
                continue;
            }
            $row = self::read($key[0], $key[1], $actor);
            if (is_wp_error($row)) {
                return $row;
            }
            $records[] = $row['payload'];
        }
        $vars = $context['vars'];
        $default_title = $kind === 'site' || ($kind === 'archive' && $id === 'home')
            ? '{site_name}' : '{title} | {site_name}';
        $title_template = (string) (self::chosen($records, 'title_template') ?? $default_title);
        $description_template = (string) (self::chosen($records, 'description_template') ?? '{excerpt}');
        $title = self::expand($title_template, $vars);
        $description = self::expand($description_template, $vars);
        $social_title_template = self::chosen($records, 'social_title_template');
        $social_description_template = self::chosen($records, 'social_description_template');
        $social_title = $social_title_template === null ? $title : self::expand((string) $social_title_template, $vars);
        $social_description = $social_description_template === null ? $description : self::expand((string) $social_description_template, $vars);
        $canonical_mode = $public_request ? Runevel_SEO_Indexing::policy_from_records($records)['canonical_mode'] : 'inherit';
        // An inactive stored alternate must not suppress current public metadata.
        $canonical_setting = in_array($canonical_mode, array('self', 'none'), true)
            ? null : self::chosen($records, 'canonical');
        $canonical = (string) ($canonical_setting ?? $context['url']);
        if (!self::valid_canonical_url($canonical)) {
            return self::error('canonical', 409);
        }
        $canonical_external = !self::same_origin($canonical);
        // An unset canonical inherits Core's self URL without changing its noindex policy.
        if (!$canonical_external && $canonical_setting !== null
            && !self::internal_canonical_indexable($canonical, $context['url'])) {
            return self::error('canonical_index', 409);
        }
        if ($canonical_external && self::chosen($records, 'canonical_external_approval') !== $canonical) {
            return self::error('canonical_approval', 409);
        }
        $image_id = (int) (self::chosen($records, 'social_image_id') ?? 0);
        if ($image_id === 0 && $kind === 'post') {
            $image_id = (int) get_post_thumbnail_id((int) $id);
        }
        $watermark_enabled = self::chosen($records, 'watermark_enabled') === true;
        $image_url = '';
        if ($image_id > 0 && wp_attachment_is_image($image_id)) {
            $image_url = (string) wp_get_attachment_image_url($image_id, 'full');
            if ($watermark_enabled) {
                $derived = self::watermark_target($image_id);
                if (is_wp_error($derived)) {
                    return $derived;
                }
                $image_url = $derived['url'];
            }
        }
        $image_alt = (string) (self::chosen($records, 'social_image_alt')
            ?? ($image_id > 0 ? get_post_meta($image_id, '_wp_attachment_image_alt', true) : ''));
        $resolved = array('kind' => $kind, 'id' => $id, 'url' => $context['url'],
            'title' => $title, 'description' => $description,
            'canonical' => $canonical_mode === 'none' ? '' : $canonical,
            'social_title' => $social_title, 'social_description' => $social_description,
            'social_image_id' => $image_id, 'social_image_url' => $image_url,
            'social_image_alt' => trim(wp_strip_all_tags($image_alt)),
            'watermark_enabled' => $watermark_enabled);
        if ($include_preview) {
            $resolved['canonical_external_warning'] = $canonical_external
                ? Runevel_Copy::text('seo.metadata.external_warning') : '';
        }
        $resolved['source_order'] = array_map(static fn(array $key): string => $key[0] . ':' . $key[1], $keys);
        if ($include_preview) {
            $resolved['preview_note'] = Runevel_Copy::text('seo.help.metadata');
        }
        return $resolved;
    }

    /** @param array<int,array<string,mixed>> $changes @return array<string,mixed>|WP_Error */
    public static function preview_batch(array $changes, ?int $actor = null)
    {
        if (!self::actor_can($actor, 'runevel_manage_settings') && !self::actor_can($actor, 'runevel_plan')) {
            return self::error('forbidden', 403);
        }
        if (count($changes) < 1 || count($changes) > 100) {
            return self::error('batch_size', 400);
        }
        $frozen = array();
        $owner_map = Runevel_SEO_Owner::view();
        if (is_wp_error($owner_map)) {
            return $owner_map;
        }
        foreach ($changes as $change) {
            if (!is_array($change) || array_diff(array_keys($change), array('kind', 'id', 'expected_version', 'fields')) !== array()
                || !isset($change['kind'], $change['id'], $change['expected_version'], $change['fields'])
                || !is_string($change['kind']) || !is_string($change['id'])
                || !is_int($change['expected_version']) || $change['expected_version'] < 0
                || !is_array($change['fields'])) {
                return self::error('batch_input', 400);
            }
            $key = $change['kind'] . ':' . $change['id'];
            if (isset($frozen[$key])) {
                return self::error('duplicate', 409);
            }
            if (($change['kind'] === 'post' && !self::actor_can($actor, 'edit_post', (int) $change['id']))
                || ($change['kind'] === 'term' && !self::actor_can($actor, 'edit_term', (int) $change['id']))) {
                return self::error('forbidden', 403);
            }
            $before = self::read($change['kind'], $change['id'], $actor);
            $fields = self::validate_fields($change['fields']);
            if (is_wp_error($before)) {
                return $before;
            }
            if (is_wp_error($fields)) {
                return $fields;
            }
            if ($before['version'] !== $change['expected_version']) {
                return self::error('version', 409);
            }
            $after = array_merge($before['payload'], $fields);
            $context = self::context($change['kind'], $change['id'], $actor);
            $before_render = self::resolve($change['kind'], $change['id'], null, array(), $actor);
            $after_render = self::resolve($change['kind'], $change['id'], $after, array(), $actor);
            if (is_wp_error($context) || is_wp_error($before_render) || is_wp_error($after_render)) {
                if (is_wp_error($context)) {
                    return $context;
                }
                return is_wp_error($before_render) ? $before_render : $after_render;
            }
            $frozen[$key] = array(
                'kind' => $change['kind'], 'id' => $change['id'],
                'expected_version' => $before['version'],
                'before' => $before['payload'], 'after' => $after,
                'before_render' => $before_render, 'after_render' => $after_render,
                'source_revision' => $context['source_revision'],
            );
        }
        $overrides = array();
        foreach ($frozen as $key => $change) { $overrides[$key] = $change['after']; }
        foreach ($frozen as &$change) {
            $render = self::resolve($change['kind'], $change['id'], null, $overrides, $actor);
            if (is_wp_error($render)) { return $render; }
            $change['after_render'] = $render;
        }
        unset($change);
        $impact = Runevel_Impact::metadata(array_values($frozen), false, $actor);
        if (is_wp_error($impact)) { return $impact; }
        $token = bin2hex(random_bytes(24));
        $preview = array('schema' => 'navira.seo-metadata-preview.v1',
            'blog_id' => get_current_blog_id(), 'actor_id' => self::actor_id($actor),
            'owner_map_version' => $owner_map['version'],
            'changes' => array_values($frozen), 'impact' => $impact);
        if (!Runevel_Client_Options::set_transient('navira_seo_metadata_' . $token, $preview, 10 * MINUTE_IN_SECONDS)) {
            return self::error('preview_store', 409);
        }
        $preview['token'] = $token;
        $view_ready = Runevel_Impact::remember($impact, array('operation' => 'metadata', 'token' => $token, 'preview' => $preview), $actor);
        if (is_wp_error($view_ready)) { Runevel_Client_Options::delete_transient('navira_seo_metadata_' . $token); return $view_ready; }
        return $preview;
    }

    /** Localized UI help is not an emitted SEO value or a source version. */
    public static function output_values(array $rendered): array
    {
        unset($rendered['preview_note']);
        return $rendered;
    }

    /** @return array<string,mixed>|WP_Error */
    public static function pending_preview(string $token)
    {
        if (!current_user_can('runevel_manage_settings') && !current_user_can('runevel_plan')) {
            return self::error('forbidden', 403);
        }
        if (preg_match('/^[a-f0-9]{48}$/D', $token) !== 1) {
            return self::error('token', 409);
        }
        $preview = Runevel_Client_Options::get_transient('navira_seo_metadata_' . $token);
        if (!self::valid_preview($preview) || $preview['actor_id'] !== get_current_user_id()) {
            return self::error('stale', 409);
        }
        $preview['token'] = $token;
        return $preview;
    }

    /** @return array<string,mixed>|WP_Error */
    public static function confirm_batch(string $token, ?int $actor = null)
    {
        global $wpdb;
        if (!self::actor_can($actor, 'runevel_manage_settings') && !self::actor_can($actor, 'runevel_apply')) {
            return self::error('forbidden', 403);
        }
        if (preg_match('/^[a-f0-9]{48}$/D', $token) !== 1) {
            return self::error('token', 409);
        }
        $preview = Runevel_Client_Options::get_transient('navira_seo_metadata_' . $token);
        if (!self::valid_preview($preview) || $preview['actor_id'] !== self::actor_id($actor)) {
            return self::error('stale', 409);
        }
        $owner_map = Runevel_SEO_Owner::view();
        if (is_wp_error($owner_map) || $owner_map['version'] !== $preview['owner_map_version']) {
            return self::error('owner_changed', 409);
        }
        $impact_ready = Runevel_Impact::validate_metadata($preview, false, $actor);
        if (is_wp_error($impact_ready)) { return $impact_ready; }
        $ready = self::ensure_schema();
        if (is_wp_error($ready)) {
            return $ready;
        }
        $tables = self::tables();
        if (!Runevel_Database::begin_transaction()) {
            return self::error('transaction', 409);
        }
        $impact_ready = Runevel_Impact::validate_metadata($preview, true, $actor);
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if (is_wp_error($impact_ready)) { $wpdb->query('ROLLBACK'); return $impact_ready; }
        $overrides = array();
        foreach ($preview['changes'] as $change) { $overrides[$change['kind'] . ':' . $change['id']] = $change['after']; }
        $current = array();
        foreach ($preview['changes'] as $index => $change) {
            if (($change['kind'] === 'post' && !self::actor_can($actor, 'edit_post', (int) $change['id']))
                || ($change['kind'] === 'term' && !self::actor_can($actor, 'edit_term', (int) $change['id']))) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
                return self::error('forbidden', 403);
            }
            $valid = self::validate_target((string) $change['kind'], (string) $change['id'], $actor);
            $fields = self::validate_fields((array) $change['after']);
            $context = self::context((string) $change['kind'], (string) $change['id'], $actor);
            $rendered = self::resolve((string) $change['kind'], (string) $change['id'], null, $overrides, $actor);
            if (is_wp_error($valid) || is_wp_error($fields)) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
                return is_wp_error($valid) ? $valid : $fields;
            }
            if (is_wp_error($context) || is_wp_error($rendered)
                || $context['source_revision'] !== $change['source_revision']
                || self::output_values($rendered) !== self::output_values($change['after_render'])) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
                return self::error('source_changed', 409);
            }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned metadata/history rows use live version, permission, CAS and rollback readback contracts; core entity/option caches cannot supply these custom records or row locks. */ $row = $wpdb->get_row($wpdb->prepare(
                'SELECT version,payload FROM %i WHERE blog_id=%d AND object_kind=%s AND object_id=%s FOR UPDATE',
                $tables['records'], get_current_blog_id(), $change['kind'], $change['id']
            ), ARRAY_A);
            if ($wpdb->last_error !== '') {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Abort the owned metadata transaction after an unreadable locked precondition; this transaction-control statement cannot use an entity or object-cache API.
                $wpdb->query('ROLLBACK');
                return self::error('read', 503);
            }
            $payload = $row === null ? array() : json_decode((string) $row['payload'], true);
            if (!is_array($payload)) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
                return self::error('record', 409);
            }
            unset($payload['schema_version']);
            if ((int) ($row['version'] ?? 0) !== $change['expected_version']
                || $payload !== $change['before']) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
                return self::error('version', 409);
            }
            $current[$index] = $row;
        }
        $materialized = array();
        foreach ($preview['changes'] as $change) {
            if (empty($change['after_render']['watermark_enabled'])) {
                continue;
            }
            $image_id = (int) ($change['after_render']['social_image_id'] ?? 0);
            if ($image_id < 1 || isset($materialized[$image_id])) {
                continue;
            }
            $image = self::materialize_watermark($image_id);
            if (is_wp_error($image)) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
                return $image;
            }
            $materialized[$image_id] = $image;
        }
        foreach ($preview['changes'] as $index => $change) {
            $encoded = wp_json_encode(array_merge(array('schema_version' => 1), $change['after']),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($encoded)) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
                return self::error('encode', 409);
            }
            if ($current[$index] === null) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned metadata/history rows use live version, permission, CAS and rollback readback contracts; core entity/option caches cannot supply these custom records or row locks. */ $written = $wpdb->insert($tables['records'], array(
                    'blog_id' => get_current_blog_id(), 'object_kind' => $change['kind'],
                    'object_id' => $change['id'], 'version' => 1,
                    'payload' => $encoded, 'updated_at' => gmdate('Y-m-d H:i:s'),
                ), array('%d', '%s', '%s', '%d', '%s', '%s'));
            } else {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned metadata/history rows use live version, permission, CAS and rollback readback contracts; core entity/option caches cannot supply these custom records or row locks. */ $written = $wpdb->update($tables['records'], array(
                    'version' => $change['expected_version'] + 1,
                    'payload' => $encoded, 'updated_at' => gmdate('Y-m-d H:i:s'),
                ), array('blog_id' => get_current_blog_id(), 'object_kind' => $change['kind'],
                    'object_id' => $change['id'], 'version' => $change['expected_version']),
                    array('%d', '%s', '%s'), array('%d', '%s', '%s', '%d'));
            }
            if ($written !== 1) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
                return self::error('cas', 409);
            }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned metadata/history rows use live version, permission, CAS and rollback readback contracts; core entity/option caches cannot supply these custom records or row locks. */ $persisted = $wpdb->get_row($wpdb->prepare(
                'SELECT version,payload FROM %i WHERE blog_id=%d AND object_kind=%s AND object_id=%s FOR UPDATE',
                $tables['records'], get_current_blog_id(), $change['kind'], $change['id']
            ), ARRAY_A);
            if (!is_array($persisted) || (int) $persisted['version'] !== $change['expected_version'] + 1
                || (string) $persisted['payload'] !== $encoded) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
                return self::error('persist', 409);
            }
        }
        $encoded_batch = wp_json_encode($preview, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $batch_id = bin2hex(random_bytes(24));
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned metadata/history rows use live version, permission, CAS and rollback readback contracts; core entity/option caches cannot supply these custom records or row locks. */ $written = $wpdb->insert($tables['batches'], array(
            'batch_id' => $batch_id, 'blog_id' => get_current_blog_id(),
            'actor_id' => self::actor_id($actor), 'state' => 'applied',
            'payload' => $encoded_batch, 'created_at' => gmdate('Y-m-d H:i:s'),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ), array('%s', '%d', '%d', '%s', '%s', '%s', '%s'));
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if ($written !== 1 || $wpdb->query('COMMIT') === false) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
            return self::error('commit', 409);
        }
        Runevel_Client_Options::delete_transient('navira_seo_metadata_' . $token);
        do_action('navira_seo_metadata_batch_changed', $preview['changes'], $preview['impact']);
        return array('batch_id' => $batch_id, 'blog_id' => get_current_blog_id(),
            'count' => count($preview['changes']), 'state' => 'applied');
    }

    /** @return array<string,mixed>|WP_Error */
    public static function rollback_batch(string $batch_id, ?int $actor = null)
    {
        global $wpdb;
        if (!self::actor_can($actor, 'runevel_manage_settings') && !self::actor_can($actor, 'runevel_apply')) {
            return self::error('forbidden', 403);
        }
        if (preg_match('/^[a-f0-9]{48}$/D', $batch_id) !== 1) {
            return self::error('batch_id', 400);
        }
        $tables = self::tables();
        if (!Runevel_Database::begin_transaction()) {
            return self::error('transaction', 409);
        }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned metadata/history rows use live version, permission, CAS and rollback readback contracts; core entity/option caches cannot supply these custom records or row locks. */ $batch = $wpdb->get_row($wpdb->prepare(
            'SELECT state,payload FROM %i WHERE batch_id=%s AND blog_id=%d FOR UPDATE',
            $tables['batches'], $batch_id, get_current_blog_id()
        ), ARRAY_A);
        $preview = is_array($batch) ? json_decode((string) $batch['payload'], true) : null;
        if (!self::valid_preview($preview) || ($batch['state'] ?? '') !== 'applied') {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
            return self::error('batch_state', 409);
        }
        foreach ($preview['changes'] as $change) {
            if (($change['kind'] === 'post' && !self::actor_can($actor, 'edit_post', (int) $change['id']))
                || ($change['kind'] === 'term' && !self::actor_can($actor, 'edit_term', (int) $change['id']))) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
                return self::error('forbidden', 403);
            }
            $valid = self::validate_target((string) $change['kind'], (string) $change['id'], $actor);
            if (is_wp_error($valid)) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
                return $valid;
            }
            foreach (array('before', 'after') as $snapshot) {
                $fields = self::validate_fields($change[$snapshot]);
                if (is_wp_error($fields) || $fields !== $change[$snapshot]) {
                    /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reject an invalid durable snapshot before any restore writes, preserving the owned transaction boundary. */ $wpdb->query('ROLLBACK');
                    return self::error('batch_payload', 409);
                }
            }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned metadata/history rows use live version, permission, CAS and rollback readback contracts; core entity/option caches cannot supply these custom records or row locks. */ $row = $wpdb->get_row($wpdb->prepare(
                'SELECT version,payload FROM %i WHERE blog_id=%d AND object_kind=%s AND object_id=%s FOR UPDATE',
                $tables['records'], get_current_blog_id(), $change['kind'], $change['id']
            ), ARRAY_A);
            $payload = is_array($row) ? json_decode((string) $row['payload'], true) : null;
            if (!is_array($payload)) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
                return self::error('rollback_conflict', 409);
            }
            unset($payload['schema_version']);
            if ((int) $row['version'] !== (int) $change['expected_version'] + 1
                || $payload !== $change['after']) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
                return self::error('rollback_conflict', 409);
            }
        }
        $reverse = array();
        foreach ($preview['changes'] as $change) { $reverse[] = array_merge($change, array('after' => $change['before'])); }
        $rollback_impact = Runevel_Impact::metadata($reverse, true, $actor);
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if (is_wp_error($rollback_impact)) { $wpdb->query('ROLLBACK'); return $rollback_impact; }
        foreach ($preview['changes'] as $change) {
            $encoded = wp_json_encode(array_merge(array('schema_version' => 1), $change['before']),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned metadata/history rows use live version, permission, CAS and rollback readback contracts; core entity/option caches cannot supply these custom records or row locks. */ $written = $wpdb->update($tables['records'], array(
                'version' => $change['expected_version'] + 2, 'payload' => $encoded,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ), array('blog_id' => get_current_blog_id(), 'object_kind' => $change['kind'],
                'object_id' => $change['id'], 'version' => $change['expected_version'] + 1),
                array('%d', '%s', '%s'), array('%d', '%s', '%s', '%d'));
            if ($written !== 1) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
                return self::error('rollback_cas', 409);
            }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned metadata/history rows use live version, permission, CAS and rollback readback contracts; core entity/option caches cannot supply these custom records or row locks. */ $restored = $wpdb->get_row($wpdb->prepare(
                'SELECT version,payload FROM %i WHERE blog_id=%d AND object_kind=%s AND object_id=%s FOR UPDATE',
                $tables['records'], get_current_blog_id(), $change['kind'], $change['id']
            ), ARRAY_A);
            if (!is_array($restored) || (int) $restored['version'] !== $change['expected_version'] + 2
                || (string) $restored['payload'] !== $encoded) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
                return self::error('rollback_cas', 409);
            }
        }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned metadata/history rows use live version, permission, CAS and rollback readback contracts; core entity/option caches cannot supply these custom records or row locks. */ $written = $wpdb->update($tables['batches'], array('state' => 'rolled_back',
            'updated_at' => gmdate('Y-m-d H:i:s')),
            array('batch_id' => $batch_id, 'blog_id' => get_current_blog_id(), 'state' => 'applied'),
            array('%s', '%s'), array('%s', '%d', '%s'));
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if ($written !== 1 || $wpdb->query('COMMIT') === false) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
            return self::error('rollback_commit', 409);
        }
        do_action('navira_seo_metadata_batch_changed', $preview['changes'], $rollback_impact);
        return array('batch_id' => $batch_id, 'blog_id' => get_current_blog_id(),
            'count' => count($preview['changes']), 'state' => 'rolled_back');
    }
}
