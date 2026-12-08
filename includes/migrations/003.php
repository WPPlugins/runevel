<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Additive schema-3 shadow stage. The reader remains on schema 2 until every mapping is validated. */
final class Runevel_Migration_003
{
    public const VERSION = 3;
    public const JOURNAL_OPTION = 'navira_migration_003';
    public const CHECKSUM = '4a2739581963c70b9d8a9e74450eeb3c2cdd8fdbf0db7ccd6e34af9d84c750f9';

    private const SOURCE_TABLES = array(
        'snapshots', 'registry', 'signals', 'recommendations', 'decisions', 'audit',
        'query_groups', 'query_members', 'page_plans', 'comparison_blocks',
        'link_proposals', 'index_observations', 'funnel_rows', 'sources', 'jobs',
        'import_rows', 'contexts', 'record_contexts', 'changes',
    );

    /** @return array<string,string> */
    public static function create_statements(): array
    {
        global $wpdb;
        $prefix = $wpdb->prefix . 'navira_';
        $engine = ' ENGINE=InnoDB ' . $wpdb->get_charset_collate();
        return array(
            'shadow_rows' => "CREATE TABLE {$prefix}shadow_rows (
                source_table varchar(64) NOT NULL,
                key_digest char(64) NOT NULL,
                source_key longtext NOT NULL,
                row_digest char(64) NOT NULL,
                raw_json longtext NOT NULL,
                PRIMARY KEY  (source_table,key_digest),
                KEY row_digest (row_digest)
            ){$engine};",
            'entity_records' => "CREATE TABLE {$prefix}entity_records (
                blog_id bigint(20) unsigned NOT NULL,
                entity_type varchar(64) NOT NULL,
                entity_id varchar(128) NOT NULL,
                title text NOT NULL,
                url text NULL,
                status varchar(16) NOT NULL,
                locale varchar(20) NULL,
                version char(64) NOT NULL,
                source_service varchar(191) NULL,
                related_entity_ref longtext NULL,
                attributes_json longtext NOT NULL,
                source_digest char(64) NOT NULL,
                mapped_digest char(64) NOT NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (blog_id,entity_type,entity_id),
                KEY status (status)
            ){$engine};",
            'field_schemas' => "CREATE TABLE {$prefix}field_schemas (
                blog_id bigint(20) unsigned NOT NULL,
                entity_type varchar(64) NOT NULL,
                field_key varchar(64) NOT NULL,
                source_field varchar(128) NOT NULL,
                display_label varchar(200) NOT NULL,
                field_type varchar(16) NOT NULL,
                nullable tinyint(1) NOT NULL,
                unit varchar(32) NULL,
                revision bigint(20) unsigned NOT NULL DEFAULT 1,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (blog_id,entity_type,field_key)
            ){$engine};",
            'entity_types' => "CREATE TABLE {$prefix}entity_types (
                blog_id bigint(20) unsigned NOT NULL,
                entity_type varchar(64) NOT NULL,
                display_label varchar(200) NOT NULL,
                kind varchar(16) NOT NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (blog_id,entity_type)
            ){$engine};",
            'measurement_records' => "CREATE TABLE {$prefix}measurement_records (
                source_table varchar(64) NOT NULL,
                key_digest char(64) NOT NULL,
                blog_id bigint(20) unsigned NOT NULL,
                entity_type varchar(64) NOT NULL,
                entity_id varchar(128) NOT NULL,
                related_entity_ref longtext NULL,
                source_service varchar(191) NULL,
                payload_json longtext NOT NULL,
                source_digest char(64) NOT NULL,
                mapped_digest char(64) NOT NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (source_table,key_digest),
                KEY entity_ref (blog_id,entity_type,entity_id)
            ){$engine};",
        );
    }

    /** @return true|WP_Error */
    public static function stage_shadow()
    {
        global $wpdb;
        $current = max((int) get_option(Runevel_Client_Options::name('navira_schema_version'), 0), (int) get_option(Runevel_Client_Options::name('navira_schema'), 0));
        if ($current !== 2 || !hash_equals(Runevel_Migration_002::CHECKSUM, (string) get_option(Runevel_Client_Options::name(Runevel_Storage::MIGRATION_CHECKSUM_OPTION), ''))) {
            return new WP_Error('navira_migration_source_version', Runevel_Copy::text('error.migration'));
        }
        $verified = Runevel_Storage::verify_schema();
        if (is_wp_error($verified)) {
            return $verified;
        }
        $lock = 'navira:v3:' . substr(hash('sha256', $wpdb->prefix), 0, 40);
        if ((int) Runevel_Database::get_lock($lock, 10) !== 1) {
            return new WP_Error('navira_migration_lock', Runevel_Copy::text('error.job_busy'));
        }
        try {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            foreach (self::create_statements() as $statement) {
                $created = Runevel_Database::apply_schema_statement($statement);
                if (is_wp_error($created)) {
                    return $created;
                }
            }
            foreach (array_keys(self::create_statements()) as $suffix) {
                $table = $wpdb->prefix . 'navira_' . $suffix;
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
                    return new WP_Error('navira_migration_shadow_schema', Runevel_Copy::text('error.migration'));
                }
            }
            foreach (self::SOURCE_TABLES as $suffix) {
                $result = self::copy_and_verify_table($suffix);
                if (is_wp_error($result)) {
                    return $result;
                }
            }
            return true;
        } finally {
            Runevel_Database::release_lock($lock);
        }
    }

    /** Validate an object without turning its nested objects into PHP arrays. */
    private static function json_object(string $json): stdClass
    {
        $object = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        if (!($object instanceof stdClass)) { throw new InvalidArgumentException('json_object'); }
        Runevel_Data_Contract::canonical_json($object);
        return $object;
    }

    /** @param array<string,mixed> $projection @return true|WP_Error */
    public static function apply_projection(array $projection)
    {
        global $wpdb;
        $stage = self::stage_shadow();
        if (is_wp_error($stage)) {
            return $stage;
        }
        $rows = $projection['rows'] ?? null;
        if (($projection['schema'] ?? '') !== 'navira.explicit_projection.v3' || !is_array($rows)
            || !array_is_list($rows) || !self::declared_count($projection['source_count'] ?? null, count($rows))
            || !self::declared_count($projection['mapped_count'] ?? null, count($rows))) {
            return new WP_Error('navira_migration_projection_shape', Runevel_Copy::text('error.migration'));
        }
        $shadow = $wpdb->prefix . 'navira_shadow_rows';
        $entity_table = $wpdb->prefix . 'navira_entity_records';
        $measurement_table = $wpdb->prefix . 'navira_measurement_records';
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration projection, keyset/digest verification and pointer CAS require live owned rows within the existing transaction; cached or deserialized values cannot replace the raw preservation/readback contract. */ $expected_count_raw = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE source_table IN ('registry','funnel_rows')", $shadow));
        if ($wpdb->last_error !== '' || (!is_int($expected_count_raw) && !is_string($expected_count_raw)) || !ctype_digit((string) $expected_count_raw)) {
            return new WP_Error('navira_migration_projection_inventory', Runevel_Copy::text('error.read_unavailable'), array('status' => 503));
        }
        $expected_count = (int) $expected_count_raw;
        if ($expected_count !== count($rows)) {
            return new WP_Error('navira_migration_projection_inventory', Runevel_Copy::text('error.migration'));
        }
        return Runevel_Storage::transaction(static function () use ($rows, $projection, $shadow, $entity_table, $measurement_table) {
            global $wpdb;
            $seen = array();
            $sums = array();
            foreach ($rows as $row) {
                if (!is_array($row) || !is_string($row['source'] ?? null)
                    || !preg_match('/^(registry|funnel_rows):([a-f0-9]{64})$/D', $row['source'], $parts)
                    || !is_string($row['source_digest'] ?? null) || !is_string($row['mapped_digest'] ?? null)
                    || !is_string($row['mapped_json'] ?? null) || !is_array($row['mapped'] ?? null)
                    || preg_match('/^[a-f0-9]{64}$/D', $row['source_digest']) !== 1
                    || preg_match('/^[a-f0-9]{64}$/D', $row['mapped_digest']) !== 1) {
                    return new WP_Error('navira_migration_projection_row', Runevel_Copy::text('error.migration'));
                }
                $source_table = $parts[1];
                $key_digest = $parts[2];
                if (isset($seen[$row['source']])) {
                    return new WP_Error('navira_migration_projection_duplicate', Runevel_Copy::text('error.migration'));
                }
                $seen[$row['source']] = true;
                if (!hash_equals($row['mapped_digest'], hash('sha256', $row['mapped_json']))) {
                    return new WP_Error('navira_migration_projection_digest', Runevel_Copy::text('error.migration'));
                }
                try {
                    $mapped_object = self::json_object($row['mapped_json']);
                    // The declared PHP projection retains its existing associative validation view.
                    $mapped = json_decode($row['mapped_json'], true, 512, JSON_THROW_ON_ERROR);
                } catch (Throwable $exception) {
                    return new WP_Error('navira_migration_projection_bytes', Runevel_Copy::text('error.migration'));
                }
                if (!is_array($mapped) || $mapped !== $row['mapped']
                    || ($mapped['source_row_digest'] ?? null) !== $row['source_digest']) {
                    return new WP_Error('navira_migration_projection_bytes', Runevel_Copy::text('error.migration'));
                }
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration projection, keyset/digest verification and pointer CAS require live owned rows within the existing transaction; cached or deserialized values cannot replace the raw preservation/readback contract. */ $stored = $wpdb->get_row($wpdb->prepare(
                    'SELECT row_digest,raw_json FROM %i WHERE source_table=%s AND key_digest=%s FOR UPDATE',
                    $shadow, $source_table, $key_digest
                ), ARRAY_A);
                if (!is_array($stored) || !hash_equals((string) $stored['row_digest'], $row['source_digest'])) {
                    return new WP_Error('navira_migration_source_changed', Runevel_Copy::text('error.migration'));
                }
                try {
                    $raw = (array) self::json_object($stored['raw_json']);
                } catch (Throwable $exception) {
                    return new WP_Error('navira_migration_source_json', Runevel_Copy::text('error.migration'));
                }
                $source_currencies = array();
                $payload = null;
                if (array_key_exists('currency', $raw)) {
                    $source_currencies[] = $raw['currency'];
                }
                if (is_string($raw['payload'] ?? null)) {
                    try {
                        $payload = (array) self::json_object($raw['payload']);
                    } catch (Throwable $exception) {
                        return new WP_Error('navira_migration_source_json', Runevel_Copy::text('error.migration'));
                    }
                    if (array_key_exists('currency', $payload)) {
                        $source_currencies[] = $payload['currency'];
                    }
                }
                foreach ($source_currencies as $currency) {
                    if (!array_key_exists('currency', $mapped) || $currency !== $mapped['currency']) {
                        return new WP_Error('navira_migration_currency', Runevel_Copy::text('error.migration'));
                    }
                }
                foreach (array('sessions', 'target_clicks', 'attributed_actions') as $metric) {
                    foreach (array($raw, is_array($payload ?? null) ? $payload : array()) as $source) {
                        if (!array_key_exists($metric, $source)) {
                            continue;
                        }
                        if (!array_key_exists($metric, $mapped)
                            || ($source[$metric] === null && $mapped[$metric] !== null)
                            || ($source[$metric] !== null && (
                                self::count_digits($source[$metric]) === null
                                || self::count_digits($mapped[$metric]) !== self::count_digits($source[$metric])))) {
                            return new WP_Error('navira_migration_metric_source', Runevel_Copy::text('error.migration'));
                        }
                    }
                    if (!array_key_exists($metric, $mapped) || $mapped[$metric] === null) {
                        continue;
                    }
                    $digits = self::count_digits($mapped[$metric]);
                    if ($digits === null) {
                        return new WP_Error('navira_migration_metric', Runevel_Copy::text('error.migration'));
                    }
                    $sums[$metric] = self::sum_digits($sums[$metric] ?? '0', $digits);
                }
                try {
                    if (!is_array($mapped['entity_ref'] ?? null)) {
                        throw new InvalidArgumentException('reference_missing');
                    }
                    $ref = Runevel_Entity_Model::checked_reference($mapped['entity_ref']);
                    $related_input = $mapped['related_entity_ref'] ?? null;
                    if ($related_input !== null && !is_array($related_input)) { throw new InvalidArgumentException('reference_shape'); }
                    $related = $related_input === null ? null : Runevel_Entity_Model::checked_reference($related_input);
                } catch (InvalidArgumentException $exception) {
                    return new WP_Error('navira_migration_reference', Runevel_Copy::text('error.migration'));
                }
                if ($ref['blog_id'] !== (int) get_current_blog_id()
                    || ($related !== null && $related['blog_id'] !== $ref['blog_id'])) {
                    return new WP_Error('navira_migration_blog_scope', Runevel_Copy::text('error.migration'));
                }
                $source_service = $mapped['source_service'] ?? null;
                if ($source_service !== null && (!is_string($source_service) || strlen($source_service) > 191 || $source_service === '')) {
                    return new WP_Error('navira_migration_source_service', Runevel_Copy::text('error.migration'));
                }
                $related_json = $related === null ? null : Runevel_Data_Contract::canonical_json($related);
                $now = current_time('mysql', true);
                if ($source_table === 'registry') {
                    $title = $mapped['title'] ?? null;
                    $status = $mapped['status'] ?? null;
                    $url = $mapped['url'] ?? null;
                    $attributes = $mapped_object->attributes ?? new stdClass();
                    if ($attributes === array()) { $attributes = new stdClass(); }
                    if (!is_string($title) || trim($title) === '' || mb_strlen($title, 'UTF-8') > 1000
                        || !in_array($status, array('public', 'private', 'draft', 'deleted'), true)
                        || ($url !== null && (!is_string($url) || !in_array(wp_parse_url($url, PHP_URL_SCHEME), array('http', 'https'), true)))
                        || !($attributes instanceof stdClass)) {
                        return new WP_Error('navira_migration_entity_value', Runevel_Copy::text('error.migration'));
                    }
                    /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration projection, keyset/digest verification and pointer CAS require live owned rows within the existing transaction; cached or deserialized values cannot replace the raw preservation/readback contract. */ $existing = $wpdb->get_row($wpdb->prepare(
                        'SELECT source_digest,mapped_digest FROM %i WHERE blog_id=%d AND entity_type=%s AND entity_id=%s FOR UPDATE',
                        $entity_table, $ref['blog_id'], $ref['entity_type'], $ref['entity_id']
                    ), ARRAY_A);
                    if ($wpdb->last_error !== '') {
                        return new WP_Error('navira_migration_projection_read', Runevel_Copy::text('error.read_unavailable'), array('status' => 503));
                    }
                    if (is_array($existing)) {
                        if ($existing['source_digest'] !== $row['source_digest'] || $existing['mapped_digest'] !== $row['mapped_digest']) {
                            return new WP_Error('navira_migration_entity_conflict', Runevel_Copy::text('error.migration'));
                        }
                        continue;
                    }
                    /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration projection, keyset/digest verification and pointer CAS require live owned rows within the existing transaction; cached or deserialized values cannot replace the raw preservation/readback contract. */ $inserted = $wpdb->insert($entity_table, array(
                        'blog_id' => $ref['blog_id'], 'entity_type' => $ref['entity_type'], 'entity_id' => $ref['entity_id'],
                        'title' => $title, 'url' => $url, 'status' => $status,
                        'locale' => $mapped['locale'] ?? null, 'version' => $row['source_digest'],
                        'source_service' => $source_service, 'related_entity_ref' => $related_json,
                        'attributes_json' => Runevel_Data_Contract::canonical_json($attributes),
                        'source_digest' => $row['source_digest'], 'mapped_digest' => $row['mapped_digest'], 'updated_at' => $now,
                    ));
                } else {
                    /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration projection, keyset/digest verification and pointer CAS require live owned rows within the existing transaction; cached or deserialized values cannot replace the raw preservation/readback contract. */ $existing = $wpdb->get_row($wpdb->prepare(
                        'SELECT source_digest,mapped_digest FROM %i WHERE source_table=%s AND key_digest=%s FOR UPDATE',
                        $measurement_table, $source_table, $key_digest
                    ), ARRAY_A);
                    if ($wpdb->last_error !== '') {
                        return new WP_Error('navira_migration_projection_read', Runevel_Copy::text('error.read_unavailable'), array('status' => 503));
                    }
                    if (is_array($existing)) {
                        if ($existing['source_digest'] !== $row['source_digest'] || $existing['mapped_digest'] !== $row['mapped_digest']) {
                            return new WP_Error('navira_migration_measurement_conflict', Runevel_Copy::text('error.migration'));
                        }
                        continue;
                    }
                    /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration projection, keyset/digest verification and pointer CAS require live owned rows within the existing transaction; cached or deserialized values cannot replace the raw preservation/readback contract. */ $inserted = $wpdb->insert($measurement_table, array(
                        'source_table' => $source_table, 'key_digest' => $key_digest,
                        'blog_id' => $ref['blog_id'], 'entity_type' => $ref['entity_type'], 'entity_id' => $ref['entity_id'],
                        'related_entity_ref' => $related_json, 'source_service' => $source_service,
                        'payload_json' => $row['mapped_json'], 'source_digest' => $row['source_digest'],
                        'mapped_digest' => $row['mapped_digest'], 'updated_at' => $now,
                    ));
                }
                if ($inserted !== 1) {
                    return new WP_Error('navira_migration_projection_write', Runevel_Copy::text('error.migration'));
                }
            }
            $declared_sums = $projection['sums'] ?? null;
            if (!is_array($declared_sums) || count($declared_sums) !== count($sums)) {
                return new WP_Error('navira_migration_sums', Runevel_Copy::text('error.migration'));
            }
            foreach ($sums as $metric => $sum) {
                if (!array_key_exists($metric, $declared_sums) || (string) $declared_sums[$metric] !== $sum) {
                    return new WP_Error('navira_migration_sums', Runevel_Copy::text('error.migration'));
                }
            }
            return true;
        });
    }

    /** @return true|WP_Error */
    public static function verify_v3_schema(bool $working = false)
    {
        global $wpdb;
        $required = array(
            'shadow_rows' => array('source_table', 'key_digest', 'source_key', 'row_digest', 'raw_json'),
            'entity_records' => array('blog_id', 'entity_type', 'entity_id', 'title', 'url', 'status', 'locale', 'version', 'source_service', 'related_entity_ref', 'attributes_json', 'source_digest', 'mapped_digest'),
            'field_schemas' => array('blog_id', 'entity_type', 'field_key', 'source_field', 'display_label', 'field_type', 'nullable', 'unit', 'revision'),
            'entity_types' => array('blog_id', 'entity_type', 'display_label', 'kind'),
            'measurement_records' => array('source_table', 'key_digest', 'blog_id', 'entity_type', 'entity_id', 'related_entity_ref', 'source_service', 'payload_json', 'source_digest', 'mapped_digest'),
        );
        $primary = array(
            'shadow_rows' => array('source_table', 'key_digest'),
            'entity_records' => array('blog_id', 'entity_type', 'entity_id'),
            'field_schemas' => array('blog_id', 'entity_type', 'field_key'),
            'entity_types' => array('blog_id', 'entity_type'),
            'measurement_records' => array('source_table', 'key_digest'),
        );
        $names = $working ? Runevel_Storage::v3_table_names()
            : array_combine(array_keys($required), array_map(static fn(string $suffix): string => $wpdb->prefix . 'navira_' . $suffix, array_keys($required)));
        $tables = array_values($names);
        // The required schema above contains exactly five tables; bind each name below.
        // Read live metadata on every call. No version flag or persistent cache can hide schema drift.
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration projection, keyset/digest verification and pointer CAS require live owned rows within the existing transaction; cached or deserialized values cannot replace the raw preservation/readback contract. */ $table_rows = $wpdb->get_results($wpdb->prepare(
            "SELECT TABLE_NAME AS Name, ENGINE AS Engine FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s,%s,%s,%s,%s)", $tables[0], $tables[1], $tables[2], $tables[3], $tables[4]
        ), ARRAY_A);
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration projection, keyset/digest verification and pointer CAS require live owned rows within the existing transaction; cached or deserialized values cannot replace the raw preservation/readback contract. */ $column_rows = $wpdb->get_results($wpdb->prepare(
            "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s,%s,%s,%s,%s)
             ORDER BY TABLE_NAME, ORDINAL_POSITION", $tables[0], $tables[1], $tables[2], $tables[3], $tables[4]
        ), ARRAY_A);
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration projection, keyset/digest verification and pointer CAS require live owned rows within the existing transaction; cached or deserialized values cannot replace the raw preservation/readback contract. */ $index_rows = $wpdb->get_results($wpdb->prepare(
            "SELECT TABLE_NAME, COLUMN_NAME AS Column_name, SEQ_IN_INDEX AS Seq_in_index
             FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
             AND TABLE_NAME IN (%s,%s,%s,%s,%s) AND INDEX_NAME = 'PRIMARY'
             ORDER BY TABLE_NAME, SEQ_IN_INDEX", $tables[0], $tables[1], $tables[2], $tables[3], $tables[4]
        ), ARRAY_A);
        $statuses = array();
        $actual_columns = array();
        $actual_indexes = array();
        foreach (is_array($table_rows) ? $table_rows : array() as $row) {
            $statuses[(string) $row['Name']] = $row;
        }
        foreach (is_array($column_rows) ? $column_rows : array() as $row) {
            $actual_columns[(string) $row['TABLE_NAME']][] = (string) $row['COLUMN_NAME'];
        }
        foreach (is_array($index_rows) ? $index_rows : array() as $row) {
            $actual_indexes[(string) $row['TABLE_NAME']][] = $row;
        }
        foreach ($required as $suffix => $columns) {
            $table = $names[$suffix];
            if (!isset($statuses[$table]) || ($statuses[$table]['Name'] ?? '') !== $table) {
                return new WP_Error('navira_migration_v3_table', Runevel_Copy::text('error.migration'));
            }
            $status = $statuses[$table];
            $actual = is_array($column_rows) ? ($actual_columns[$table] ?? array()) : null;
            $indexes = is_array($index_rows) ? ($actual_indexes[$table] ?? array()) : null;
            if (is_array($indexes)) {
                usort($indexes, static fn(array $a, array $b): int => (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index']);
            }
            if (!is_array($status) || strtoupper((string) ($status['Engine'] ?? '')) !== 'INNODB'
                || !is_array($actual) || array_diff($columns, $actual)) {
                return new WP_Error('navira_migration_v3_columns', Runevel_Copy::text('error.migration'));
            }
            if (!is_array($indexes) || array_column($indexes, 'Column_name') !== $primary[$suffix]) {
                return new WP_Error('navira_migration_v3_primary', Runevel_Copy::text('error.migration'));
            }
        }
        return true;
    }

    /** @param array<string,mixed> $projection @return true|WP_Error */
    public static function commit_switch(array $projection)
    {
        global $wpdb;
        try {
            $digest = hash('sha256', Runevel_Data_Contract::canonical_json($projection));
        } catch (Throwable $exception) {
            return new WP_Error('navira_migration_projection_shape', Runevel_Copy::text('error.migration'));
        }
        $current = max((int) get_option(Runevel_Client_Options::name('navira_schema_version'), 0), (int) get_option(Runevel_Client_Options::name('navira_schema'), 0));
        if ($current === self::VERSION) {
            try {
                $journal_name = Runevel_Client_Options::name(self::JOURNAL_OPTION);
                wp_cache_delete($journal_name, 'options');
                wp_cache_delete('notoptions', 'options');
                $raw = get_option($journal_name, '');
                if (!is_string($raw) || !str_starts_with(ltrim($raw), '{')) { throw new RuntimeException('journal'); }
                $journal = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
                if (!is_array($journal)) { throw new RuntimeException('journal'); }
                Runevel_Data_Contract::canonical_json($journal);
            } catch (Throwable $exception) { return new WP_Error('navira_migration_v3_replay_conflict', Runevel_Copy::text('error.migration')); }
            $rows = $projection['rows'] ?? null;
            $checksum = get_option(Runevel_Client_Options::name(Runevel_Storage::MIGRATION_CHECKSUM_OPTION), '');
            return is_string($checksum) && hash_equals(self::CHECKSUM, $checksum)
                && is_array($rows) && array_is_list($rows) && ($projection['schema'] ?? null) === 'navira.explicit_projection.v3'
                && self::references_match_scope($rows)
                && self::declared_count($projection['source_count'] ?? null, count($rows))
                && self::declared_count($projection['mapped_count'] ?? null, count($rows))
                && ($journal['projection_digest'] ?? null) === $digest && ($journal['migration'] ?? null) === self::VERSION
                && ($journal['source_version'] ?? null) === 2 && ($journal['source_checksum'] ?? null) === Runevel_Migration_002::CHECKSUM
                && ($journal['target_checksum'] ?? null) === self::CHECKSUM && ($journal['mapped_rows'] ?? null) === count($rows)
                && !is_wp_error(self::verify_v3_schema(true))
                ? true : new WP_Error('navira_migration_v3_replay_conflict', Runevel_Copy::text('error.migration'));
        }
        if ($current !== 2) {
            return new WP_Error('navira_migration_source_version', Runevel_Copy::text('error.migration'));
        }
        $applied = self::apply_projection($projection);
        if (is_wp_error($applied)) {
            return $applied;
        }
        $schema = self::verify_v3_schema();
        if (is_wp_error($schema)) {
            return $schema;
        }
        $lock = 'navira:v3:' . substr(hash('sha256', $wpdb->prefix), 0, 40);
        if ((int) Runevel_Database::get_lock($lock, 10) !== 1) {
            return new WP_Error('navira_migration_lock', Runevel_Copy::text('error.job_busy'));
        }
        try {
            $result = Runevel_Storage::transaction(static function () use ($projection, $digest) {
                global $wpdb;
                $options = $wpdb->options;
                $names = array(Runevel_Client_Options::name('navira_schema_version'), Runevel_Client_Options::name(Runevel_Storage::MIGRATION_CHECKSUM_OPTION));
                $values = array();
                foreach ($names as $name) {
                    /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration projection, keyset/digest verification and pointer CAS require live owned rows within the existing transaction; cached or deserialized values cannot replace the raw preservation/readback contract. */ $row = $wpdb->get_row($wpdb->prepare(
                        'SELECT option_id,option_value FROM %i WHERE option_name=%s FOR UPDATE', $options, $name
                    ), ARRAY_A);
                    if (!is_array($row)) {
                        return new WP_Error('navira_migration_pointer_missing', Runevel_Copy::text('error.migration'));
                    }
                    $values[$name] = (string) $row['option_value'];
                }
                if ($values[Runevel_Client_Options::name('navira_schema_version')] !== '2'
                    || !hash_equals(Runevel_Migration_002::CHECKSUM, $values[Runevel_Client_Options::name(Runevel_Storage::MIGRATION_CHECKSUM_OPTION)])) {
                    return new WP_Error('navira_migration_pointer_changed', Runevel_Copy::text('error.migration'));
                }
                foreach (self::SOURCE_TABLES as $suffix) {
                    $verified = self::copy_and_verify_table($suffix);
                    if (is_wp_error($verified)) {
                        return $verified;
                    }
                }
                $rows = $projection['rows'] ?? null;
                if (!is_array($rows) || !array_is_list($rows)) {
                    return new WP_Error('navira_migration_projection_shape', Runevel_Copy::text('error.migration'));
                }
                $expected = array('registry' => array(), 'funnel_rows' => array());
                foreach ($rows as $row) {
                    if (!is_array($row) || !is_string($row['source'] ?? null)
                        || preg_match('/^(registry|funnel_rows):([a-f0-9]{64})$/D', $row['source'], $parts) !== 1) {
                        return new WP_Error('navira_migration_projection_row', Runevel_Copy::text('error.migration'));
                    }
                    $table = $parts[1] === 'registry' ? $wpdb->prefix . 'navira_entity_records'
                        : $wpdb->prefix . 'navira_measurement_records';
                    $ref = $row['mapped']['entity_ref'] ?? null;
                    if (!is_array($ref)) {
                        return new WP_Error('navira_migration_projection_ref', Runevel_Copy::text('error.migration'));
                    }
                    try { $ref = Runevel_Entity_Model::checked_reference($ref); }
                    catch (InvalidArgumentException $exception) { return new WP_Error('navira_migration_projection_ref', Runevel_Copy::text('error.migration')); }
                    $stored = $parts[1] === 'registry'
                        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration projection, keyset/digest verification and pointer CAS require live owned rows within the existing transaction; cached or deserialized values cannot replace the raw preservation/readback contract. */ ? $wpdb->get_row($wpdb->prepare(
                            'SELECT source_digest,mapped_digest FROM %i WHERE blog_id=%d AND entity_type=%s AND entity_id=%s FOR UPDATE',
                            $table, $ref['blog_id'], $ref['entity_type'], $ref['entity_id']
                        ), ARRAY_A)
                        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration projection, keyset/digest verification and pointer CAS require live owned rows within the existing transaction; cached or deserialized values cannot replace the raw preservation/readback contract. */ : $wpdb->get_row($wpdb->prepare(
                            'SELECT source_digest,mapped_digest FROM %i WHERE source_table=%s AND key_digest=%s FOR UPDATE',
                            $table, $parts[1], $parts[2]
                        ), ARRAY_A);
                    if (!is_array($stored) || !hash_equals((string) $stored['source_digest'], (string) $row['source_digest'])
                        || !hash_equals((string) $stored['mapped_digest'], (string) $row['mapped_digest'])) {
                        return new WP_Error('navira_migration_projection_readback', Runevel_Copy::text('error.migration'));
                    }
                    $expected[$parts[1]][$parts[2]] = true;
                }
                foreach ($expected as $suffix => $keys) {
                    $shadow = $wpdb->prefix . 'navira_shadow_rows';
                    /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration projection, keyset/digest verification and pointer CAS require live owned rows within the existing transaction; cached or deserialized values cannot replace the raw preservation/readback contract. */ $actual = $wpdb->get_col($wpdb->prepare(
                        'SELECT key_digest FROM %i WHERE source_table=%s ORDER BY key_digest FOR UPDATE', $shadow, $suffix
                    ));
                    $declared = array_keys($keys);
                    sort($declared, SORT_STRING);
                    if ($wpdb->last_error !== '' || !is_array($actual) || $actual !== $declared) {
                        return new WP_Error('navira_migration_projection_keyset', Runevel_Copy::text('error.migration'));
                    }
                }
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration projection, keyset/digest verification and pointer CAS require live owned rows within the existing transaction; cached or deserialized values cannot replace the raw preservation/readback contract. */ $entity_count = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $wpdb->prefix . 'navira_entity_records'));
                if ($wpdb->last_error !== '' || (!is_int($entity_count) && !is_string($entity_count)) || !ctype_digit((string) $entity_count)) {
                    return new WP_Error('navira_migration_projection_count', Runevel_Copy::text('error.read_unavailable'), array('status' => 503));
                }
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration projection, keyset/digest verification and pointer CAS require live owned rows within the existing transaction; cached or deserialized values cannot replace the raw preservation/readback contract. */ $measurement_count = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $wpdb->prefix . 'navira_measurement_records'));
                if ($wpdb->last_error !== '' || (!is_int($measurement_count) && !is_string($measurement_count)) || !ctype_digit((string) $measurement_count)) {
                    return new WP_Error('navira_migration_projection_count', Runevel_Copy::text('error.read_unavailable'), array('status' => 503));
                }
                if ((int) $entity_count !== count($expected['registry']) || (int) $measurement_count !== count($expected['funnel_rows'])) {
                    return new WP_Error('navira_migration_projection_count', Runevel_Copy::text('error.migration'));
                }
                $journal = Runevel_Data_Contract::canonical_json(array('migration' => self::VERSION,
                    'source_version' => 2, 'source_checksum' => Runevel_Migration_002::CHECKSUM,
                    'target_checksum' => self::CHECKSUM, 'projection_digest' => $digest,
                    'mapped_rows' => count($rows)));
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration projection, keyset/digest verification and pointer CAS require live owned rows within the existing transaction; cached or deserialized values cannot replace the raw preservation/readback contract. */ if ($wpdb->insert($options, array('option_name' => Runevel_Client_Options::name(self::JOURNAL_OPTION),
                    'option_value' => $journal, 'autoload' => 'no')) !== 1
                    /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration projection, keyset/digest verification and pointer CAS require live owned rows within the existing transaction; cached or deserialized values cannot replace the raw preservation/readback contract. */ || $wpdb->update($options, array('option_value' => self::CHECKSUM),
                        array('option_name' => Runevel_Client_Options::name(Runevel_Storage::MIGRATION_CHECKSUM_OPTION))) !== 1
                    /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration projection, keyset/digest verification and pointer CAS require live owned rows within the existing transaction; cached or deserialized values cannot replace the raw preservation/readback contract. */ || $wpdb->update($options, array('option_value' => (string) self::VERSION),
                        array('option_name' => Runevel_Client_Options::name('navira_schema_version'))) !== 1) {
                    return new WP_Error('navira_migration_switch_write', Runevel_Copy::text('error.migration'));
                }
                return true;
            });
            if (!is_wp_error($result)) {
                foreach (array(Runevel_Client_Options::name('navira_schema_version'), Runevel_Client_Options::name(Runevel_Storage::MIGRATION_CHECKSUM_OPTION), Runevel_Client_Options::name(self::JOURNAL_OPTION), 'alloptions', 'notoptions') as $name) {
                    wp_cache_delete($name, 'options');
                }
            }
            return $result;
        } finally {
            Runevel_Database::release_lock($lock);
        }
    }

    /** A historical receipt validates its original typed input, not later mutable working records. */
    private static function references_match_scope(array $rows): bool
    {
        try {
            foreach ($rows as $row) {
                if (!is_array($row) || !is_array($row['mapped'] ?? null) || !is_array($row['mapped']['entity_ref'] ?? null)) { return false; }
                $mapped = $row['mapped'];
                $reference = Runevel_Entity_Model::checked_reference($mapped['entity_ref']);
                if ($reference['blog_id'] !== (int) get_current_blog_id()) { return false; }
                $related = $mapped['related_entity_ref'] ?? null;
                if ($related !== null) {
                    if (!is_array($related)) { return false; }
                    $related = Runevel_Entity_Model::checked_reference($related);
                    if ($related['blog_id'] !== $reference['blog_id']) { return false; }
                }
            }
            return true;
        } catch (InvalidArgumentException $exception) { return false; }
    }

    /** Preserve canonical count strings and integral JSON numbers without casting containers or booleans. */
    private static function declared_count($value, int $count): bool
    {
        return (is_int($value) && $value === $count) || (is_string($value) && $value === (string) $count)
            || (is_float($value) && is_finite($value) && $value === (float) $count);
    }

    private static function sum_digits(string $left, string $right): string
    {
        $carry = 0;
        $sum = '';
        for ($i = strlen($left) - 1, $j = strlen($right) - 1; $i >= 0 || $j >= 0 || $carry > 0; --$i, --$j) {
            $digit = $carry + ($i >= 0 ? (int) $left[$i] : 0) + ($j >= 0 ? (int) $right[$j] : 0);
            $sum = (string) ($digit % 10) . $sum;
            $carry = intdiv($digit, 10);
        }
        return $sum;
    }

    private static function count_digits($value): ?string
    {
        if (is_int($value) && $value >= 0) {
            return (string) $value;
        }
        return is_string($value) && preg_match('/^(?:0|[1-9][0-9]*)$/D', $value) === 1
            ? $value : null;
    }

    /** @return true|WP_Error */
    private static function copy_and_verify_table(string $suffix)
    {
        global $wpdb;
        $source = Runevel_Storage::legacy_table_names()[$suffix] ?? '';
        $shadow = $wpdb->prefix . 'navira_shadow_rows';
        if ($source === '' || !in_array($suffix, self::SOURCE_TABLES, true)) {
            return new WP_Error('navira_migration_source_table', Runevel_Copy::text('error.migration'));
        }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ $indexes = $wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i WHERE Key_name = %s', $source, 'PRIMARY'), ARRAY_A);
        if (!is_array($indexes) || !$indexes) {
            return new WP_Error('navira_migration_primary_key', Runevel_Copy::text('error.migration'));
        }
        usort($indexes, static fn(array $a, array $b): int => (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index']);
        $primary = array_column($indexes, 'Column_name');
        if (!$primary || count(array_unique($primary)) !== count($primary)) {
            return new WP_Error('navira_migration_primary_key', Runevel_Copy::text('error.migration'));
        }
        $order = implode(',', array_map(static fn(string $key): string => $wpdb->prepare('%i', $key), $primary));
        $expected = array();
        for ($offset = 0; ; $offset += 500) {
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Order columns come from this owned table primary index and each is identifier-prepared with %i; table/limit/offset are also prepared.
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Migration projection, keyset/digest verification and pointer CAS require live owned rows within the existing transaction; cached or deserialized values cannot replace the raw preservation/readback contract. */ $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i ORDER BY {$order} LIMIT %d OFFSET %d", $source, 500, $offset), ARRAY_A);
            if (!is_array($rows)) {
                return new WP_Error('navira_migration_source_read', Runevel_Copy::text('error.migration'));
            }
            foreach ($rows as $row) {
                $key = array_intersect_key($row, array_fill_keys($primary, true));
                $key_json = Runevel_Data_Contract::canonical_json($key);
                $raw_json = Runevel_Data_Contract::canonical_json($row);
                $key_digest = hash('sha256', $key_json);
                $row_digest = hash('sha256', $raw_json);
                if (isset($expected[$key_digest])) {
                    return new WP_Error('navira_migration_key_conflict', Runevel_Copy::text('error.migration'));
                }
                $expected[$key_digest] = $row_digest;
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration projection, keyset/digest verification and pointer CAS require live owned rows within the existing transaction; cached or deserialized values cannot replace the raw preservation/readback contract. */ $stored = $wpdb->get_row($wpdb->prepare('SELECT source_key,row_digest,raw_json FROM %i WHERE source_table=%s AND key_digest=%s', $shadow, $suffix, $key_digest), ARRAY_A);
                if ($wpdb->last_error !== '') { return new WP_Error('navira_migration_source_read', Runevel_Copy::text('error.migration')); }
                if (is_array($stored)) {
                    if (!is_string($stored['source_key']) || !is_string($stored['row_digest']) || !is_string($stored['raw_json'])
                        || !hash_equals($stored['source_key'], $key_json) || !hash_equals($stored['row_digest'], $row_digest)
                        || !hash_equals($row_digest, hash('sha256', $stored['raw_json']))) {
                        return new WP_Error('navira_migration_shadow_conflict', Runevel_Copy::text('error.migration'));
                    }
                    continue;
                }
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration projection, keyset/digest verification and pointer CAS require live owned rows within the existing transaction; cached or deserialized values cannot replace the raw preservation/readback contract. */ if ($wpdb->insert($shadow, array('source_table' => $suffix, 'key_digest' => $key_digest,
                    'source_key' => $key_json, 'row_digest' => $row_digest, 'raw_json' => $raw_json),
                    array('%s', '%s', '%s', '%s', '%s')) !== 1) {
                    return new WP_Error('navira_migration_shadow_write', Runevel_Copy::text('error.migration'));
                }
            }
            if (count($rows) < 500) {
                break;
            }
        }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration projection, keyset/digest verification and pointer CAS require live owned rows within the existing transaction; cached or deserialized values cannot replace the raw preservation/readback contract. */ $stored_rows = $wpdb->get_results($wpdb->prepare('SELECT key_digest,row_digest FROM %i WHERE source_table=%s', $shadow, $suffix), ARRAY_A);
        if (!is_array($stored_rows) || count($stored_rows) !== count($expected)) {
            return new WP_Error('navira_migration_shadow_count', Runevel_Copy::text('error.migration'));
        }
        foreach ($stored_rows as $stored) {
            $key = (string) $stored['key_digest'];
            if (!isset($expected[$key]) || !hash_equals($expected[$key], (string) $stored['row_digest'])) {
                return new WP_Error('navira_migration_shadow_difference', Runevel_Copy::text('error.migration'));
            }
        }
        $source_after = array();
        for ($offset = 0; ; $offset += 500) {
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Order columns come from this owned table primary index and each is identifier-prepared with %i; table/limit/offset are also prepared.
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Migration projection, keyset/digest verification and pointer CAS require live owned rows within the existing transaction; cached or deserialized values cannot replace the raw preservation/readback contract. */ $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i ORDER BY {$order} LIMIT %d OFFSET %d", $source, 500, $offset), ARRAY_A);
            if (!is_array($rows)) {
                return new WP_Error('navira_migration_source_read', Runevel_Copy::text('error.migration'));
            }
            foreach ($rows as $row) {
                $key = array_intersect_key($row, array_fill_keys($primary, true));
                $key_digest = hash('sha256', Runevel_Data_Contract::canonical_json($key));
                $source_after[$key_digest] = hash('sha256', Runevel_Data_Contract::canonical_json($row));
            }
            if (count($rows) < 500) {
                break;
            }
        }
        if ($source_after !== $expected) {
            return new WP_Error('navira_migration_source_changed', Runevel_Copy::text('error.migration'));
        }
        return true;
    }
}
