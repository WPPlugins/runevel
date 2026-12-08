<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class Runevel_Community
{
    /** @return array<string,mixed> */
    public static function local_findings(): array
    {
        $inventory = Runevel_Registry::inventory();
        $rows = is_array($inventory['rows'] ?? null) ? $inventory['rows'] : array();
        $known = array();
        $inbound = array();
        foreach ($rows as $row) {
            $url = (string) ($row['url'] ?? '');
            if ($url !== '') {
                $known[$url] = true;
                $inbound[$url] = 0;
            }
        }

        $links = array();
        $broken = array();
        foreach ($rows as $row) {
            $payload = is_array($row['payload'] ?? null) ? $row['payload'] : array();
            $object_id = (int) ($row['object_id'] ?? 0);
            $source = (string) ($row['url'] ?? '');
            $post = ($row['kind'] ?? '') === 'page' && $object_id > 0 ? get_post($object_id) : null;
            if (!$post instanceof WP_Post) {
                continue;
            }
            foreach (self::content_urls((string) $post->post_content) as $raw_url) {
                $target = Runevel_Site::canonical_url($raw_url);
                if ($target === '' || !self::same_site($target)) {
                    continue;
                }
                $links[] = array('source' => $source, 'target' => $target);
                if (isset($inbound[$target])) {
                    ++$inbound[$target];
                } else {
                    $broken[] = array('source' => $source, 'target' => $target);
                }
            }
            if (empty($payload['eligible']) || empty($payload['indexable'])) {
                $row['local_state'] = 'not_indexable_locally';
            }
        }

        $home = Runevel_Site::canonical_url(home_url('/'));
        $orphans = array();
        foreach ($rows as $row) {
            $url = (string) ($row['url'] ?? '');
            $payload = is_array($row['payload'] ?? null) ? $row['payload'] : array();
            if ($url !== '' && $url !== $home && !empty($payload['eligible']) && ($inbound[$url] ?? 0) === 0) {
                $orphans[] = $url;
            }
        }
        return array(
            'registry_complete' => !empty($inventory['complete']),
            'pages' => count($rows),
            'internal_links' => $links,
            'broken_links' => $broken,
            'orphans' => $orphans,
            'claim' => Runevel_Copy::text('helptext.index'),
        );
    }

    /** @return array<string,mixed>|WP_Error */
    public static function add_note(string $url, string $note, int $actor_id)
    {
        $url = Runevel_Site::canonical_url($url);
        $note = trim(wp_strip_all_tags($note));
        if ($url === '' || $note === '' || mb_strlen($note) > 2000) {
            return new WP_Error('navira_note_invalid', Runevel_Copy::text('error.invalid_url'));
        }
        return Runevel_Audit::append(
            'community_note',
            'page:' . hash('sha256', $url),
            array('url' => $url, 'note' => $note),
            $actor_id
        );
    }

    /** @return array<string,mixed>|WP_Error */
    public static function backup()
    {
        global $wpdb;
        $identity = Runevel_Database::connection_identity();
        if ($identity === null || !Runevel_Database::begin_snapshot()) { return self::backup_error(); }
        $complete = false;
        try {
            $sources = self::backup_sources();
            if (is_wp_error($sources)) { return $sources; }
            [$payload, $tables, $sections] = $sources;
            $payload['tables'] = array();
            foreach ($tables as $key => $table) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct read of a closed owned table for the legacy array contract.
                $payload['tables'][$key] = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i', $table), ARRAY_A);
                if ($wpdb->last_error !== '' || !is_array($payload['tables'][$key])) { return self::backup_error(); }
            }
            foreach ($sections as $key => [$table, $fields, $filter, $filter_args, $unique_key]) {
                $projection = $fields ? implode(',', array_fill(0, count($fields), '%i')) : '*';
                $args = array_merge($fields, array($table), $filter_args, array($unique_key));
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Closed projection and filter; every identifier, option name and metadata pattern is prepared.
                $payload[$key] = $wpdb->get_results($wpdb->prepare('SELECT ' . $projection . ' FROM %i' . $filter . ' ORDER BY %i', $args), ARRAY_A);
                if ($wpdb->last_error !== '' || !is_array($payload[$key])) { return self::backup_error(); }
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Commit only this method's fixed read snapshot after checking the live session; transaction state cannot be cached.
            if (Runevel_Database::connection_identity() !== $identity || $wpdb->query('COMMIT') === false) {
                return self::backup_error();
            }
            $complete = true;
            return $payload + array('usermeta' => array());
        } catch (Throwable $error) {
            return self::backup_error();
        } finally {
            if (!$complete && Runevel_Database::connection_identity() === $identity) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Discard only this method's failed read snapshot; a caller's transaction is refused before entry.
                $wpdb->query('ROLLBACK');
            }
        }
    }

    /** @return resource|WP_Error */
    public static function backup_stream()
    {
        global $wpdb;
        $identity = Runevel_Database::connection_identity();
        if ($identity === null || !Runevel_Database::begin_snapshot()) { return self::backup_error(); }
        $stream = null;
        $ready = false;
        try {
            $sources = self::backup_sources();
            if (is_wp_error($sources)) { return $sources; }
            [$header, $tables, $sections] = $sources;
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The local spill stream keeps RAM bounded and prevents partial downloads on failure.
            $stream = fopen('php://temp/maxmemory:1048576', 'w+b');
            if (!is_resource($stream)) { return self::backup_error(); }
            self::write_backup($stream, $header, $tables, $sections);
            if (!rewind($stream) || Runevel_Database::connection_identity() !== $identity) { return self::backup_error(); }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Commit only the snapshot started above, after the whole backup has been written.
            if ($wpdb->query('COMMIT') === false) { return self::backup_error(); }
            $ready = true;
            return $stream;
        } catch (Throwable $error) {
            return self::backup_error();
        } finally {
            if (!$ready) {
                if (Runevel_Database::connection_identity() === $identity) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- End only this failed snapshot on the original connection.
                    $wpdb->query('ROLLBACK');
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Discard the incomplete spill stream before returning an error.
                if (is_resource($stream)) { fclose($stream); }
            }
        }
    }

    private static function backup_error(): WP_Error
    {
        return new WP_Error('navira_backup_read', Runevel_Copy::text('error.export_failed'));
    }

    private static function backup_sources()
    {
        global $wpdb;
        $tables = Runevel_Storage::table_names();
        if (Runevel_Entity_Store::active()) {
            $tables = array_merge($tables, Runevel_Storage::v3_table_names());
        }
        $optional = array_merge(Runevel_Storage::seo_metadata_table_names(), Runevel_Storage::sitemap_table_names(),
            Runevel_Redirect_Stats::owned_tables());
        if (class_exists('Runevel_Link_Sets', false)) {
            foreach (Runevel_Link_Sets::tables() as $key => $table) {
                $optional['link_sets_' . $key] = $table;
            }
        }
        foreach ($optional as $key => $table) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Optional owned schemas may not have been created yet; backup inspects current existence without creating or migrating them. */ $present = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
            if ($wpdb->last_error !== '') {
                return self::backup_error();
            }
            if ($present === $table) { $tables[$key] = $table; }
        }
        try { $owned = Runevel_Storage::purge_inventory(); }
        catch (Throwable $error) { return self::backup_error(); }
        [$postmeta_filter, $postmeta_args] = Runevel_Client_Meta::storage_filter();
        $option_slots = implode(',', array_fill(0, count($owned['options']), '%s'));
        $sections = array(
            'options' => array($wpdb->options, array('option_name', 'option_value', 'autoload'),
                " WHERE option_name IN ({$option_slots})", $owned['options'], 'option_name'),
            'postmeta' => array($wpdb->postmeta, array(), $postmeta_filter, $postmeta_args, 'meta_id'),
        );
        // Network user metadata has no site ownership marker.
        if (!is_multisite()) {
            $sections['usermeta'] = array($wpdb->usermeta, array(), ' WHERE meta_key LIKE %s',
                array($wpdb->esc_like(Runevel_Storage::OWNED_USERMETA_MARKER) . '%'), 'umeta_id');
        }
        $snapshot_tables = array_values($tables);
        foreach ($sections as $section) { $snapshot_tables[] = $section[0]; }
        foreach (array_unique($snapshot_tables) as $table) {
            if (!Runevel_Database::transactional_table($table)) { return self::backup_error(); }
        }
        $header = array('schema' => 'navira.community-backup.v1', 'created_at' => gmdate('c'),
            'site' => Runevel_Site::site_url(), 'schema_version' => (int) get_option(Runevel_Client_Options::name('navira_schema_version'), 0));
        return array($header, $tables, $sections);
    }

    /** @param resource $stream */
    private static function write_backup($stream, array $header, array $tables, array $sections): void
    {
        $encode = static function ($value): string {
            $json = wp_json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($json)) { throw new RuntimeException('backup_encode'); }
            return $json;
        };
        $write = static function (string $bytes) use ($stream): void {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write one row at a time to the local bounded spill stream.
            if (fwrite($stream, $bytes) !== strlen($bytes)) { throw new RuntimeException('backup_write'); }
        };
        $rows = static function (Generator $source) use ($encode, $write): void {
            $write('[');
            $separator = '';
            foreach ($source as $row) {
                $write($separator . $encode($row));
                $separator = ',';
            }
            $write(']');
        };
        $write(substr($encode($header), 0, -1) . ',"tables":{');
        $separator = '';
        foreach ($tables as $key => $table) {
            $write($separator . $encode($key) . ':');
            $rows(Runevel_Database::read_rows($table));
            $separator = ',';
        }
        $write('}');
        foreach ($sections as $key => $source) {
            $write(',' . $encode($key) . ':');
            $rows(Runevel_Database::read_rows(...$source));
        }
        if (!isset($sections['usermeta'])) { $write(',"usermeta":[]'); }
        $write('}');
    }

    /** @return true|WP_Error */
    public static function purge(string $owner_marker = '')
    {
        return Runevel_Storage::purge_all($owner_marker);
    }

    /** @return array<int,string> */
    private static function content_urls(string $html): array
    {
        if ($html === '') {
            return array();
        }
        preg_match_all('/<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1/isu', $html, $matches);
        return array_values(array_unique(array_map('html_entity_decode', $matches[2] ?? array())));
    }

    private static function same_site(string $url): bool
    {
        return strtolower((string) wp_parse_url($url, PHP_URL_HOST)) === strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
    }
}
