<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Per-blog, actor-approved rule sets with monotonic revisions and native SQL CAS. */
final class Runevel_Redirect_Store
{
    public const OPTION = 'navira_seo_redirect_rules';
    public const SUGGESTIONS = 'navira_seo_redirect_suggestions';
    private const PREVIEW = 'navira_redirect_preview_';
    private const MAX_BYTES = 4194304;
    private const HISTORY = 5;

    public static function suggestions()
    {
        global $wpdb;
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $row = $wpdb->get_row($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", Runevel_Client_Options::name(self::SUGGESTIONS)), ARRAY_A);
        if ($wpdb->last_error !== '') { return Runevel_Redirect_Model::error('read', 409); }
        if ($row === null) {
            return array('schema' => 'navira.redirect-suggestions.v1', 'blog_id' => get_current_blog_id(),
                'origin' => Runevel_Redirect_Model::origin(), 'items' => array(), '_raw' => null);
        }
        $raw = $row['option_value'] ?? null;
        try {
            $tree = is_string($raw) && strlen($raw) <= 256 * 1024
                ? Runevel_Strict_Json::decode_object($raw, 16) : null;
            $record = $tree instanceof stdClass ? json_decode($raw, true, 16) : null;
        } catch (JsonException | InvalidArgumentException $exception) {
            $record = null;
        }
        if (!is_array($record) || !self::json_suggestions_shape($tree) || ($record['schema'] ?? '') !== 'navira.redirect-suggestions.v1'
            || ($record['blog_id'] ?? null) !== get_current_blog_id()
            || ($record['origin'] ?? '') !== Runevel_Redirect_Model::origin()
            || !is_array($record['items'] ?? null) || !array_is_list($record['items']) || count($record['items']) > 100) {
            return Runevel_Redirect_Model::error('suggestions', 409);
        }
        foreach ($record['items'] as $item) {
            if (!is_array($item) || !is_int($item['created_at'] ?? null) || !is_string($item['id'] ?? null)
                || preg_match('/^[a-f0-9]{64}$/D', $item['id']) !== 1
                || !is_array($item['rule'] ?? null) || !self::valid_suggestion_subject($item)) {
                return Runevel_Redirect_Model::error('suggestions', 409);
            }
            $valid = Runevel_Redirect_Model::validate(array($item['rule']), array());
            if (is_wp_error($valid) || $valid['rules'][0] !== $item['rule']) {
                return Runevel_Redirect_Model::error('suggestions', 409);
            }
        }
        $record['_raw'] = $raw;
        return $record;
    }

    /** An editorial move never enters the published rules without manager approval. */
    public static function suggest_move(int $post_id, string $from, string $to): bool
    {
        $post = get_post($post_id);
        if (is_wp_error(self::owner()) || !$post instanceof WP_Post || $post->post_status !== 'publish'
            || $post->post_password !== '' || !is_post_type_viewable($post->post_type)
            || $to === '') {
            return false;
        }
        $rule = self::suggestion_rule($from, $to);
        if ($rule === null) {
            return false;
        }
        $id = hash('sha256', get_current_blog_id() . ':' . $post_id . ':' . $rule['source'] . ':' . $rule['target']);
        return self::append_suggestions(array(array('id' => $id, 'post_id' => $post_id,
            'created_at' => time(), 'rule' => $rule)));
    }

    private static function valid_suggestion_subject(array $item): bool
    {
        if (!array_key_exists('event', $item)) {
            return is_int($item['post_id'] ?? null) && $item['post_id'] > 0;
        }
        if (!is_int($item['object_id'] ?? null) || $item['object_id'] < 1) {
            return false;
        }
        $status = $item['rule']['status'] ?? null;
        $taxonomy = $item['taxonomy'] ?? null;
        if ($item['event'] === 'post_removed') {
            return $status === 410 && $taxonomy === null;
        }
        return is_string($taxonomy) && preg_match('/\A[a-z0-9_-]{1,32}\z/D', $taxonomy) === 1
            && (($item['event'] === 'term_removed' && $status === 410)
                || ($item['event'] === 'term_moved' && $status === 301));
    }

    /** Persist a batch from one native editor event through the existing proposal store. */
    public static function suggest_lifecycle(array $changes): bool
    {
        if (RUNEVEL_EDITION !== 'pro' || is_wp_error(self::owner())) {
            return false;
        }
        $items = array();
        $now = time();
        foreach ($changes as $change) {
            $rule = self::suggestion_rule($change['from'], $change['to']);
            if ($rule === null) {
                continue;
            }
            $subject = array('event' => $change['event'], 'object_id' => $change['object_id']);
            if (isset($change['taxonomy'])) {
                $subject['taxonomy'] = $change['taxonomy'];
            }
            $item = $subject + array('created_at' => $now, 'rule' => $rule);
            if (!self::valid_suggestion_subject($item)) {
                continue;
            }
            $item['id'] = hash('sha256', wp_json_encode(array(get_current_blog_id(), $subject, $rule['source'], $rule['target'])));
            $items[] = $item;
        }
        return $items !== array() && self::append_suggestions($items);
    }

    public static function suggestion_is_current(array $item): bool
    {
        if (!isset($item['event'])) {
            return true;
        }
        if (RUNEVEL_EDITION !== 'pro' || $item['created_at'] < time() - 30 * DAY_IN_SECONDS) {
            return false;
        }
        if ($item['event'] === 'post_removed') {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A restore after preview must be read from the current post row, including during approval.
            $status = $wpdb->get_var($wpdb->prepare('SELECT post_status FROM %i WHERE ID=%d', $wpdb->posts, $item['object_id']));
            return $wpdb->last_error === '' && ($status === null || $status === 'trash');
        }
        $term = get_term($item['object_id'], $item['taxonomy']);
        if ($item['event'] === 'term_removed') {
            return $term === null;
        }
        if (!$term instanceof WP_Term) {
            return false;
        }
        $url = get_term_link($term);
        $normalized = is_string($url) ? Runevel_Redirect_Model::literal_destination($url) : null;
        return is_array($normalized) && $normalized['url'] === $item['rule']['target'];
    }

    public static function current_suggestion(string $id): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $id) !== 1) {
            return null;
        }
        $record = self::suggestions();
        if (is_wp_error($record)) {
            return null;
        }
        foreach ($record['items'] as $item) {
            if ($item['id'] === $id) {
                return self::suggestion_is_current($item) ? $item : null;
            }
        }
        return null;
    }

    private static function suggestion_rule(string $from, string $to): ?array
    {
        if ($from === $to) {
            return null;
        }
        $sources = $to === '' ? array($from) : array($from, $to);
        foreach ($sources as $url) {
            $parts = wp_parse_url($url);
            if (!is_array($parts)) {
                return null;
            }
            $origin = strtolower(($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? ''))
                . (isset($parts['port']) ? ':' . $parts['port'] : '');
            if ($origin !== Runevel_Redirect_Model::origin() || isset($parts['user']) || isset($parts['pass'])
                || isset($parts['query']) || isset($parts['fragment'])) {
                return null;
            }
        }
        $valid = Runevel_Redirect_Model::validate(array(array('mode' => 'exact',
            'source' => wp_parse_url($from, PHP_URL_PATH) ?: '/', 'target' => $to, 'status' => $to === '' ? 410 : 301)), array());
        return is_wp_error($valid) ? null : $valid['rules'][0];
    }

    private static function append_suggestions(array $items): bool
    {
        global $wpdb;
        $name = Runevel_Client_Options::name(self::SUGGESTIONS);
        $ids = array_fill_keys(array_column($items, 'id'), true);
        $after = time() - 30 * DAY_IN_SECONDS;
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $before = self::suggestions();
            if (is_wp_error($before)) {
                return false;
            }
            $next = $before;
            unset($next['_raw']);
            $fresh = array_filter($before['items'], static fn(array $item): bool =>
                $item['created_at'] >= $after && !isset($ids[$item['id']]));
            $next['items'] = array_slice(array_merge($fresh, $items), -100);
            $encoded = wp_json_encode($next, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($encoded)) {
                return false;
            }
            if ($encoded === $before['_raw']) {
                return true;
            }
            $count = $before['_raw'] === null
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Insert only if there is no existing proposal option. */ ? $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'off') ON DUPLICATE KEY UPDATE option_name=option_name", $name, $encoded))
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Preserve concurrent proposal batches by comparing the complete source record. */ : $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND BINARY option_value=BINARY %s", $encoded, $name, $before['_raw']));
            if ($count === 1) {
                foreach (array($name, 'alloptions', 'notoptions') as $key) {
                    wp_cache_delete($key, 'options');
                }
                return true;
            }
            if ($count === false) {
                return false;
            }
        }
        return false;
    }

    private static function json_rules_shape(mixed $rules): bool
    {
        if (!is_array($rules)) { return false; }
        foreach ($rules as $rule) {
            if (!$rule instanceof stdClass) { return false; }
            $fields = Runevel_Redirect_Response_Headers::FIELD;
            if (property_exists($rule, $fields) && !$rule->$fields instanceof stdClass) { return false; }
            foreach (array('exclude', 'query_allowlist') as $key) {
                if (property_exists($rule, $key) && !is_array($rule->{$key})) { return false; }
            }
            if (property_exists($rule, 'request_conditions')) {
                if (!is_array($rule->request_conditions)) { return false; }
                foreach ($rule->request_conditions as $condition) {
                    if (!$condition instanceof stdClass) { return false; }
                }
            }
        }
        return true;
    }

    private static function json_trash_shape(stdClass $value): bool
    {
        if (!property_exists($value, 'trash')) { return true; }
        if (!is_array($value->trash)) { return false; }
        foreach ($value->trash as $item) {
            if (!$item instanceof stdClass || !self::json_rules_shape(array($item->rule ?? null))) { return false; }
        }
        return true;
    }

    private static function json_rule_creation_shape(stdClass $value): bool
    {
        if (!property_exists($value, 'rule_creation')) { return true; }
        if (!$value->rule_creation instanceof stdClass) { return false; }
        foreach ($value->rule_creation as $bucket) {
            if (!$bucket instanceof stdClass) { return false; }
            foreach ($bucket as $mark) {
                if (!$mark instanceof stdClass) { return false; }
            }
        }
        return true;
    }

    private static function json_optional_settings_shape(stdClass $value): bool
    {
        $origins = Runevel_Redirect_Origins::CONFIG;
        $missing = Runevel_Redirect_Missing::CONFIG;
        $log = Runevel_Redirect_Log::CONFIG;
        $headers = Runevel_Redirect_Response_Headers::CONFIG;
        return (!property_exists($value, $origins)
                || ($value->$origins instanceof stdClass && is_array($value->$origins->aliases ?? null)))
            && (!property_exists($value, $missing) || $value->$missing instanceof stdClass)
            && (!property_exists($value, $log) || ($value->$log instanceof stdClass && is_array($value->$log->exclude ?? null)))
            && (!property_exists($value, $headers) || $value->$headers instanceof stdClass);
    }

    private static function json_record_shape(stdClass $value): bool
    {
        if (!self::json_rules_shape($value->rules ?? null) || !is_array($value->allowlist ?? null)
            || !is_array($value->history ?? null) || !self::json_trash_shape($value) || !self::json_rule_creation_shape($value)
            || !self::json_optional_settings_shape($value)
            || (property_exists($value, 'categories') && !is_array($value->categories))) { return false; }
        foreach ($value->history as $batch) {
            if (!$batch instanceof stdClass || !($batch->before_config ?? null) instanceof stdClass
                || !self::json_rules_shape($batch->before_config->rules ?? null)
                || !is_array($batch->before_config->allowlist ?? null)
                || !self::json_trash_shape($batch->before_config) || !self::json_rule_creation_shape($batch->before_config)
                || !self::json_optional_settings_shape($batch->before_config)
                || (property_exists($batch->before_config, 'categories') && !is_array($batch->before_config->categories))) { return false; }
        }
        return true;
    }

    private static function json_suggestions_shape(stdClass $value): bool
    {
        if (!is_array($value->items ?? null)) { return false; }
        foreach ($value->items as $item) {
            if (!$item instanceof stdClass || !($item->rule ?? null) instanceof stdClass
                || !self::json_rules_shape(array($item->rule))) { return false; }
        }
        return true;
    }

    public static function read()
    {
        global $wpdb;
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $row = $wpdb->get_row($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", Runevel_Client_Options::name(self::OPTION)), ARRAY_A);
        if ($wpdb->last_error !== '') { return Runevel_Redirect_Model::error('read', 409); }
        if ($row === null) {
            return array('schema' => 'navira.redirect-record.v1', 'blog_id' => get_current_blog_id(),
                'origin' => Runevel_Redirect_Model::origin(), 'version' => 0, 'rules' => array(), 'allowlist' => array(),
                'log_enabled' => false, 'history' => array(), 'last_batch' => null, '_raw' => null);
        }
        $raw = $row['option_value'] ?? null;
        try {
            $tree = is_string($raw) && strlen($raw) <= self::MAX_BYTES
                ? Runevel_Strict_Json::decode_object($raw, 32) : null;
            $record = $tree instanceof stdClass ? json_decode($raw, true, 32) : null;
        } catch (JsonException | InvalidArgumentException $exception) {
            $record = null;
        }
        if (!is_array($record) || !self::json_record_shape($tree) || ($record['schema'] ?? '') !== 'navira.redirect-record.v1'
            || ($record['blog_id'] ?? null) !== get_current_blog_id()
            || ($record['origin'] ?? null) !== Runevel_Redirect_Model::origin()
            || !is_int($record['version'] ?? null) || $record['version'] < 1
            || !is_bool($record['log_enabled'] ?? null) || !is_array($record['rules'] ?? null)
            || !is_array($record['allowlist'] ?? null) || !is_array($record['history'] ?? null)
            || !array_is_list($record['history']) || count($record['history']) > self::HISTORY
            || !array_key_exists('last_batch', $record)
            || ($record['last_batch'] !== null && (!is_string($record['last_batch'])
                || preg_match('/^[a-f0-9]{48}$/D', $record['last_batch']) !== 1))) {
            return Runevel_Redirect_Model::error('record', 409);
        }
        $valid = Runevel_Redirect_Model::validate($record['rules'], $record['allowlist']);
        if (is_wp_error($valid) || $valid['rules'] !== $record['rules'] || $valid['allowlist'] !== $record['allowlist']
            || !self::valid_trash($record['trash'] ?? array()) || !self::valid_rule_creation($record)
            || !self::valid_origins($record) || !self::valid_missing_redirect($record) || !self::valid_log_policy($record) || !self::valid_headers($record)
            || self::category_catalog($record['categories'] ?? array()) !== ($record['categories'] ?? array())) {
            return Runevel_Redirect_Model::error('record', 409);
        }
        $record['_raw'] = $raw;
        foreach ($record['history'] as $batch) {
            if (!is_array($batch) || !is_string($batch['id'] ?? null)
                || preg_match('/^[a-f0-9]{48}$/D', $batch['id']) !== 1
                || !in_array($batch['state'] ?? '', array('applied', 'rolled_back'), true)
                || !is_int($batch['actor_id'] ?? null) || $batch['actor_id'] < 1
                || !is_int($batch['after_version'] ?? null) || $batch['after_version'] < 1
                || !is_string($batch['after_config_sha256'] ?? null)
                || preg_match('/^[a-f0-9]{64}$/D', $batch['after_config_sha256']) !== 1
                || !is_string($batch['owner_sha256'] ?? null)
                || preg_match('/^[a-f0-9]{64}$/D', $batch['owner_sha256']) !== 1
                || !is_array($batch['before_config'] ?? null) || !self::valid_config($batch['before_config'])) {
                return Runevel_Redirect_Model::error('record', 409);
            }
        }
        return $record;
    }

    private static function config(array $record, bool $include_creation = true): array
    {
        $config = array('rules' => $record['rules'], 'allowlist' => $record['allowlist'], 'log_enabled' => $record['log_enabled']);
        if (!empty($record['trash'])) { $config['trash'] = $record['trash']; }
        if (!empty($record['categories'])) { $config['categories'] = $record['categories']; }
        foreach (array(Runevel_Redirect_Origins::CONFIG, Runevel_Redirect_Missing::CONFIG, Runevel_Redirect_Log::CONFIG,
                Runevel_Redirect_Response_Headers::CONFIG) as $key) {
            if (isset($record[$key])) { $config[$key] = $record[$key]; }
        }
        if ($include_creation && isset($record['rule_creation'])) { $config['rule_creation'] = $record['rule_creation']; }
        return $config;
    }

    public static function valid_rule_creation(array $config): bool
    {
        if (!array_key_exists('rule_creation', $config)) { return true; }
        $creation = $config['rule_creation'];
        if (!is_array($creation) || !$creation || array_diff(array_keys($creation), array('rules', 'trash'))) {
            return false;
        }
        foreach ($creation as $bucket => $marks) {
            if (!is_array($marks) || !$marks) { return false; }
            $ids = array_fill_keys(array_column($config[$bucket] ?? array(), 'id'), true);
            foreach ($marks as $id => $mark) {
                if (!isset($ids[$id]) || !is_array($mark) || count($mark) !== 2
                    || !is_int($mark['created_at'] ?? null) || $mark['created_at'] < 1
                    || !is_int($mark['version'] ?? null) || $mark['version'] < 1) {
                    return false;
                }
            }
        }
        return true;
    }

    /** Stamp only a configuration that is being committed under the writer's existing revision lock. */
    public static function with_rule_creation(array $before, array $after, int $version, int $now, bool $stamp_new): array
    {
        $prior_rules = array_column($before['rules'], null, 'id');
        $next_rules = array_column($after['rules'], null, 'id');
        $prior_trash = array_column($before['trash'] ?? array(), null, 'id');
        $next_trash = array_column($after['trash'] ?? array(), null, 'id');
        $creation = $before['rule_creation'] ?? array();
        $restored = array();
        foreach (array_diff_key($prior_trash, $next_trash) as $entry_id => $entry) {
            $id = $entry['rule']['id'];
            if (($next_rules[$id] ?? null) === $entry['rule']) {
                $restored[$id] = $creation['trash'][$entry_id] ?? null;
            }
        }
        $next = array();
        foreach (array_keys($next_rules) as $id) {
            if (isset($prior_rules[$id])) {
                $mark = $creation['rules'][$id] ?? null;
            } elseif (array_key_exists($id, $restored)) {
                $mark = $restored[$id];
            } else {
                $mark = $stamp_new ? array('created_at' => $now, 'version' => $version) : null;
            }
            if ($mark !== null) { $next['rules'][$id] = $mark; }
        }
        foreach ($next_trash as $id => $entry) {
            $mark = isset($prior_trash[$id]) ? ($creation['trash'][$id] ?? null)
                : ($creation['rules'][$entry['rule']['id']] ?? null);
            if ($mark !== null) { $next['trash'][$id] = $mark; }
        }
        unset($after['rule_creation']);
        if ($next) { $after['rule_creation'] = $next; }
        return $after;
    }

    private static function category_catalog(array $values): ?array
    {
        if (!array_is_list($values)) { return null; }
        $paths = array();
        foreach ($values as $value) {
            if (!is_string($value) || $value === '' || Runevel_Redirect_Model::category_path($value) !== $value) {
                return null;
            }
            $paths[mb_strtolower($value, 'UTF-8')] ??= $value;
        }
        ksort($paths, SORT_STRING);
        return array_values($paths);
    }

    private static function category_only_change(array $before, array $after): bool
    {
        if ($before === $after) { return false; }
        $strip = static function (array $config): array {
            unset($config['categories'], $config['rule_creation']);
            foreach ($config['rules'] as &$rule) { unset($rule['category']); }
            unset($rule);
            if (isset($config['trash'])) {
                foreach ($config['trash'] as &$entry) { unset($entry['rule']['category']); }
                unset($entry);
            }
            return $config;
        };
        return $strip($before) === $strip($after);
    }

    /** Archived rules stay readable after changes to the current destination allowlist.
     * The ordinary rule validator checks the full candidate at restoration time.
     */
    private static function valid_trash(mixed $trash): bool
    {
        if (!is_array($trash) || !array_is_list($trash)) { return false; }
        $seen = array();
        foreach ($trash as $item) {
            if (!is_array($item) || count($item) !== 3 || !is_string($item['id'] ?? null)
                || preg_match('/^[a-f0-9]{64}$/D', $item['id']) !== 1 || isset($seen[$item['id']])
                || !is_int($item['removed_at'] ?? null) || $item['removed_at'] < 1
                || !is_array($item['rule'] ?? null)) {
                return false;
            }
            $rule = $item['rule'];
            if (!is_string($rule['id'] ?? null) || !Runevel_Redirect_Model::supported_mode($rule['mode'] ?? null)
                || !is_string($rule['source'] ?? null) || !is_string($rule['target'] ?? null)
                || !is_int($rule['status'] ?? null) || !is_array($rule['exclude'] ?? null)
                || !Runevel_Redirect_Model::valid_schedule($rule) || !Runevel_Redirect_Model::valid_category($rule)
                || !array_is_list($rule['exclude']) || !Runevel_Redirect_Model::valid_query_condition($rule)
                || (array_key_exists('ignore_case', $rule) && $rule['ignore_case'] !== true)
                || (array_key_exists('condition', $rule) && !Runevel_Redirect_Model::valid_condition_id($rule['condition']))
                || (array_key_exists('request_conditions', $rule)
                    && (Runevel_Redirect_Request_Conditions::normalize($rule['request_conditions']) !== $rule['request_conditions']
                        || $rule['request_conditions'] === array()))
                || !self::valid_headers($rule, Runevel_Redirect_Response_Headers::FIELD)
                || (array_key_exists('cache_seconds', $rule) && (!Runevel_Redirect_Model::valid_cache_seconds($rule['cache_seconds'])
                    || Runevel_Redirect_Model::terminal_status($rule['status']) || $rule['mode'] === 'site'))
                || (array_key_exists('legal_notice', $rule) && ($rule['status'] !== 451 || $rule['legal_notice'] === ''
                    || !is_string($rule['legal_notice']) || Runevel_Redirect_Model::legal_notice($rule['legal_notice']) !== $rule['legal_notice']))
                || $rule['id'] !== Runevel_Redirect_Model::rule_id($rule['mode'], $rule['source'],
                    $rule['match_query'] ?? null, $rule['ignore_case'] ?? false, $rule['condition'] ?? null,
                    $rule['request_conditions'] ?? array())) {
                return false;
            }
            $seen[$item['id']] = true;
        }
        return true;
    }

    private static function valid_origins(array $config): bool
    {
        $key = Runevel_Redirect_Origins::CONFIG;
        if (!array_key_exists($key, $config)) { return true; }
        $routes = $config[$key];
        return is_array($routes) && $routes !== array() && !Runevel_Redirect_Origins::has_move($config['rules'])
            && Runevel_Redirect_Origins::validate($routes, Runevel_Redirect_Model::origin()) === $routes;
    }

    private static function valid_missing_redirect(array $config): bool
    {
        $key = Runevel_Redirect_Missing::CONFIG;
        if (!array_key_exists($key, $config)) { return true; }
        $policy = $config[$key];
        return is_array($policy) && $policy !== array()
            && Runevel_Redirect_Missing::validate($policy, $config['allowlist']) === $policy
            && Runevel_Redirect_Missing::allowed_with_origins($policy, $config[Runevel_Redirect_Origins::CONFIG] ?? array());
    }

    private static function valid_log_policy(array $config): bool
    {
        $key = Runevel_Redirect_Log::CONFIG;
        if (!array_key_exists($key, $config)) { return true; }
        $value = $config[$key];
        return is_array($value) && $value !== array() && Runevel_Redirect_Log::validate_policy($value) === $value;
    }

    private static function valid_headers(array $config, string $key = Runevel_Redirect_Response_Headers::CONFIG): bool
    {
        if (!array_key_exists($key, $config)) { return true; }
        $value = $config[$key];
        return is_array($value) && $value !== array()
            && Runevel_Redirect_Response_Headers::validate($value) === $value
            && ($key !== Runevel_Redirect_Response_Headers::FIELD || !isset($value['strict-transport-security']));
    }

    private static function settings_only_change(array $before, array $after, string ...$keys): bool
    {
        if ($before === $after) { return false; }
        foreach ($keys as $key) { unset($before[$key], $after[$key]); }
        return $before === $after;
    }

    private static function valid_config(array $config): bool
    {
        if (array_diff(array_keys($config), array('rules', 'allowlist', 'log_enabled', 'trash', 'categories', 'rule_creation',
                Runevel_Redirect_Origins::CONFIG, Runevel_Redirect_Missing::CONFIG, Runevel_Redirect_Log::CONFIG,
                Runevel_Redirect_Response_Headers::CONFIG))
            || !is_array($config['rules'] ?? null) || !is_array($config['allowlist'] ?? null)
            || !is_bool($config['log_enabled'] ?? null)
            || (array_key_exists('trash', $config) && !self::valid_trash($config['trash']))
            || (array_key_exists('categories', $config) && (!is_array($config['categories'])
                || self::category_catalog($config['categories']) !== $config['categories']))
            || !self::valid_origins($config) || !self::valid_missing_redirect($config) || !self::valid_log_policy($config) || !self::valid_headers($config)
            || !self::valid_rule_creation($config)) {
            return false;
        }
        $valid = Runevel_Redirect_Model::validate($config['rules'], $config['allowlist']);
        return !is_wp_error($valid) && $valid['rules'] === $config['rules'] && $valid['allowlist'] === $config['allowlist'];
    }

    private static function authorize()
    {
        return get_current_user_id() > 0 && current_user_can('runevel_manage_settings')
            ? true : Runevel_Redirect_Model::error('forbidden', 403);
    }

    private static function owner()
    {
        $owner = Runevel_SEO_Owner::read();
        return !is_wp_error($owner) && ($owner['groups']['redirects']['mode'] ?? '') === 'active'
            ? $owner : Runevel_Redirect_Model::error('ownership', 409);
    }

    /** Add one forecast at each upcoming boundary of the changed rules. */
    private static function scheduled_samples(array $before, array $after, array $samples, int $now): array|WP_Error
    {
        $old = array_column($before, null, 'id');
        $new = array_column($after, null, 'id');
        $checks = array();
        foreach (array_keys($new + $old) as $id) {
            $before_rule = $old[$id] ?? array();
            $after_rule = $new[$id] ?? array();
            unset($before_rule['category'], $after_rule['category']);
            if ($before_rule === $after_rule) { continue; }
            // Check both the interval being replaced and the new one.
            foreach (array($old[$id] ?? null, $new[$id] ?? null) as $candidate) {
                if ($candidate === null || !($candidate['enabled'] ?? true)) { continue; }
                $times = array_filter(array_intersect_key($candidate, array_flip(Runevel_Redirect_Model::SCHEDULE_FIELDS)),
                    static fn(int $time): bool => $time > $now);
                if ($times === array()) { continue; }
                $examples = $candidate['mode'] === 'exact' ? array(Runevel_Redirect_Model::source_example($candidate)) : array_filter($samples,
                    static function (string $url) use ($candidate): bool {
                        $path = wp_parse_url($url, PHP_URL_PATH);
                        $path = is_string($path) ? Runevel_Redirect_Model::path($path) : null;
                        $query = wp_parse_url($url, PHP_URL_QUERY);
                        return is_string($path) && Runevel_Redirect_Model::source_matches($candidate, $path, is_string($query) ? $query : '');
                    });
                if ($examples === array()) { return Runevel_Redirect_Model::error('bulk_examples'); }
                foreach ($examples as $url) {
                    foreach ($times as $time) { $checks[$url][$time] = true; }
                }
            }
        }
        if ($checks === array()) {
            return array_map(static fn(string $url): array => array('url' => $url), $samples);
        }
        $requests = array();
        foreach (array_unique(array_merge($samples, array_keys($checks))) as $url) {
            $requests[] = array('url' => $url);
            if (!isset($checks[$url])) { continue; }
            ksort($checks[$url], SORT_NUMERIC);
            foreach (array_keys($checks[$url]) as $time) {
                $requests[] = array('url' => $url, 'at' => $time);
            }
        }
        return count($requests) > 100 ? Runevel_Redirect_Model::error('samples') : $requests;
    }

    private static function audience_samples(array $before, array $after, array $requests, int $now): array
    {
        $has_viewer_conditions = static fn(array $rules): bool =>
            array_column($rules, 'audience') !== array() || array_column($rules, 'signed_in_target') !== array()
            || array_column($rules, 'condition') !== array();
        if (!$has_viewer_conditions($before) && !$has_viewer_conditions($after)) { return $requests; }
        $checks = array();
        foreach ($requests as $request) {
            $at = $request['at'] ?? $now;
            $url = $request['url'];
            $varies = false;
            foreach (array($before, $after) as $rules) {
                $guest = Runevel_Redirect_Model::trace($rules, $url, $at);
                $signed_in = Runevel_Redirect_Model::trace($rules, $url, $at, true);
                if ($guest !== $signed_in) {
                    $varies = true;
                    break;
                }
            }
            if ($varies) {
                $checks[] = $request + array('signed_in' => false);
                $checks[] = $request + array('signed_in' => true);
            } else {
                $checks[] = $request;
            }
        }
        return $checks;
    }

    private static function new_request_roles_available(array $before, array $after): bool
    {
        $active_before = array_filter($before, static fn(array $rule): bool => $rule['enabled'] ?? true);
        $prior = array_column($active_before, 'request_conditions', 'id');
        foreach ($after as $rule) {
            $conditions = $rule['request_conditions'] ?? array();
            if ($conditions !== array() && ($rule['enabled'] ?? true)
                && ($prior[$rule['id']] ?? array()) !== $conditions
                && !Runevel_Redirect_Request_Conditions::roles_available($conditions)) {
                return false;
            }
        }
        return true;
    }

    private static function request_samples(array $before, array $after, array $requests, int $now): array|WP_Error
    {
        $previous = array_column($before, null, 'id');
        $changed = array();
        foreach ($after as $rule) {
            if (!isset($rule['request_conditions']) || !($rule['enabled'] ?? true)) { continue; }
            $old = $previous[$rule['id']] ?? array();
            unset($rule['category'], $old['category']);
            if ($old !== $rule) { $changed[] = $rule; }
        }
        if ($changed === array()) { return $requests; }

        $checks = array();
        foreach ($requests as $request) {
            $sample = Runevel_Redirect_Model::trace(array(), $request['url']);
            if (is_wp_error($sample) || !empty($sample['protected'])) { continue; }
            $path = wp_parse_url($sample['terminal'], PHP_URL_PATH);
            $query = (string) wp_parse_url($sample['terminal'], PHP_URL_QUERY);
            if (!is_string($path)) { continue; }
            $at = $request['at'] ?? $now;
            foreach ($changed as $rule) {
                if (!Runevel_Redirect_Model::active_at($rule, $at) || !Runevel_Redirect_Model::source_matches($rule, $path, $query)) {
                    continue;
                }
                $profile = $rule['request_conditions'];
                $audience = $rule['audience'] ?? 'everyone';
                $viewers = match (true) {
                    $audience === 'guest' => array(false),
                    $audience === 'signed_in', in_array('role', array_column($profile, 'type'), true) => array(true),
                    isset($rule['condition']) => array(false, true),
                    default => array(false),
                };
                foreach ($viewers as $signed_in) {
                    $row = array('url' => $request['url'], 'signed_in' => $signed_in, 'request_profile' => $profile);
                    if (isset($request['at'])) { $row['at'] = $request['at']; }
                    $checks[wp_json_encode($row)] = $row;
                    if (count($requests) + count($checks) > 200) {
                        return Runevel_Redirect_Model::error('samples');
                    }
                }
            }
        }
        return array_merge($requests, array_values($checks));
    }

    private static function native_import_unchanged(mixed $input, bool $lock = false): bool
    {
        if (RUNEVEL_EDITION !== 'pro' || !is_array($input) || array_keys($input) !== array('vendor', 'digest')
            || !is_string($input['vendor']) || !is_string($input['digest'])
            || preg_match('/^[a-f0-9]{64}$/D', $input['digest']) !== 1) {
            return false;
        }
        $live = Runevel_Redirect_Native_Import::snapshot($input['vendor'], $lock);
        return !is_wp_error($live) && hash_equals($input['digest'], $live['digest']);
    }

    public static function preview(int $version, array $rules, array $allowlist, bool $log_enabled, array $samples,
        ?array $trash = null, ?array $category_catalog = null, ?string $suggestion_id = null,
        ?array $origin_redirects = null, ?array $missing_redirect = null, ?array $log_policy = null, ?array $site_headers = null,
        ?array $native_import = null)
    {
        $allowed = self::authorize();
        if (is_wp_error($allowed)) {
            return $allowed;
        }
        $before = self::read();
        $owner = self::owner();
        if (is_wp_error($before) || is_wp_error($owner)) {
            return is_wp_error($before) ? $before : $owner;
        }
        if ($version !== $before['version'] || $version < 0) {
            return Runevel_Redirect_Model::error('version', 409);
        }
        if ($native_import !== null && !self::native_import_unchanged($native_import)) {
            return Runevel_Redirect_Model::error('native_import_changed', 409);
        }
        if ($suggestion_id !== null && self::current_suggestion($suggestion_id) === null) {
            return Runevel_Redirect_Model::error('suggestions', 409);
        }
        $candidate = Runevel_Redirect_Model::validate($rules, $allowlist);
        if (is_wp_error($candidate)) {
            return $candidate;
        }
        $existing = array_column($before['rules'], null, 'id');
        $header_field = Runevel_Redirect_Response_Headers::FIELD;
        $conditions = null;
        foreach ($candidate['rules'] as $rule) {
            $prior = $existing[$rule['id']] ?? null;
            if ($rule['mode'] === 'site' && ($rule['enabled'] ?? true) && $rule !== $prior) {
                if (RUNEVEL_EDITION !== 'pro') { return Runevel_Redirect_Model::error('rule'); }
                if ($rule['source'] !== Runevel_Redirect_Model::site_home_path()) {
                    return Runevel_Redirect_Model::error('site_move_source');
                }
            }
            if (RUNEVEL_EDITION !== 'pro' && (($prior === null
                && (isset($rule['match_query']) || isset($rule['ignore_case']) || isset($rule['condition'])))
                || (($rule['request_conditions'] ?? null) !== ($prior['request_conditions'] ?? null))
                || (($rule[$header_field] ?? null) !== ($prior[$header_field] ?? null))
                || ($rule['mode'] === 'site' && ($prior['mode'] ?? null) !== 'site')
                || (($rule['cache_seconds'] ?? null) !== ($prior['cache_seconds'] ?? null)
                    && !Runevel_Redirect_Model::terminal_status($rule['status']) && $rule['mode'] !== 'site')
                || ($rule['status'] === 451 && (($prior['status'] ?? null) !== 451
                    || ($rule['legal_notice'] ?? null) !== ($prior['legal_notice'] ?? null))))) {
                return Runevel_Redirect_Model::error('rule');
            }
            if (!isset($rule['condition']) || !($rule['enabled'] ?? true)) { continue; }
            $previous = $prior ?? array();
            unset($previous['category'], $rule['category']);
            if ($previous === $rule) { continue; }
            $conditions ??= Runevel_Redirect_Model::registered_conditions();
            if (!isset($conditions[$rule['condition']])) { return Runevel_Redirect_Model::error('condition_missing'); }
        }
        if (!self::new_request_roles_available($before['rules'], $candidate['rules'])) {
            return Runevel_Redirect_Model::error('request_conditions_role_missing');
        }
        $candidate['log_enabled'] = $log_enabled;
        $trash = $trash ?? ($before['trash'] ?? array());
        if (!self::valid_trash($trash)) {
            return Runevel_Redirect_Model::error('trash');
        }
        if ($trash !== array()) { $candidate['trash'] = $trash; }
        $catalog = self::category_catalog(array_merge(
            $category_catalog ?? ($before['categories'] ?? array()),
            array_column($candidate['rules'], 'category'),
            array_column(array_column($trash, 'rule'), 'category')
        ));
        if ($catalog === null) { return Runevel_Redirect_Model::error('category'); }
        if ($catalog !== array()) { $candidate['categories'] = $catalog; }
        $key = Runevel_Redirect_Origins::CONFIG;
        $origins = $before[$key] ?? array();
        if ($origin_redirects !== null) {
            if (RUNEVEL_EDITION !== 'pro') { return Runevel_Redirect_Model::error('forbidden', 403); }
            $origins = Runevel_Redirect_Origins::validate($origin_redirects, $before['origin']);
            if (is_wp_error($origins)) { return $origins; }
            if ($origins === ($before[$key] ?? array())) { return Runevel_Redirect_Model::error('origin_unchanged'); }
        }
        if ($origins !== array()) {
            if (Runevel_Redirect_Origins::has_move($candidate['rules'])) {
                return Runevel_Redirect_Model::error('origin_move_conflict');
            }
            $candidate[$key] = $origins;
        }
        $missing_key = Runevel_Redirect_Missing::CONFIG;
        $previous_missing = $before[$missing_key] ?? array();
        $missing = Runevel_Redirect_Missing::validate($missing_redirect ?? $previous_missing, $candidate['allowlist']);
        if (is_wp_error($missing)) { return $missing; }
        if ($missing_redirect !== null) {
            if (RUNEVEL_EDITION !== 'pro') { return Runevel_Redirect_Model::error('forbidden', 403); }
            if ($missing === $previous_missing) { return Runevel_Redirect_Model::error('missing_unchanged'); }
        }
        if (!Runevel_Redirect_Missing::allowed_with_origins($missing, $origins)) {
            return Runevel_Redirect_Model::error('missing_target');
        }
        if ($missing !== array()) { $candidate[$missing_key] = $missing; }
        $log_key = Runevel_Redirect_Log::CONFIG;
        $previous_log = $before[$log_key] ?? array();
        $log = $previous_log;
        if ($log_policy !== null) {
            if (RUNEVEL_EDITION !== 'pro') { return Runevel_Redirect_Model::error('forbidden', 403); }
            $log = Runevel_Redirect_Log::validate_policy($log_policy);
            if (is_wp_error($log)) { return $log; }
            if ($log === $previous_log && $log_enabled === $before['log_enabled']) {
                return Runevel_Redirect_Model::error('log_policy_unchanged');
            }
        }
        if ($log !== array()) { $candidate[$log_key] = $log; }
        $header_key = Runevel_Redirect_Response_Headers::CONFIG;
        $previous_headers = $before[$header_key] ?? array();
        $headers = $previous_headers;
        if ($site_headers !== null) {
            if (RUNEVEL_EDITION !== 'pro') { return Runevel_Redirect_Model::error('forbidden', 403); }
            $headers = Runevel_Redirect_Response_Headers::validate($site_headers);
            if (is_wp_error($headers)) { return $headers; }
            if ($headers === $previous_headers) { return Runevel_Redirect_Model::error('response_headers_unchanged'); }
            if ($samples === array()) { return Runevel_Redirect_Model::error('response_headers_example'); }
        }
        if ($headers !== array()) { $candidate[$header_key] = $headers; }
        $server_ready = self::domain_server_ready($before, $candidate);
        if (is_wp_error($server_ready)) { return $server_ready; }

        $stored = self::config($before, false);
        $origin_only = $origin_redirects !== null && self::settings_only_change($stored, $candidate, $key);
        $log_only = $log_policy !== null && self::settings_only_change($stored, $candidate, $log_key, 'log_enabled');
        $missing_removal = $missing_redirect !== null && $missing === array()
            && self::settings_only_change($stored, $candidate, $missing_key);
        if ($origin_only && $origins !== array()) {
            // Verify the only destination through the real signed handler. Never fetch a submitted alias.
            $samples = array(home_url('/'));
        }
        if ($missing_redirect !== null && $missing !== array() && $samples === array()) {
            return Runevel_Redirect_Model::error('missing_example');
        }
        if (!array_is_list($samples) || count($samples) > 100
            || ($samples === array() && !$origin_only && !$missing_removal && !$log_only
                && ($category_catalog === null || !self::category_only_change($stored, $candidate)))) {
            return Runevel_Redirect_Model::error('samples');
        }
        if (count(array_filter($samples, 'is_string')) !== count($samples)) {
            return Runevel_Redirect_Model::error('sample');
        }
        $now = time();
        $requests = self::scheduled_samples($before['rules'], $candidate['rules'], $samples, $now);
        if (is_wp_error($requests)) { return $requests; }
        $requests = self::audience_samples($before['rules'], $candidate['rules'], $requests, $now);
        $requests = self::request_samples($before['rules'], $candidate['rules'], $requests, $now);
        if (is_wp_error($requests)) { return $requests; }
        $traces = array();
        $probe_context = array();
        foreach ($requests as $request) {
            $url = $request['url'];
            $at = $request['at'] ?? null;
            $signed_in = $request['signed_in'] ?? false;
            $viewer = (int) $signed_in;
            $probe_context[$viewer] ??= Runevel_Redirect_Probe::context();
            $profile = $request['request_profile'] ?? array();
            $old = Runevel_Redirect_Probe::trace($before['rules'], $before['allowlist'], $url, $probe_context[$viewer],
                $at, $signed_in, $profile, $previous_missing, $previous_headers, $site_headers !== null);
            $new = Runevel_Redirect_Probe::trace($candidate['rules'], $candidate['allowlist'], $url, $probe_context[$viewer],
                $at, $signed_in, $profile, $missing, $headers, $site_headers !== null);
            if (is_wp_error($new)) {
                return $new;
            }
            if (is_wp_error($old)) {
                // An existing broken route may be repaired by a safe candidate.
                // Its observed failure is explicit rather than a fabricated chain.
                $old = array('input' => $url, 'steps' => array(), 'terminal' => null,
                    'observation_error' => $old->get_error_code());
            }
            $traces[] = $request + array('before' => $old, 'after' => $new);
        }
        if ($missing_redirect !== null && $missing !== array()) {
            $verified = false;
            foreach ($traces as $trace) {
                $after_trace = $trace['after'];
                if (($after_trace['steps'][0]['rule_id'] ?? null) !== Runevel_Redirect_Missing::PROBE_RULE) { continue; }
                $status = $after_trace['status'] ?? 0;
                if (empty($after_trace['external']) && ($status < 200 || $status >= 300)) {
                    return Runevel_Redirect_Model::error('missing_target');
                }
                if (!isset($trace['at'], $trace['request_profile']) && !isset($trace['at'])
                    && !isset($trace['request_profile']) && empty($trace['signed_in'])
                    && in_array($trace['url'], $samples, true)) {
                    $verified = true;
                }
            }
            if (!$verified) { return Runevel_Redirect_Model::error('missing_example'); }
        }
        if ($site_headers !== null) {
            $pending_headers = array_diff_assoc($headers, $previous_headers);
            foreach ($traces as $trace) {
                if (isset($trace['at']) || isset($trace['request_profile']) || !empty($trace['signed_in'])) { continue; }
                foreach ($trace['after']['response_headers'] ?? array() as $actual) {
                    $pending_headers = array_diff_assoc($pending_headers, $actual['fields']);
                }
            }
            if ($pending_headers) { return Runevel_Redirect_Model::error('response_headers_example'); }
        }
        $tested = array();
        foreach ($traces as $trace) {
            $matched = $trace['after']['steps'][0]['rule_id'] ?? null;
            if (is_string($matched)) {
                $tested[$matched] = true;
            }
        }
        foreach ($candidate['rules'] as $rule) {
            $old_cache = $existing[$rule['id']]['cache_seconds'] ?? null;
            $rule_headers_changed = ($existing[$rule['id']][$header_field] ?? null) !== ($rule[$header_field] ?? null);
            if (($rule['status'] !== 451 && $rule['mode'] !== 'site' && $old_cache === ($rule['cache_seconds'] ?? null)
                    && !isset($rule['match_query']) && !isset($rule['ignore_case']) && !isset($rule['condition'])
                    && !isset($rule['request_conditions']) && !$rule_headers_changed
                    && !in_array($rule['mode'], Runevel_Redirect_Model::LITERAL_MATCH_MODES, true))
                || !($rule['enabled'] ?? true) || ($rule['ends_at'] ?? PHP_INT_MAX) <= $now || isset($tested[$rule['id']])) {
                continue;
            }
            $previous = $existing[$rule['id']] ?? array();
            unset($previous['category'], $rule['category']);
            if ($previous !== $rule) {
                $field = match (true) {
                    $rule['status'] === 451 => 'legal_example',
                    $rule['mode'] === 'site' => 'site_move_example',
                    $old_cache !== ($rule['cache_seconds'] ?? null) => 'cache_example',
                    $rule_headers_changed => 'response_headers_example',
                    isset($rule['request_conditions']) => 'request_conditions_example',
                    isset($rule['condition']) => 'condition_example',
                    isset($rule['match_query']) => 'query_example',
                    isset($rule['ignore_case']) => 'case_example',
                    default => 'literal_example',
                };
                return Runevel_Redirect_Model::error($field);
            }
        }
        $token = bin2hex(random_bytes(24));
        $preview = array('schema' => 'navira.redirect-preview.v1', 'blog_id' => get_current_blog_id(),
            'actor_id' => get_current_user_id(), 'origin' => Runevel_Redirect_Model::origin(), 'expected_version' => $version,
            'before_raw' => $before['_raw'], 'before_config' => $stored,
            'after_config' => $candidate,
            'owner_raw' => $owner['_raw'], 'traces' => $traces, 'approved' => false, 'created_at' => gmdate('c'));
        if ($suggestion_id !== null) {
            $preview['suggestion_id'] = $suggestion_id;
        }
        if ($native_import !== null) { $preview['native_import'] = $native_import; }
        $preview['impact'] = Runevel_Impact::redirect($preview['before_config'], $preview['after_config'], $traces, $version, $owner['_raw']);
        if (!Runevel_Client_Options::set_transient(self::PREVIEW . $token, $preview, 10 * MINUTE_IN_SECONDS)) {
            return Runevel_Redirect_Model::error('preview_store', 409);
        }
        $view_ready = Runevel_Impact::remember($preview['impact'], array('operation' => 'redirect', 'token' => $token));
        if (is_wp_error($view_ready)) { Runevel_Client_Options::delete_transient(self::PREVIEW . $token); return $view_ready; }
        return array_merge($preview, array('token' => $token));
    }

    private static function domain_server_ready(array $before, array $after): bool|WP_Error
    {
        if (RUNEVEL_EDITION !== 'pro') { return true; }
        $active_move = static fn(array $rule): bool => $rule['mode'] === 'site' && ($rule['enabled'] ?? true);
        $moves = array_values(array_filter($after['rules'], $active_move));
        $move_changed = $moves !== array() && $moves !== array_values(array_filter($before['rules'], $active_move));
        $key = Runevel_Redirect_Origins::CONFIG;
        $origins_changed = isset($after[$key]) && $after[$key] !== ($before[$key] ?? null);
        $header_key = Runevel_Redirect_Response_Headers::CONFIG;
        $field = Runevel_Redirect_Response_Headers::FIELD;
        $headers_changed = ($before[$header_key] ?? array()) !== ($after[$header_key] ?? array())
            || array_column($before['rules'], $field, 'id') !== array_column($after['rules'], $field, 'id');
        if (!$move_changed && !$origins_changed && !$headers_changed) { return true; }
        $activation = Runevel_Redirect_Apache::active_token();
        $check = Runevel_Redirect_Server_Export::check($before, $activation);
        $format = $check['format'] ?? '';
        if ($format !== '' && !($format === 'apache' && $activation !== null && $check['result'] === 'current')) {
            return Runevel_Redirect_Model::error(match (true) {
                $origins_changed => 'origin_server',
                $move_changed => 'site_move_server',
                default => 'response_headers_server',
            });
        }
        return true;
    }

    public static function pending_preview(string $token)
    {
        $allowed = self::authorize();
        if (is_wp_error($allowed)) {
            return $allowed;
        }
        if (preg_match('/^[a-f0-9]{48}$/D', $token) !== 1) {
            return Runevel_Redirect_Model::error('token', 409);
        }
        $preview = Runevel_Client_Options::get_transient(self::PREVIEW . $token);
        if (!is_array($preview) || ($preview['schema'] ?? '') !== 'navira.redirect-preview.v1'
            || ($preview['blog_id'] ?? null) !== get_current_blog_id()
            || ($preview['actor_id'] ?? null) !== get_current_user_id()
            || ($preview['origin'] ?? '') !== Runevel_Redirect_Model::origin()
            || !is_int($preview['expected_version'] ?? null) || !array_key_exists('before_raw', $preview)
            || ($preview['before_raw'] !== null && !is_string($preview['before_raw']))
            || !is_array($preview['before_config'] ?? null) || !self::valid_config($preview['before_config'])
            || !is_array($preview['after_config'] ?? null) || !is_bool($preview['approved'] ?? null)
            || !self::valid_config($preview['after_config']) || !is_array($preview['traces'] ?? null)
            || !array_is_list($preview['traces']) || count($preview['traces']) > 200
            || ($preview['traces'] === array() && !self::category_only_change($preview['before_config'], $preview['after_config'])
                && !self::settings_only_change($preview['before_config'], $preview['after_config'], Runevel_Redirect_Origins::CONFIG)
                && (RUNEVEL_EDITION !== 'pro' || !self::settings_only_change($preview['before_config'],
                    $preview['after_config'], Runevel_Redirect_Log::CONFIG, 'log_enabled'))
                && (isset($preview['after_config'][Runevel_Redirect_Missing::CONFIG])
                    || !self::settings_only_change($preview['before_config'], $preview['after_config'], Runevel_Redirect_Missing::CONFIG)))
            || !is_string($preview['owner_raw'] ?? null)) {
            return Runevel_Redirect_Model::error('stale', 409);
        }
        if (!self::new_request_roles_available($preview['before_config']['rules'], $preview['after_config']['rules'])) {
            return Runevel_Redirect_Model::error('request_conditions_role_missing');
        }
        if (RUNEVEL_EDITION !== 'pro') {
            foreach (array(Runevel_Redirect_Origins::CONFIG, Runevel_Redirect_Missing::CONFIG, Runevel_Redirect_Log::CONFIG,
                    Runevel_Redirect_Response_Headers::CONFIG) as $key) {
                if (($preview['before_config'][$key] ?? null) !== ($preview['after_config'][$key] ?? null)) {
                    return Runevel_Redirect_Model::error('forbidden', 403);
                }
            }
            $field = Runevel_Redirect_Response_Headers::FIELD;
            $previous = array_column($preview['before_config']['rules'], $field, 'id');
            foreach ($preview['after_config']['rules'] as $rule) {
                if (($rule[$field] ?? null) !== ($previous[$rule['id']] ?? null)) {
                    return Runevel_Redirect_Model::error('forbidden', 403);
                }
            }
        }
        if (array_key_exists('native_import', $preview) && !self::native_import_unchanged($preview['native_import'])) {
            return Runevel_Redirect_Model::error('native_import_changed', 409);
        }
        if (array_key_exists('suggestion_id', $preview)
            && (!is_string($preview['suggestion_id']) || self::current_suggestion($preview['suggestion_id']) === null)) {
            return Runevel_Redirect_Model::error('suggestions', 409);
        }
        $now = time();
        foreach ($preview['traces'] as $row) {
            if (!is_array($row) || !is_string($row['url'] ?? null) || !is_array($row['before'] ?? null)
                || !is_array($row['after'] ?? null)
                || (array_key_exists('at', $row) && !is_int($row['at']))
                || (array_key_exists('signed_in', $row) && !is_bool($row['signed_in']))
                || (array_key_exists('request_profile', $row) && (!is_array($row['request_profile'])
                    || $row['request_profile'] === array()
                    || Runevel_Redirect_Request_Conditions::normalize($row['request_profile']) !== $row['request_profile']))) {
                return Runevel_Redirect_Model::error('stale', 409);
            }
            if (isset($row['at']) && $row['at'] <= $now) {
                return Runevel_Redirect_Model::error('schedule_changed', 409);
            }
        }
        $current = self::read(); $owner = self::owner();
        if (is_wp_error($current) || is_wp_error($owner)) { return is_wp_error($current) ? $current : $owner; }
        $impact_ready = Runevel_Impact::compare($preview['impact'] ?? null,
            Runevel_Impact::redirect(self::config($current, false), $preview['after_config'], $preview['traces'], $current['version'], $owner['_raw']));
        if (is_wp_error($impact_ready)) { return $impact_ready; }
        return array_merge($preview, array('token' => $token));
    }

    public static function approve(string $token, bool $approval)
    {
        $preview = self::pending_preview($token);
        if (is_wp_error($preview)) {
            return $preview;
        }
        if (!$approval) {
            return Runevel_Redirect_Model::error('approval_required');
        }
        $preview['approved'] = true;
        unset($preview['token']);
        return Runevel_Client_Options::set_transient(self::PREVIEW . $token, $preview, 10 * MINUTE_IN_SECONDS)
            ? true : Runevel_Redirect_Model::error('preview_store', 409);
    }

    public static function cancel_preview(string $token)
    {
        $preview = self::pending_preview($token);
        if (is_wp_error($preview)) { return $preview; }
        Runevel_Client_Options::delete_transient(self::PREVIEW . $token);
        return true;
    }

    private static function begin()
    {
        global $wpdb;
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like($wpdb->options)), ARRAY_A);
        return is_array($status) && ($status['Name'] ?? '') === $wpdb->options
            && strtoupper($status['Engine'] ?? '') === 'INNODB' && Runevel_Database::begin_transaction()
            ? true : Runevel_Redirect_Model::error('transaction', 409);
    }

    private static function lock_owner(): ?string
    {
        global $wpdb;
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Serialize the active owner with the exact redirect record and Apache activation. */ $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE", Runevel_Client_Options::name(Runevel_SEO_Owner::OPTION)));
        return is_string($raw) ? $raw : null;
    }

    public static function synchronize_apache(int $version, bool $enable, bool $after_save = false): array|WP_Error
    {
        if (RUNEVEL_EDITION !== 'pro' || !current_user_can('runevel_manage_settings')
            || (!$after_save && !current_user_can('manage_options'))) {
            return Runevel_Redirect_Model::error('forbidden', 403);
        }
        $ready = self::begin();
        if (is_wp_error($ready)) { return $ready; }
        global $wpdb;
        try {
            $owner_raw = self::lock_owner();
            $record = self::locked_record();
            if (is_wp_error($record) || $record['version'] !== $version || $owner_raw === null) {
                return Runevel_Redirect_Model::error('version', 409);
            }
            if ($enable) {
                if (is_wp_error(self::owner())) { return Runevel_Redirect_Model::error('ownership', 409); }
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read and lock the active plugin list through Apache activation so standard deactivation can disarm the latest block. */ $enabled = maybe_unserialize($wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name='active_plugins' FOR UPDATE"));
                if (!is_array($enabled) || !in_array(plugin_basename(RUNEVEL_FILE), $enabled, true)) {
                    return Runevel_Redirect_Model::error('server_sync_unsupported', 409);
                }
            }
            return Runevel_Redirect_Apache::synchronize($record, $enable);
        } finally {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Release locks; this operation never writes the authoritative WordPress records. */ $wpdb->query('ROLLBACK');
        }
    }

    private static function follow_apache(bool $was_active, int $version): ?array
    {
        if (!$was_active || RUNEVEL_EDITION !== 'pro') { return null; }
        $result = self::synchronize_apache($version, true, true);
        return is_wp_error($result) ? array('result' => 'sync_fallback') : $result;
    }

    private static function locked_record()
    {
        global $wpdb;
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE", Runevel_Client_Options::name(self::OPTION)));
        if ($wpdb->last_error !== '') { return new WP_Error('navira_redirect_storage', Runevel_Copy::text('error.read_unavailable'), array('status' => 503, 'field' => 'storage')); }
        return self::read();
    }

    private static function write(array $before, array $record)
    {
        global $wpdb;
        unset($record['_raw']);
        $raw = wp_json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($raw) || strlen($raw) > self::MAX_BYTES) {
            return Runevel_Redirect_Model::error('record_limit', 409);
        }
        $changed = $before['_raw'] === null
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ ? $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no')", Runevel_Client_Options::name(self::OPTION), $raw))
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ : $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND BINARY option_value=BINARY %s",
                $raw, Runevel_Client_Options::name(self::OPTION), $before['_raw']));
        return $changed === 1 ? true : Runevel_Redirect_Model::error('cas', 409);
    }

    private static function invalidate(): void
    {
        wp_cache_delete(Runevel_Client_Options::name(self::OPTION), 'options');
        wp_cache_delete('notoptions', 'options');
    }

    public static function confirm(string $token)
    {
        global $wpdb;
        $preview = self::pending_preview($token);
        if (is_wp_error($preview)) {
            return $preview;
        }
        if (!$preview['approved']) {
            return Runevel_Redirect_Model::error('approval_required');
        }
        $origin_key = Runevel_Redirect_Origins::CONFIG;
        $header_key = Runevel_Redirect_Response_Headers::CONFIG;
        $before_headers = $preview['before_config'][$header_key] ?? array();
        $after_headers = $preview['after_config'][$header_key] ?? array();
        $current = self::read();
        if (is_wp_error($current)) { return $current; }
        $server_ready = self::domain_server_ready($current, $preview['after_config']);
        if (is_wp_error($server_ready)) { return $server_ready; }
        $probe_context = array();
        foreach ($preview['traces'] as $row) {
            $signed_in = $row['signed_in'] ?? false;
            $viewer = (int) $signed_in;
            $probe_context[$viewer] ??= Runevel_Redirect_Probe::context();
            $fresh = Runevel_Redirect_Probe::trace($preview['after_config']['rules'],
                $preview['after_config']['allowlist'], $row['url'], $probe_context[$viewer], $row['at'] ?? null,
                $signed_in, $row['request_profile'] ?? array(), $preview['after_config'][Runevel_Redirect_Missing::CONFIG] ?? array(),
                $after_headers, $after_headers !== $before_headers);
            if (is_wp_error($fresh) || $fresh !== $row['after']) {
                return Runevel_Redirect_Model::error('probe_changed', 409);
            }
        }
        $ready = self::begin();
        if (is_wp_error($ready)) {
            return $ready;
        }
        $committed = false;
        try {
            $owner_raw = self::lock_owner();
            $before = self::locked_record();
            if (!is_string($owner_raw) || !hash_equals($preview['owner_raw'], $owner_raw)
                || is_wp_error(self::owner()) || is_wp_error($before)
                || $before['version'] !== $preview['expected_version'] || $before['_raw'] !== $preview['before_raw']) {
                return Runevel_Redirect_Model::error('stale', 409);
            }
            $impact_ready = Runevel_Impact::compare($preview['impact'],
                Runevel_Impact::redirect(self::config($before, false), $preview['after_config'], $preview['traces'], $before['version'], $owner_raw));
            if (is_wp_error($impact_ready)) { return $impact_ready; }
            if (isset($preview['native_import']) && !self::native_import_unchanged($preview['native_import'], true)) {
                return Runevel_Redirect_Model::error('native_import_changed', 409);
            }
            if (isset($preview['suggestion_id']) && self::current_suggestion($preview['suggestion_id']) === null) {
                return Runevel_Redirect_Model::error('suggestions', 409);
            }
            $after = $preview['after_config'];
            $now = time();
            foreach ($preview['traces'] as $row) {
                if (isset($row['at']) && $row['at'] <= $now) {
                    return Runevel_Redirect_Model::error('schedule_changed', 409);
                }
            }
            if ($before['version'] === PHP_INT_MAX) {
                return Runevel_Redirect_Model::error('version_limit', 409);
            }
            if (!self::valid_config($after)) {
                return Runevel_Redirect_Model::error('candidate', 409);
            }
            if ($after === self::config($before, false)) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if ($wpdb->query('COMMIT') === false) {
                    return Runevel_Redirect_Model::error('commit', 409);
                }
                $committed = true;
                Runevel_Client_Options::delete_transient(self::PREVIEW . $token);
                return array('version' => $before['version'], 'batch_id' => $before['last_batch'], 'state' => 'unchanged');
            }
            $batch_id = bin2hex(random_bytes(24));
            $version = $before['version'] + 1;
            $after = self::with_rule_creation($before, $after, $version, $now, RUNEVEL_EDITION === 'pro');
            $record = array_merge($before, $after, array('version' => $version, 'last_batch' => $batch_id));
            if (!isset($after['trash'])) { unset($record['trash']); }
            if (!isset($after['categories'])) { unset($record['categories']); }
            if (!isset($after[$origin_key])) { unset($record[$origin_key]); }
            $missing_key = Runevel_Redirect_Missing::CONFIG;
            if (!isset($after[$missing_key])) { unset($record[$missing_key]); }
            if (!isset($after[Runevel_Redirect_Log::CONFIG])) { unset($record[Runevel_Redirect_Log::CONFIG]); }
            if (!isset($after[$header_key])) { unset($record[$header_key]); }
            if (!isset($after['rule_creation'])) { unset($record['rule_creation']); }
            $record['history'][] = array('id' => $batch_id, 'state' => 'applied', 'actor_id' => get_current_user_id(),
                'created_at' => gmdate('c', $now), 'before_config' => self::config($before), 'after_version' => $record['version'],
                'after_config_sha256' => hash('sha256', wp_json_encode($after)), 'owner_sha256' => hash('sha256', $owner_raw));
            $record['history'] = array_slice($record['history'], -self::HISTORY);
            $apache = Runevel_Redirect_Apache::disarm();
            if (is_wp_error($apache)) { return $apache; }
            $written = self::write($before, $record);
            if (is_wp_error($written)) {
                return $written;
            }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if ($wpdb->query('COMMIT') === false) {
                return Runevel_Redirect_Model::error('commit', 409);
            }
            $committed = true;
            Runevel_Client_Options::delete_transient(self::PREVIEW . $token);
            self::invalidate();
            if (!self::category_only_change(self::config($before), $after)) {
                Runevel_SEO_Metadata::page_cache_site_changed();
            }
            return array('version' => $record['version'], 'batch_id' => $batch_id, 'state' => 'applied',
                'server_check' => self::follow_apache($apache, $record['version']));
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
        if (preg_match('/^[a-f0-9]{48}$/D', $batch_id) !== 1) {
            return Runevel_Redirect_Model::error('batch');
        }
        $ready = self::begin();
        if (is_wp_error($ready)) {
            return $ready;
        }
        $committed = false;
        try {
            $owner_raw = self::lock_owner();
            $record = self::locked_record();
            if (!is_string($owner_raw) || is_wp_error(self::owner()) || is_wp_error($record)
                || $record['version'] !== $version || $record['last_batch'] !== $batch_id) {
                return Runevel_Redirect_Model::error('rollback_conflict', 409);
            }
            $index = count($record['history']) - 1;
            if ($version === PHP_INT_MAX) {
                return Runevel_Redirect_Model::error('version_limit', 409);
            }
            $batch = $record['history'][$index] ?? null;
            if (!is_array($batch) || ($batch['id'] ?? '') !== $batch_id || ($batch['state'] ?? '') !== 'applied'
                || ($batch['after_version'] ?? null) !== $version
                || ($batch['owner_sha256'] ?? '') !== hash('sha256', $owner_raw)
                || ($batch['after_config_sha256'] ?? '') !== hash('sha256', wp_json_encode(self::config($record)))
                || !is_array($batch['before_config'] ?? null)) {
                return Runevel_Redirect_Model::error('rollback_conflict', 409);
            }
            $before_config = $batch['before_config'];
            if (!self::valid_config($before_config)) {
                return Runevel_Redirect_Model::error('rollback_conflict', 409);
            }
            $next = array_merge($record, $before_config, array('version' => $version + 1, 'last_batch' => null));
            if (!isset($before_config['trash'])) { unset($next['trash']); }
            if (!isset($before_config['categories'])) { unset($next['categories']); }
            $origin_key = Runevel_Redirect_Origins::CONFIG;
            if (!isset($before_config[$origin_key])) { unset($next[$origin_key]); }
            $missing_key = Runevel_Redirect_Missing::CONFIG;
            if (!isset($before_config[$missing_key])) { unset($next[$missing_key]); }
            if (!isset($before_config[Runevel_Redirect_Log::CONFIG])) { unset($next[Runevel_Redirect_Log::CONFIG]); }
            $header_key = Runevel_Redirect_Response_Headers::CONFIG;
            if (!isset($before_config[$header_key])) { unset($next[$header_key]); }
            if (!isset($before_config['rule_creation'])) { unset($next['rule_creation']); }
            $next['history'][$index]['state'] = 'rolled_back';
            $next['history'][$index]['rolled_back_at'] = gmdate('c');
            $apache = Runevel_Redirect_Apache::disarm();
            if (is_wp_error($apache)) { return $apache; }
            $written = self::write($record, $next);
            if (is_wp_error($written)) {
                return $written;
            }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if ($wpdb->query('COMMIT') === false) {
                return Runevel_Redirect_Model::error('commit', 409);
            }
            $committed = true;
            self::invalidate();
            if (!self::category_only_change(self::config($record), $before_config)) {
                Runevel_SEO_Metadata::page_cache_site_changed();
            }
            return array('version' => $next['version'], 'state' => 'rolled_back',
                'server_check' => self::follow_apache($apache, $next['version']));
        } finally {
            if (!$committed) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
            }
        }
    }
}
