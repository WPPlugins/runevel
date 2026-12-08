<?php

declare(strict_types=1);

if (!defined('ABSPATH')) { exit; }

/** Backend-specific synchronization and bounded reads on the WordPress connection. */
final class Runevel_Database
{
    /** @var array<string,array{handle:resource,legacy:resource|null,depth:int}> */
    private static array $sqlite_locks = array();

    public static function is_sqlite(): bool
    {
        global $wpdb;
        return (class_exists('WP_SQLite_DB', false) && $wpdb instanceof WP_SQLite_DB)
            || (defined('DB_ENGINE') && DB_ENGINE === 'sqlite');
    }

    private static function sqlite_driver(): object
    {
        global $wpdb;
        if (!is_callable(array($wpdb, 'get_driver'))) { throw new RuntimeException('sqlite_driver_unsupported'); }
        $driver = $wpdb->get_driver();
        if (!is_object($driver) || !is_callable(array($driver, 'inTransaction'))
            || !is_callable(array($driver, 'get_sqlite_pdo'))) { throw new RuntimeException('sqlite_driver_unsupported'); }
        return $driver;
    }

    public static function autocommit_enabled(): bool
    {
        global $wpdb;
        if (self::is_sqlite()) {
            // SQLite has no MySQL @@autocommit variable. Its real transaction
            // state defines whether this connection is in automatic commit mode.
            try { return !self::sqlite_driver()->inTransaction(); }
            catch (Throwable $error) { return false; }
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This is live session state; cached values could allow a caller's transaction to be committed.
        $enabled = $wpdb->get_var('SELECT @@session.autocommit');
        return $wpdb->last_error === '' && (string) $enabled === '1';
    }

    /** Keep the SQLite object alive so a reconnect cannot reuse its identity. */
    public static function connection_identity(): object|string|null
    {
        global $wpdb;
        if (self::is_sqlite()) {
            try { return self::sqlite_driver()->get_sqlite_pdo(); }
            catch (Throwable $error) { return null; }
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A snapshot is valid only on the same live database session; a cached connection ID would hide reconnects.
        $id = $wpdb->get_var('SELECT CONNECTION_ID()');
        return $wpdb->last_error === '' && is_scalar($id) && ctype_digit((string) $id) ? (string) $id : null;
    }

    /**
     * Read owned backup rows through wpdb in primary-key order on the caller's snapshot.
     *
     * The filter contains only caller-owned SQL with placeholders. Section readers may
     * supply a known unique key to retain their established export order.
     */
    public static function read_rows(string $table, array $fields = array(), string $filter = '',
        array $filter_args = array(), ?string $unique_key = null): Generator
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Use current column types and sizes on the same snapshot as the export.
        $columns = $wpdb->get_results($wpdb->prepare('SHOW FULL COLUMNS FROM %i', $table), ARRAY_A);
        if ($wpdb->last_error !== '' || !$columns) { throw new RuntimeException('backup_columns'); }
        $types = array_column($columns, 'Type', 'Field');

        if ($unique_key === null) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The live primary key determines lossless page boundaries.
            $indexes = $wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i WHERE Key_name=%s', $table, 'PRIMARY'), ARRAY_A);
            if ($wpdb->last_error !== '' || !$indexes) { throw new RuntimeException('backup_primary_key'); }
            $primary = array_column($indexes, 'Column_name', 'Seq_in_index');
            ksort($primary, SORT_NUMERIC);
            $primary = array_values($primary);
        } else {
            $primary = array($unique_key);
        }
        $numeric = array();
        foreach ($primary as $column) {
            $type = $types[$column] ?? '';
            $numeric[$column] = preg_match('/^(?:tinyint|smallint|mediumint|int|integer|bigint)\\b/i', $type) === 1;
            if (!$numeric[$column] && preg_match('/^(?:char|varchar)\\([0-9]+\\)$/iD', $type) !== 1) {
                throw new RuntimeException('backup_primary_type');
            }
        }

        $selected = $fields ?: array_keys($types);
        $projection = $fields ? implode(',', array_fill(0, count($fields), '%i')) : '*';
        $sqlite = self::is_sqlite();
        // SQLite DECIMAL is floating point in the adapter; SIGNED preserves native int64 cursors.
        $integer_cast = $sqlite ? 'CAST(%s AS SIGNED)' : 'CAST(%s AS DECIMAL(65,0))';
        $size = $sqlite ? 'COALESCE(LENGTH(HEX(%i)),0)' : 'COALESCE(LENGTH(%i),0)';
        $sizes = implode(' + ', array_fill(0, count($selected), $size));
        $page_budget = $sqlite ? 524288 : 262144;
        $order = implode(',', array_fill(0, count($primary), '%i ASC'));
        $cursor = null;
        while (true) {
            $args = array_merge(array($table), $filter_args);
            $where = $filter;
            if ($cursor !== null) {
                $branches = array();
                foreach ($primary as $position => $column) {
                    $parts = array();
                    for ($prior = 0; $prior <= $position; ++$prior) {
                        $name = $primary[$prior];
                        $operator = $prior === $position ? ' > ' : ' = ';
                        $parts[] = '%i' . $operator . ($numeric[$name] ? $integer_cast : '%s');
                        $args[] = $name;
                        $args[] = $cursor[$name];
                    }
                    $branches[] = '(' . implode(' AND ', $parts) . ')';
                }
                $where .= ($filter === '' ? ' WHERE (' : ' AND (') . implode(' OR ', $branches) . ')';
            }
            $args = array_merge($args, $primary);
            $tail = $where . ' ORDER BY ' . $order;

            // Measure before fetching payloads. SQLite LENGTH(text) stops at NUL;
            // HEX preserves all bytes and uses two characters per byte.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Every identifier, filter value, cursor and limit is bound; the SQL fragments are closed expressions and placeholders.
            $lengths = $wpdb->get_col($wpdb->prepare('SELECT ' . $sizes . ' FROM %i' . $tail . ' LIMIT %d', array_merge($selected, $args, array(128))));
            if ($wpdb->last_error !== '' || !is_array($lengths)) { throw new RuntimeException('backup_page_sizes'); }
            if (!$lengths) { break; }
            $limit = 0;
            $units = 0;
            foreach ($lengths as $length) {
                if (!is_numeric($length) || (int) $length < 0) { throw new RuntimeException('backup_row_size'); }
                $units += (int) $length;
                if ($limit > 0 && $units > $page_budget) { break; }
                ++$limit;
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Same bounded prepared range as the size read. The only literal projection is the closed * for a fully owned table.
            $rows = $wpdb->get_results($wpdb->prepare('SELECT ' . $projection . ' FROM %i' . $tail . ' LIMIT %d', array_merge($fields, $args, array($limit))), ARRAY_A);
            if ($wpdb->last_error !== '' || !is_array($rows) || count($rows) !== $limit) {
                throw new RuntimeException('backup_page_rows');
            }
            $wpdb->flush();
            foreach ($rows as $row) {
                $next = array();
                foreach ($primary as $column) {
                    $value = $row[$column] ?? null;
                    if ((!is_string($value) && !is_int($value))
                        || ($numeric[$column] && preg_match('/^-?[0-9]+$/D', (string) $value) !== 1)) {
                        throw new RuntimeException('backup_cursor_value');
                    }
                    $next[$column] = (string) $value;
                }
                if ($next === $cursor) { throw new RuntimeException('backup_cursor_stalled'); }
                $cursor = $next;
                yield $row;
            }
            unset($rows, $row);
        }
    }

    /** Begin a consistent transaction without implicitly committing a caller's work. */
    public static function begin_snapshot(): bool
    {
        return self::start_transaction('REPEATABLE READ', true);
    }

    /** Preserve the session isolation unless a writer explicitly requires another level. */
    public static function begin_transaction(?string $isolation = null): bool
    {
        return self::start_transaction($isolation, false);
    }

    /** Prepare a writer's next transaction without starting or ending a caller's work. */
    public static function prepare_write_scope(): bool
    {
        return self::autocommit_enabled() && self::transaction_boundary(null);
    }

    private static function transaction_boundary(?string $isolation): bool
    {
        global $wpdb;
        if ($isolation !== null && !in_array($isolation, array('REPEATABLE READ', 'READ COMMITTED'), true)) { return false; }
        if (self::is_sqlite()) {
            try {
                // The official adapter maps START TRANSACTION to BEGIN IMMEDIATE.
                // Its SQL START would commit a previous transaction, so inspect it first.
                if (self::sqlite_driver()->inTransaction()) { return false; }
            } catch (Throwable $error) { return false; }
        } else {
            $guard = $isolation === 'READ COMMITTED' ? 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED'
                : ($isolation === 'REPEATABLE READ' ? 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' : 'SET TRANSACTION READ WRITE');
            $suppressed = $wpdb->suppress_errors(true);
            try {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $guard is one of three closed SQL literals. SET TRANSACTION rejects a caller's active transaction; READ WRITE leaves its session isolation unchanged. The expected refusal is handled by the caller as an error result.
                if ($wpdb->query($guard) === false) { return false; }
            } finally { $wpdb->suppress_errors($suppressed); }
        }
        return true;
    }

    private static function start_transaction(?string $isolation, bool $snapshot): bool
    {
        global $wpdb;
        if (!self::transaction_boundary($isolation)) { return false; }
        if (!self::is_sqlite() && $snapshot) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Execute this fixed transaction-control literal on the current connection; there are no interpolated values.
            return $wpdb->query('START TRANSACTION WITH CONSISTENT SNAPSHOT') !== false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Execute this fixed transaction-control literal. SQLite's official adapter supplies a real write lock and consistent snapshot.
        return $wpdb->query('START TRANSACTION') !== false;
    }

    /** Check and hold the exact table's engine within a namespace transaction. */
    public static function transactional_table(string $table): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Acquire the exact table's metadata lock before the engine check.
        if ($wpdb->query($wpdb->prepare('SELECT 1 FROM %i LIMIT 1', $table)) === false) { return false; }
        if (self::is_sqlite()) { return true; }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This is the live engine for the table that will be written within the transaction.
        $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name=%s', $table), ARRAY_A);
        return ($status['Name'] ?? '') === $table && strtoupper($status['Engine'] ?? '') === 'INNODB';
    }

    /** Run one owned schema statement and handle the database error at its source. @return true|WP_Error */
    public static function apply_schema_statement(string $statement)
    {
        global $wpdb;
        $suppressed = $wpdb->suppress_errors(true);
        try {
            dbDelta($statement);
            return $wpdb->last_error === ''
                ? true : new WP_Error('navira_schema_write', Runevel_Copy::text('error.database_schema'));
        } finally {
            $wpdb->suppress_errors($suppressed);
        }
    }

    /** All sites sharing the SQLite database use the same uploads directory for locks. */
    private static function sqlite_lock_directory(): ?string
    {
        $main = is_multisite() ? get_main_site_id(get_main_network_id()) : get_current_blog_id();
        if ($main < 1) { return null; }
        $switched = $main !== get_current_blog_id();
        if ($switched) { switch_to_blog($main); }
        try {
            $uploads = wp_upload_dir(null, false);
        } finally {
            if ($switched) { restore_current_blog(); }
        }
        $base = $uploads['basedir'] ?? null;
        if (!empty($uploads['error']) || !is_string($base) || !path_is_absolute($base) || wp_is_stream($base)
            || (!is_dir($base) && !wp_mkdir_p($base))) { return null; }
        $resolved = realpath($base);
        if (!is_string($resolved)) { return null; }
        $path = rtrim(wp_normalize_path($resolved), '/');
        foreach (array('runevel', 'sqlite-locks') as $component) {
            $path .= '/' . $component;
            if (is_link($path) || (!is_dir($path) && !wp_mkdir_p($path))) { return null; }
            $actual = realpath($path);
            if (!is_string($actual) || wp_normalize_path($actual) !== $path) { return null; }
        }
        return $path;
    }

    /** Verify that the opened regular file still corresponds to the requested entry. */
    private static function sqlite_lock_file_matches($handle, string $path): bool
    {
        clearstatcache(true, $path);
        $stat = fstat($handle);
        $entry = @lstat($path);
        return is_array($stat) && is_array($entry) && ($entry['mode'] & 0170000) === 0100000
            && $stat['dev'] === $entry['dev'] && $stat['ino'] === $entry['ino'];
    }

    private static function sqlite_lock_until($handle, int $deadline): bool
    {
        do {
            if (flock($handle, LOCK_EX | LOCK_NB)) { return true; }
            if (hrtime(true) >= $deadline) { return false; }
            usleep(10000);
        } while (true);
    }

    /** Return the same strict '1'/'0' convention as MySQL GET_LOCK. */
    public static function get_lock(string $name, int $timeout = 0): string
    {
        global $wpdb;
        if ($name === '' || strlen($name) > 64 || $timeout < 0 || $timeout > 30) { return '0'; }
        if (!self::is_sqlite()) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory locks belong to the current live connection and must not be cached.
            return (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,%d)', $name, $timeout)) === '1' ? '1' : '0';
        }
        if (!defined('DB_PATH') || !is_string(DB_PATH) || DB_PATH === '') { return '0'; }
        $database = realpath(DB_PATH);
        if (!is_string($database) || !is_file($database)) { return '0'; }
        $key = hash('sha256', $database . "\0" . $name);
        if (isset(self::$sqlite_locks[$key])) { ++self::$sqlite_locks[$key]['depth']; return '1'; }
        $directory = self::sqlite_lock_directory();
        if ($directory === null) { return '0'; }
        $name = '.runevel-lock-' . $key;
        $path = $directory . '/' . $name;
        if (is_link($path) || (file_exists($path) && !is_file($path))) { return '0'; }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- An empty SQLite sidecar needs an OS-held advisory file lock; WordPress whole-file APIs cannot provide mutual exclusion or automatic crash release.
        $handle = @fopen($path, 'c+b');
        if (!is_resource($handle)) { return '0'; }
        $deadline = hrtime(true) + $timeout * 1000000000;
        $legacy = null;
        try {
            if (!self::sqlite_lock_file_matches($handle, $path)) { return '0'; }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Protect the empty lock inode created within WordPress uploads.
            if (!@chmod($path, 0600) || !self::sqlite_lock_until($handle, $deadline)) { return '0'; }
            // Coordinate with requests still running the previous release when
            // its lock already exists. Never create or modify the old file.
            $old = dirname($database) . '/' . $name;
            if ($old !== $path && (file_exists($old) || is_link($old))) {
                if (is_link($old) || !is_file($old)) { return '0'; }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Read-only compatibility with the previous release's empty lock inode.
                $legacy = @fopen($old, 'rb');
                if (!is_resource($legacy) || !self::sqlite_lock_file_matches($legacy, $old)
                    || !self::sqlite_lock_until($legacy, $deadline)) { return '0'; }
            }
            self::$sqlite_locks[$key] = array('handle' => $handle, 'legacy' => $legacy, 'depth' => 1);
            return '1';
        } finally {
            if (!isset(self::$sqlite_locks[$key])) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing either handle releases its OS lock on every unsuccessful acquisition.
                if (is_resource($legacy)) { fclose($legacy); }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing releases the new OS lock even if the legacy acquisition failed.
                fclose($handle);
            }
        }
    }

    public static function release_lock(string $name): bool
    {
        global $wpdb;
        if (!self::is_sqlite()) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the advisory lock on its live MySQL connection, including MySQL's nested acquisition count.
            return (string) $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name)) === '1';
        }
        $database = defined('DB_PATH') && is_string(DB_PATH) ? realpath(DB_PATH) : false;
        if (!is_string($database)) { return false; }
        $key = hash('sha256', $database . "\0" . $name);
        if (!isset(self::$sqlite_locks[$key])) { return false; }
        if (--self::$sqlite_locks[$key]['depth'] > 0) { return true; }
        $lock = self::$sqlite_locks[$key];
        unset(self::$sqlite_locks[$key]);
        $released = flock($lock['handle'], LOCK_UN);
        if (is_resource($lock['legacy'])) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the compatibility lock without changing the historical inode.
            fclose($lock['legacy']);
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing releases the OS lock even when the request terminates unexpectedly; never unlink a shared lock inode.
        fclose($lock['handle']);
        return $released;
    }
}
