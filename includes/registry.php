<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class Runevel_Native_Registry_Adapter
{
    public const LIMIT = 200;

    /** @return array<int,string> */
    public static function sources(): array
    {
        return Runevel_Site::registry_sources();
    }

    /** @return array{rows:array<int,array<string,mixed>>,next_cursor:string,done:bool} */
    public function fetch(string $source, string $cursor, int $limit = self::LIMIT): array
    {
        if (!in_array($source, self::sources(), true) || $limit < 1 || $limit > self::LIMIT) {
            throw new InvalidArgumentException('registry_source');
        }
        if ($source === 'home') {
            return array(
                'rows' => $cursor === '' ? array($this->home_entry()) : array(),
                'next_cursor' => '1',
                'done' => true,
            );
        }
        if (Runevel_Site::post_type_for_source($source) !== null) {
            return $this->fetch_posts($source, $cursor, $limit);
        }
        return $this->fetch_virtual($source, $cursor, $limit);
    }

    /** @return array{rows:array<int,array<string,mixed>>,next_cursor:string,done:bool} */
    private function fetch_posts(string $source, string $cursor, int $limit): array
    {
        global $wpdb;
        $post_type = Runevel_Site::post_type_for_source($source);
        if ($post_type === null) {
            throw new InvalidArgumentException('registry_source');
        }
        $after_id = ctype_digit($cursor) ? $cursor : '0';
        if (Runevel_Database::is_sqlite()) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Preserve the raw native numeric keyset while reading the current bounded registry scan. */ $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT ID,post_type,post_status,post_title,post_name,post_content,post_excerpt,post_password,post_modified_gmt FROM {$wpdb->posts} WHERE post_type=%s AND post_status='publish' AND ID>CAST(%s AS SIGNED) ORDER BY ID ASC LIMIT %d",
                $post_type, $after_id, $limit + 1
            ));
        } else {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Preserve the raw native numeric keyset while reading the current bounded registry scan. */ $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT ID,post_type,post_status,post_title,post_name,post_content,post_excerpt,post_password,post_modified_gmt FROM {$wpdb->posts} WHERE post_type=%s AND post_status='publish' AND ID>CAST(%s AS DECIMAL(65,0)) ORDER BY ID ASC LIMIT %d",
                $post_type, $after_id, $limit + 1
            ));
        }
        if ($wpdb->last_error !== '' || !is_array($rows)) {
            throw new RuntimeException('registry_posts_read_failed');
        }
        $done = count($rows) <= $limit;
        $rows = array_slice($rows, 0, $limit);
        $entries = array();
        foreach ($rows as $post) {
            if (!$post instanceof WP_Post && !is_object($post)) {
                continue;
            }
            $raw_id = (string) ($post->ID ?? '');
            $maximum = (string) PHP_INT_MAX;
            if (preg_match('/^[1-9][0-9]*$/D', $raw_id) !== 1 || strlen($raw_id) > strlen($maximum)
                || (strlen($raw_id) === strlen($maximum) && strcmp($raw_id, $maximum) > 0)) {
                continue;
            }
            $entry = $this->post_entry($source, $post);
            if ($entry !== null) {
                $entries[] = $entry;
            }
        }
        $next = empty($rows) ? $after_id : (string) end($rows)->ID;
        return array('rows' => $entries, 'next_cursor' => $next, 'done' => $done);
    }

    /** @return array{rows:array<int,array<string,mixed>>,next_cursor:string,done:bool} */
    private function fetch_virtual(string $source, string $cursor, int $limit): array
    {
        $entries = $this->virtual_entries($source);
        $entries = apply_filters('navira_registry_virtual_entries', $entries, $source);
        $keyed = array();
        foreach (is_array($entries) ? $entries : array() as $entry) {
            if (!is_array($entry) || empty($entry['canonical_url'])) {
                continue;
            }
            $key = isset($entry['_cursor_key']) ? (string) $entry['_cursor_key'] : (string) $entry['canonical_url'];
            if ($key !== '' && ($cursor === '' || strcmp($key, $cursor) > 0)) {
                $keyed[$key] = $entry;
            }
        }
        ksort($keyed, SORT_STRING);
        $slice = array_slice($keyed, 0, $limit + 1, true);
        $done = count($slice) <= $limit;
        if (!$done) {
            array_pop($slice);
        }
        $next = empty($slice) ? $cursor : (string) array_key_last($slice);
        $rows = array_values($slice);
        foreach ($rows as &$row) {
            unset($row['_cursor_key']);
        }
        unset($row);
        return array('rows' => $rows, 'next_cursor' => $next, 'done' => $done);
    }

    /** @return array<string,mixed> */
    private function home_entry(): array
    {
        return $this->entry(Runevel_Site::site_url(), 'home', null, 'publish', true, null, get_bloginfo('name') ?: Runevel_Copy::text('screen.overview.title'), true, array(), array());
    }

    /** @return array<string,mixed>|null */
    private function post_entry(string $source, object $post): ?array
    {
        $id = (int) $post->ID;
        $eligible = (string) $post->post_status === 'publish' && (string) $post->post_password === '';
        $protected = false;
        $topics = array();
        $quality = array();
        $kind = Runevel_Site::registry_kind_for_source($source);
        $url = (string) get_permalink($id);
        if ((int) get_option('page_on_front') === $id) {
            $url = Runevel_Site::site_url();
            $protected = true;
        } elseif ($post->post_type === 'post') {
            $topics = wp_get_post_terms($id, 'category', array('fields' => 'slugs'));
            $topics = is_wp_error($topics) ? array() : array_values(array_map('sanitize_key', $topics));
        }
        $url = Runevel_Site::canonical_url($url);
        if ($url === '') {
            $quality[] = 'invalid_native_route';
            return null;
        }
        $changed = (string) $post->post_modified_gmt;
        $changed = $changed !== '' && $changed !== '0000-00-00 00:00:00' ? str_replace(' ', 'T', $changed) . 'Z' : null;
        $entry = $this->entry($url, $kind, $id, 'publish', $eligible, $changed, (string) $post->post_title, $protected, $topics, $quality);
        return apply_filters('navira_registry_post_entry', $entry, $post, $source);
    }

    /** @return array<int,array<string,mixed>> */
    private function virtual_entries(string $source): array
    {
        if ($source === 'categories') {
            return $this->category_entries();
        }
        return array();
    }

    /** @return array<int,array<string,mixed>> */
    private function category_entries(): array
    {
        global $wpdb;
        $entries = array();
        // A failed term query must not become a cached empty reconciliation snapshot.
        $wpdb->last_error = '';
        $terms = get_terms(array('taxonomy' => 'category', 'hide_empty' => false, 'cache_results' => false));
        if (is_wp_error($terms) || $wpdb->last_error !== '' || !is_array($terms)) {
            throw new RuntimeException('registry_terms_read_failed');
        }
        foreach ($terms as $term) {
            if (!$term instanceof WP_Term) {
                continue;
            }
            $url = get_term_link($term);
            if (is_wp_error($url)) {
                throw new RuntimeException('registry_term_link_failed');
            }
            $url = Runevel_Site::canonical_url((string) $url);
            if ($url === '') {
                continue;
            }
            $entry = $this->entry($url, 'category', (int) $term->term_id, 'publish', true, null, (string) $term->name, false, array((string) $term->slug), array());
            $entry['_cursor_key'] = 'category:' . (int) $term->term_id;
            $entries[] = $entry;
        }
        return $entries;
    }

    /** @param array<int,string> $topics @param array<int,string> $quality @return array<string,mixed> */
    private function entry(string $url, string $kind, ?int $object_id, string $state, bool $eligible, ?string $changed, string $title, bool $protected, array $topics, array $quality): array
    {
        return array(
            'canonical_url' => $this->production_url($url),
            'kind' => $kind,
            'object_id_or_null' => $object_id,
            'published_state' => $state,
            'eligible' => $eligible,
            'indexable' => $eligible,
            'last_content_change_or_null' => $changed,
            'title' => $title,
            'manually_overridden' => false,
            'protected' => $protected,
            'active_topics' => array_values(array_unique(array_map('strval', $topics))),
            'known_data_quality' => array_values(array_unique(array_map('strval', $quality))),
        );
    }

    private function production_url(string $url): string
    {
        $canonical = Runevel_Site::canonical_url($url);
        if ($canonical !== '') {
            return $canonical;
        }
        return '';
    }
}

