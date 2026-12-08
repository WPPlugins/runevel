<?php

declare(strict_types=1);

if (!defined('ABSPATH')) { exit; }

/** Private, per-site trial receipts. Only aggregate counts survive closing a trial. */
final class Runevel_Conversion_Trial_Store
{
    public const OPTION = 'runevel_conversion_trials_v1';
    private const SUFFIX = 'runevel_conversion_assignments';

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::SUFFIX;
    }

    private static function marker(): string
    {
        return 'runevel.conversion-assignment.v1:' . get_current_blog_id();
    }

    public static function owned_tables(): array
    {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify ownership in the native schema before data storage or removal.
        $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like($table)), ARRAY_A);
        if ($wpdb->last_error !== '') { throw new RuntimeException('trial_schema'); }
        $assignments = ($status['Name'] ?? '') === $table && strtoupper((string) ($status['Engine'] ?? '')) === 'INNODB'
            && ($status['Comment'] ?? '') === self::marker() ? array(self::SUFFIX => $table) : array();
        return $assignments + Runevel_Conversion_Purchase_Store::owned_tables();
    }

    public static function ensure_table(): bool
    {
        global $wpdb;
        $table = self::table();
        $collation = $wpdb->get_charset_collate();
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.NoCaching -- DDL uses the charset and collation of the WordPress connection. Identifiers and the table marker are bound; a schema write has no cached result.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table and owner marker are prepared, and the collation is the native WordPress database setting.
        $result = $wpdb->query($wpdb->prepare("CREATE TABLE IF NOT EXISTS %i (
            trial char(32) NOT NULL,
            browser char(64) NOT NULL,
            arm char(1) NOT NULL,
            joined bigint unsigned NOT NULL,
            receipt char(64) NULL,
            message bigint unsigned NULL,
            PRIMARY KEY (trial,browser),
            UNIQUE KEY receipt (trial,receipt)
        ) ENGINE=InnoDB {$collation} COMMENT=%s", $table, self::marker()));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.NoCaching
        if ($result === false || !isset(self::owned_tables()[self::SUFFIX])) { return false; }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Check the uniqueness boundaries used by deduplication.
        $keys = $wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i', $table), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($keys)) { return false; }
        $unique = array();
        foreach ($keys as $key) {
            if ((int) $key['Non_unique'] === 0) { $unique[$key['Key_name']][(int) $key['Seq_in_index']] = $key['Column_name']; }
        }
        return ($unique['PRIMARY'] ?? array()) === array(1 => 'trial', 2 => 'browser')
            && ($unique['receipt'] ?? array()) === array(1 => 'trial', 2 => 'receipt');
    }

    public static function state(): array
    {
        $state = get_option(self::OPTION, null);
        if ($state === null) { return array('current' => null, 'history' => array()); }
        if (!is_array($state) || !$state || !array_key_exists('current', $state)
            || !is_array($state['history'] ?? null) || ($state['current'] !== null && !is_array($state['current']))) {
            throw new RuntimeException('trial_state');
        }
        return $state;
    }

    public static function save(array $state): bool
    {
        return update_option(self::OPTION, $state, false);
    }

    /** A shared site lock serializes writes and prevents assignments arriving after finalization. */
    public static function locked(callable $operation): mixed
    {
        global $wpdb;
        $lock = 'runevel:trial:' . substr(hash('sha256', $wpdb->prefix), 0, 40);
        if ((int) Runevel_Database::get_lock($lock, 1) !== 1) { throw new RuntimeException('trial_busy'); }
        try {
            wp_cache_delete(self::OPTION, 'options');
            wp_cache_delete('notoptions', 'options');
            return $operation();
        } finally {
            Runevel_Database::release_lock($lock);
        }
    }

    public static function browser(string $trial, string $browser): ?array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the exact participant under the site-wide write lock.
        $row = $wpdb->get_row($wpdb->prepare('SELECT arm,joined,receipt FROM %i WHERE trial=%s AND browser=%s',
            self::table(), $trial, $browser), ARRAY_A);
        if ($wpdb->last_error !== '') { throw new RuntimeException('trial_read'); }
        return is_array($row) ? $row : null;
    }

    public static function join(string $trial, string $browser, string $arm, int $now): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The primary key and the site lock prevent duplicate browser assignment.
        return $wpdb->insert(self::table(), array('trial'=>$trial, 'browser'=>$browser, 'arm'=>$arm, 'joined'=>$now),
            array('%s','%s','%s','%d')) === 1;
    }

    public static function accept(string $trial, string $browser, string $receipt, int $message): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The linked provider receipt is unique per trial, and a browser retains its first accepted submission only.
        $used = $wpdb->get_var($wpdb->prepare('SELECT browser FROM %i WHERE trial=%s AND receipt=%s', self::table(), $trial, $receipt));
        if ($wpdb->last_error !== '' || $used !== null) { return false; }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Only enrollments can get a receipt; previous results are never overwritten.
        return $wpdb->query($wpdb->prepare('UPDATE %i SET receipt=%s,message=%d WHERE trial=%s AND browser=%s AND receipt IS NULL',
            self::table(), $receipt, $message, $trial, $browser)) === 1;
    }

    public static function forget(string $trial, string $browser): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Delete the exact pseudonymous participant after withdrawing consent. Deleting the specified measurement does not read cacheable data.
        return $wpdb->delete(self::table(), array('trial'=>$trial, 'browser'=>$browser), array('%s','%s')) !== false;
    }

    public static function clear(string $trial): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- An archived comparison only retains aggregates. Deleting measurements for this trial is a write.
        return $wpdb->delete(self::table(), array('trial'=>$trial), array('%s')) !== false;
    }

    public static function counts(string $trial, int $channel): array
    {
        global $wpdb;
        $groups = array('a'=>array('visitors'=>0,'leads'=>0), 'b'=>array('visitors'=>0,'leads'=>0));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The read must respect currently trashed, spammed or unlinked Flamingo entries. Only counts leave this query.
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT a.arm,COUNT(*) visitors,SUM(CASE WHEN f.ID IS NOT NULL AND
               EXISTS (SELECT 1 FROM %i t WHERE t.object_id=f.ID AND t.term_taxonomy_id=%d)
               AND EXISTS (SELECT 1 FROM %i s WHERE s.post_id=f.ID AND s.meta_key=%s AND s.meta_value IN (%s,%s))
               AND EXISTS (SELECT 1 FROM %i h WHERE h.post_id=f.ID AND h.meta_key=%s AND h.meta_value<>%s)
               THEN 1 ELSE 0 END) leads
             FROM %i a LEFT JOIN %i f ON f.ID=a.message AND f.post_type=%s AND f.post_status=%s
             WHERE a.trial=%s GROUP BY a.arm',
            $wpdb->term_relationships, $channel, $wpdb->postmeta, '_submission_status', 'mail_sent', 'mail_failed',
            $wpdb->postmeta, '_hash', '', self::table(), $wpdb->posts, 'flamingo_inbound', 'publish', $trial
        ), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($rows)) { throw new RuntimeException('trial_counts'); }
        foreach ($rows as $row) {
            if (!array_key_exists($row['arm'], $groups)) { throw new RuntimeException('trial_arm'); }
            $groups[$row['arm']] = array('visitors'=>(int) $row['visitors'], 'leads'=>(int) $row['leads']);
        }
        return $groups;
    }
}
