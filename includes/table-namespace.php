<?php

declare(strict_types=1);

if (!defined('ABSPATH')) { exit; }

/** Per-site table-name transition, separate from historical row/schema migrations. */
final class Runevel_Table_Namespace
{
    public const OPTION = 'runevel_client_table_names_v1';
    private const CORE_V3 = array('shadow_rows', 'entity_records', 'field_schemas', 'entity_types', 'measurement_records');
    private const OPTIONAL_KEYS = array(
        'seo_metadata_records' => array('blog_id', 'object_kind', 'object_id'),
        'seo_metadata_batches' => array('batch_id'),
        'seo_sitemap_rows' => array('blog_id', 'object_kind', 'object_id'),
        'seo_sitemap_counters' => array('blog_id', 'group_slug'),
        'seo_sitemap_fragments' => array('blog_id', 'group_slug', 'page_no'),
        'link_sets' => array('blog_id', 'set_id'),
        'seo_redirect_404' => array('path_hash'),
        'seo_redirect_stats' => array('counter_key'),
    );

    private const OPTIONAL_MARKERS = array(
        'seo_metadata_records' => array('navira_seo_metadata_schema', array('1')),
        'seo_metadata_batches' => array('navira_seo_metadata_schema', array('1')),
        'seo_sitemap_rows' => array('navira_seo_sitemap_schema', array('1','2')),
        'seo_sitemap_counters' => array('navira_seo_sitemap_schema', array('1','2')),
        'seo_sitemap_fragments' => array('navira_seo_sitemap_schema', array('1','2')),
        'link_sets' => array('navira_link_sets_schema', array('1')),
    );

    private static function owned_suffixes(): array
    {
        static $suffixes;
        return $suffixes ??= array_merge(array_keys(Runevel_Storage::legacy_table_names()), self::CORE_V3, array_keys(self::OPTIONAL_KEYS));
    }

    private static function site_prefix(): string
    {
        global $wpdb;
        if (!preg_match('/^[A-Za-z0-9_]+$/D', $wpdb->prefix)) { throw new RuntimeException('table_namespace_prefix'); }
        return $wpdb->prefix;
    }

    public static function table(string $suffix): string
    {
        if (!in_array($suffix, self::owned_suffixes(), true)) { throw new InvalidArgumentException('table_namespace_suffix'); }
        $state = get_option(self::OPTION, array());
        if ($state !== array() && (!self::matches_site($state) || $state['phase'] !== 'current')) {
            throw new RuntimeException('table_namespace_pending');
        }
        return self::site_prefix() . ($state === array() ? 'navira_' : 'runevel_') . $suffix;
    }

    public static function moving(): bool
    {
        $state = get_option(self::OPTION, array());
        return $state !== array() && (!self::matches_site($state) || $state['phase'] !== 'current');
    }

    private static function matches_site($state): bool
    {
        return is_array($state) && ($state['version'] ?? null) === 1
            && ($state['site'] ?? null) === (int) get_current_blog_id()
            && ($state['prefix'] ?? null) === self::site_prefix()
            && in_array($state['phase'] ?? null, array('moving', 'current'), true);
    }