final class Runevel_Registry
{
    public const PAGE_SIZE = 50;
    /** A saved scan remains an untrusted typed state, not a truthy completion flag. */
    public static function valid_scan_state($state): bool
    {
        $fields = array('schema', 'scan_id', 'source_index', 'source_cursor', 'counts_by_type',
            'seen_hashes', 'complete', 'started_at', 'completed_at');
        $sources = Runevel_Native_Registry_Adapter::sources();
        if (!is_array($state) || count($state) !== count($fields)
            || array_diff(array_keys($state), $fields)
            || $state['schema'] !== 'navira.registry_scan.v1'
            || !is_string($state['scan_id']) || preg_match('/^[a-f0-9]{64}$/D', $state['scan_id']) !== 1
            || !is_int($state['source_index']) || $state['source_index'] < 0 || $state['source_index'] > count($sources)
            || !is_string($state['source_cursor']) || preg_match('//u', $state['source_cursor']) !== 1
            || preg_match('/[\\x00-\\x1f\\x7f]/', $state['source_cursor']) === 1
            || !is_bool($state['complete']) || $state['complete'] !== ($state['source_index'] === count($sources))
            || ($state['complete'] && $state['source_cursor'] !== '')
            || !is_array($state['counts_by_type']) || !is_array($state['seen_hashes'])
            || !array_is_list($state['seen_hashes']) || !is_string($state['started_at'])
            || ($state['complete'] ? !is_string($state['completed_at']) : $state['completed_at'] !== null)) { return false; }
        foreach ($state['counts_by_type'] as $source => $count) {
            if (!in_array($source, $sources, true) || !is_int($count) || $count < 0) { return false; }
        }
        $seen = array();
        foreach ($state['seen_hashes'] as $hash) {
            if (!is_string($hash) || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1 || isset($seen[$hash])) { return false; }
            $seen[$hash] = true;
        }
        foreach (array('started_at', 'completed_at') as $field) {
            if ($state[$field] === null) { continue; }
            if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $state[$field]) !== 1) { return false; }
            $time = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $state[$field], new DateTimeZone('UTC'));
            if (!$time || $time->format('Y-m-d H:i:s') !== $state[$field]) { return false; }
        }
        return true;
    }

    /** Validate only data, preserving JSON extension fields supplied by adapters. */
    private static function valid_entry($entry, bool $stored = false): bool
    {
        $required = array('canonical_url', 'kind', 'object_id_or_null', 'published_state', 'eligible',
            'last_content_change_or_null', 'title', 'manually_overridden', 'protected', 'active_topics', 'known_data_quality', 'indexable');
        if ($stored) { $required = array_merge($required, array('first_seen_at', 'last_seen_at', '_scan_id', '_source_priority')); }
        if (!is_array($entry) || array_diff($required, array_keys($entry))) { return false; }
        $finite = static function ($value, int $depth = 0) use (&$finite): bool {
            if ($depth > 512) { return false; }
            if (is_array($value)) {
                foreach ($value as $key => $child) {
                    if ((is_string($key) && preg_match('//u', $key) !== 1) || !$finite($child, $depth + 1)) { return false; }
                }
                return true;
            }
            return $value === null || is_bool($value) || is_int($value)
                || (is_float($value) && is_finite($value)) || (is_string($value) && preg_match('//u', $value) === 1);
        };
        if (!$finite($entry) || !is_string($entry['kind']) || !in_array($entry['kind'], Runevel_Site::registry_kinds(), true)
            || !in_array($entry['published_state'], array('publish', 'gone'), true)
            || ($entry['object_id_or_null'] !== null && (!is_int($entry['object_id_or_null']) || $entry['object_id_or_null'] < 0))
            || !is_string($entry['title']) || mb_strlen($entry['title'], 'UTF-8') > 500) { return false; }
        try { Runevel_Data_Contract::validate_url($entry['canonical_url']); } catch (Throwable $exception) { return false; }
        foreach (array('eligible', 'indexable', 'manually_overridden', 'protected') as $field) {
            if (!is_bool($entry[$field])) { return false; }
        }
        foreach (array('active_topics', 'known_data_quality') as $field) {
            if (!is_array($entry[$field]) || !array_is_list($entry[$field])) { return false; }
            foreach ($entry[$field] as $value) { if (!is_string($value)) { return false; } }
        }
        if ($entry['last_content_change_or_null'] !== null && !self::valid_entry_date($entry['last_content_change_or_null'], true)) { return false; }
        foreach (array('archive', 'filter_combination') as $field) {
            if (array_key_exists($field, $entry) && !is_bool($entry[$field])) { return false; }
        }
        foreach (array('locale', 'semantic_scope', 'intent') as $field) {
            if (array_key_exists($field, $entry) && !is_string($entry[$field])) { return false; }
        }
        if (isset($entry['meta_noindex']) && !is_bool($entry['meta_noindex'])) { return false; }
        if (isset($entry['redirect_target']) && !is_string($entry['redirect_target'])) { return false; }
        if ($stored && (!self::valid_entry_date($entry['first_seen_at']) || !self::valid_entry_date($entry['last_seen_at'])
            || !is_string($entry['_scan_id']) || preg_match('/^[a-f0-9]{64}$/D', $entry['_scan_id']) !== 1
            || !is_int($entry['_source_priority']) || $entry['_source_priority'] < 0)) { return false; }
        return true;
    }

    private static function valid_entry_date($value, bool $iso = false): bool
    {
        if (!is_string($value) || preg_match($iso ? '/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/D'
            : '/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $value) !== 1) { return false; }
        $format = $iso ? 'Y-m-d\\TH:i:s\\Z' : 'Y-m-d H:i:s';
        $date = DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone('UTC'));
        return $date && $date->format($format) === $value;
    }

    private static function column_integer($value, int $minimum, int $maximum = PHP_INT_MAX): ?int
    {
        if ((!is_int($value) && !is_string($value)) || preg_match('/^(0|[1-9][0-9]*)$/D', (string) $value) !== 1) { return null; }
        $digits = (string) $value; $limit = (string) $maximum;
        if (strlen($digits) > strlen($limit) || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)) { return null; }
        $integer = (int) $digits;
        return $integer >= $minimum ? $integer : null;
    }

    /** The typed payload is returned only when it matches its physical row. */
    private static function decode_row(array $row): ?array
    {
        if (!is_string($row['payload'] ?? null)) { return null; }
        $payload = json_decode($row['payload'], true);
        if (!self::valid_entry($payload, true) || !is_string($row['url'] ?? null) || !is_string($row['url_hash'] ?? null)
            || !hash_equals(hash('sha256', $row['url']), $row['url_hash']) || $payload['canonical_url'] !== $row['url']
            || ($row['kind'] ?? null) !== $payload['kind'] || !array_key_exists('object_id', $row)
            || self::column_integer($row['revision'] ?? null, 1, PHP_INT_MAX - 1) === null
            || !self::valid_entry_date($row['observed_at'] ?? null)) { return null; }
        if ($row['object_id'] === null) {
            if ($payload['object_id_or_null'] !== null) { return null; }
        } else {
            $id = self::column_integer($row['object_id'], 0);
            if ($id === null || $id !== $payload['object_id_or_null']) { return null; }
        }
        $row['payload'] = $payload;
        return $row;
    }

    /** Occupancy does not depend on whether a stored payload is currently readable. */
    public static function has_url(string $canonical_url): bool
    {
        global $wpdb;
        try { Runevel_Data_Contract::validate_url($canonical_url); } catch (Throwable $exception) { return false; }
        $table = Runevel_Storage::table_names()['registry'];
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Current URL occupancy must include unreadable owned rows so a corrupt payload cannot authorize a conflicting new target. */ $hash = $wpdb->get_var($wpdb->prepare('SELECT url_hash FROM %i WHERE url_hash=%s', $table, hash('sha256', $canonical_url)));
        return $wpdb->last_error !== '' || $hash !== null;
    }

    /** @return array<string,mixed> */
    public static function inventory(): array
    {
        global $wpdb;
        $tables = Runevel_Storage::table_names();
        $rows = array();
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Intentional current registry/keyset snapshot for scan completeness, revision/digest and reconciliation; cached entity results do not preserve this raw bounded scan/custom-index contract. */ $raw = $wpdb->get_results($wpdb->prepare('SELECT url_hash,url,kind,object_id,payload,revision,observed_at FROM %i ORDER BY url ASC', $tables['registry']), ARRAY_A);
        $read_available = is_array($raw) && $wpdb->last_error === '';
        foreach (is_array($raw) ? $raw : array() as $row) {
            $decoded = self::decode_row($row);
            if ($decoded === null) { $read_available = false; continue; }
            $rows[] = $decoded;
        }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Intentional current registry/keyset snapshot for scan completeness, revision/digest and reconciliation; cached entity results do not preserve this raw bounded scan/custom-index contract. */ $latest = $wpdb->get_row($wpdb->prepare('SELECT object_key,payload FROM %i WHERE action=%s ORDER BY id DESC LIMIT 1', $tables['audit'], 'registry_scan'), ARRAY_A);
        if ($wpdb->last_error !== '') { $read_available = false; }
        $scan = null;
        if (is_array($latest)) {
            try {
                $scan = json_decode((string) $latest['payload'], true, 512, JSON_THROW_ON_ERROR);
                Runevel_Data_Contract::canonical_json($scan);
            } catch (JsonException $exception) { $scan = null; }
            if (!self::valid_scan_state($scan) || ($latest['object_key'] ?? null) !== 'registry:' . ($scan['scan_id'] ?? '')) {
                $scan = null;
                $read_available = false;
            }
        }
        $complete = $read_available && is_array($scan) && $scan['complete'] === true;
        $projection = array_map(static fn(array $row): array => array(
            'url' => (string) $row['url'],
            'kind' => (string) $row['kind'],
            'revision' => (int) $row['revision'],
            'payload' => (array) $row['payload'],
        ), $rows);
        return array(
            'complete' => $complete,
            'read_available' => $read_available,
            'scan' => is_array($scan) ? $scan : array(),
            'rows' => $rows,
            'digest' => hash('sha256', Runevel_Data_Contract::canonical_json($projection)),
            'count' => count($rows),
        );
    }

    /** @return array<string,mixed>|WP_Error */
    public static function start(int $actor_id)
    {
        $scan_id = hash('sha256', wp_generate_uuid4() . "\0" . microtime(true));
        $state = array(
            'schema' => 'navira.registry_scan.v1',
            'scan_id' => $scan_id,
            'source_index' => 0,
            'source_cursor' => '',
            'counts_by_type' => array(),
            'seen_hashes' => array(),
            'complete' => false,
            'started_at' => current_time('mysql', true),
            'completed_at' => null,
        );
        $result = Runevel_Storage::transaction(static function () use ($state, $actor_id) {
            $audit = Runevel_Audit::append('registry_scan', 'registry:' . $state['scan_id'], $state, $actor_id);
            return is_wp_error($audit) ? $audit : $state;
        });
        return $result;
    }

    /** @return array<string,mixed>|WP_Error */
    public static function step(string $scan_id, int $actor_id, ?Runevel_Native_Registry_Adapter $adapter = null)
    {
        if (preg_match('/^[a-f0-9]{64}$/', $scan_id) !== 1) {
            return new WP_Error('navira_registry_scan', Runevel_Copy::text('error.not_found'));
        }
        global $wpdb;
        $latest = Runevel_Audit::latest('registry_scan', 'registry:' . $scan_id);
        if ($wpdb->last_error !== '') { return new WP_Error('navira_audit_read', Runevel_Copy::text('error.read_unavailable'), array('status' => 503)); }
        if ($latest === null || !is_array($latest['payload'] ?? null)) {
            return new WP_Error('navira_registry_scan', Runevel_Copy::text('error.not_found'));
        }
        $state = $latest['payload'];
        if (!self::valid_scan_state($state) || $state['scan_id'] !== $scan_id) {
            return new WP_Error('navira_registry_state', Runevel_Copy::text('error.read_unavailable'));
        }
        if ($state['complete'] === true) {
            return $state;
        }
        $sources = Runevel_Native_Registry_Adapter::sources();
        $source_index = (int) ($state['source_index'] ?? 0);
        if (!isset($sources[$source_index])) {
            return new WP_Error('navira_registry_state', Runevel_Copy::text('error.unknown'));
        }
        $source = $sources[$source_index];
        $adapter = $adapter ?? new Runevel_Native_Registry_Adapter();
        try {
            $batch = $adapter->fetch($source, (string) ($state['source_cursor'] ?? ''), Runevel_Native_Registry_Adapter::LIMIT);
        } catch (Throwable $exception) {
            return new WP_Error('navira_registry_source', Runevel_Copy::text('error.unknown'));
        }
        return Runevel_Storage::transaction(static function () use ($state, $batch, $source, $source_index, $sources, $scan_id, $actor_id) {
            $seen = array_fill_keys(array_values(array_map('strval', (array) ($state['seen_hashes'] ?? array()))), true);
            $processed = 0;
            foreach ($batch['rows'] as $entry) {
                $normalized = self::normalize_entry($entry);
                if (is_wp_error($normalized)) {
                    return $normalized;
                }
                $hash = hash('sha256', $normalized['canonical_url']);
                $stored = self::upsert($normalized, $scan_id, Runevel_Site::registry_source_priority($source));
                if (is_wp_error($stored)) {
                    return $stored;
                }
                $seen[$hash] = true;
                ++$processed;
            }
            $counts = is_array($state['counts_by_type'] ?? null) ? $state['counts_by_type'] : array();
            $counts[$source] = (int) ($counts[$source] ?? 0) + $processed;
            $next_index = $source_index;
            $next_cursor = (string) $batch['next_cursor'];
            if (!empty($batch['done'])) {
                ++$next_index;
                $next_cursor = '';
            }
            $complete = $next_index >= count($sources);
            if ($complete) {
                $reconciled = self::reconcile_gone(array_keys($seen));
                if (is_wp_error($reconciled)) {
                    return $reconciled;
                }
            }
            $next = array(
                'schema' => 'navira.registry_scan.v1',
                'scan_id' => $scan_id,
                'source_index' => $next_index,
                'source_cursor' => $next_cursor,
                'counts_by_type' => $counts,
                'seen_hashes' => array_keys($seen),
                'complete' => $complete,
                'started_at' => (string) $state['started_at'],
                'completed_at' => $complete ? current_time('mysql', true) : null,
            );
            $audit = Runevel_Audit::append('registry_scan', 'registry:' . $scan_id, $next, $actor_id);
            return is_wp_error($audit) ? $audit : $next;
        });
    }

    /** @param array<string,mixed> $entry @return array<string,mixed>|WP_Error */
    private static function normalize_entry(array $entry)
    {
        $required = array('canonical_url', 'kind', 'object_id_or_null', 'published_state', 'eligible', 'last_content_change_or_null', 'title', 'manually_overridden', 'protected', 'active_topics', 'known_data_quality');
        foreach ($required as $key) {
            if (!array_key_exists($key, $entry)) {
                return new WP_Error('navira_registry_entry', Runevel_Copy::text('error.incomplete'));
            }
        }
        try {
            Runevel_Data_Contract::validate_url($entry['canonical_url']);
        } catch (Throwable $exception) {
            return new WP_Error('navira_registry_url', Runevel_Copy::text('error.invalid_url'));
        }
        if (!in_array($entry['kind'], Runevel_Site::registry_kinds(), true)
            || !in_array($entry['published_state'], array('publish', 'gone'), true)
            || !is_bool($entry['eligible']) || !is_bool($entry['manually_overridden']) || !is_bool($entry['protected'])
            || (!is_int($entry['object_id_or_null']) && $entry['object_id_or_null'] !== null)
            || !is_string($entry['title']) || mb_strlen($entry['title'], 'UTF-8') > 500
            || !is_array($entry['active_topics']) || !is_array($entry['known_data_quality'])) {
            return new WP_Error('navira_registry_entry', Runevel_Copy::text('error.schema'));
        }
        if (!array_key_exists('indexable', $entry)) { $entry['indexable'] = $entry['eligible']; }
        return self::valid_entry($entry) ? $entry : new WP_Error('navira_registry_entry', Runevel_Copy::text('error.schema'));
    }

    /** @param array<string,mixed> $entry @return array<string,mixed>|WP_Error */
    private static function upsert(array $entry, string $scan_id, int $priority)
    {
        global $wpdb;
        $table = Runevel_Storage::table_names()['registry'];
        $hash = hash('sha256', $entry['canonical_url']);
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Intentional current registry/keyset snapshot for scan completeness, revision/digest and reconciliation; cached entity results do not preserve this raw bounded scan/custom-index contract. */ $existing = $wpdb->get_row($wpdb->prepare('SELECT url_hash,url,kind,object_id,payload,revision,observed_at FROM %i WHERE url_hash=%s FOR UPDATE', $table, $hash), ARRAY_A);
        if ($wpdb->last_error !== '') { return new WP_Error('navira_registry_read', Runevel_Copy::text('error.read_unavailable'), array('status' => 503)); }
        $now = current_time('mysql', true);
        $revision = 1;
        $first_seen = $now;
        $old_payload = array();
        if (is_array($existing)) {
            $decoded = self::decode_row($existing);
            if ($decoded === null) { return new WP_Error('navira_registry_entry', Runevel_Copy::text('error.read_unavailable')); }
            $old_payload = $decoded['payload'];
            if (($old_payload['_scan_id'] ?? '') === $scan_id && (int) ($old_payload['_source_priority'] ?? 0) > $priority) {
                return array('url_hash' => $hash, 'skipped_lower_priority' => true);
            }
            $revision = max(1, (int) $existing['revision']);
            $first_seen = (string) ($old_payload['first_seen_at'] ?? $now);
            $entry['manually_overridden'] = $old_payload['manually_overridden'] === true || $entry['manually_overridden'];
            $entry['protected'] = $old_payload['protected'] === true || $entry['protected'];
        }
        $payload = $entry;
        $payload['first_seen_at'] = $first_seen;
        $payload['last_seen_at'] = $now;
        $payload['_scan_id'] = $scan_id;
        $payload['_source_priority'] = $priority;
        $old_comparable = $old_payload;
        $new_comparable = $payload;
        foreach (array('last_seen_at', '_scan_id') as $volatile) {
            unset($old_comparable[$volatile], $new_comparable[$volatile]);
        }
        if (is_array($existing) && Runevel_Data_Contract::canonical_json($old_comparable) !== Runevel_Data_Contract::canonical_json($new_comparable)) {
            ++$revision;
        }
        $json = Runevel_Data_Contract::canonical_json($payload);
        if (is_array($existing)) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Intentional current registry/keyset snapshot for scan completeness, revision/digest and reconciliation; cached entity results do not preserve this raw bounded scan/custom-index contract. */ $updated = $wpdb->update($table, array('url' => $entry['canonical_url'], 'kind' => $entry['kind'], 'object_id' => $entry['object_id_or_null'], 'payload' => $json, 'revision' => $revision, 'observed_at' => $now), array('url_hash' => $hash), array('%s', '%s', '%d', '%s', '%d', '%s'), array('%s'));
            if ($updated === false) {
                return new WP_Error('navira_registry_storage', Runevel_Copy::text('error.unknown'));
            }
        } else {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Intentional current registry/keyset snapshot for scan completeness, revision/digest and reconciliation; cached entity results do not preserve this raw bounded scan/custom-index contract. */ $inserted = $wpdb->insert($table, array('url_hash' => $hash, 'url' => $entry['canonical_url'], 'kind' => $entry['kind'], 'object_id' => $entry['object_id_or_null'], 'payload' => $json, 'revision' => $revision, 'observed_at' => $now), array('%s', '%s', '%s', '%d', '%s', '%d', '%s'));
            if ($inserted !== 1) {
                return new WP_Error('navira_registry_storage', Runevel_Copy::text('error.unknown'));
            }
        }
        return array('url_hash' => $hash, 'revision' => $revision);
    }

    /** @param array<int,string> $seen_hashes @return array<string,int>|WP_Error */
    private static function reconcile_gone(array $seen_hashes)
    {
        global $wpdb;
        $table = Runevel_Storage::table_names()['registry'];
        $seen = array_fill_keys($seen_hashes, true);
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Intentional current registry/keyset snapshot for scan completeness, revision/digest and reconciliation; cached entity results do not preserve this raw bounded scan/custom-index contract. */ $rows = $wpdb->get_results($wpdb->prepare('SELECT url_hash,url,kind,object_id,payload,revision,observed_at FROM %i', $table), ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error !== '') { return new WP_Error('navira_registry_reconcile', Runevel_Copy::text('error.read_unavailable')); }
        $validated = array();
        foreach ($rows as $row) {
            $decoded = self::decode_row($row);
            if ($decoded === null) { return new WP_Error('navira_registry_entry', Runevel_Copy::text('error.read_unavailable')); }
            $validated[] = $decoded;
        }
        $gone = 0;
        foreach ($validated as $row) {
            if (isset($seen[$row['url_hash']])) {
                continue;
            }
            $payload = $row['payload'];
            if ($payload['published_state'] === 'gone') {
                continue;
            }
            $payload['published_state'] = 'gone';
            $payload['eligible'] = false;
            $payload['indexable'] = false;
            $quality = array_values(array_unique(array_merge((array) ($payload['known_data_quality'] ?? array()), array('gone_after_complete_scan'))));
            $payload['known_data_quality'] = $quality;
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Intentional current registry/keyset snapshot for scan completeness, revision/digest and reconciliation; cached entity results do not preserve this raw bounded scan/custom-index contract. */ $updated = $wpdb->update($table, array('payload' => Runevel_Data_Contract::canonical_json($payload), 'revision' => (int) $row['revision'] + 1, 'observed_at' => current_time('mysql', true)), array('url_hash' => $row['url_hash']), array('%s', '%d', '%s'), array('%s'));
            if ($updated === false) {
                return new WP_Error('navira_registry_reconcile', Runevel_Copy::text('error.unknown'));
            }
            ++$gone;
        }
        return array('gone' => $gone);
    }

    /** @return array{rows:array<int,array<string,mixed>>,page:int,pages:int,total:int,counts_by_type:array<string,int>} */
    public static function page(int $page = 1): array
    {
        global $wpdb;
        $table = Runevel_Storage::table_names()['registry'];
        $page = max(1, $page);
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Intentional current registry/keyset snapshot for scan completeness, revision/digest and reconciliation; cached entity results do not preserve this raw bounded scan/custom-index contract. */ $total = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table));
        $pages = max(1, intdiv($total, self::PAGE_SIZE) + ($total % self::PAGE_SIZE === 0 ? 0 : 1));
        $raw = array();
        $read_available = $wpdb->last_error === '';
        if ($page <= $pages) {
            $offset = ($page - 1) * self::PAGE_SIZE;
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Intentional current registry/keyset snapshot for scan completeness, revision/digest and reconciliation; cached entity results do not preserve this raw bounded scan/custom-index contract. */ $raw = $wpdb->get_results($wpdb->prepare('SELECT url_hash,url,kind,object_id,payload,revision,observed_at FROM %i ORDER BY kind ASC,url ASC LIMIT %d OFFSET %d', $table, self::PAGE_SIZE, $offset), ARRAY_A);
        }
        $rows = array();
        $read_available = $read_available && is_array($raw) && $wpdb->last_error === '';
        foreach (is_array($raw) ? $raw : array() as $row) {
            $decoded = self::decode_row($row);
            if ($decoded === null) { $read_available = false; continue; }
            $rows[] = $decoded;
        }
        $counts = array();
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Intentional current registry/keyset snapshot for scan completeness, revision/digest and reconciliation; cached entity results do not preserve this raw bounded scan/custom-index contract. */ $grouped_counts = $wpdb->get_results($wpdb->prepare('SELECT kind,COUNT(*) AS total FROM %i GROUP BY kind ORDER BY kind', $table), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($grouped_counts)) {
            $read_available = false;
        } else {
            foreach ($grouped_counts as $count) {
                $counts[(string) $count['kind']] = (int) $count['total'];
            }
        }
        return array('rows' => $rows, 'page' => $page, 'pages' => $pages, 'total' => $total, 'counts_by_type' => $counts, 'read_available' => $read_available);
    }

    /** @return array<string,mixed>|null */
    public static function find(string $canonical_url): ?array
    {
        global $wpdb;
        try {
            Runevel_Data_Contract::validate_url($canonical_url);
        } catch (Throwable $exception) {
            return null;
        }
        $table = Runevel_Storage::table_names()['registry'];
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Intentional current registry/keyset snapshot for scan completeness, revision/digest and reconciliation; cached entity results do not preserve this raw bounded scan/custom-index contract. */ $row = $wpdb->get_row($wpdb->prepare('SELECT url_hash,url,kind,object_id,payload,revision,observed_at FROM %i WHERE url_hash=%s', $table, hash('sha256', $canonical_url)), ARRAY_A);
        if (!is_array($row)) {
            return null;
        }
        return self::decode_row($row);
    }
}
