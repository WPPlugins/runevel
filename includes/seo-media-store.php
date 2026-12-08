<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Per-blog author-content transaction: selected IDs, verified source and durable preimages. */
final class Runevel_Media_Store
{
    public const OPTION = 'navira_seo_media';
    private const PREFIX = 'navira_media_preview_';
    private const LIMIT = 8388608;

    private static function authorize()
    {
        return get_current_user_id() > 0 && current_user_can('runevel_manage_settings') && current_user_can('upload_files')
            ? true : Runevel_Media_Model::error('forbidden', 403);
    }
    private static function hex($value): bool { return is_string($value) && preg_match('/^[a-f0-9]{48}$/D', $value) === 1; }
    private static function digest($value): string { return Runevel_Media_Model::digest($value); }

    private static function json_map(mixed $value): bool
    {
        return $value instanceof stdClass || $value === array();
    }

    private static function json_id(mixed $value): bool
    {
        return (is_string($value) || is_int($value)) && preg_match('/^[1-9][0-9]*$/D', (string) $value) === 1
            && (string) (int) $value === (string) $value;
    }

    private static function json_snapshot_shape(mixed $snapshot): bool
    {
        if (!$snapshot instanceof stdClass || !self::json_map($snapshot->images ?? null)
            || !self::json_map($snapshot->posts ?? null)) { return false; }
        foreach ($snapshot->images as $id => $image) {
            if (!self::json_id($id) || !$image instanceof stdClass || !is_int($image->attachment_id ?? null)
                || (string) $image->attachment_id !== (string) $id || !($image->post ?? null) instanceof stdClass
                || !self::json_id($image->post->ID ?? null) || (string) $image->post->ID !== (string) $id
                || !is_array($image->meta ?? null) || !is_bool($image->alt_present ?? null)) { return false; }
            foreach (array('post_title', 'post_excerpt', 'post_content') as $key) {
                if (!is_string($image->post->{$key} ?? null)) { return false; }
            }
            foreach (array('file_sha256', 'version') as $key) {
                if (!is_string($image->{$key} ?? null) || preg_match('/^[a-f0-9]{64}$/D', $image->{$key}) !== 1) { return false; }
            }
            foreach (array('file_bytes', 'width', 'height') as $key) {
                if (!is_int($image->{$key} ?? null) || $image->{$key} < 1) { return false; }
            }
            foreach (array('filename', 'alt', 'title', 'caption', 'description') as $key) {
                if (!is_string($image->{$key} ?? null)) { return false; }
            }
            foreach ($image->meta as $row) {
                if (!$row instanceof stdClass || !self::json_id($row->meta_id ?? null)
                    || !self::json_id($row->post_id ?? null) || (string) $row->post_id !== (string) $id
                    || !is_string($row->meta_key ?? null) || !property_exists($row, 'meta_value')
                    || (!is_string($row->meta_value) && $row->meta_value !== null)) { return false; }
            }
        }
        foreach ($snapshot->posts as $id => $post) {
            if (!self::json_id($id) || !$post instanceof stdClass || !self::json_id($post->ID ?? null)
                || (string) $post->ID !== (string) $id) { return false; }
            foreach (array('post_content', 'post_modified', 'post_modified_gmt') as $key) {
                if (!is_string($post->{$key} ?? null)) { return false; }
            }
        }
        return true;
    }