    /** @return true|WP_Error */
    public static function migrate()
    {
        global $wpdb;
        $state = get_option(self::OPTION, array());
        if (self::matches_site($state) && $state['phase'] === 'current') { return true; }
        $lock = 'navira:migration:' . substr(hash('sha256', $wpdb->prefix), 0, 40);
        if (Runevel_Database::get_lock($lock, 10) !== '1') {
            return new WP_Error('runevel_table_namespace_busy', Runevel_Copy::text('error.job_busy'));
        }
        $suppressed = $wpdb->suppress_errors(true);
        try {
            // Refresh the site's journal after acquiring the same lock used by schema upgrades.
            foreach (array(self::OPTION, 'alloptions', 'notoptions') as $key) { wp_cache_delete($key, 'options'); }
            $state = get_option(self::OPTION, array());
            if ($state !== array() && !self::matches_site($state)) { throw new RuntimeException('table_namespace_journal'); }
            if (($state['phase'] ?? '') === 'current') { return true; }
            if ((int) get_option(Runevel_Client_Options::name('navira_schema_version'), 0) !== Runevel_Storage::SCHEMA_VERSION
                || !hash_equals(Runevel_Migration_003::CHECKSUM, (string) get_option(Runevel_Client_Options::name(Runevel_Storage::MIGRATION_CHECKSUM_OPTION), ''))
                || !Runevel_Database::prepare_write_scope()) {
                throw new RuntimeException('table_namespace_schema');
            }

            [$legacy, $current] = self::layout();
            if ($legacy !== array() && $current !== array()) { throw new RuntimeException('table_namespace_collision'); }
            if ($state === array()) {
                if ($current !== array() || is_wp_error(Runevel_Storage::verify_schema(true))
                    || is_wp_error(Runevel_Migration_003::verify_v3_schema())) {
                    throw new RuntimeException('table_namespace_source');
                }
                self::validate_optional($legacy);
                $state = array('version'=>1, 'site'=>(int) get_current_blog_id(), 'prefix'=>self::site_prefix(),
                    'phase'=>'moving', 'tables'=>$legacy);
                self::write_journal($state);
            } elseif (!is_array($state['tables'] ?? null) || $state['tables'] === array()) {
                throw new RuntimeException('table_namespace_journal_tables');
            }

            if ($legacy !== array()) {
                if ($legacy !== $state['tables']) { throw new RuntimeException('table_namespace_legacy_changed'); }
                $pairs = array();
                foreach ($legacy as $suffix=>$fingerprint) {
                    $pairs[self::site_prefix() . 'navira_' . $suffix] = self::site_prefix() . 'runevel_' . $suffix;
                }
                if (Runevel_Database::is_sqlite()) {
                    self::copy_sqlite($pairs, $state['tables']);
                } else {
                    $identifiers = array();
                    foreach ($pairs as $from=>$to) { $identifiers[] = $from; $identifiers[] = $to; }
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Each verified pair contributes two identifier placeholders and two bound names to the single atomic rename.
                    self::execute($wpdb->prepare('RENAME TABLE ' . implode(', ', array_fill(0, count($pairs), '%i TO %i')), $identifiers));
                }
                [$legacy, $current] = self::layout();
            }
            if ($legacy !== array() || $current !== $state['tables']) { throw new RuntimeException('table_namespace_readback'); }
            $state['phase'] = 'current';
            self::write_journal($state);
            return true;
        } catch (Throwable $error) {
            $reason = preg_match('/^table_namespace_[a-z_]+$/D', $error->getMessage())
                ? $error->getMessage() : 'table_namespace_backend';
            return new WP_Error('runevel_table_namespace_failed', Runevel_Copy::text('error.migration'),
                array('reason'=>$reason));
        } finally {
            $wpdb->suppress_errors($suppressed);
            Runevel_Database::release_lock($lock);
        }
    }

    private static function write_journal(array $state): void
    {
        update_option(self::OPTION, $state, false);
        wp_cache_delete(self::OPTION, 'options');
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        if (get_option(self::OPTION, array()) !== $state) { throw new RuntimeException('table_namespace_journal_write'); }
    }

