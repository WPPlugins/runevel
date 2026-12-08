<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Shared, credential-free diagnostic reader. */
final class Runevel_Notify_Read
{
    public const OPTION = 'navira_index_notify';
    public const KIND = 'index_notify_job';
    public static function record(): array
    {
        global $wpdb;
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Current owned notification configuration/job state is schema/site validated as raw JSON; queue progress and version readback must not be served from a stale independent cache. */ $raw = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, Runevel_Client_Options::name(self::OPTION)));
        if ($wpdb->last_error !== '') { throw new RuntimeException('notification_read'); }
        $value = $raw === null ? null : maybe_unserialize($raw);
        if ($value === null) {
            return array('schema' => 'navira.index-notify.v1', 'blog_id' => get_current_blog_id(),
                'home' => home_url('/'), 'version' => 0, 'providers' => array());
        }
        if (!is_array($value) || ($value['schema'] ?? '') !== 'navira.index-notify.v1'
            || ($value['blog_id'] ?? 0) !== get_current_blog_id() || ($value['home'] ?? '') !== home_url('/')) {
            throw new RuntimeException('notification_scope');
        }
        return $value;
    }
    private static function digest(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }
    private static function nonnegative(mixed $value): bool
    {
        return is_int($value) && $value >= 0;
    }
    /** Shared persisted-job boundary; current content and permission checks belong to dispatch. */
    public static function decode_job(string $raw, array $row): array
    {
        $value = Runevel_Strict_Json::decode_typed($raw);
        foreach (array('post_id','url','provider','action','content_version','source_revision','eligible_type',
            'blog_id','site','fingerprint','approved_actor','approved_at','credential_version','status',
            'attempts','next_due_at','http_status','receipt_sha256','sent_at') as $field) {
            if (!array_key_exists($field, $value)) { throw new RuntimeException('notification_shape'); }
        }
        foreach (array('post_id','blog_id','approved_actor','credential_version') as $field) {
            if (!is_int($value[$field]) || $value[$field] < 1) { throw new RuntimeException('notification_shape'); }
        }
        foreach (array('fingerprint','content_version','source_revision') as $field) {
            if (!self::digest($value[$field])) { throw new RuntimeException('notification_shape'); }
        }
        if (!is_string($value['provider']) || !in_array($value['provider'], array('indexnow','google'), true)
            || !is_string($value['action']) || !in_array($value['action'], array('URL_UPDATED','URL_DELETED'), true)
            || !is_string($value['url']) || $value['url'] === '' || preg_match('/[\x00-\x20\x7f]/', $value['url'])
            || !is_string($value['site']) || $value['site'] !== home_url('/') || $value['blog_id'] !== get_current_blog_id()
            || ($value['eligible_type'] !== null && !in_array($value['eligible_type'], array('JobPosting','VideoObject/BroadcastEvent'), true))
            || !is_string($value['approved_at']) || $value['approved_at'] === ''
            || !is_string($value['status']) || !in_array($value['status'], array('queued','in_flight','accepted','retry_wait',
                'rate_limited','quota_wait','stale','rejected','delivery_unknown','foreign_url','unsupported_type'), true)
            || !self::nonnegative($value['attempts']) || !self::nonnegative($value['next_due_at'])
            || ($value['http_status'] !== null && !self::nonnegative($value['http_status']))
            || ($value['receipt_sha256'] !== null && !self::digest($value['receipt_sha256']))
            || ($value['sent_at'] !== null && (!is_string($value['sent_at']) || $value['sent_at'] === ''))) {
            throw new RuntimeException('notification_shape');
        }
        $url = wp_parse_url($value['url']);
        if (!is_array($url) || !in_array($url['scheme'] ?? '', array('http','https'), true)
            || !is_string($url['host'] ?? null) || $url['host'] === '' || isset($url['user']) || isset($url['pass']) || isset($url['fragment'])) {
            throw new RuntimeException('notification_shape');
        }
        if (array_key_exists('attempted_at', $value)
            && (!is_string($value['attempted_at']) || $value['attempted_at'] === '')) { throw new RuntimeException('notification_shape'); }
        foreach (array('preflight_attempts','last_preflight_http_status','provider_backoff_http_status') as $field) {
            if (array_key_exists($field, $value) && !self::nonnegative($value[$field])) { throw new RuntimeException('notification_shape'); }
        }
        if ($value['status'] === 'accepted' && ($value['attempts'] < 1 || $value['receipt_sha256'] === null || $value['sent_at'] === null
            || $value['next_due_at'] !== 0 || !in_array($value['http_status'], $value['provider'] === 'indexnow' ? array(200,202) : array(200), true))) {
            throw new RuntimeException('notification_receipt');
        }
        foreach (array('fingerprint','status','provider','url_hash') as $field) {
            if (!is_string($row[$field] ?? null)) { throw new RuntimeException('notification_identity'); }
        }
        $fingerprint = hash('sha256', Runevel_Data_Contract::canonical_json(array(
            $value['provider'], $value['site'], $value['url'], $value['content_version'], $value['action'])));
        if ($row['fingerprint'] !== $value['fingerprint'] || $row['status'] !== $value['status'] || $row['provider'] !== $value['provider']
            || $row['url_hash'] !== hash('sha256', $value['url']) || $fingerprint !== $value['fingerprint']
            || (array_key_exists('kind', $row) && $row['kind'] !== self::KIND)) { throw new RuntimeException('notification_identity'); }
        return $value;
    }
    public static function jobs(int $limit = 50): array
    {
        if (!current_user_can('runevel_read')) { throw new RuntimeException('notification_forbidden'); }
        global $wpdb;
        $table = Runevel_Storage::table_names()['index_observations'];
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Current owned notification configuration/job state is schema/site validated as raw JSON; queue progress and version readback must not be served from a stale independent cache. */ $rows = $wpdb->get_results($wpdb->prepare('SELECT fingerprint,status,provider,url_hash,kind,payload FROM %i
            WHERE kind=%s ORDER BY id DESC LIMIT %d', $table, self::KIND, min(100, max(1, $limit))), ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error !== '') { throw new RuntimeException('notification_read'); }
        $public = array();
        foreach ($rows as $row) {
            $value = self::decode_job($row['payload'], $row);
            $public[] = array_intersect_key($value, array_flip(array('fingerprint', 'provider', 'url', 'content_version',
                'action', 'status', 'attempts', 'next_due_at', 'http_status', 'receipt_sha256', 'approved_at', 'sent_at')));
        }
        return $public;
    }
    public static function status_copy(string $status): string
    {
        return match ($status) {
            'accepted' => 'seo.index_notify.accepted',
            'rate_limited', 'quota_wait' => 'seo.index_notify.rate_limit',
            'queued', 'retry_wait' => 'seo.index_notify.queued',
            'foreign_url' => 'seo.index_notify.foreign_url',
            'unsupported_type' => 'seo.index_notify.unsupported_type',
            'stale' => 'signal.stale_source',
            'in_flight', 'delivery_unknown' => 'common.unknown',
            default => 'error.unknown',
        };
    }
}
