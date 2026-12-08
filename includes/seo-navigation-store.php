<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Per-blog opt-ins, explicit approval, immutable preimages and monotonic SQL CAS revisions. */
final class Runevel_Navigation_Store
{
    public const OPTION = 'navira_seo_navigation';
    private const PREVIEW = 'navira_navigation_preview_';
    private const MAX_BYTES = 1048576;
    private const HISTORY = 5;
    private const ENVIRONMENT = array('home', 'siteurl', 'permalink_structure', 'category_base', 'show_on_front',
        'page_on_front', 'wp_attachment_pages_enabled', 'blogname', 'posts_per_rss', 'rss_use_excerpt',
        'WPLANG', 'stylesheet', 'template', 'active_plugins', 'rewrite_rules');

    private static function authorize(string $scope = '', array $input = array(), array $before = array(), array $after = array())
    {
        if (get_current_user_id() < 1 || !current_user_can('runevel_manage_settings')) {
            return Runevel_Navigation_Model::error('forbidden', 403);
        }
        if (in_array($scope, array('breadcrumb', 'attachment'), true)) {
            $key = $scope === 'breadcrumb' ? 'post_id' : 'attachment_id';
            return current_user_can('edit_post', (int) ($input[$key] ?? 0))
                ? true : Runevel_Navigation_Model::error('forbidden', 403);
        }
        if ($scope === 'category_map') {
            $original = array_column($before['category_map'] ?? array(), null, 'term_id');
            $candidate = array_column($after['category_map'] ?? array(), null, 'term_id');
            foreach (array_unique(array_merge(array_keys($original), array_keys($candidate))) as $id) {
                if (($original[$id] ?? null) === ($candidate[$id] ?? null)) {
                    continue;
                }
                if (!current_user_can('edit_term', (int) $id)) {
                    return Runevel_Navigation_Model::error('forbidden', 403);
                }
            }
        }
        return true;
    }

    private static function digest($value): string
    {
        return hash('sha256', wp_json_encode($value));
    }

