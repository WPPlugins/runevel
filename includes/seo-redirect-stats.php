<?php

declare(strict_types=1);

if (!defined('ABSPATH')) { exit; }

/** Per-rule response totals. Request URLs and visitor identifiers are never submitted to this store. */
final class Runevel_Redirect_Stats
{
    public const TABLE_SUFFIX = 'seo_redirect_stats';

    private static function marker(): string
    {
        return 'runevel.redirect-stats.v1:' . get_current_blog_id();
    }

    private static function status(string $table): ?array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The live per-site table marker excludes unrelated tables at the same name.
        $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like($table)), ARRAY_A);
        if ($wpdb->last_error !== '') {
            throw new RuntimeException('redirect_stats_storage');
        }
        return is_array($status) ? $status : null;
    }

    private static function has_marker(string $table, ?array $status): bool
    {
        return ($status['Name'] ?? '') === $table && strtoupper((string) ($status['Engine'] ?? '')) === 'INNODB'
            && ($status['Comment'] ?? '') === self::marker();
    }

    private static function owns(string $table): bool
    {
        global $wpdb;
        if (!self::has_marker($table, self::status($table))) {
            return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Backup, purge, migration and administration verify the entire small schema.
        $columns = $wpdb->get_results($wpdb->prepare('SHOW FULL COLUMNS FROM %i', $table), ARRAY_A);
        $expected = array('counter_key' => 'char(64)', 'hits' => 'bigint unsigned', 'last_hit' => 'datetime');
        if ($wpdb->last_error !== '' || count($columns ?? array()) !== count($expected)) {
            return false;
        }
        foreach ($columns as $column) {
            $type = preg_replace('/^bigint\([0-9]+\)/', 'bigint', strtolower($column['Type']));
            if (($expected[$column['Field']] ?? null) !== $type || $column['Null'] !== 'NO') {
                return false;
            }
            unset($expected[$column['Field']]);
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The primary key is the atomic aggregation boundary.
        $indexes = $wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i', $table), ARRAY_A);
        return $wpdb->last_error === '' && $expected === array() && count($indexes ?? array()) === 1
            && $indexes[0]['Key_name'] === 'PRIMARY' && $indexes[0]['Column_name'] === 'counter_key'
            && (string) $indexes[0]['Non_unique'] === '0';
    }

    public static function owns_legacy_table(string $table): bool
    {
        global $wpdb;
        return $table === $wpdb->prefix . 'navira_' . self::TABLE_SUFFIX && self::owns($table);
    }

    /** Existing owned tables for this site, including when Community carries data from Pro. */
    public static function owned_tables(): array
    {
        $table = Runevel_Table_Namespace::table(self::TABLE_SUFFIX);
        return self::owns($table) ? array(self::TABLE_SUFFIX => $table) : array();
    }

    public static function initialize(): void
    {
        if (RUNEVEL_EDITION === 'pro' && current_user_can('runevel_manage_settings')) {
            self::ensure_table();
        }
    }

    public static function ensure_table(): bool
    {
        global $wpdb;
        if (RUNEVEL_EDITION !== 'pro' || Runevel_Table_Namespace::moving()) {
            return false;
        }
        $quiet = $wpdb->suppress_errors(true);
        try {
            $table = Runevel_Table_Namespace::table(self::TABLE_SUFFIX);
            if (self::status($table) === null) {
                $collation = $wpdb->get_charset_collate();
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The charset and collation come from this wpdb connection; the table identifier and owner marker are bound.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Identifier and comment are prepared; charset comes from WordPress wpdb configuration.
                $created = $wpdb->query($wpdb->prepare("CREATE TABLE IF NOT EXISTS %i (
                    counter_key char(64) NOT NULL,
                    hits bigint unsigned NOT NULL,
                    last_hit datetime NOT NULL,
                    PRIMARY KEY (counter_key)
                ) ENGINE=InnoDB {$collation} COMMENT=%s", $table, self::marker()));
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                if ($created === false) { return false; }
            }
            return self::owns($table);
        } catch (Throwable $error) {
            return false;
        } finally {
            $wpdb->suppress_errors($quiet);
        }
    }

    public static function key(string $rule_id, ?array $creation): string
    {
        return $creation === null ? $rule_id : hash('sha256', $rule_id . ':' . $creation['version']);
    }

    public static function record(string $key): void
    {
        global $wpdb;
        if (RUNEVEL_EDITION !== 'pro' || preg_match('/^[a-f0-9]{64}$/D', $key) !== 1) {
            return;
        }
        $quiet = $wpdb->suppress_errors(true);
        try {
            $table = Runevel_Table_Namespace::table(self::TABLE_SUFFIX);
            if (!self::has_marker($table, self::status($table))) { return; }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One native update accumulates the aggregate under concurrent requests.
            $wpdb->query($wpdb->prepare("INSERT INTO %i (counter_key,hits,last_hit) VALUES (%s,1,%s)
                ON DUPLICATE KEY UPDATE hits=LEAST(hits,2147483646)+1,last_hit=GREATEST(last_hit,VALUES(last_hit))",
                $table, $key, gmdate('Y-m-d H:i:s')));
        } catch (Throwable $error) {
            // A metrics storage failure must not interrupt the response.
        } finally {
            $wpdb->suppress_errors($quiet);
        }
    }

    /** Null means statistics are unavailable; a missing key in a result means no hits yet. */
    public static function read(array $keys): ?array
    {
        global $wpdb;
        if (RUNEVEL_EDITION !== 'pro' || !current_user_can('runevel_manage_settings')) { return null; }
        $keys = array_values(array_unique(array_filter($keys, static fn($key): bool =>
            is_string($key) && preg_match('/^[a-f0-9]{64}$/D', $key) === 1)));
        if ($keys === array()) { return array(); }
        if (count($keys) > Runevel_Redirect_Model::MAX_RULES) { return null; }
        $quiet = $wpdb->suppress_errors(true);
        try {
            $tables = self::owned_tables();
            if (!$tables) { return null; }
            $slots = implode(',', array_fill(0, count($keys), '%s'));
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Slots are generated solely by array_fill; counter keys and the table identifier are bound separately.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The list is constructed solely from a bounded number of placeholders.
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT counter_key,hits,last_hit FROM %i WHERE counter_key IN ({$slots})",
                array_merge(array($tables[self::TABLE_SUFFIX]), $keys)), ARRAY_A);
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            return $wpdb->last_error === '' && is_array($rows) ? array_column($rows, null, 'counter_key') : null;
        } catch (Throwable $error) {
            return null;
        } finally {
            $wpdb->suppress_errors($quiet);
        }
    }
}