    private static function json_requests_shape(mixed $requests): bool
    {
        if (!is_array($requests)) { return false; }
        foreach ($requests as $request) {
            if (!$request instanceof stdClass || !is_int($request->attachment_id ?? null) || $request->attachment_id < 1
                || !is_string($request->version ?? null) || preg_match('/^[a-f0-9]{64}$/D', $request->version) !== 1
                || !self::json_map($request->fields ?? null) || !($request->source ?? null) instanceof stdClass
                || !in_array($request->source->kind ?? null, array('editor', 'ai'), true)
                || ($request->source->verified ?? null) !== true || !is_array($request->occurrences ?? null)) { return false; }
            foreach ($request->fields as $key => $value) {
                if (!in_array($key, Runevel_Media_Model::FIELDS, true) || !Runevel_Media_Model::text($value)) { return false; }
            }
            foreach ($request->occurrences as $occurrence) {
                if (!$occurrence instanceof stdClass || !is_int($occurrence->post_id ?? null) || $occurrence->post_id < 1
                    || !is_int($occurrence->index ?? null) || $occurrence->index < 0
                    || !is_string($occurrence->version ?? null) || preg_match('/^[a-f0-9]{64}$/D', $occurrence->version) !== 1
                    || !is_bool($occurrence->decorative ?? null) || !self::json_map($occurrence->fields ?? null)) { return false; }
                foreach ($occurrence->fields as $key => $value) {
                    if (!in_array($key, array('alt', 'title'), true) || !Runevel_Media_Model::text($value)) { return false; }
                }
            }
        }
        return true;
    }

    private static function json_record_shape(stdClass $value): bool
    {
        if (!is_array($value->history ?? null)) { return false; }
        foreach ($value->history as $batch) {
            if (!$batch instanceof stdClass || !self::json_snapshot_shape($batch->before ?? null)
                || !self::json_snapshot_shape($batch->after ?? null) || !self::json_requests_shape($batch->requests ?? null)
                || !($batch->environment ?? null) instanceof stdClass) { return false; }
            foreach ($batch->environment as $entry) { if (!is_string($entry) && $entry !== null) { return false; } }
        }
        return true;
    }