    private static function hex($value, int $length = 64): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{' . $length . '}$/D', $value) === 1;
    }

    private static function keys(array $value, array $keys): bool
    {
        return count($value) === count($keys) && array_diff(array_keys($value), $keys) === array();
    }

    private static function valid_config($value): bool
    {
        return is_array($value) && !is_wp_error(Runevel_Navigation_Policy::validate($value));
    }

    private static function json_config_shape(mixed $value): bool
    {
        if (!$value instanceof stdClass || !($value->head_cleanup ?? null) instanceof stdClass
            || !($value->feed_before ?? null) instanceof stdClass || !($value->feed_after ?? null) instanceof stdClass) { return false; }
        foreach (array('breadcrumbs', 'attachments', 'category_map') as $key) {
            if (!is_array($value->{$key} ?? null)) { return false; }
            foreach ($value->{$key} as $row) {
                if (!$row instanceof stdClass || ($key === 'breadcrumbs' && !($row->selection ?? null) instanceof stdClass)) { return false; }
            }
        }
        return true;
    }

    private static function json_record_shape(stdClass $value): bool
    {
        if (!self::json_config_shape($value->config ?? null) || !is_array($value->history ?? null)) { return false; }
        foreach ($value->history as $batch) {
            if (!$batch instanceof stdClass || !self::json_config_shape($batch->before_config ?? null)
                || !($batch->dependencies ?? null) instanceof stdClass || !is_array($batch->dependencies->typed_ids ?? null)) { return false; }
            foreach ($batch->dependencies->typed_ids as $id) { if (!$id instanceof stdClass) { return false; } }
            foreach (array('input', 'inverse_input') as $key) {
                $input = $batch->{$key} ?? null;
                if (!$input instanceof stdClass && $input !== array()) { return false; }
                foreach ($input instanceof stdClass ? get_object_vars($input) : $input as $field => $part) {
                    if (!is_string($field)) { return false; }
                }
                if (($batch->scope ?? null) === 'category_map') {
                    if (!$input instanceof stdClass || !is_array($input->rows ?? null)) { return false; }
                    foreach ($input->rows as $row) { if (!$row instanceof stdClass) { return false; } }
                }
                if (($batch->scope ?? null) === 'breadcrumb' && $input instanceof stdClass
                    && isset($input->selection) && !$input->selection instanceof stdClass) { return false; }
            }
        }
        return true;
    }

    public static function read()
    {
        global $wpdb;
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $row = $wpdb->get_row($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", Runevel_Client_Options::name(self::OPTION)), ARRAY_A);
        if ($wpdb->last_error !== '') { return Runevel_Navigation_Model::error('read', 409); }
        if ($row === null) {
            return array('schema' => 'navira.navigation-record.v1', 'blog_id' => get_current_blog_id(),
                'origin' => Runevel_Redirect_Model::origin(), 'version' => 0,
                'config' => Runevel_Navigation_Policy::empty_config(), 'history' => array(), 'last_batch' => null, '_raw' => null);
        }
        $raw = $row['option_value'] ?? null;
        try {
            $tree = is_string($raw) && strlen($raw) <= self::MAX_BYTES
                ? Runevel_Strict_Json::decode_object($raw, 48) : null;
            $record = $tree instanceof stdClass ? json_decode($raw, true, 48) : null;
        } catch (JsonException | InvalidArgumentException $exception) {
            $record = null;
        }
        if (!is_array($record) || !self::json_record_shape($tree) || !self::keys($record, array('schema', 'blog_id', 'origin', 'version', 'config', 'history', 'last_batch'))
            || $record['schema'] !== 'navira.navigation-record.v1' || $record['blog_id'] !== get_current_blog_id()
            || $record['origin'] !== Runevel_Redirect_Model::origin() || !is_int($record['version']) || $record['version'] < 1
            || !self::valid_config($record['config']) || !is_array($record['history']) || !array_is_list($record['history'])
            || count($record['history']) > self::HISTORY || ($record['last_batch'] !== null && !self::hex($record['last_batch'], 48))) {
            return Runevel_Navigation_Model::error('record', 409);
        }
        foreach ($record['history'] as $batch) {
            if (!is_array($batch) || !self::hex($batch['id'] ?? null, 48)
                || !self::hex($batch['approval_id'] ?? null, 48) || !self::hex($batch['after_config_sha256'] ?? null)
                || !self::hex($batch['owner_sha256'] ?? null) || !is_int($batch['actor_id'] ?? null) || $batch['actor_id'] < 1
                || !is_int($batch['after_version'] ?? null) || $batch['after_version'] < 1
                || !in_array($batch['state'] ?? '', array('applied', 'rolled_back'), true)
                || !self::valid_config($batch['before_config'] ?? null) || !is_string($batch['scope'] ?? null)
                || !is_array($batch['input'] ?? null) || !is_array($batch['inverse_input'] ?? null)
                || !self::valid_dependencies($batch['dependencies'] ?? null)) {
                return Runevel_Navigation_Model::error('record', 409);
            }
            $selector = $batch['input'];
            $valid_selector = match ($batch['scope']) {
                'breadcrumb' => is_int($selector['post_id'] ?? null) && $selector['post_id'] > 0,
                'attachment' => is_int($selector['attachment_id'] ?? null) && $selector['attachment_id'] > 0,
                'head_cleanup' => is_string($selector['option'] ?? null) && isset($batch['before_config']['head_cleanup'][$selector['option']]),
                'feed_before', 'feed_after', 'category_map' => true,
                default => false,
            };
            if (!$valid_selector) {
                return Runevel_Navigation_Model::error('record', 409);
            }
        }
        return array_merge($record, array('_raw' => $raw));
    }

    private static function normalize_ids(array $ids): array
    {
        $result = array();
        foreach ($ids as $id) {
            if (!is_array($id) || !self::keys($id, array('kind', 'id', 'taxonomy'))
                || !in_array($id['kind'], array('post', 'term'), true) || !is_int($id['id']) || $id['id'] < 1
                || !is_string($id['taxonomy']) || ($id['kind'] === 'post' && $id['taxonomy'] !== '')
                || ($id['kind'] === 'term' && preg_match('/^[a-z0-9_-]{1,32}$/D', $id['taxonomy']) !== 1)) {
                return array();
            }
            $result[$id['kind'] . ':' . $id['id'] . ':' . $id['taxonomy']] = $id;
        }
        ksort($result);
        return array_values($result);
    }

    private static function valid_dependencies($value): bool
    {
        return is_array($value) && self::keys($value, array('blog_id', 'origin', 'typed_ids', 'source_sha256',
            'schema_sha256', 'environment_sha256', 'owner_sha256'))
            && $value['blog_id'] === get_current_blog_id() && $value['origin'] === Runevel_Redirect_Model::origin()
            && is_array($value['typed_ids']) && array_is_list($value['typed_ids']) && count($value['typed_ids']) <= 500
            && self::normalize_ids($value['typed_ids']) === $value['typed_ids']
            && self::hex($value['source_sha256']) && self::hex($value['schema_sha256'])
            && self::hex($value['environment_sha256']) && self::hex($value['owner_sha256']);
    }

    /** SQL source rows are hashed privately; content/meta are never copied into the UI or audit history. */
    private static function source_rows(array $ids, bool $lock = false)
    {
        global $wpdb;
        $suffix = $lock ? ' FOR UPDATE' : '';
        $rows = array();
        foreach ($ids as $id) {
            $key = $id['kind'] . ':' . $id['id'] . ':' . $id['taxonomy'];
            $queries = $id['kind'] === 'post' ? array(
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
                $wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d" . $suffix, $id['id']),
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
                $wpdb->prepare("SELECT * FROM {$wpdb->postmeta} WHERE post_id=%d ORDER BY meta_id" . $suffix, $id['id']),
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
                $wpdb->prepare("SELECT * FROM {$wpdb->term_relationships} WHERE object_id=%d ORDER BY term_taxonomy_id" . $suffix, $id['id'])) : array(
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
                $wpdb->prepare("SELECT * FROM {$wpdb->terms} WHERE term_id=%d" . $suffix, $id['id']),
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
                $wpdb->prepare("SELECT * FROM {$wpdb->term_taxonomy} WHERE term_id=%d AND taxonomy=%s ORDER BY term_taxonomy_id" . $suffix, $id['id'], $id['taxonomy']),
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
                $wpdb->prepare("SELECT * FROM {$wpdb->termmeta} WHERE term_id=%d ORDER BY meta_id" . $suffix, $id['id']));
            if (class_exists('Runevel_SEO_Metadata')) {
                $tables = Runevel_SEO_Metadata::tables();
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Identifiers and values use prepare() placeholders; the suffix is a closed literal selected by the private boolean lock argument.
                $queries[] = $wpdb->prepare('SELECT * FROM %i WHERE blog_id=%d AND object_kind=%s AND object_id=%s' . $suffix,
                    $tables['records'], get_current_blog_id(), $id['kind'], (string) $id['id']);
            }
            $rows[$key] = array();
            foreach ($queries as $query) {
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Every query in this private list is produced by prepare() immediately above; no external SQL is accepted.
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- This private list contains only immediately prepared source queries with a closed lock suffix; live source/meta snapshots are required for version and ownership comparison. */ $actual = $wpdb->get_results($query, ARRAY_A);
                if ($wpdb->last_error !== '' || !is_array($actual)) {
                    return Runevel_Navigation_Model::error('source_read', 409);
                }
                $rows[$key][] = $actual;
            }
        }
        return $rows;
    }

    private static function environment(bool $lock = false)
    {
        global $wpdb;
        $rows = array();
        foreach (self::ENVIRONMENT as $key) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $rows[$key] = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s"
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
                . ($lock ? ' FOR UPDATE' : ''), $key));
            if ($wpdb->last_error !== '') {
                return Runevel_Navigation_Model::error('environment_read', 409);
            }
        }
        return $rows;
    }

    private static function invalidate_sources(array $ids): void
    {
        foreach (self::ENVIRONMENT as $key) {
            wp_cache_delete($key, 'options');
        }
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        foreach ($ids as $id) {
            if ($id['kind'] === 'post') {
                clean_post_cache($id['id']);
                wp_cache_delete($id['id'], 'post_meta');
            } else {
                clean_term_cache($id['id'], $id['taxonomy']);
                wp_cache_delete($id['id'], 'term_meta');
            }
        }
    }

    private static function dependencies(string $scope, array $input, array $before, array $after)
    {
        $ids = Runevel_Navigation_Preview::sample_ids($scope);
        $schema = array();
        $owner_hash = null;
        foreach (array($before, $after) as $config) {
            $dependency = Runevel_Navigation_Policy::dependencies($scope, $input, $config);
            if (is_wp_error($dependency)) {
                // A broken old primary selection is explicitly repairable; the candidate must still be valid.
                if ($config === $before && $scope === 'breadcrumb' && $before !== $after) {
                    continue;
                }
                return $dependency;
            }
            $ids = array_merge($ids, $dependency['typed_ids']);
            $schema[] = $dependency['schema_sha256'];
            $owner_hash = $dependency['owner_sha256'];
        }
        $ids = self::normalize_ids($ids);
        if (count($ids) > 500 || $owner_hash === null) {
            return Runevel_Navigation_Model::error('dependency_limit', 409);
        }
        $rows = self::source_rows($ids);
        $environment = self::environment();
        return is_wp_error($rows) ? $rows : (is_wp_error($environment) ? $environment
            : array('blog_id' => get_current_blog_id(), 'origin' => Runevel_Redirect_Model::origin(), 'typed_ids' => $ids,
                'source_sha256' => self::digest($rows), 'schema_sha256' => self::digest($schema),
                'environment_sha256' => self::digest($environment), 'owner_sha256' => $owner_hash));
    }

    /** Reconstruct an edit for a validated configuration using only its typed selector. */
    private static function input_for_config(string $scope, array $selector, array $config): array
    {
        if ($scope === 'breadcrumb') {
            foreach ($config['breadcrumbs'] as $row) {
                if ($row['post_id'] === $selector['post_id']) {
                    return $row;
                }
            }
            return array('post_id' => $selector['post_id'], 'selection' => null);
        }
        if ($scope === 'head_cleanup') {
            return array('option' => $selector['option'], 'enabled' => $config['head_cleanup'][$selector['option']]);
        }
        if ($scope === 'attachment') {
            foreach ($config['attachments'] as $row) {
                if ($row['attachment_id'] === $selector['attachment_id']) {
                    return array('attachment_id' => $row['attachment_id'], 'policy' => $row['policy']);
                }
            }
            return array('attachment_id' => $selector['attachment_id'], 'policy' => 'keep');
        }
        return $scope === 'category_map' ? array('rows' => $config['category_map']) : $config[$scope];
    }

    public static function preview(int $version, string $scope, array $input)
    {
        $allowed = self::authorize();
        if (is_wp_error($allowed)) {
            return $allowed;
        }
        $before = self::read();
        if (is_wp_error($before)) {
            return $before;
        }
        if ($version < 0 || $version > PHP_INT_MAX - 2 || $before['version'] !== $version) {
            return Runevel_Navigation_Model::error('version', 409);
        }
        $after = Runevel_Navigation_Policy::edit($before['config'], $scope, $input);
        if (is_wp_error($after)) {
            return $after;
        }
        $input = self::input_for_config($scope, $input, $after);
        $allowed = self::authorize($scope, $input, $before['config'], $after);
        if (is_wp_error($allowed)) {
            return $allowed;
        }
        $dependencies = self::dependencies($scope, $input, $before['config'], $after);
        if (is_wp_error($dependencies)) {
            return $dependencies;
        }
        $actual = Runevel_Navigation_Preview::observe($scope, $input, $before['config'], $after);
        if (is_wp_error($actual)) {
            return $actual;
        }
        foreach ($actual['typed_ids'] as $id) {
            if (!in_array($id, $dependencies['typed_ids'], true)) {
                return Runevel_Navigation_Model::error('dependency_scope', 409);
            }
        }
        self::invalidate_sources($dependencies['typed_ids']);
        $fresh = self::dependencies($scope, $input, $before['config'], $after);
        if (is_wp_error($fresh) || $fresh !== $dependencies || self::read() !== $before) {
            return Runevel_Navigation_Model::error('preview_changed', 409);
        }
        $token = bin2hex(random_bytes(24));
        $preview = array('schema' => 'navira.navigation-preview.v1', 'blog_id' => get_current_blog_id(),
            'origin' => Runevel_Redirect_Model::origin(), 'actor_id' => get_current_user_id(), 'expected_version' => $version,
            'scope' => $scope, 'input' => $input, 'inverse_input' => self::input_for_config($scope, $input, $before['config']),
            'before_raw' => $before['_raw'], 'before_config' => $before['config'], 'after_config' => $after,
            'dependencies' => $dependencies, 'actual' => $actual, 'approved' => false, 'created_at' => time());
        $preview['impact'] = Runevel_Impact::existing('navigation', $preview);
        if (is_wp_error($preview['impact'])) { return $preview['impact']; }
        if (strlen(wp_json_encode($preview)) > 4194304 || !Runevel_Client_Options::set_transient(self::PREVIEW . $token, $preview, 10 * MINUTE_IN_SECONDS)) {
            return Runevel_Navigation_Model::error('preview_store', 409);
        }
        Runevel_Impact::remember($preview['impact'], array('operation' => 'navigation', 'token' => $token, 'preview' => $preview));
        return array_merge($preview, array('token' => $token));
    }

    public static function pending_preview(string $token)
    {
        $allowed = self::authorize();
        if (is_wp_error($allowed)) {
            return $allowed;
        }
        if (!self::hex($token, 48)) {
            return Runevel_Navigation_Model::error('token', 409);
        }
        $value = Runevel_Client_Options::get_transient(self::PREVIEW . $token);
        if (!is_array($value) || !self::keys($value, array('schema', 'blog_id', 'origin', 'actor_id', 'expected_version',
                'scope', 'input', 'inverse_input', 'before_raw', 'before_config', 'after_config', 'dependencies', 'actual', 'approved', 'created_at', 'impact'))
            || $value['schema'] !== 'navira.navigation-preview.v1' || $value['blog_id'] !== get_current_blog_id()
            || $value['origin'] !== Runevel_Redirect_Model::origin() || $value['actor_id'] !== get_current_user_id()
            || !is_int($value['expected_version']) || $value['expected_version'] < 0 || $value['expected_version'] > PHP_INT_MAX - 2 || !is_string($value['scope'])
            || !is_array($value['input']) || !is_array($value['inverse_input'])
            || ($value['before_raw'] !== null && !is_string($value['before_raw']))
            || !self::valid_config($value['before_config']) || !self::valid_config($value['after_config'])
            || !self::valid_dependencies($value['dependencies']) || !is_array($value['actual']) || !is_bool($value['approved'])
            || !is_int($value['created_at']) || $value['created_at'] > time() || time() - $value['created_at'] > 600) {
            return Runevel_Navigation_Model::error('stale', 409);
        }
        $allowed = self::authorize($value['scope'], $value['input'], $value['before_config'], $value['after_config']);
        if (is_wp_error($allowed)) {
            return $allowed;
        }
        $candidate = Runevel_Navigation_Policy::edit($value['before_config'], $value['scope'], $value['input']);
        if (is_wp_error($candidate) || $candidate !== $value['after_config']) {
            return Runevel_Navigation_Model::error('stale', 409);
        }
        // Older previews may have retained the submitted representation of an accepted edit.
        $value['input'] = self::input_for_config($value['scope'], $value['input'], $candidate);
        $value['inverse_input'] = self::input_for_config($value['scope'], $value['input'], $value['before_config']);
        $impact = Runevel_Impact::validate_existing('navigation', $value);
        return is_wp_error($impact) ? $impact : array_merge($value, array('token' => $token));
    }

    public static function approve(string $token, bool $approval)
    {
        $value = self::pending_preview($token);
        if (is_wp_error($value)) {
            return $value;
        }
        if (!$approval) {
            return Runevel_Navigation_Model::error('approval_required');
        }
        if ($value['approved']) {
            return true;
        }
        $value['approved'] = true;
        unset($value['token']);
        return Runevel_Client_Options::set_transient(self::PREVIEW . $token, $value, max(1, 600 - (time() - $value['created_at'])))
            ? true : Runevel_Navigation_Model::error('preview_store', 409);
    }

    private static function begin()
    {
        global $wpdb;
        // Never change autocommit or implicitly commit somebody else's transaction.
        $autocommit = Runevel_Database::autocommit_enabled();
        if (!$autocommit) {
            return Runevel_Navigation_Model::error('transaction_active', 409);
        }
        $tables = array($wpdb->options, $wpdb->posts, $wpdb->postmeta, $wpdb->term_relationships, $wpdb->terms, $wpdb->term_taxonomy, $wpdb->termmeta);
        if (class_exists('Runevel_SEO_Metadata')) {
            $tables[] = Runevel_SEO_Metadata::tables()['records'];
        }
        foreach ($tables as $table) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like($table)), ARRAY_A);
            if (!is_array($status) || ($status['Name'] ?? '') !== $table || strtoupper($status['Engine'] ?? '') !== 'INNODB') {
                return Runevel_Navigation_Model::error('transaction_engine', 409);
            }
        }
        // The shared backend guard rejects an existing transaction without changing its data.
        return Runevel_Database::begin_transaction() ? true : Runevel_Navigation_Model::error('transaction', 409);
    }

    private static function lock(array $dependencies)
    {
        global $wpdb;
        $shown = $wpdb->hide_errors();
        try {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE", Runevel_Client_Options::name(self::OPTION)));
            if ($wpdb->last_error !== '') {
                return Runevel_Navigation_Model::error('transaction_lock', 409);
            }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE", Runevel_Client_Options::name(Runevel_SEO_Owner::OPTION)));
            if ($wpdb->last_error !== '') {
                return Runevel_Navigation_Model::error('transaction_lock', 409);
            }
            $rows = self::source_rows($dependencies['typed_ids'], true);
            $environment = self::environment(true);
            self::invalidate_sources($dependencies['typed_ids']);
            return is_wp_error($rows) ? $rows : (is_wp_error($environment) ? $environment : true);
        } finally {
            $wpdb->show_errors($shown);
        }
    }

    private static function write(array $before, array $record)
    {
        global $wpdb;
        unset($record['_raw']);
        $raw = wp_json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($raw) || strlen($raw) > self::MAX_BYTES) {
            return Runevel_Navigation_Model::error('record_limit', 409);
        }
        $changed = $before['_raw'] === null
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ ? $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no')", Runevel_Client_Options::name(self::OPTION), $raw))
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ : $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND BINARY option_value=BINARY %s",
                $raw, Runevel_Client_Options::name(self::OPTION), $before['_raw']));
        return $changed === 1 ? true : Runevel_Navigation_Model::error('cas', 409);
    }

    private static function invalidate(): void
    {
        wp_cache_delete(Runevel_Client_Options::name(self::OPTION), 'options');
        wp_cache_delete('notoptions', 'options');
        Runevel_Navigation_Output::invalidate();
    }

    public static function confirm(string $token)
    {
        global $wpdb;
        $allowed = self::authorize();
        if (is_wp_error($allowed)) {
            return $allowed;
        }
        $record = self::read();
        if (!is_wp_error($record) && self::hex($token, 48)) {
            foreach ($record['history'] as $batch) {
                if ($batch['approval_id'] === $token && $batch['actor_id'] === get_current_user_id()
                    && $batch['state'] === 'applied' && $record['last_batch'] === $batch['id']
                    && $record['version'] === $batch['after_version'] && self::digest($record['config']) === $batch['after_config_sha256']) {
                    $input = self::input_for_config($batch['scope'], $batch['input'], $record['config']);
                    $allowed = self::authorize($batch['scope'], $input, $batch['before_config'], $record['config']);
                    return is_wp_error($allowed) ? $allowed
                        : array('version' => $record['version'], 'batch_id' => $batch['id'], 'state' => 'unchanged');
                }
            }
        }
        $preview = self::pending_preview($token);
        if (is_wp_error($preview)) {
            return $preview;
        }
        if (!$preview['approved']) {
            return Runevel_Navigation_Model::error('approval_required');
        }
        self::invalidate_sources($preview['dependencies']['typed_ids']);
        $fresh = self::dependencies($preview['scope'], $preview['input'], $preview['before_config'], $preview['after_config']);
        if (is_wp_error($fresh) || $fresh !== $preview['dependencies']) {
            return Runevel_Navigation_Model::error('dependencies_changed', 409);
        }
        $actual = Runevel_Navigation_Preview::observe($preview['scope'], $preview['input'], $preview['before_config'], $preview['after_config']);
        if (is_wp_error($actual) || $actual !== $preview['actual']) {
            return Runevel_Navigation_Model::error('probe_changed', 409);
        }
        $ready = self::begin();
        if (is_wp_error($ready)) {
            return $ready;
        }
        $committed = false;
        try {
            $locked = self::lock($preview['dependencies']);
            if (is_wp_error($locked)) {
                return $locked;
            }
            $impact = Runevel_Impact::validate_existing('navigation', $preview, true); if (is_wp_error($impact)) { return $impact; }
            $before = self::read();
            $dependencies = self::dependencies($preview['scope'], $preview['input'], $preview['before_config'], $preview['after_config']);
            if (is_wp_error($before) || $before['_raw'] !== $preview['before_raw'] || $before['version'] !== $preview['expected_version']
                || is_wp_error($dependencies) || $dependencies !== $preview['dependencies']
                || is_wp_error(self::authorize($preview['scope'], $preview['input'], $preview['before_config'], $preview['after_config']))) {
                return Runevel_Navigation_Model::error('stale', 409);
            }
            if ($before['version'] === PHP_INT_MAX) {
                return Runevel_Navigation_Model::error('version_limit', 409);
            }
            if ($before['config'] === $preview['after_config']) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if ($wpdb->query('COMMIT') === false) {
                    return Runevel_Navigation_Model::error('commit', 409);
                }
                $committed = true;
                return array('version' => $before['version'], 'batch_id' => $before['last_batch'], 'state' => 'unchanged');
            }
            $id = bin2hex(random_bytes(24));
            $next = $before;
            $next['version']++;
            $next['config'] = $preview['after_config'];
            $next['last_batch'] = $id;
            $next['history'][] = array('id' => $id, 'approval_id' => $token, 'state' => 'applied', 'actor_id' => get_current_user_id(),
                'created_at' => gmdate('c'), 'scope' => $preview['scope'], 'input' => $preview['input'],
                'inverse_input' => $preview['inverse_input'], 'before_config' => $preview['before_config'],
                'after_version' => $next['version'], 'after_config_sha256' => self::digest($next['config']),
                'owner_sha256' => $dependencies['owner_sha256'], 'dependencies' => $dependencies);
            $next['history'] = array_slice($next['history'], -self::HISTORY);
            $written = self::write($before, $next);
            if (is_wp_error($written)) {
                return $written;
            }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if ($wpdb->query('COMMIT') === false) {
                return Runevel_Navigation_Model::error('commit', 409);
            }
            $committed = true;
            Runevel_Client_Options::delete_transient(self::PREVIEW . $token);
            self::invalidate(); Runevel_SEO_Metadata::page_cache_site_changed();
            return array('version' => $next['version'], 'batch_id' => $id, 'state' => 'applied');
        } finally {
            if (!$committed) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
            }
        }
    }

    public static function rollback(int $version, string $batch_id)
    {
        global $wpdb;
        $allowed = self::authorize();
        if (is_wp_error($allowed)) {
            return $allowed;
        }
        $record = self::read();
        $index = is_array($record) ? count($record['history']) - 1 : -1;
        $batch = is_array($record) ? ($record['history'][$index] ?? null) : null;
        if (is_wp_error($record) || !self::hex($batch_id, 48) || $record['version'] !== $version
            || $record['last_batch'] !== $batch_id || !is_array($batch) || $batch['id'] !== $batch_id
            || $batch['state'] !== 'applied' || $batch['after_version'] !== $version
            || self::digest($record['config']) !== $batch['after_config_sha256']) {
            return Runevel_Navigation_Model::error('rollback_conflict', 409);
        }
        $input = self::input_for_config($batch['scope'], $batch['input'], $record['config']);
        $inverse = self::input_for_config($batch['scope'], $input, $batch['before_config']);
        $allowed = self::authorize($batch['scope'], $inverse, $record['config'], $batch['before_config']);
        if (is_wp_error($allowed)) {
            return $allowed;
        }
        self::invalidate_sources($batch['dependencies']['typed_ids']);
        $dependencies = self::dependencies($batch['scope'], $input, $batch['before_config'], $record['config']);
        if (is_wp_error($dependencies) || $dependencies !== $batch['dependencies']) {
            return Runevel_Navigation_Model::error('rollback_conflict', 409);
        }
        $actual = Runevel_Navigation_Preview::observe($batch['scope'], $inverse, $record['config'], $batch['before_config']);
        if (is_wp_error($actual)) {
            return $actual;
        }
        $ready = self::begin();
        if (is_wp_error($ready)) {
            return $ready;
        }
        $committed = false;
        try {
            $locked = self::lock($dependencies);
            if (is_wp_error($locked)) {
                return $locked;
            }
            $fresh = self::read();
            $sources = self::dependencies($batch['scope'], $input, $batch['before_config'], $record['config']);
            if (is_wp_error($fresh) || $fresh['_raw'] !== $record['_raw'] || is_wp_error($sources)
                || $sources !== $dependencies
                || is_wp_error(self::authorize($batch['scope'], $inverse, $record['config'], $batch['before_config']))) {
                return Runevel_Navigation_Model::error('rollback_conflict', 409);
            }
            if ($version === PHP_INT_MAX) {
                return Runevel_Navigation_Model::error('version_limit', 409);
            }
            $next = $record;
            $next['version']++;
            $next['config'] = $batch['before_config'];
            $next['last_batch'] = null;
            $next['history'][$index]['input'] = $input;
            $next['history'][$index]['inverse_input'] = $inverse;
            $next['history'][$index]['state'] = 'rolled_back';
            $next['history'][$index]['rolled_back_at'] = gmdate('c');
            $written = self::write($record, $next);
            if (is_wp_error($written)) {
                return $written;
            }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if ($wpdb->query('COMMIT') === false) {
                return Runevel_Navigation_Model::error('commit', 409);
            }
            $committed = true;
            self::invalidate(); Runevel_SEO_Metadata::page_cache_site_changed();
            return array('version' => $next['version'], 'state' => 'rolled_back');
        } finally {
            if (!$committed) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
            }
        }
    }
}
