<?php

declare(strict_types=1);

if (!defined('ABSPATH')) { exit; }

/** Public connection metadata only. Credentials and raw quarantine bodies never enter this option. */
final class Runevel_Connections_Read
{
    public const OPTION = 'navira_connections';
    public static function providers(): array
    {
        $providers = array('gsc' => 'provider.gsc', 'ga4' => 'provider.ga4',
            'webmaster' => 'provider.yandex_webmaster', 'metrika' => 'provider.metrika');
        if (class_exists('Runevel_Bing_Traffic', false)) { $providers['bing'] = 'provider.bing'; }
        return $providers;
    }
    public static function record(): array
    {
        $value = get_option(Runevel_Client_Options::name(self::OPTION), null);
        if ($value === null || $value === false) {
            return array('schema' => 'navira.connections.v1', 'blog_id' => get_current_blog_id(),
                'home' => home_url('/'), 'version' => 0, 'connections' => array());
        }
        if (!is_array($value) || ($value['schema'] ?? '') !== 'navira.connections.v1'
            || ($value['blog_id'] ?? 0) !== get_current_blog_id() || ($value['home'] ?? '') !== home_url('/')) {
            throw new RuntimeException('connection_scope');
        }
        return $value;
    }
    public static function status_copy(string $status, string $provider = ''): string
    {
        return match ($status) {
            'connected', 'complete' => $provider === 'bing' ? 'seo.bing.read_connected' : 'status.source_ready',
            'revoked' => 'seo.connections.access_revoked',
            'receiving' => 'seo.connections.receiving',
            'partial' => 'seo.connections.partial',
            'rate_limited' => 'seo.connections.rate_limit',
            'quarantined' => 'seo.connections.response_unknown',
            default => 'seo.state.not_connected',
        };
    }
    public static function view(): array
    {
        if (!current_user_can('runevel_read')) { throw new RuntimeException('connection_forbidden'); }
        $record = self::record(); $rows = array();
        foreach (self::providers() as $provider => $copy) {
            $row = $record['connections'][$provider] ?? array();
            // An explicit projection prevents new private fields from becoming public by accident.
            $rows[$provider] = array_intersect_key($row, array_flip(array('status', 'config', 'scope',
                'verified_at', 'job', 'inspection', 'version', 'epoch')));
            $rows[$provider]['status'] = $row['status'] ?? 'not_connected';
            if (isset($rows[$provider]['job'])) {
                $rows[$provider]['job'] = array_intersect_key($row['job'], array_flip(array(
                    'id', 'state', 'offset', 'pages', 'received_rows', 'total', 'retry_at',
                    'started_at', 'completeness', 'snapshot_digest', 'quarantine_sha256')));
                if (isset($row['job']['collection_id'])) { $rows[$provider]['job']['automatic'] = true; }
            }
            $collection = $row['collection'] ?? null;
            if (is_array($collection) && class_exists('Runevel_Connection_Collection', false)) {
                $active = is_int($collection['due'] ?? null) && Runevel_Connection_Collection::actor_available($collection);
                $public = array_intersect_key($collection, array_flip(array('status', 'due', 'day', 'last_day', 'snapshot', 'rows')));
                $public['active'] = $active;
                if (!$active && is_int($collection['due'] ?? null)) { $public['status'] = 'revoked'; }
                $rows[$provider]['collection'] = $public;
            }
        }
        return $rows;
    }
}
