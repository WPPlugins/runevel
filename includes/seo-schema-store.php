<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Per-post drafts, explicit approvals and monotonic, conflict-safe publication revisions. */
final class Runevel_Schema_Store
{
    public const RECORD = '_navira_schema_record';
    private const BATCH_PREFIX = '_navira_schema_batch_';
    private const TRANSIENT_PREFIX = 'navira_schema_preview_';
    private const MAX_EDITOR_BYTES = 65536;

    public static function read(int $post_id)
    {
        $row = self::meta_row($post_id, self::RECORD, false);
        if (is_wp_error($row)) {
            return $row;
        }
        if ($row === null) {
            return array('version' => 0, 'graph' => null, 'editor_labels' => array(), 'editor_fields' => array(), 'last_batch' => null,
                'source_revision' => null, '_raw' => null, '_meta_id' => null);
        }
        $record = Runevel_Schema_Graph::decode_json((string) $row['meta_value'], false, 32,
            Runevel_Schema_Graph::MAX_BYTES + self::MAX_EDITOR_BYTES + 8192);
        if (!is_array($record) || ($record['schema'] ?? '') !== 'navira.schema-record.v1'
            || ($record['blog_id'] ?? null) !== get_current_blog_id() || ($record['post_id'] ?? null) !== $post_id
            || !is_int($record['version'] ?? null) || $record['version'] < 1
            || !array_key_exists('last_batch', $record)
            || ($record['last_batch'] !== null && (!is_string($record['last_batch'])
                || preg_match('/^[a-f0-9]{48}$/D', $record['last_batch']) !== 1))
            || !array_key_exists('graph', $record)
            || ($record['graph'] !== null && (!is_array($record['graph'])
                || is_wp_error(Runevel_Schema_Graph::validate($record['graph']))))
            || !is_string($record['source_revision'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $record['source_revision']) !== 1) {
            return self::error('record', 409);
        }
        $record['_raw'] = (string) $row['meta_value'];
        $record['_meta_id'] = (int) $row['meta_id'];
        $labels = self::validate_labels($record['graph'], $record['editor_labels'] ?? array());
        if (is_wp_error($labels)) {
            return $labels;
        }
        $record['editor_labels'] = $labels;
        $fields = self::validate_editor_fields($record['graph'], $record['editor_fields'] ?? array());
        if (is_wp_error($fields)) {
            return $fields;
        }
        $record['editor_fields'] = $fields;
        return $record;
    }

    /** Direct source read avoids accepting a stale WordPress object-cache snapshot. */
    public static function source_snapshot(int $post_id)
    {
        global $wpdb;
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $row = $post_id > 0 ? $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->posts} WHERE ID=%d", $post_id), ARRAY_A) : null;
        if (!is_array($row) || in_array($row['post_type'], array('revision', 'nav_menu_item'), true)
            || $row['post_status'] === 'trash') {
            return self::error('object', 404);
        }
        $post = new WP_Post((object) $row);
        $source = array('ID' => $post_id, 'blog_id' => get_current_blog_id(),
            'title' => $post->post_title, 'content' => $post->post_content, 'excerpt' => $post->post_excerpt,
            'date_gmt' => $post->post_date_gmt, 'modified_gmt' => $post->post_modified_gmt,
            'status' => $post->post_status, 'password' => $post->post_password,
            'type' => $post->post_type, 'url' => (string) get_permalink($post), 'home' => home_url('/'));
        if (class_exists('Runevel_Commerce', false) && Runevel_Commerce::supports('post:' . $post->post_type)) {
            $commerce = Runevel_Commerce::read($post_id);
            if ($wpdb->last_error !== '') { return new WP_Error('navira_schema_store_read', Runevel_Copy::text('error.read_unavailable'), array('status' => 503)); }
            $source['commerce_revision'] = hash('sha256', Runevel_Data_Contract::canonical_json($commerce));
        }
        $json = wp_json_encode($source, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return is_string($json) ? array('sha256' => hash('sha256', $json), 'post' => $post)
            : self::error('source', 409);
    }

    /** Preview is stored only in an expiring actor-bound transient, never in the published record. */
    public static function preview(int $post_id, int $expected_version, ?array $document,
        array $editor_labels = array(), array $editor_fields = array())
    {
        $allowed = self::authorize($post_id);
        if (is_wp_error($allowed)) {
            return $allowed;
        }
        $before = self::read($post_id);
        $source = self::source_snapshot($post_id);
        $owner = Runevel_SEO_Owner::read();
        if (is_wp_error($before) || is_wp_error($source) || is_wp_error($owner)) {
            return is_wp_error($before) ? $before : (is_wp_error($source) ? $source : $owner);
        }
        if ($expected_version < 0 || $expected_version > PHP_INT_MAX - 2
            || $before['version'] !== $expected_version) {
            return self::error('version', 409);
        }
        if ($document !== null) {
            $json = Runevel_Schema_Graph::serialize($document);
            $document = is_string($json) ? Runevel_Schema_Graph::import_candidate($post_id, $json)
                : self::error('encode', 400);
            if (is_wp_error($document)) {
                return $document;
            }
            $facts = Runevel_Schema_Graph::check_own_content($post_id, $document);
            if (is_wp_error($facts)) {
                return $facts;
            }
        }
        $labels = self::validate_labels($document, $editor_labels);
        if (is_wp_error($labels)) {
            return $labels;
        }
        $fields = self::validate_editor_fields($document, $editor_fields);
        if (is_wp_error($fields)) {
            return $fields;
        }
        $token = bin2hex(random_bytes(24));
        $preview = array('schema' => 'navira.schema-preview.v1', 'blog_id' => get_current_blog_id(),
            'actor_id' => get_current_user_id(), 'post_id' => $post_id, 'expected_version' => $expected_version,
            'before_raw' => $before['_raw'], 'before_graph' => $before['graph'], 'after_graph' => $document,
            'before_editor_labels' => $before['editor_labels'], 'after_editor_labels' => $labels,
            'before_editor_fields' => $before['editor_fields'], 'after_editor_fields' => $fields,
            'source_revision' => $source['sha256'], 'owner_raw' => $owner['_raw'], 'approved' => false,
            'created_at' => gmdate('c'));
        $preview['impact'] = Runevel_Impact::existing('schema', $preview);
        if (is_wp_error($preview['impact'])) { return $preview['impact']; }
        if (!Runevel_Client_Options::set_transient(self::TRANSIENT_PREFIX . $token, $preview, 10 * MINUTE_IN_SECONDS)) {
            return self::error('preview_store', 409);
        }
        $preview['token'] = $token;
        Runevel_Impact::remember($preview['impact'], array('operation' => 'schema', 'token' => $token, 'preview' => $preview));
        return $preview;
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

    private static function preview_payload(array $value): bool
    {
        if (!self::preview_value($value) || ($value['post_id'] ?? 0) < 1 || ($value['expected_version'] ?? -1) < 0
            || ($value['expected_version'] ?? -1) > PHP_INT_MAX - 2
            || !is_bool($value['approved'] ?? null) || !is_string($value['created_at'] ?? null)
            || !is_array($value['impact'] ?? null)
            || !is_string($value['source_revision'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $value['source_revision']) !== 1) { return false; }
        $date = DateTimeImmutable::createFromFormat('!' . DateTimeInterface::ATOM, $value['created_at']);
        if ($date === false || $date->format('c') !== $value['created_at']
            || (isset($value['approved_at']) && !is_string($value['approved_at']))) { return false; }
        foreach (array('before_raw', 'owner_raw') as $key) {
            if (!array_key_exists($key, $value) || ($value[$key] !== null && !is_string($value[$key]))) { return false; }
        }
        foreach (array('before', 'after') as $side) {
            $key = $side . '_graph';
            if (!array_key_exists($key, $value)
                || ($value[$key] !== null && (!is_array($value[$key]) || is_wp_error(Runevel_Schema_Graph::validate($value[$key]))))
                || !is_array($value[$side . '_editor_labels'] ?? null) || !is_array($value[$side . '_editor_fields'] ?? null)
                || is_wp_error(self::validate_labels($value[$key], $value[$side . '_editor_labels']))
                || is_wp_error(self::validate_editor_fields($value[$key], $value[$side . '_editor_fields']))) { return false; }
        }
        return true;
    }

    public static function pending_preview(string $token)
    {
        if (preg_match('/^[a-f0-9]{48}$/D', $token) !== 1) {
            return self::error('token', 409);
        }
        $preview = Runevel_Client_Options::get_transient(self::TRANSIENT_PREFIX . $token);
        if (!is_array($preview) || ($preview['schema'] ?? '') !== 'navira.schema-preview.v1'
            || ($preview['blog_id'] ?? null) !== get_current_blog_id()
            || ($preview['actor_id'] ?? null) !== get_current_user_id()
            || !is_int($preview['post_id'] ?? null) || !is_int($preview['expected_version'] ?? null)
            || !array_key_exists('after_graph', $preview) || !array_key_exists('before_raw', $preview)
            || !is_string($preview['source_revision'] ?? null) || !array_key_exists('owner_raw', $preview) || !self::preview_payload($preview)) {
            return self::error('stale', 409);
        }
        $allowed = self::authorize($preview['post_id']);
        if (is_wp_error($allowed)) {
            return $allowed;
        }
        $labels = self::validate_labels($preview['after_graph'], $preview['after_editor_labels'] ?? array());
        if (is_wp_error($labels)) {
            return $labels;
        }
        $preview['after_editor_labels'] = $labels;
        $fields = self::validate_editor_fields($preview['after_graph'], $preview['after_editor_fields'] ?? array());
        if (is_wp_error($fields)) {
            return $fields;
        }
        $preview['after_editor_fields'] = $fields;
        $preview['token'] = $token;
        return $preview;
    }

    /** The UI must ask the actor to compare every candidate assertion to their own visible page. */
    public static function approve(string $token, bool $own_content_verified)
    {
        $preview = self::pending_preview($token);
        if (is_wp_error($preview)) {
            return $preview;
        }
        if (!$own_content_verified) {
            return self::error('approval_required', 400);
        }
        $current = self::check_preview_current($preview);
        if (is_wp_error($current)) {
            return $current;
        }
        $preview['approved'] = true;
        $preview['approved_at'] = gmdate('c');
        unset($preview['token']);
        if (!Runevel_Client_Options::set_transient(self::TRANSIENT_PREFIX . $token, $preview, 10 * MINUTE_IN_SECONDS)) {
            return self::error('preview_store', 409);
        }
        $preview['token'] = $token;
        return $preview;
    }

    public static function confirm(string $token)
    {
        global $wpdb;
        $preview = self::pending_preview($token);
        if (is_wp_error($preview)) {
            return $preview;
        }
        if (($preview['approved'] ?? false) !== true) {
            return self::error('approval_required', 400);
        }
        $ready = self::begin_transaction();
        if (is_wp_error($ready)) {
            return $ready;
        }
        $committed = false;
        $shown = $wpdb->hide_errors();
        try {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $owner = $wpdb->get_var($wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE", Runevel_Client_Options::name(Runevel_SEO_Owner::OPTION)));
            if ($wpdb->last_error !== '') { return self::error('conflict', 409); }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $locked = $wpdb->get_var($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE ID=%d FOR UPDATE", $preview['post_id']));
            if ($wpdb->last_error !== '') { return self::error('conflict', 409); }
            $row = self::meta_row($preview['post_id'], self::RECORD, true);
            if ($owner !== $preview['owner_raw'] || (int) $locked !== $preview['post_id'] || is_wp_error($row)) {
                return self::error('conflict', 409);
            }
            $current = self::check_preview_current($preview, true);
            if (is_wp_error($current)) {
                return $current;
            }
            $batch_id = bin2hex(random_bytes(24));
            $record = array('schema' => 'navira.schema-record.v1', 'blog_id' => get_current_blog_id(),
                'post_id' => $preview['post_id'], 'version' => $preview['expected_version'] + 1,
                'graph' => $preview['after_graph'], 'source_revision' => $preview['source_revision'],
                'editor_labels' => $preview['after_editor_labels'],
                'editor_fields' => $preview['after_editor_fields'],
                'applied_by' => get_current_user_id(), 'applied_at' => gmdate('c'), 'last_batch' => $batch_id);
            $raw = self::encode($record);
            if (is_wp_error($raw)) {
                return $raw;
            }
            $written = self::write_meta($preview['post_id'], self::RECORD, $row, $raw);
            if (is_wp_error($written)) {
                return $written;
            }
            $batch = array('schema' => 'navira.schema-batch.v1', 'blog_id' => get_current_blog_id(),
                'post_id' => $preview['post_id'], 'actor_id' => get_current_user_id(), 'state' => 'applied',
                'before_graph' => $preview['before_graph'], 'after_sha256' => hash('sha256', $raw),
                'before_editor_labels' => $preview['before_editor_labels'] ?? array(),
                'before_editor_fields' => $preview['before_editor_fields'] ?? array(),
                'after_version' => $record['version'], 'source_revision' => $preview['source_revision'],
                'created_at' => gmdate('c'));
            $batch_raw = self::encode($batch);
            if (is_wp_error($batch_raw) || is_wp_error(self::write_meta($preview['post_id'],
                self::BATCH_PREFIX . $batch_id, null, $batch_raw))) {
                return self::error('batch_store', 409);
            }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if ($wpdb->query('COMMIT') === false) {
                return self::error('commit', 409);
            }
            $committed = true;
            Runevel_Client_Options::delete_transient(self::TRANSIENT_PREFIX . $token);
            wp_cache_delete($preview['post_id'], 'post_meta');
            do_action('navira_schema_changed', $preview['post_id'], $record['version']);
            Runevel_Impact::record_applied('schema',$token,$preview['impact'],array('post_id'=>$preview['post_id'],'version'=>$record['version'],'batch_id'=>$batch_id));
            return array('post_id' => $preview['post_id'], 'version' => $record['version'],
                'batch_id' => $batch_id, 'state' => 'applied');
        } finally {
            if (!$committed) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
            }
            $wpdb->show_errors($shown);
        }
    }

    public static function rollback(int $post_id, string $batch_id, ?int $expected_version = null)
    {
        global $wpdb;
        $allowed = self::authorize($post_id);
        if (is_wp_error($allowed)) {
            return $allowed;
        }
        if (preg_match('/^[a-f0-9]{48}$/D', $batch_id) !== 1) {
            return self::error('batch', 400);
        }
        $ready = self::begin_transaction();
        if (is_wp_error($ready)) {
            return $ready;
        }
        $committed = false;
        $shown = $wpdb->hide_errors();
        try {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $locked = $wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID=%d FOR UPDATE", $post_id));
            if ($wpdb->last_error !== '') { return self::error('rollback_conflict', 409); }
            $row = self::meta_row($post_id, self::RECORD, true);
            $batch_row = self::meta_row($post_id, self::BATCH_PREFIX . $batch_id, true);
            if ((int) $locked !== $post_id || !is_array($row) || !is_array($batch_row)) {
                return self::error('rollback_conflict', 409);
            }
            $record = self::read($post_id);
            $source = self::source_snapshot($post_id);
            $batch = Runevel_Schema_Graph::decode_json((string) $batch_row['meta_value'], false, 32,
                Runevel_Schema_Graph::MAX_BYTES + self::MAX_EDITOR_BYTES + 8192);
            if (is_wp_error($record) || is_wp_error($source) || !is_array($batch)
                || ($batch['schema'] ?? '') !== 'navira.schema-batch.v1'
                || ($batch['blog_id'] ?? null) !== get_current_blog_id() || ($batch['post_id'] ?? null) !== $post_id
                || ($batch['state'] ?? '') !== 'applied' || !array_key_exists('before_graph', $batch)
                || ($expected_version !== null && $record['version'] !== $expected_version)
                || $record['version'] !== ($batch['after_version'] ?? null)
                || $record['last_batch'] !== $batch_id
                || hash('sha256', $record['_raw']) !== ($batch['after_sha256'] ?? null)
                || $source['sha256'] !== ($batch['source_revision'] ?? null)) {
                return self::error('rollback_conflict', 409);
            }
            if ($record['version'] === PHP_INT_MAX) {
                return self::error('rollback_conflict', 409);
            }
            if ($batch['before_graph'] !== null) {
                $facts = is_array($batch['before_graph'])
                    ? Runevel_Schema_Graph::check_own_content($post_id, $batch['before_graph']) : self::error('batch', 409);
                if (is_wp_error($facts)) {
                    return $facts;
                }
            }
            unset($record['_raw'], $record['_meta_id']);
            $record['version']++;
            $record['graph'] = $batch['before_graph'];
            $labels = self::validate_labels($record['graph'], $batch['before_editor_labels'] ?? array());
            if (is_wp_error($labels)) {
                return $labels;
            }
            $record['editor_labels'] = $labels;
            $fields = self::validate_editor_fields($record['graph'], $batch['before_editor_fields'] ?? array());
            if (is_wp_error($fields)) {
                return $fields;
            }
            $record['editor_fields'] = $fields;
            $record['last_batch'] = null;
            $record['applied_by'] = get_current_user_id();
            $record['applied_at'] = gmdate('c');
            $raw = self::encode($record);
            $batch['state'] = 'rolled_back';
            $batch['rolled_back_at'] = gmdate('c');
            $batch_raw = self::encode($batch);
            if (is_wp_error($raw) || is_wp_error($batch_raw)
                || is_wp_error(self::write_meta($post_id, self::RECORD, $row, $raw))
                || is_wp_error(self::write_meta($post_id, self::BATCH_PREFIX . $batch_id, $batch_row, $batch_raw))
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ || $wpdb->query('COMMIT') === false) {
                return self::error('rollback_write', 409);
            }
            $committed = true;
            wp_cache_delete($post_id, 'post_meta');
            do_action('navira_schema_changed', $post_id, $record['version']);
            return array('post_id' => $post_id, 'version' => $record['version'], 'batch_id' => $batch_id, 'state' => 'rolled_back');
        } finally {
            if (!$committed) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
            }
            $wpdb->show_errors($shown);
        }
    }

    /** Frontend consumes only the confirmed graph whose factual source has not changed. */
    public static function output_document(int $post_id): ?array
    {
        $record = self::read($post_id);
        $source = self::source_snapshot($post_id);
        if (is_wp_error($record) || is_wp_error($source) || !is_array($record['graph'])
            || $record['source_revision'] !== $source['sha256'] || $source['post']->post_status !== 'publish'
            || $source['post']->post_password !== '' || !is_post_type_viewable($source['post']->post_type)) {
            return null;
        }
        return $record['graph'];
    }

    /** Read only the persistent state of the exact actor/post/batch already bound to an apply. */
    public static function impact_state(int $post_id, string $batch_id, int $actor)
    {
        if((!current_user_can('runevel_read')&&!current_user_can('manage_options')) || $post_id<1 || $actor<1
            || !current_user_can('read_post',$post_id) || preg_match('/^[a-f0-9]{48}$/D',$batch_id)!==1){return self::error('forbidden',403);}
        $row=self::meta_row($post_id,self::BATCH_PREFIX.$batch_id,false);
        if(is_wp_error($row)){return $row;}if(!is_array($row)){return self::error('batch',409);}
        $b=Runevel_Schema_Graph::decode_json((string)$row['meta_value'],false,32,Runevel_Schema_Graph::MAX_BYTES+self::MAX_EDITOR_BYTES+8192);
        if(!is_array($b) || ($b['schema']??'')!=='navira.schema-batch.v1' || ($b['blog_id']??null)!==get_current_blog_id()
            || ($b['post_id']??null)!==$post_id || ($b['actor_id']??null)!==$actor || !in_array($b['state']??null,array('applied','rolled_back'),true)
            || !is_int($b['after_version']??null) || $b['after_version']<1 || !array_key_exists('before_graph',$b)
            || ($b['before_graph']!==null&&!is_array($b['before_graph']))
            || !is_string($b['after_sha256']??null) || preg_match('/^[a-f0-9]{64}$/D',$b['after_sha256'])!==1
            || !is_string($b['source_revision']??null) || preg_match('/^[a-f0-9]{64}$/D',$b['source_revision'])!==1){return self::error('batch',409);}
        return array('state'=>$b['state'],'receipt'=>array('post_id'=>$post_id,'version'=>$b['after_version'],'batch_id'=>$batch_id));
    }

    private static function authorize(int $post_id)
    {
        return $post_id > 0 && current_user_can('runevel_manage_settings') && current_user_can('edit_post', $post_id)
            ? true : self::error('forbidden', 403);
    }

    /** UI labels are bounded user data, never assertions in the public graph. */
    private static function validate_labels(?array $document, $labels)
    {
        $raw = is_array($labels) ? Runevel_Schema_Graph::serialize($labels) : null;
        if (!is_string($raw) || strlen($raw) > 4096 || ($document === null && $labels !== array())) {
            return self::error('editor_labels', 400);
        }
        $nodes = array();
        foreach ($document['@graph'] ?? array() as $node) {
            $nodes[$node['@id']] = $node;
        }
        foreach ($labels as $id => $fields) {
            if (!is_string($id) || !isset($nodes[$id]) || !is_array($fields)) {
                return self::error('editor_labels', 400);
            }
            foreach ($fields as $property => $label) {
                if (!is_string($property) || !array_key_exists($property, $nodes[$id])
                    || in_array($property, array('@id', '@type'), true) || !is_string($label)) {
                    return self::error('editor_labels', 400);
                }
                $label = Runevel_Schema_Graph::editor_label($label);
                if ($label === null) { return self::error('editor_labels', 400); }
                $labels[$id][$property] = $label;
            }
        }
        return $labels;
    }

    /** Editing metadata is private, bounded and tied to existing graph properties. */
    private static function validate_editor_fields(?array $document, $fields)
    {
        $raw = is_array($fields) ? Runevel_Schema_Graph::serialize($fields) : null;
        if (!is_string($raw) || strlen($raw) > self::MAX_EDITOR_BYTES
            || ($document === null && $fields !== array())) {
            return self::error('editor_fields', 400);
        }
        $nodes = array();
        foreach ($document['@graph'] ?? array() as $node) {
            $nodes[$node['@id']] = $node;
        }
        foreach ($fields as $id => $properties) {
            if (!is_string($id) || !isset($nodes[$id]) || !is_array($properties)) {
                return self::error('editor_fields', 400);
            }
            foreach ($properties as $property => $definition) {
                if (!is_string($property) || !array_key_exists($property, $nodes[$id])
                    || in_array($property, array('@id', '@type'), true) || !is_array($definition)
                    || count($definition) !== 2 || !in_array($definition['kind'] ?? null, Runevel_Schema_Graph::EDITOR_KINDS, true)
                    || !in_array($definition['source'] ?? null, Runevel_Schema_Graph::EDITOR_SOURCES, true)) {
                    return self::error('editor_fields', 400);
                }
            }
        }
        return $fields;
    }

    private static function check_preview_current(array $preview, bool $lock = false)
    {
        $impact = Runevel_Impact::validate_existing('schema', $preview, $lock);
        if (is_wp_error($impact)) { return $impact; }
        $before = self::read($preview['post_id']);
        $source = self::source_snapshot($preview['post_id']);
        $owner = Runevel_SEO_Owner::read();
        if (is_wp_error($before) || is_wp_error($source) || is_wp_error($owner)
            || $before['version'] !== $preview['expected_version'] || $before['_raw'] !== $preview['before_raw']
            || $source['sha256'] !== $preview['source_revision'] || $owner['_raw'] !== $preview['owner_raw']) {
            return self::error('conflict', 409);
        }
        return $preview['after_graph'] === null ? true
            : Runevel_Schema_Graph::check_own_content($preview['post_id'], $preview['after_graph']);
    }

    private static function begin_transaction()
    {
        global $wpdb;
        foreach (array($wpdb->posts, $wpdb->postmeta, $wpdb->options) as $table) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like($table)), ARRAY_A);
            if (!is_array($status) || ($status['Name'] ?? '') !== $table
                || strtoupper((string) ($status['Engine'] ?? '')) !== 'INNODB') {
                return self::error('transaction_engine', 409);
            }
        }
        return Runevel_Database::begin_transaction() ? true : self::error('transaction', 409);
    }

