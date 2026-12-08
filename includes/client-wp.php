<?php

declare(strict_types=1);

if (!defined('ABSPATH')) { exit; }

/** WordPress-owned option and usermeta containers with a closed set of Runevel members. */
final class Runevel_Client_WP
{
    public static function legacy_caps(): array
    {
        return array_map(static fn($name)=>'navira_' . substr($name, 8),
            array_merge(Runevel_Storage::CAPABILITIES, Runevel_Storage::RETIRED_CAPABILITIES));
    }

    public static function cron_hook(string $current): string
    {
        return Runevel_Client_Options::current() ? $current : 'navira_' . substr($current, 8);
    }

    public static function map_caps(array $required, string $requested): array
    {
        if (in_array($requested, Runevel_Storage::CAPABILITIES, true) && !Runevel_Client_Options::current()) {
            foreach ($required as &$capability) {
                if ($capability === $requested) { $capability = 'navira_' . substr($requested, 8); }
            }
            unset($capability);
        }
        return $required;
    }

    private static function project_caps(array $caps): array
    {
        $legacy = array_combine(self::legacy_caps(), array_merge(Runevel_Storage::CAPABILITIES, Runevel_Storage::RETIRED_CAPABILITIES));
        $current = array_flip($legacy);
        $result = array();
        foreach ($caps as $capability=>$grant) {
            if (isset($current[$capability])) { throw new RuntimeException('client_option_namespace_cap_collision'); }
            $result[$legacy[$capability] ?? $capability] = $grant;
        }
        return $result;
    }

    public static function project_roles(array $roles): array
    {
        foreach ($roles as &$role) {
            if (!is_array($role) || !is_array($role['capabilities'] ?? null)) {
                throw new RuntimeException('client_option_namespace_role_shape');
            }
            $role['capabilities'] = self::project_caps($role['capabilities']);
        }
        unset($role);
        return $roles;
    }

    public static function project_cron(array $cron): array
    {
        $legacy = array();
        foreach (Runevel_Storage::CRON_HOOKS as $hook) {
            $legacy['navira_' . substr($hook, 8)] = $hook;
        }
        $current = array_flip($legacy);
        foreach ($cron as $timestamp=>&$events) {
            if ($timestamp === 'version') { continue; }
            if (!is_int($timestamp) || !is_array($events)) {
                throw new RuntimeException('client_option_namespace_cron_shape');
            }
            $renamed = array();
            foreach ($events as $hook=>$jobs) {
                if (isset($current[$hook])) { throw new RuntimeException('client_option_namespace_cron_collision'); }
                $renamed[$legacy[$hook] ?? $hook] = $jobs;
            }
            $events = $renamed;
        }
        unset($events);
        return $cron;
    }

    public static function migrate_user_caps(string $key, object|string $connection): array
    {
        global $wpdb;
        if (!Runevel_Database::transactional_table($wpdb->usermeta)) {
            throw new RuntimeException('client_option_namespace_user_engine');
        }
        $users = array();
        $cursor = '0';
        do {
            $rows = is_string($connection)
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read only this site's primitive grants while preserving network users and other sites' grants.
                ? $wpdb->get_results($wpdb->prepare('SELECT umeta_id,user_id,meta_key,meta_value FROM %i WHERE meta_key=%s AND umeta_id>CAST(%s AS DECIMAL(65,0)) ORDER BY umeta_id LIMIT 100',
                    $wpdb->usermeta, $key, $cursor), ARRAY_A)
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the same primitive site grants using exact SQLite identities.
                : $wpdb->get_results($wpdb->prepare('SELECT umeta_id,user_id,meta_key,meta_value FROM %i WHERE meta_key=%s AND umeta_id>CAST(%s AS SIGNED) ORDER BY umeta_id LIMIT 100',
                    $wpdb->usermeta, $key, $cursor), ARRAY_A);
            if ($wpdb->last_error !== '' || !is_array($rows)) { throw new RuntimeException('client_option_namespace_user_read'); }
            foreach ($rows as $row) {
                $cursor = (string)$row['umeta_id'];
                if ($row['meta_key'] !== $key) { continue; }
                $original = $row['meta_value'];
                $caps = self::decode($original);
                $translated = self::project_caps($caps);
                if ($translated === $caps) { continue; }
                $next = serialize($translated);
                $changed = is_string($connection)
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomically compare and rewrite the exact site capability map on the verified connection.
                    ? $wpdb->query($wpdb->prepare('UPDATE %i SET meta_value=%s WHERE umeta_id=CAST(%s AS DECIMAL(65,0)) AND meta_key=%s AND BINARY meta_value=BINARY %s AND CONNECTION_ID()=%s',
                        $wpdb->usermeta, $next, $cursor, $key, $original, $connection))
                    : $wpdb->query($wpdb->prepare('UPDATE %i SET meta_value=%s WHERE umeta_id=CAST(%s AS SIGNED) AND meta_key=%s AND BINARY meta_value=BINARY %s',
                        $wpdb->usermeta, $next, $cursor, $key, $original));
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- This assignment updates only the expected readback array in memory.
                $row['meta_value'] = $next;
                $actual = is_string($connection)
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify exact grant bytes and user identity before the shared namespace can commit.
                    ? $wpdb->get_row($wpdb->prepare('SELECT umeta_id,user_id,meta_key,meta_value FROM %i WHERE umeta_id=CAST(%s AS DECIMAL(65,0))',
                        $wpdb->usermeta, $cursor), ARRAY_A)
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify the same raw capability row on the SQLite transaction.
                    : $wpdb->get_row($wpdb->prepare('SELECT umeta_id,user_id,meta_key,meta_value FROM %i WHERE umeta_id=CAST(%s AS SIGNED)',
                        $wpdb->usermeta, $cursor), ARRAY_A);
                if ($changed !== 1 || $wpdb->last_error !== '' || $actual !== $row) {
                    throw new RuntimeException('client_option_namespace_user_write');
                }
                $users[(string)$row['user_id']] = true;
            }
        } while (count($rows) === 100);
        return array_keys($users);
    }

    public static function decode(string $raw): array
    {
        $decoded = is_serialized($raw) ? unserialize($raw, array('allowed_classes'=>false)) : null; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- WordPress stores these native containers as PHP serialization; object construction is disabled and an exact round trip is required.
        if (!is_array($decoded) || serialize($decoded) !== $raw) {
            throw new RuntimeException('client_option_namespace_serialized');
        }
        return $decoded;
    }

    public static function refresh_access(array $users): void
    {
        foreach ($users as $user) { wp_cache_delete($user, 'user_meta'); }
        wp_roles()->for_site(get_current_blog_id());
        $current_user = wp_get_current_user();
        if ($current_user->exists()) { $current_user->for_site(get_current_blog_id()); }
    }
}

