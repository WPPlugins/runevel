<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Opt-in per-blog 404 aggregates. No request values are stored in clear text. */
final class Runevel_Redirect_Log
{
    public const CONFIG = 'log_policy';
    public const MAX_ROWS = 10000;
    public const RETENTION_DAYS = 30;
    private const RETENTION_HOOK = 'runevel_redirect_log_retention';

    public static function validate_policy(mixed $value): array|WP_Error
    {
        if ($value === array()) { return array(); }
        if (!is_array($value) || count($value) !== 2 || !is_int($value['days'] ?? null)
            || $value['days'] < 1 || $value['days'] > self::RETENTION_DAYS
            || !is_array($value['exclude'] ?? null) || !array_is_list($value['exclude']) || count($value['exclude']) > 50) {
            return Runevel_Redirect_Model::error('log_policy');
        }
        $paths = array();
        foreach ($value['exclude'] as $entry) {
            if (!is_string($entry)) { return Runevel_Redirect_Model::error('log_exclude'); }
            $section = str_ends_with($entry, '/*');
            $path = Runevel_Redirect_Model::path($section ? substr($entry, 0, -1) : $entry);
            if (is_wp_error($path) || ($section && $path === '/')) {
                return Runevel_Redirect_Model::error('log_exclude');
            }
            $path = $path === '/' ? $path : rtrim($path, '/');
            $paths[$path . ($section ? '/*' : '')] = true;
        }
        $paths = array_keys($paths);
        sort($paths, SORT_STRING);
        return $value['days'] === self::RETENTION_DAYS && !$paths ? array()
            // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- This is the log retention policy array, not a WP_Query argument.
            : array('days' => $value['days'], 'exclude' => $paths);
    }

    public static function retention_days(array $record): int
    {
        return $record[self::CONFIG]['days'] ?? self::RETENTION_DAYS;
    }

    private static function cutoff(array $record): string
    {
        return gmdate('Y-m-d H:i:s', time() - self::retention_days($record) * DAY_IN_SECONDS);
    }

    private static function excluded(string $path, array $record): bool
    {
        $path = $path === '/' ? $path : rtrim($path, '/');
        foreach ($record[self::CONFIG]['exclude'] ?? array() as $excluded) {
            if (str_ends_with($excluded, '/*')) {
                $section = substr($excluded, 0, -2);
                if ($path === $section || str_starts_with($path, $section . '/')) { return true; }
            } elseif ($path === $excluded) {
                return true;
            }
        }
        return false;
    }

    public static function register(): void
    {
        add_action('init', array(__CLASS__, 'schedule'), 25);
        add_action('init', static function (): void {
            add_action(Runevel_Client_WP::cron_hook(self::RETENTION_HOOK), array(__CLASS__, 'trim'));
        }, -999);
    }

    public static function schedule(): void
    {
        if (wp_doing_cron() || !self::owned() || wp_next_scheduled(Runevel_Client_WP::cron_hook(self::RETENTION_HOOK))) {
            return;
        }
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', Runevel_Client_WP::cron_hook(self::RETENTION_HOOK));
    }

    public static function trim(): bool
    {
        global $wpdb;
        if (Runevel_Database::get_lock(self::lock(), 0) !== '1') {
            return false;
        }
        try {
            $record = Runevel_Redirect_Store::read();
            if (is_wp_error($record) || !self::owned()) {
                return false;
            }
            $oldest = self::cutoff($record);
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Opt-in owned 404 aggregation, retention and bounded eviction use live lock-protected rows; schema/marker checks and masked path/hash storage are preserved without an independent stale cache. */ return $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE last_seen < %s', self::table(), $oldest)) !== false;
        } finally {
            Runevel_Database::release_lock(self::lock());
        }
    }

    public static function table(): string
    {
        global $wpdb;
        return Runevel_Table_Namespace::table('seo_redirect_404');
    }

    private static function marker(): string
    {
        return 'navira.redirect-404.v1:' . get_current_blog_id() . ':' . hash('sha256', Runevel_Redirect_Model::origin());
    }

    private static function lock(): string
    {
        global $wpdb;
        return 'navira404:' . substr(hash('sha256', DB_NAME . ':' . $wpdb->prefix), 0, 48);
    }

    public static function owns_legacy_table(string $table): bool
    {
        global $wpdb;
        return $table === $wpdb->prefix . 'navira_seo_redirect_404' && self::owned(false, $table);
    }

