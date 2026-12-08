<?php

declare(strict_types=1);

if (!defined('ABSPATH')) { exit; }

/** Site-scoped client metadata. Historical records keep their raw payloads. */
final class Runevel_Client_Meta
{
    private const KEYS = array('_navira_ai_generated', '_navira_schema_record', '_navira_sitemap_news', '_navira_google_news_visibility',
        '_navira_sitemap_video', '_navira_sitemap_video_mode', '_navira_sitemap_video_details', '_navira_seo_auto_link_receipt');
    private const BATCH = '_navira_schema_batch_';

    private static function owned(string $legacy): bool
    {
        return in_array($legacy, self::KEYS, true)
            || preg_match('/^_navira_schema_batch_[a-f0-9]{48}$/D', $legacy) === 1;
    }

    private static function current(string $legacy): string
    {
        return '_runevel_' . substr($legacy, strlen('_navira_'));
    }

    public static function name(string $legacy): string
    {
        return self::owned($legacy) && Runevel_Client_Options::current() ? self::current($legacy) : $legacy;
    }

    /** @return array{string,list<string>} Prepared WHERE clause for backup and confirmed purge. */
    public static function storage_filter(): array
    {
        global $wpdb;
        $current = array_map(array(self::class, 'current'), self::KEYS);
        // Hex preserves exact key bytes under case-insensitive database collations.
        $hex = static fn(string $key): string => strtoupper(bin2hex($key));
        $keys = array_map($hex, array_merge(self::KEYS, $current));
        $slots = implode(',', array_fill(0, count($keys), '%s'));
        // Each lowercase hexadecimal batch digit is an ASCII byte 30–39 or 61–66.
        $batch = '^(' . $hex(self::BATCH) . '|' . $hex(self::current(self::BATCH)) . ')(3[0-9]|6[1-6]){48}$';
        return array(
            ' WHERE (meta_key LIKE %s OR HEX(meta_key) IN (' . $slots . ') OR HEX(meta_key) REGEXP %s)',
            array_merge(array($wpdb->esc_like(Runevel_Storage::OWNED_POSTMETA_MARKER) . '%'), $keys, array($batch)),
        );
    }

    /** Runs inside the same site transaction as the option namespace marker. */
    public static function migrate(object|string $connection): array
    {
        global $wpdb;
        if (!Runevel_Database::transactional_table($wpdb->postmeta)) {
            throw new RuntimeException('client_option_namespace_meta_engine');
        }

        foreach (array_merge(self::KEYS, array(self::BATCH)) as $legacy) {
            if (self::rows(self::current($legacy), $legacy === self::BATCH)->valid()) {
                throw new RuntimeException('client_option_namespace_meta_collision');
            }
        }

        $posts = array();
        foreach (array_merge(self::KEYS, array(self::BATCH)) as $legacy) {
            foreach (self::rows($legacy, $legacy === self::BATCH) as $row) {
                $key = $row['meta_key'];
                $name = self::current($key);
                $id = (string) $row['meta_id'];
                $post = (string) $row['post_id'];
                $changed = is_string($connection)
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Rekey the exact native row on the verified connection while retaining its identity and stored bytes.
                    ? $wpdb->query($wpdb->prepare('UPDATE %i SET meta_key=%s WHERE meta_id=CAST(%s AS DECIMAL(65,0)) AND post_id=CAST(%s AS DECIMAL(65,0)) AND meta_key=%s AND CONNECTION_ID()=%s',
                        $wpdb->postmeta, $name, $id, $post, $key, $connection))
                    // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Update the stored key of one known metadata row.
                    : $wpdb->update($wpdb->postmeta, array('meta_key'=>$name),
                        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Match the primary meta ID and exact owning post and previous key to preserve the compare-and-swap.
                        array('meta_id'=>$id, 'post_id'=>$post, 'meta_key'=>$key), array('%s'), array('%s','%s','%s'));
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- This assignment updates only the expected readback array in memory.
                $row['meta_key'] = $name;
                $actual = is_string($connection)
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify raw metadata on the same connection before the namespace marker can commit.
                    ? $wpdb->get_row($wpdb->prepare('SELECT meta_id,post_id,meta_key,meta_value FROM %i WHERE meta_id=CAST(%s AS DECIMAL(65,0))',
                        $wpdb->postmeta, $id), ARRAY_A)
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify the same exact metadata identity on the SQLite transaction.
                    : $wpdb->get_row($wpdb->prepare('SELECT meta_id,post_id,meta_key,meta_value FROM %i WHERE meta_id=CAST(%s AS SIGNED)',
                        $wpdb->postmeta, $id), ARRAY_A);
                if ($changed !== 1 || $wpdb->last_error !== '' || $actual !== $row) {
                    throw new RuntimeException('client_option_namespace_meta_readback');
                }
                $posts[$post] = true;
            }
        }
        return array_keys($posts);
    }

    private static function rows(string $key, bool $batch): Generator
    {
        global $wpdb;
        $cursor = '0';
        $sqlite = Runevel_Database::is_sqlite();
        do {
            if ($sqlite) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Keyset pages enumerate only closed metadata keys in the active SQLite transaction.
                $rows = $batch ? $wpdb->get_results($wpdb->prepare(
                    'SELECT meta_id,post_id,meta_key,meta_value FROM %i WHERE meta_key LIKE %s AND meta_id>CAST(%s AS SIGNED) ORDER BY meta_id LIMIT 50',
                    $wpdb->postmeta, $wpdb->esc_like($key) . '%', $cursor
                ), ARRAY_A)
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the exact closed metadata key from the same SQLite keyset.
                    : $wpdb->get_results($wpdb->prepare(
                        'SELECT meta_id,post_id,meta_key,meta_value FROM %i WHERE meta_key=%s AND meta_id>CAST(%s AS SIGNED) ORDER BY meta_id LIMIT 50',
                        $wpdb->postmeta, $key, $cursor
                    ), ARRAY_A);
            } else {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Preserve unsigned native IDs while paging closed keys in the active transaction.
                $rows = $batch ? $wpdb->get_results($wpdb->prepare(
                    'SELECT meta_id,post_id,meta_key,meta_value FROM %i WHERE meta_key LIKE %s AND meta_id>CAST(%s AS DECIMAL(65,0)) ORDER BY meta_id LIMIT 50',
                    $wpdb->postmeta, $wpdb->esc_like($key) . '%', $cursor
                ), ARRAY_A)
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the exact closed metadata key with its unsigned native keyset.
                    : $wpdb->get_results($wpdb->prepare(
                        'SELECT meta_id,post_id,meta_key,meta_value FROM %i WHERE meta_key=%s AND meta_id>CAST(%s AS DECIMAL(65,0)) ORDER BY meta_id LIMIT 50',
                        $wpdb->postmeta, $key, $cursor
                    ), ARRAY_A);
            }
            if ($wpdb->last_error !== '' || !is_array($rows)) { throw new RuntimeException('client_option_namespace_meta_read'); }
            foreach ($rows as $row) {
                $cursor = (string) $row['meta_id'];
                if ((!$batch && $row['meta_key'] === $key)
                    || ($batch && str_starts_with($row['meta_key'], $key)
                        && preg_match('/^[a-f0-9]{48}$/D', substr($row['meta_key'], strlen($key))) === 1)) {
                    yield $row;
                }
            }
        } while (count($rows) === 50);
    }

    public static function flush(array $posts): void
    {
        foreach ($posts as $post) { wp_cache_delete($post, 'post_meta'); }
        if ($posts !== array()) { wp_cache_set_last_changed('posts'); }
    }
}

