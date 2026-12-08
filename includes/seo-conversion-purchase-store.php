<?php

declare(strict_types=1);

if (!defined('ABSPATH')) { exit; }

/** Private checkout associations. A closed experiment retains only aggregate results. */
final class Runevel_Conversion_Purchase_Store
{
    private const SUFFIX = 'runevel_conversion_purchases';
    private const INCOMPLETE_PREFIX = 'runevel_purchase_trial_incomplete_';

    private static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::SUFFIX;
    }

    private static function marker(): string
    {
        return 'runevel.conversion-purchases.v1:' . get_current_blog_id();
    }

    public static function owned_tables(): array
    {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Only a table with the exact native ownership marker may be removed.
        $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like($table)), ARRAY_A);
        if ($wpdb->last_error !== '') { throw new RuntimeException('purchase_schema'); }
        return ($status['Name'] ?? '') === $table && strtoupper((string) ($status['Engine'] ?? '')) === 'INNODB'
            && ($status['Comment'] ?? '') === self::marker() ? array(self::SUFFIX=>$table) : array();
    }

    public static function coverage_option(string $trial): string
    {
        return self::INCOMPLETE_PREFIX . $trial;
    }

    /** Explicit purge owns only Runevel's exact trial markers. */
    public static function owned_options(): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Cleanup must see the actual site option inventory, including markers left by an interrupted trial.
        $names = $wpdb->get_col($wpdb->prepare('SELECT option_name FROM %i WHERE option_name LIKE %s AND option_value=%s',
            $wpdb->options, $wpdb->esc_like(self::INCOMPLETE_PREFIX) . '%', '1'));
        if ($wpdb->last_error !== '') { throw new RuntimeException('purchase_options'); }
        return array_values(array_filter($names, static fn(string $name): bool =>
            preg_match('/\A' . self::INCOMPLETE_PREFIX . '[a-f0-9]{32}\z/D', $name) === 1));
    }

    public static function ensure_table(): bool
    {
        global $wpdb;
        $collation = $wpdb->get_charset_collate();
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.NoCaching -- The connection supplies its native charset/collation. Identifiers and marker are bound.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Create only the site-owned experiment table.
        $result = $wpdb->query($wpdb->prepare("CREATE TABLE IF NOT EXISTS %i (
            trial char(32) NOT NULL,
            order_id bigint unsigned NOT NULL,
            browser char(64) NOT NULL,
            checkout bigint unsigned NOT NULL,
            revision bigint unsigned NOT NULL DEFAULT 0,
            state varchar(12) NOT NULL DEFAULT 'pending',
            attempts tinyint unsigned NOT NULL DEFAULT 0,
            due bigint unsigned NOT NULL DEFAULT 0,
            receipt char(64) NULL,
            currency char(3) NULL,
            net bigint unsigned NULL,
            PRIMARY KEY (trial,order_id),
            UNIQUE KEY receipt (trial,receipt),
            KEY participant (trial,browser),
            KEY pending (trial,state,due,order_id)
        ) ENGINE=InnoDB {$collation} COMMENT=%s", self::table(), self::marker()));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.NoCaching
        if ($result === false || self::owned_tables() === array()) { return false; }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Check the native uniqueness constraints before enrolling participants.
        $rows = $wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i', self::table()), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($rows)) { return false; }
        $unique = array();
        foreach ($rows as $row) {
            if ((int) $row['Non_unique'] === 0) { $unique[$row['Key_name']][(int) $row['Seq_in_index']] = $row['Column_name']; }
        }
        return ($unique['PRIMARY'] ?? array()) === array(1=>'trial',2=>'order_id')
            && ($unique['receipt'] ?? array()) === array(1=>'trial',2=>'receipt');
    }

    /** Called under the trial lock. Checkout retries cannot move an order to another participant. */
    public static function record(string $trial, int $order, string $browser, int $checkout): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A retry keeps the original association.
        $found = $wpdb->get_var($wpdb->prepare('SELECT browser FROM %i WHERE trial=%s AND order_id=%d', self::table(), $trial, $order));
        if ($wpdb->last_error !== '') { return false; }
        if ($found !== null) { return true; }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The checkout and approved participant are recorded without modifying the order.
        return $wpdb->insert(self::table(), array('trial'=>$trial, 'order_id'=>$order, 'browser'=>$browser, 'checkout'=>$checkout),
            array('%s','%d','%s','%d')) === 1;
    }

    public static function forget(string $trial, string $browser): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A withdrawn participant's order associations must disappear immediately.
        return $wpdb->delete(self::table(), array('trial'=>$trial,'browser'=>$browser), array('%s','%s')) !== false;
    }

    public static function clear(string $trial): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The archived trial retains only aggregates.
        return $wpdb->delete(self::table(), array('trial'=>$trial), array('%s')) !== false;
    }

    /** Order saves outside the experiment do not contend for its write lock. */
    public static function tracks(string $trial, int $order): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Only order associations belonging to the current trial can invalidate reconciliation.
        $found = $wpdb->get_var($wpdb->prepare('SELECT 1 FROM %i WHERE trial=%s AND order_id=%d', self::table(), $trial, $order));
        if ($wpdb->last_error !== '') { throw new RuntimeException('purchase_lookup'); }
        return $found !== null;
    }

    public static function invalidate(string $trial, int $order): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A changed order invalidates any in-flight reconciliation of an older version.
        return $wpdb->query($wpdb->prepare("UPDATE %i SET revision=revision+1,state='pending',attempts=0,due=0,
            receipt=NULL,currency=NULL,net=NULL WHERE trial=%s AND order_id=%d", self::table(), $trial, $order)) !== false;
    }

    /** Make a bounded read of eligible checkouts. The caller contacts providers outside the write lock. */
    public static function batch(string $trial, int $now, int $limit): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Do not process a checkout if its participant has withdrawn.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT p.order_id,p.browser,p.checkout,p.revision,p.attempts,a.joined
            FROM %i p INNER JOIN %i a ON a.trial=p.trial AND a.browser=p.browser
            WHERE p.trial=%s AND p.state='pending' AND p.due<=%d ORDER BY p.due,p.order_id LIMIT %d",
            self::table(), Runevel_Conversion_Trial_Store::table(), $trial, $now, $limit), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($rows)) { throw new RuntimeException('purchase_batch'); }
        return $rows;
    }

    public static function pending(string $trial): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Pending checkouts are not counted as negative conversions.
        $found = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM %i WHERE trial=%s AND state='pending' LIMIT 1", self::table(), $trial));
        if ($wpdb->last_error !== '') { throw new RuntimeException('purchase_pending'); }
        return $found !== null;
    }

    /** Keep one payment receipt and accept only the version of the row sent out for verification. */
    public static function complete(string $trial, array $claim, array $observed): bool
    {
        global $wpdb;
        $receipt = $observed['receipt'] ?? null;
        if ($receipt !== null) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A payment receipt can count at most once in the experiment.
            $found = $wpdb->get_var($wpdb->prepare('SELECT order_id FROM %i WHERE trial=%s AND receipt=%s',
                self::table(), $trial, $receipt));
            if ($wpdb->last_error !== '') { return false; }
            if ($found !== null && (int) $found !== (int) $claim['order_id']) {
                $observed = array('state'=>'unverified');
            }
        }
        $fields = array(
            'state'=>$observed['state'], 'attempts'=>(int) $claim['attempts']+1, 'due'=>$observed['due'] ?? 0,
            'receipt'=>$observed['receipt'] ?? null, 'currency'=>$observed['currency'] ?? null, 'net'=>$observed['net'] ?? null,
        );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A changed order, a retry, or withdrawal can obsolete this exact result.
        return $wpdb->update(self::table(), $fields, array('trial'=>$trial,'order_id'=>(int) $claim['order_id'],
            'revision'=>(int) $claim['revision'],'attempts'=>(int) $claim['attempts'],'state'=>'pending'),
            array('%s','%d','%d','%s','%s','%d'), array('%s','%d','%d','%d','%s')) !== false;
    }

    public static function counts(string $trial): array
    {
        global $wpdb;
        $blank = array('visitors'=>0,'buyers'=>0,'orders'=>0,'refunded'=>0,'unverified'=>0,'currencies'=>array());
        $groups = array('a'=>$blank, 'b'=>$blank);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Produce aggregates over current eligible participants only.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT a.arm,COUNT(DISTINCT a.browser) visitors,
            COUNT(DISTINCT CASE WHEN p.state='paid' THEN a.browser END) buyers,
            SUM(CASE WHEN p.state='paid' THEN 1 ELSE 0 END) orders,
            SUM(CASE WHEN p.state='refunded' THEN 1 ELSE 0 END) refunded,
            SUM(CASE WHEN p.state IN ('pending','unverified') THEN 1 ELSE 0 END) unverified
            FROM %i a LEFT JOIN %i p ON p.trial=a.trial AND p.browser=a.browser
            WHERE a.trial=%s GROUP BY a.arm", Runevel_Conversion_Trial_Store::table(), self::table(), $trial), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($rows)) { throw new RuntimeException('purchase_counts'); }
        foreach ($rows as $row) {
            $arm = $row['arm'];
            if (!isset($groups[$arm])) { throw new RuntimeException('purchase_arm'); }
            foreach (array('visitors','buyers','orders','refunded','unverified') as $field) {
                $groups[$arm][$field] = (int) $row[$field];
            }
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Never mix currencies or expose individual order amounts.
        $amounts = $wpdb->get_results($wpdb->prepare("SELECT a.arm,p.currency,SUM(p.net) total
            FROM %i a INNER JOIN %i p ON p.trial=a.trial AND p.browser=a.browser
            WHERE a.trial=%s AND p.state='paid' GROUP BY a.arm,p.currency",
            Runevel_Conversion_Trial_Store::table(), self::table(), $trial), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($amounts)) { throw new RuntimeException('purchase_amounts'); }
        foreach ($amounts as $row) {
            $arm = $row['arm'];
            $total = (string) $row['total'];
            if (!isset($groups[$arm]) || Runevel_Currency_Amount::scale($row['currency']) === null) {
                throw new RuntimeException('purchase_currency');
            }
            if (!preg_match('/\A[0-9]{1,18}\z/D', $total)) {
                $groups[$arm]['unverified']++;
                continue;
            }
            $groups[$arm]['currencies'][$row['currency']] = (int) $total;
        }
        return $groups;
    }
}