    private static function owned(bool $create = false, ?string $table = null): bool
    {
        global $wpdb;
        $table = $table ?? self::table();
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Opt-in owned 404 aggregation, retention and bounded eviction use live lock-protected rows; schema/marker checks and masked path/hash storage are preserved without an independent stale cache. */ $meta = $wpdb->get_row($wpdb->prepare(
            'SELECT ENGINE,TABLE_COMMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',
            $table), ARRAY_A);
        if ($meta === null && $create) {
            $collation = $wpdb->get_charset_collate();
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- The explicit opt-in logger creates its missing owned table only, with a prepared identifier/comment and full engine/columns/index/ownership-marker validation; existing foreign tables are never altered. */ $created = $wpdb->query($wpdb->prepare("CREATE TABLE %i (
                path_hash char(64) NOT NULL,
                path_shape varchar(512) NOT NULL,
                visits bigint unsigned NOT NULL,
                first_seen datetime NOT NULL,
                last_seen datetime NOT NULL,
                PRIMARY KEY (path_hash), KEY last_seen (last_seen)
            ) ENGINE=InnoDB {$collation} COMMENT=%s", $table, self::marker())); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The charset/collation clause comes from WordPress wpdb server configuration; the table identifier and ownership comment use prepare() placeholders.
            if ($created === false) {
                return false;
            }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Opt-in owned 404 aggregation, retention and bounded eviction use live lock-protected rows; schema/marker checks and masked path/hash storage are preserved without an independent stale cache. */ $meta = $wpdb->get_row($wpdb->prepare(
                'SELECT ENGINE,TABLE_COMMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',
                $table), ARRAY_A);
        }
        if (!is_array($meta) || $meta['ENGINE'] !== 'InnoDB' || $meta['TABLE_COMMENT'] !== self::marker()) {
            return false;
        }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Opt-in owned 404 aggregation, retention and bounded eviction use live lock-protected rows; schema/marker checks and masked path/hash storage are preserved without an independent stale cache. */ $columns = $wpdb->get_results($wpdb->prepare(
            'SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s ORDER BY ORDINAL_POSITION',
            $table), ARRAY_A);
        $expected = array('path_hash' => 'char(64)', 'path_shape' => 'varchar(512)',
            'visits' => 'bigint unsigned', 'first_seen' => 'datetime', 'last_seen' => 'datetime');
        if (count($columns) !== count($expected)) {
            return false;
        }
        foreach ($columns as $column) {
            $type = preg_replace('/^bigint\([0-9]+\)/', 'bigint', strtolower($column['COLUMN_TYPE']));
            if (($expected[$column['COLUMN_NAME']] ?? '') !== $type || $column['IS_NULLABLE'] !== 'NO') {
                return false;
            }
            unset($expected[$column['COLUMN_NAME']]);
        }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Opt-in owned 404 aggregation, retention and bounded eviction use live lock-protected rows; schema/marker checks and masked path/hash storage are preserved without an independent stale cache. */ $indexes = $wpdb->get_results($wpdb->prepare(
            'SELECT INDEX_NAME,COLUMN_NAME,NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s ORDER BY INDEX_NAME,SEQ_IN_INDEX',
            $table), ARRAY_A);
        return $expected === array() && $indexes === array(
            array('INDEX_NAME' => 'last_seen', 'COLUMN_NAME' => 'last_seen', 'NON_UNIQUE' => '1'),
            array('INDEX_NAME' => 'PRIMARY', 'COLUMN_NAME' => 'path_hash', 'NON_UNIQUE' => '0'));
    }

    /** Unknown segments are hidden, even if a credential was embedded in a path. */
    public static function shape(string $path): string
    {
        $segments = explode('/', $path);
        foreach ($segments as &$segment) {
            if ($segment !== '') {
                $segment = '{segment}';
            }
        }
        unset($segment);
        return implode('/', $segments);
    }

    private static function path_hash(string $path, int $at): string
    {
        return hash_hmac('sha256', gmdate('Y-m-d', $at) . ':' . $path, wp_salt('nonce') . ':' . get_current_blog_id());
    }

    public static function record(string $path): bool
    {
        global $wpdb;
        $owner = Runevel_SEO_Owner::read();
        $record = Runevel_Redirect_Store::read();
        $canonical = Runevel_Redirect_Model::path($path);
        if (is_wp_error($owner) || ($owner['groups']['redirects']['mode'] ?? '') !== 'active'
            || is_wp_error($record) || !$record['log_enabled'] || is_wp_error($canonical)
            || self::excluded($canonical, $record)
            || Runevel_Redirect_Model::protected_path($canonical)
            || Runevel_Database::get_lock(self::lock(), 0) !== '1') {
            return false;
        }
        try {
            if (!self::owned(true)) {
                return false;
            }
            $table = self::table();
            $at = time();
            $now = gmdate('Y-m-d H:i:s', $at);
            $oldest = self::cutoff($record);
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Opt-in owned 404 aggregation, retention and bounded eviction use live lock-protected rows; schema/marker checks and masked path/hash storage are preserved without an independent stale cache. */ if ($wpdb->query($wpdb->prepare('DELETE FROM %i WHERE last_seen < %s', $table, $oldest)) === false) {
                return false;
            }
            // Keyed aggregation cannot disclose an IP, cookie, query or token.
            $hash = self::path_hash($canonical, $at);
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Opt-in owned 404 aggregation, retention and bounded eviction use live lock-protected rows; schema/marker checks and masked path/hash storage are preserved without an independent stale cache. */ $existing = $wpdb->get_var($wpdb->prepare('SELECT path_hash FROM %i WHERE path_hash=%s', $table, $hash));
            if ($wpdb->last_error !== '') { return false; }
            if ($existing === null) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Opt-in owned 404 aggregation, retention and bounded eviction use live lock-protected rows; schema/marker checks and masked path/hash storage are preserved without an independent stale cache. */ $row_count = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table));
                if ($wpdb->last_error !== '' || (!is_int($row_count) && !is_string($row_count)) || !ctype_digit((string) $row_count)) { return false; }
                if ((int) $row_count >= self::MAX_ROWS) {
                    /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Opt-in owned 404 aggregation, retention and bounded eviction use live lock-protected rows; schema/marker checks and masked path/hash storage are preserved without an independent stale cache. */ if ($wpdb->query($wpdb->prepare('DELETE FROM %i ORDER BY last_seen,path_hash LIMIT 1', $table)) !== 1) {
                        return false;
                    }
                }
            }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Opt-in owned 404 aggregation, retention and bounded eviction use live lock-protected rows; schema/marker checks and masked path/hash storage are preserved without an independent stale cache. */ return $wpdb->query($wpdb->prepare("INSERT INTO %i (path_hash,path_shape,visits,first_seen,last_seen)
                VALUES (%s,%s,1,%s,%s) ON DUPLICATE KEY UPDATE visits=LEAST(visits,2147483646)+1,last_seen=VALUES(last_seen)",
                $table, $hash, self::shape($canonical), $now, $now)) !== false;
        } finally {
            Runevel_Database::release_lock(self::lock());
        }
    }

    public static function read(int $limit = 100)
    {
        if (!current_user_can('runevel_manage_settings')) {
            return Runevel_Redirect_Model::error('forbidden', 403);
        }
        return self::read_rows(max(1, min(100, $limit)));
    }

    /** Return every retained daily aggregate in the inclusive UTC date range. */
    public static function export_rows(string $from, string $to): array|WP_Error
    {
        if (RUNEVEL_EDITION !== 'pro' || !current_user_can('runevel_manage_settings')) {
            return Runevel_Redirect_Model::error('forbidden', 403);
        }
        $owner = Runevel_SEO_Owner::read();
        if (is_wp_error($owner)) { return $owner; }
        if (($owner['groups']['redirects']['mode'] ?? '') !== 'active') {
            return Runevel_Redirect_Model::error('forbidden', 403);
        }
        if (!self::valid_export_day($from) || !self::valid_export_day($to) || ($from !== '' && $to !== '' && $from > $to)) {
            return self::export_period_error();
        }

        return self::read_rows(self::MAX_ROWS, $from, $to);
    }

    public static function export_period_error(): WP_Error
    {
        return new WP_Error('navira_redirect_log_export_period', Runevel_Copy::text('seo.redirect_editor.log_export_period_error'),
            array('status' => 400));
    }

    private static function valid_export_day(string $day): bool
    {
        return $day === '' || (preg_match('/^([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})$/D', $day, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]));
    }

    private static function read_rows(int $limit, string $from = '', string $to = ''): array|WP_Error
    {
        global $wpdb;
        $owned = self::owned();
        if ($wpdb->last_error !== '') { return self::read_error(); }
        if (!$owned) {
            return array();
        }
        $record = Runevel_Redirect_Store::read();
        if (is_wp_error($record)) { return $record; }

        $oldest = max(self::cutoff($record), $from === '' ? '' : $from . ' 00:00:00');
        $newest = $to === '' ? '9999-12-31 23:59:59' : $to . ' 23:59:59';
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The owned log is read with its live retention bound and exact UTC dates; it has no WordPress entity API. */ $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT path_hash,path_shape,visits,first_seen,last_seen FROM %i WHERE last_seen >= %s AND last_seen <= %s ORDER BY last_seen DESC,path_hash LIMIT %d',
            self::table(), $oldest, $newest, $limit), ARRAY_A);
        if ($wpdb->last_error !== '') { return self::read_error(); }
        return $rows;
    }

    public static function lookup(string $source): array|WP_Error
    {
        global $wpdb;
        if (RUNEVEL_EDITION !== 'pro' || !current_user_can('runevel_manage_settings')) {
            return Runevel_Redirect_Model::error('forbidden', 403);
        }
        $path = Runevel_Redirect_Model::editor_source(trim($source), 'exact');
        if (is_wp_error($path) || Runevel_Redirect_Model::protected_path($path)) {
            return Runevel_Redirect_Model::error('log_search_path');
        }
        $owned = self::owned();
        if ($wpdb->last_error !== '') { return self::read_error(); }
        if (!$owned) { return array('visits' => 0); }
        $record = Runevel_Redirect_Store::read();
        if (is_wp_error($record)) { return $record; }

        $now = time();
        $days = self::retention_days($record);
        $hashes = array();
        for ($day = 0; $day <= $days; $day++) {
            $hashes[] = self::path_hash($path, $now - $day * DAY_IN_SECONDS);
        }
        $bindings = implode(',', array_fill(0, count($hashes), '%s'));
        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Each daily path hash has its own generated %s slot.
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The values and table use placeholders; only the bounded placeholder list is built dynamically. */
        $visits = $wpdb->get_var($wpdb->prepare("SELECT SUM(visits) FROM %i WHERE last_seen >= %s AND path_hash IN ($bindings)",
            self::table(), gmdate('Y-m-d H:i:s', $now - $days * DAY_IN_SECONDS), ...$hashes));
        // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        if ($wpdb->last_error !== '') { return self::read_error(); }
        return $visits === null ? array('visits' => 0) : array('visits' => (int) $visits, 'source' => $path);
    }

    private static function read_error(): WP_Error
    {
        return new WP_Error('navira_redirect_log_read', Runevel_Copy::text('error.read_unavailable'), array('status' => 503, 'field' => 'storage'));
    }

    public static function purge(bool $confirmed, ?array $selected = null)
    {
        global $wpdb;
        if (!current_user_can('runevel_manage_settings')) {
            return Runevel_Redirect_Model::error('forbidden', 403);
        }
        if (!$confirmed) {
            return Runevel_Redirect_Model::error('approval_required');
        }
        if ($selected !== null) {
            if (RUNEVEL_EDITION !== 'pro') { return Runevel_Redirect_Model::error('forbidden', 403); }
            if (!array_is_list($selected) || !$selected || count($selected) > 100) {
                return Runevel_Redirect_Model::error('log_selection');
            }
            foreach ($selected as $hash) {
                if (!is_string($hash) || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
                    return Runevel_Redirect_Model::error('log_selection');
                }
            }
            $selected = array_values(array_unique($selected));
        }
        if (Runevel_Database::get_lock(self::lock(), 0) !== '1') {
            return Runevel_Redirect_Model::error('log_conflict', 409);
        }
        try {
            if (!self::owned()) {
                return Runevel_Redirect_Model::error('log_ownership', 409);
            }
            if ($selected === null) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The capability-checked, owned log can be cleared after explicit confirmation. */
                $count = $wpdb->query($wpdb->prepare('DELETE FROM %i', self::table()));
            } else {
                $bindings = implode(',', array_fill(0, count($selected), '%s'));
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only the bounded placeholder list is dynamic; every selected hash is bound. Each selected hash is bound to one generated %s placeholder. */
                $count = $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE path_hash IN ($bindings)", self::table(), ...$selected));
            }
            return $count === false ? Runevel_Redirect_Model::error('log_write', 409) : array('purged' => $count);
        } finally {
            Runevel_Database::release_lock(self::lock());
        }
    }
}