    private static function layout(): array
    {
        global $wpdb;
        $layout = array();
        foreach (array('navira_', 'runevel_') as $namespace) {
            $tables = array();
            foreach (self::owned_suffixes() as $suffix) {
                $name = self::site_prefix() . $namespace . $suffix;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact live ownership-set discovery must see the physical names.
                $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($name)));
                if ($wpdb->last_error !== '' || ($found !== null && $found !== $name)) { throw new RuntimeException('table_namespace_inventory'); }
                if ($found === $name) { $tables[$suffix] = hash('sha256', self::definition($name)); }
            }
            $layout[] = $tables;
        }
        return $layout;
    }

    private static function validate_optional(array $legacy): void
    {
        global $wpdb;
        foreach (self::OPTIONAL_KEYS as $suffix=>$primary) {
            if (!isset($legacy[$suffix])) { continue; }
            $name = self::site_prefix() . 'navira_' . $suffix;
            if (isset(self::OPTIONAL_MARKERS[$suffix])) {
                [$option, $versions] = self::OPTIONAL_MARKERS[$suffix];
                if (!in_array((string)get_option($option, ''), $versions, true)) {
                    throw new RuntimeException('table_namespace_optional_marker');
                }
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The optional storage is accepted only with its owned live shape.
            $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like($name)), ARRAY_A);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify the actual primary key before moving the optional table.
            $rows = $wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i WHERE Key_name=%s', $name, 'PRIMARY'), ARRAY_A);
            $keys = array_column($rows ?: array(), 'Column_name', 'Seq_in_index');
            ksort($keys, SORT_NUMERIC);
            if (($status['Name'] ?? '') !== $name || strtoupper((string)($status['Engine'] ?? '')) !== 'INNODB'
                || array_values($keys) !== $primary || $wpdb->last_error !== ''
                || ($suffix === 'seo_redirect_404' && !Runevel_Redirect_Log::owns_legacy_table($name))
                || ($suffix === 'seo_redirect_stats' && !Runevel_Redirect_Stats::owns_legacy_table($name))) {
                throw new RuntimeException('table_namespace_optional');
            }
        }
    }

    private static function definition(string $table): string
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- SHOW CREATE reads the live definition of an exact owned table without changing the schema.
        $row = $wpdb->get_row($wpdb->prepare('SHOW CREATE TABLE %i', $table), ARRAY_A);
        $sql = $row['Create Table'] ?? null;
        $quote = chr(96);
        $head = 'CREATE TABLE ' . $quote . $table . $quote;
        if ($wpdb->last_error !== '' || !is_string($sql) || !str_starts_with($sql, $head . ' (')) {
            throw new RuntimeException('table_namespace_ddl');
        }
        $definition = substr($sql, strlen($head));
        // Only the table option may vary as new rows arrive. Column AUTO_INCREMENT stays in the fingerprint.
        return preg_replace('/(\n\)[^\r\n]*?)\s+AUTO_INCREMENT=[0-9]+(?=\s|$)/i', '$1', $definition);
    }

    private static function execute(string $sql): int
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Private callers supply bound statements, fixed transaction commands or native DDL from the verified owned table.
        $result = $wpdb->query($sql);
        if ($result === false || $wpdb->last_error !== '') { throw new RuntimeException('table_namespace_statement'); }
        return (int) $result;
    }

    private static function row_digest(string $table): array
    {
        $hash = hash_init('sha256');
        $count = 0;
        foreach (Runevel_Database::read_rows($table) as $row) {
            $bytes = serialize($row);
            hash_update($hash, strlen($bytes) . ':' . $bytes);
            ++$count;
        }
        return array($count, hash_final($hash));
    }

    private static function sqlite_sequence(PDO $connection, string $table): ?int
    {
        $query = $connection->prepare('SELECT seq FROM sqlite_sequence WHERE name=?');
        $query->execute(array($table));
        $value = $query->fetchColumn();
        if ($value === false) { return null; }
        if (!ctype_digit((string)$value) || (string)(int)$value !== (string)$value || (int)$value >= PHP_INT_MAX) {
            throw new RuntimeException('table_namespace_sequence');
        }
        return (int)$value;
    }

    private static function copy_sqlite(array $pairs, array $fingerprints): void
    {
        global $wpdb;
        $connection = Runevel_Database::connection_identity();
        if (!$connection instanceof PDO || !Runevel_Database::begin_transaction()) {
            throw new RuntimeException('table_namespace_transaction');
        }
        try {
            foreach ($pairs as $from=>$to) {
                $suffix = substr($from, strlen(self::site_prefix() . 'navira_'));
                $ddl = self::definition($from);
                if (!hash_equals($fingerprints[$suffix], hash('sha256', $ddl))
                    || preg_match('/\b(?:FOREIGN KEY|REFERENCES)\b/i', $ddl)) {
                    throw new RuntimeException('table_namespace_source_drift');
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Use the ordered live fields when copying raw values.
                $fields = $wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i', $from));
                if ($wpdb->last_error !== '' || !$fields) { throw new RuntimeException('table_namespace_columns'); }
                $expected = self::row_digest($from);
                $sequence = self::sqlite_sequence($connection, $from);
                $quote = chr(96);
                self::execute('CREATE TABLE ' . $quote . $to . $quote . $ddl);
                if ($expected[0] > 0) {
                    $list = implode(',', array_fill(0, count($fields), '%i'));
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Both generated lists contain only identifier placeholders.
                    self::execute($wpdb->prepare("INSERT INTO %i ($list) SELECT $list FROM %i", $to, ...array_merge($fields, $fields, array($from))));
                }
                if ($sequence !== null) {
                    self::execute($wpdb->prepare('ALTER TABLE %i AUTO_INCREMENT = %d', $to, $sequence + 1));
                }
                if (self::definition($to) !== $ddl || self::row_digest($to) !== $expected
                    || self::sqlite_sequence($connection, $to) !== $sequence) {
                    throw new RuntimeException('table_namespace_copy_readback');
                }
            }
            foreach ($pairs as $from=>$to) { self::execute($wpdb->prepare('DROP TABLE %i', $from)); }
            [$legacy, $current] = self::layout();
            if ($legacy !== array() || $current !== $fingerprints || Runevel_Database::connection_identity() !== $connection) {
                throw new RuntimeException('table_namespace_transaction_readback');
            }
            self::execute('COMMIT');
        } catch (Throwable $error) {
            if (Runevel_Database::connection_identity() === $connection) { self::execute('ROLLBACK'); }
            throw $error;
        }
    }
}