    private static function meta_row(int $post_id, string $key, bool $lock)
    {
        global $wpdb;
        $shown = $wpdb->hide_errors();
        try {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT meta_id,meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key=%s LIMIT 2"
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
                    . ($lock ? ' FOR UPDATE' : ''), $post_id, Runevel_Client_Meta::name($key)), ARRAY_A);
            if ($wpdb->last_error !== '' || !is_array($rows) || count($rows) > 1
                || (count($rows) === 1 && strlen((string) $rows[0]['meta_value']) > Runevel_Schema_Graph::MAX_BYTES + self::MAX_EDITOR_BYTES + 8192)) {
                return self::error('record', 409);
            }
            return $rows[0] ?? null;
        } finally {
            $wpdb->show_errors($shown);
        }
    }

    private static function write_meta(int $post_id, string $key, ?array $before, string $raw)
    {
        global $wpdb;
        $written = $before === null
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. Here meta_key and meta_value are inserted data, not search predicates. */ ? $wpdb->insert($wpdb->postmeta, array('post_id' => $post_id, 'meta_key' => Runevel_Client_Meta::name($key), 'meta_value' => $raw), array('%d', '%s', '%s'))
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ : $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->postmeta} SET meta_value=%s WHERE meta_id=%d AND post_id=%d AND BINARY meta_value=BINARY %s",
                $raw, (int) $before['meta_id'], $post_id, (string) $before['meta_value']));
        if ($written !== 1) {
            return self::error('cas', 409);
        }
        $after = self::meta_row($post_id, $key, true);
        return is_array($after) && (string) $after['meta_value'] === $raw ? true : self::error('persist', 409);
    }

    private static function encode(array $value)
    {
        $raw = Runevel_Schema_Graph::serialize($value);
        return is_string($raw) && strlen($raw) <= Runevel_Schema_Graph::MAX_BYTES + self::MAX_EDITOR_BYTES + 8192
            ? $raw : self::error('encode', 400);
    }

    private static function error(string $code, int $status): WP_Error
    {
        return new WP_Error('navira_schema_store_' . $code,
            Runevel_Copy::text($status === 403 ? 'error.forbidden' : 'seo.state.conflict'), array('status' => $status));
    }
}