    public static function read()
    {
        global $wpdb;
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $row = $wpdb->get_row($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", Runevel_Client_Options::name(self::OPTION)), ARRAY_A);
        if ($wpdb->last_error !== '') { return Runevel_Media_Model::error('read', 409); }
        if ($row === null) { return array('schema' => 'navira.media-record.v1', 'blog_id' => get_current_blog_id(),
            'origin' => Runevel_Redirect_Model::origin(), 'version' => 0, 'history' => array(), '_raw' => null); }
        $raw = $row['option_value'] ?? null;
        try {
            $tree = is_string($raw) && strlen($raw) <= self::LIMIT
                ? Runevel_Strict_Json::decode_object($raw, 64) : null;
            $record = $tree instanceof stdClass ? json_decode($raw, true, 64) : null;
        } catch (JsonException | InvalidArgumentException $exception) {
            $record = null;
        }
        if (!is_array($record) || !self::json_record_shape($tree) || ($record['schema'] ?? '') !== 'navira.media-record.v1'
            || ($record['blog_id'] ?? null) !== get_current_blog_id() || ($record['origin'] ?? '') !== Runevel_Redirect_Model::origin()
            || !is_int($record['version'] ?? null) || $record['version'] < 1 || !is_array($record['history'] ?? null)
            || !array_is_list($record['history']) || count($record['history']) > 5) { return Runevel_Media_Model::error('record', 409); }
        foreach ($record['history'] as $index => $batch) {
            if (!is_array($batch) || !self::hex($batch['id'] ?? null) || !self::hex($batch['approval_id'] ?? null)
                || !is_int($batch['actor_id'] ?? null) || !is_int($batch['after_version'] ?? null)
                || !in_array($batch['state'] ?? '', array('applied', 'rolled_back'), true)
                || !is_array($batch['before'] ?? null) || !is_array($batch['after'] ?? null)
                || !is_array($batch['requests'] ?? null) || !is_array($batch['environment'] ?? null)) { return Runevel_Media_Model::error('record', 409); }
            $requests = self::requests_with_valid_sources($batch['requests']);
            if ($requests === null) { return Runevel_Media_Model::error('record', 409); }
            $record['history'][$index]['requests'] = $requests;
        }
        $record['_raw'] = $raw; return $record;
    }

    private static function environment(bool $lock = false, bool $code = true)
    {
        global $wpdb;
        $rows = array();
        foreach (array(Runevel_SEO_Owner::OPTION, Runevel_Navigation_Store::OPTION, 'navira_settings',
            'home', 'siteurl', 'upload_path', 'upload_url_path', 'permalink_structure', 'active_plugins') as $key) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $rows[$key] = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s"
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
                . ($lock ? ' FOR UPDATE' : ''), Runevel_Client_Options::name($key)));
            if ($wpdb->last_error !== '') { return Runevel_Media_Model::error('read', 409); }
        }
        if ($code) {
            $rows['source_sha256'] = hash_file('sha256', __DIR__ . '/seo-media-model.php');
            $rows['store_sha256'] = hash_file('sha256', __FILE__);
        }
        $rows['schema'] = 'navira.media-record.v1';
        return $rows;
    }

    private static function snapshot(array $requests, array $post_ids)
    {
        global $wpdb;
        $images = array(); $posts = array();
        foreach ($requests as $request) {
            if (!current_user_can('edit_post', $request['attachment_id'])) { return Runevel_Media_Model::error('forbidden', 403); }
            $image = Runevel_Media_Model::image($request['attachment_id']);
            if (is_wp_error($image)) { return $image; }
            $images[$request['attachment_id']] = $image;
        }
        foreach ($post_ids as $id) {
            if (!current_user_can('edit_post', $id)) { return Runevel_Media_Model::error('forbidden', 403); }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $posts[$id] = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $id), ARRAY_A);
            if ($wpdb->last_error !== '' || !is_array($posts[$id])) { return Runevel_Media_Model::error('read', 409); }
        }
        ksort($images); ksort($posts); return array('images' => $images, 'posts' => $posts);
    }

    /** The persisted provenance consists only of the independently verified source fields. */
    private static function requests_with_valid_sources(array $requests): ?array
    {
        foreach ($requests as $index => $request) {
            $source = is_array($request) ? Runevel_Media_Model::edit_source($request['source'] ?? null) : null;
            if ($source === null) {
                return null;
            }
            $requests[$index]['source'] = $source;
        }
        return $requests;
    }

    public static function preview(int $version, array $requests)
    {
        $allow = self::authorize(); if (is_wp_error($allow)) { return $allow; }
        $record = self::read(); $environment = self::environment();
        if (is_wp_error($record) || is_wp_error($environment)) { return is_wp_error($record) ? $record : $environment; }
        if ($record['version'] !== $version || $version > PHP_INT_MAX - 2) { return Runevel_Media_Model::error('version', 409); }
        $requests = self::requests_with_valid_sources($requests);
        if ($requests === null) { return Runevel_Media_Model::error('source_verified'); }
        $candidate = Runevel_Media_Model::candidate($requests);
        if (is_wp_error($candidate)) { return $candidate; }
        $before = array('images' => $candidate['images'], 'posts' => $candidate['posts']);
        $fresh = self::snapshot($requests, array_keys($candidate['posts']));
        if (is_wp_error($fresh) || $fresh !== $before || self::environment() !== $environment || self::read() !== $record) {
            return Runevel_Media_Model::error('version', 409);
        }
        $token = bin2hex(random_bytes(24));
        $value = array('schema' => 'navira.media-preview.v1', 'blog_id' => get_current_blog_id(),
            'origin' => Runevel_Redirect_Model::origin(), 'actor_id' => get_current_user_id(), 'created_at' => time(),
            'expected_version' => $version, 'record_raw' => $record['_raw'], 'requests' => $requests,
            'environment' => $environment, 'candidate' => $candidate, 'approved' => false);
        $value['impact'] = Runevel_Impact::existing('media', $value);
        if (is_wp_error($value['impact'])) { return $value['impact']; }
        if (strlen(wp_json_encode($value)) > self::LIMIT || !Runevel_Client_Options::set_transient(self::PREFIX . $token, $value, 600)) {
            return Runevel_Media_Model::error('preview_store', 409);
        }
        Runevel_Impact::remember($value['impact'], array('operation' => 'media', 'token' => $token, 'preview' => $value));
        return array_merge($value, array('token' => $token));
    }

    private static function preview_value($value, int $depth = 0): bool
    {
        if ($depth > 64) { return false; }
        if (is_string($value)) { return wp_check_invalid_utf8($value, true) === $value; }
        if (is_float($value)) { return is_finite($value); }
        if ($value === null || is_int($value) || is_bool($value)) { return true; }
        if (!is_array($value) && (!is_object($value) || get_class($value) !== stdClass::class)) { return false; }
        foreach ($value as $part) { if (!self::preview_value($part, $depth + 1)) { return false; } }
        return true;
    }

    public static function pending(string $token)
    {
        $allow = self::authorize(); if (is_wp_error($allow)) { return $allow; }
        if (!self::hex($token)) { return Runevel_Media_Model::error('token', 409); }
        $value = Runevel_Client_Options::get_transient(self::PREFIX . $token);
        if (!is_array($value) || ($value['schema'] ?? '') !== 'navira.media-preview.v1'
            || ($value['blog_id'] ?? null) !== get_current_blog_id() || ($value['origin'] ?? '') !== Runevel_Redirect_Model::origin()
            || ($value['actor_id'] ?? null) !== get_current_user_id() || !is_int($value['created_at'] ?? null)
            || time() < $value['created_at'] || time() - $value['created_at'] > 600
            || !is_int($value['expected_version'] ?? null) || $value['expected_version'] > PHP_INT_MAX - 2 || !is_array($value['requests'] ?? null)
            || !is_array($value['environment'] ?? null) || !is_array($value['candidate'] ?? null)
            || !is_bool($value['approved'] ?? null) || !self::preview_value($value)
            || !array_key_exists('record_raw', $value) || ($value['record_raw'] !== null && !is_string($value['record_raw']))) { return Runevel_Media_Model::error('stale', 409); }
        $requests = self::requests_with_valid_sources($value['requests']);
        if ($requests === null) { return Runevel_Media_Model::error('source_verified'); }
        $value['requests'] = $requests;
        $candidate = Runevel_Media_Model::candidate($requests);
        if (is_wp_error($candidate)) { return $candidate; }
        $record = self::read();
        if (is_wp_error($record) || $record['_raw'] !== $value['record_raw'] || $record['version'] !== $value['expected_version']
            || self::environment() !== $value['environment'] || $candidate !== $value['candidate']) { return Runevel_Media_Model::error('version', 409); }
        $impact = Runevel_Impact::validate_existing('media', $value);
        return is_wp_error($impact) ? $impact : array_merge($value, array('token' => $token));
    }

    public static function approve(string $token, bool $approved)
    {
        $preview = self::pending($token); if (is_wp_error($preview)) { return $preview; }
        if (!$approved) { return Runevel_Media_Model::error('approval_required'); }
        if ($preview['approved']) { return true; }
        $preview['approved'] = true; unset($preview['token']);
        return Runevel_Client_Options::set_transient(self::PREFIX . $token, $preview, max(1, 600 - (time() - $preview['created_at'])))
            ? true : Runevel_Media_Model::error('preview_store', 409);
    }

    public static function cancel(string $token)
    {
        $preview = self::pending($token);
        return is_wp_error($preview) ? $preview : Runevel_Client_Options::delete_transient(self::PREFIX . $token);
    }

    private static function begin()
    {
        global $wpdb;
        if (!Runevel_Database::autocommit_enabled()) {
            return Runevel_Media_Model::error('transaction_active', 409);
        }
        foreach (array($wpdb->options, $wpdb->posts, $wpdb->postmeta) as $table) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ $row = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like($table)), ARRAY_A);
            if (!is_array($row) || ($row['Name'] ?? '') !== $table || strtoupper($row['Engine'] ?? '') !== 'INNODB') {
                return Runevel_Media_Model::error('transaction_engine', 409);
            }
        }
        // The shared backend guard rejects an existing transaction without changing its data.
        return Runevel_Database::begin_transaction() ? true : Runevel_Media_Model::error('transaction', 409);
    }

    private static function lock(array $before)
    {
        global $wpdb;
        $shown = $wpdb->hide_errors();
        try {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE", Runevel_Client_Options::name(self::OPTION)));
            if ($wpdb->last_error !== '') { return Runevel_Media_Model::error('lock', 409); }
            $environment = self::environment(true); if (is_wp_error($environment)) { return $environment; }
            $ids = array_unique(array_merge(array_keys($before['images']), array_keys($before['posts']))); sort($ids);
            foreach ($ids as $id) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $locked = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d FOR UPDATE", $id), ARRAY_A);
                if (!is_array($locked) || $wpdb->last_error !== '') { return Runevel_Media_Model::error('lock', 409); }
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $locked = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->postmeta} WHERE post_id=%d ORDER BY meta_id FOR UPDATE", $id), ARRAY_A);
                if (!is_array($locked) || $wpdb->last_error !== '') { return Runevel_Media_Model::error('lock', 409); }
                clean_post_cache($id);
            }
            return true;
        } finally { $wpdb->show_errors($shown); }
    }

    private static function write_record(array $before, array $next)
    {
        global $wpdb;
        unset($next['_raw']); $raw = wp_json_encode($next, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($raw) || strlen($raw) > self::LIMIT) { return Runevel_Media_Model::error('record_limit', 409); }
        $changed = $before['_raw'] === null
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ ? $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no')", Runevel_Client_Options::name(self::OPTION), $raw))
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ : $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND BINARY option_value=BINARY %s", $raw, Runevel_Client_Options::name(self::OPTION), $before['_raw']));
        return $changed === 1 ? true : Runevel_Media_Model::error('cas', 409);
    }

    private static function clear(array $snapshot): void
    {
        foreach (array_unique(array_merge(array_keys($snapshot['images']), array_keys($snapshot['posts']))) as $id) { clean_post_cache($id); }
        wp_cache_delete(Runevel_Client_Options::name(self::OPTION), 'options'); wp_cache_delete('notoptions', 'options');
        Runevel_Navigation_Output::invalidate();
    }

    private static function publish(array $snapshot): void
    {
        self::clear($snapshot);
        // The existing sitemap producer refreshes just the affected object/media references.
        // Keep this outside the SQL transaction; aborted or rejected previews publish nothing.
        foreach (array_unique(array_merge(array_keys($snapshot['images']), array_keys($snapshot['posts']))) as $id) {
            $post = get_post($id);
            if ($post instanceof WP_Post) { Runevel_SEO_Sitemap::post_changed($id, $post, true); }
        }
    }

    private static function apply_values(array $preview)
    {
        global $wpdb;
        foreach ($preview['requests'] as $request) {
            $id = $request['attachment_id']; $post = array();
            foreach (array('title' => 'post_title', 'caption' => 'post_excerpt', 'description' => 'post_content') as $field => $column) {
                if (array_key_exists($field, $request['fields'])) { $post[$column] = $request['fields'][$field]; }
            }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ if ($post !== array() && $wpdb->update($wpdb->posts, $post, array('ID' => $id)) === false) { return Runevel_Media_Model::error('write', 409); }
            if (array_key_exists('alt', $request['fields'])) {
                $rows = array_values(array_filter($preview['candidate']['images'][$id]['meta'], static fn($r) => $r['meta_key'] === '_wp_attachment_image_alt'));
                $changed = $rows === array()
                    /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. Here meta_key and meta_value are inserted data, not search predicates. */ ? $wpdb->insert($wpdb->postmeta, array('post_id' => $id, 'meta_key' => '_wp_attachment_image_alt', 'meta_value' => $request['fields']['alt']))
                    /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. This update selects one row by its primary meta_id. */ : $wpdb->update($wpdb->postmeta, array('meta_value' => $request['fields']['alt']), array('meta_id' => $rows[0]['meta_id']));
                if ($changed === false) { return Runevel_Media_Model::error('write', 409); }
            }
        }
        foreach ($preview['candidate']['after_posts'] as $id => $post) {
            $before = $preview['candidate']['posts'][$id];
            if ($post['post_content'] === $before['post_content']) { continue; }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $changed = $wpdb->query($wpdb->prepare("UPDATE {$wpdb->posts} SET post_content=%s,post_modified=%s,post_modified_gmt=%s WHERE ID=%d AND BINARY post_content=BINARY %s",
                $post['post_content'], current_time('mysql'), current_time('mysql', true), $id, $before['post_content']));
            if ($changed !== 1) { return Runevel_Media_Model::error('cas', 409); }
        }
        return true;
    }

    public static function confirm(string $token)
    {
        global $wpdb;
        $allow = self::authorize(); if (is_wp_error($allow)) { return $allow; }
        $record = self::read();
        if (!is_wp_error($record) && self::hex($token)) {
            $last = end($record['history']);
            if (is_array($last) && $last['approval_id'] === $token && $last['actor_id'] === get_current_user_id()
                && $last['state'] === 'applied' && $record['version'] === $last['after_version']) {
                $actual = self::snapshot($last['requests'], array_keys($last['after']['posts']));
                if (!is_wp_error($actual) && $actual === $last['after'] && self::environment(false, false) === $last['environment']) {
                    return array('version' => $record['version'], 'batch_id' => $last['id'], 'state' => 'unchanged');
                }
                return Runevel_Media_Model::error('version', 409);
            }
        }
        $preview = self::pending($token); if (is_wp_error($preview)) { return $preview; }
        if (!$preview['approved']) { return Runevel_Media_Model::error('approval_required'); }
        $ready = self::begin(); if (is_wp_error($ready)) { return $ready; }
        $before = array('images' => $preview['candidate']['images'], 'posts' => $preview['candidate']['posts']);
        $committed = false;
        try {
            $locked = self::lock($before); if (is_wp_error($locked)) { return $locked; }
            $impact = Runevel_Impact::validate_existing('media', $preview, true); if (is_wp_error($impact)) { return $impact; }
            $record = self::read(); $fresh = self::snapshot($preview['requests'], array_keys($before['posts']));
            if (is_wp_error($record) || is_wp_error($fresh) || $fresh !== $before || $record['_raw'] !== $preview['record_raw']
                || $record['version'] !== $preview['expected_version'] || self::environment() !== $preview['environment']
                || is_wp_error(self::authorize())) { return Runevel_Media_Model::error('version', 409); }
            $written = self::apply_values($preview); if (is_wp_error($written)) { return $written; }
            self::clear($before); $after = self::snapshot($preview['requests'], array_keys($before['posts']));
            if (is_wp_error($after)) { return $after; }
            foreach ($after['images'] as $id => $image) {
                if ($image['file_sha256'] !== $before['images'][$id]['file_sha256'] || $image['file_bytes'] !== $before['images'][$id]['file_bytes']) {
                    return Runevel_Media_Model::error('file', 409);
                }
                foreach ($preview['requests'] as $request) {
                    if ($request['attachment_id'] === $id) {
                        foreach ($request['fields'] as $key => $value) {
                            if ($image[$key] !== $value) { return Runevel_Media_Model::error('readback', 409); }
                        }
                    }
                }
            }
            foreach ($preview['candidate']['after_posts'] as $id => $post) {
                if ($after['posts'][$id]['post_content'] !== $post['post_content']) { return Runevel_Media_Model::error('readback', 409); }
            }
            $id = bin2hex(random_bytes(24)); $next = $record; ++$next['version'];
            $next['history'][] = array('id' => $id, 'approval_id' => $token, 'actor_id' => get_current_user_id(),
                'after_version' => $next['version'], 'state' => 'applied', 'before' => $before, 'after' => $after,
                'requests' => $preview['requests'], 'environment' => self::environment(false, false));
            $next['history'] = array_slice($next['history'], -5);
            $written = self::write_record($record, $next); if (is_wp_error($written)) { return $written; }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if ($wpdb->query('COMMIT') === false) { return Runevel_Media_Model::error('commit', 409); }
            $committed = true; Runevel_Client_Options::delete_transient(self::PREFIX . $token); self::publish($after);
            return array('version' => $next['version'], 'batch_id' => $id, 'state' => 'applied');
        } finally {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if (!$committed) { $wpdb->query('ROLLBACK'); self::clear($before); }
        }
    }

    public static function rollback(int $version, string $batch_id, bool $approved)
    {
        global $wpdb;
        $allow = self::authorize(); if (is_wp_error($allow)) { return $allow; }
        if (!$approved || !self::hex($batch_id)) { return Runevel_Media_Model::error('approval_required'); }
        $record = self::read(); if (is_wp_error($record)) { return $record; }
        $batch = end($record['history']);
        if (!is_array($batch) || $batch['id'] !== $batch_id || $record['version'] !== $version || $version === PHP_INT_MAX
            || $batch['state'] !== 'applied' || $batch['after_version'] !== $version) { return Runevel_Media_Model::error('version', 409); }
        $ready = self::begin(); if (is_wp_error($ready)) { return $ready; }
        $committed = false;
        try {
            $locked = self::lock($batch['after']); if (is_wp_error($locked)) { return $locked; }
            $fresh = self::snapshot($batch['requests'], array_keys($batch['after']['posts']));
            if (is_wp_error($fresh) || $fresh !== $batch['after'] || self::read() !== $record
                || self::environment(false, false) !== $batch['environment'] || is_wp_error(self::authorize())) { return Runevel_Media_Model::error('version', 409); }
            foreach ($batch['before']['images'] as $id => $image) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ if ($wpdb->update($wpdb->posts, array('post_title' => $image['post']['post_title'],
                    'post_excerpt' => $image['post']['post_excerpt'], 'post_content' => $image['post']['post_content']), array('ID' => $id)) === false) {
                    return Runevel_Media_Model::error('write', 409);
                }
                $old = array_values(array_filter($image['meta'], static fn($row) => $row['meta_key'] === '_wp_attachment_image_alt'));
                $new = array_values(array_filter($batch['after']['images'][$id]['meta'], static fn($row) => $row['meta_key'] === '_wp_attachment_image_alt'));
                if ($old === array() && $new === array()) { continue; }
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $result = $old === array() ? $wpdb->delete($wpdb->postmeta, array('meta_id' => $new[0]['meta_id']))
                    /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. This update selects one row by its primary meta_id. */ : $wpdb->update($wpdb->postmeta, array('meta_value' => $old[0]['meta_value']), array('meta_id' => $old[0]['meta_id']));
                if ($result === false) { return Runevel_Media_Model::error('write', 409); }
            }
            foreach ($batch['before']['posts'] as $id => $post) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ if ($wpdb->update($wpdb->posts, array('post_content' => $post['post_content'], 'post_modified' => $post['post_modified'],
                    'post_modified_gmt' => $post['post_modified_gmt']), array('ID' => $id)) === false) { return Runevel_Media_Model::error('write', 409); }
            }
            self::clear($batch['before']);
            $actual = self::snapshot($batch['requests'], array_keys($batch['before']['posts']));
            if (is_wp_error($actual) || $actual !== $batch['before']) { return Runevel_Media_Model::error('readback', 409); }
            $next = $record; ++$next['version']; $index = count($next['history']) - 1;
            $next['history'][$index]['state'] = 'rolled_back';
            $written = self::write_record($record, $next); if (is_wp_error($written)) { return $written; }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if ($wpdb->query('COMMIT') === false) { return Runevel_Media_Model::error('commit', 409); }
            $committed = true; self::publish($batch['before']); return array('version' => $next['version'], 'state' => 'rolled_back');
        } finally {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if (!$committed) { $wpdb->query('ROLLBACK'); self::clear($batch['after']); }
        }
    }
}
