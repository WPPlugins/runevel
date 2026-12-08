<?php

declare(strict_types=1);

if (!defined('ABSPATH')) { exit; }

/** Exact physical WordPress option names for the client plugin. */
final class Runevel_Client_Options
{
    public const OPTION = 'runevel_client_option_names_v1';

    private static function legacy_names(): array
    {
        static $names;
        return $names ??= array_values(array_unique(array_merge(
            array_filter(Runevel_Storage::OWNED_OPTIONS, static fn($name)=>str_starts_with($name, 'navira_')),
            array(
                'navira_ai_drafts', 'navira_ai_drafts_credentials', 'navira_commerce_digital_types',
                'navira_connections', 'navira_connection_credentials', 'navira_organizations',
                'navira_rest_tokens_v1', 'navira_rest_plans_v1', 'navira_seo_media', 'navira_seo_navigation',
                'navira_seo_redirect_rules', 'navira_seo_redirect_suggestions', 'navira_seo_virtual_robots',
            )
        )));
    }

    private const DYNAMIC = array(
        'navira_source_name_' => '[a-f0-9]{64}',
        '_navira_seo_import_batch_' => '[a-f0-9]{48}',
    );

    private const TRANSIENTS = array(
        'navira_ai_ui_' => '[a-f0-9]{32}',
        'navira_connection_ui_' => '[a-f0-9]{48}',
        'navira_conversion_trial_preview_' => '[a-f0-9]{48}',
        'navira_title_trial_preview_' => '[a-f0-9]{48}',
        'navira_ai_draft_preview_' => '[a-f0-9]{48}',
        'navira_drafts_ui_' => '[a-f0-9]{32}',
        'navira_external_ui_' => '[a-f0-9]{32}',
        'navira_demand_ui_' => '[a-f0-9]{32}',
        'navira_wordstat_backoff_' => '[1-9][0-9]*',
        'navira_wordstat_response_' => '[a-f0-9]{64}',
        'navira_content_preview_' => '[a-f0-9]{48}',
        'navira_impact_view_' => '[1-9][0-9]*',
        'navira_impact_notice_' => '[1-9][0-9]*_[1-9][0-9]*',
        'navira_seo_metadata_' => '[a-f0-9]{48}',
        'navira_seo_import_ui_' => '[a-f0-9]{48}',
        'navira_seo_import_preview_' => '[a-f0-9]{48}',
        'navira_auto_links_preview_' => '[a-f0-9]{48}',
        'navira_video_oembed_' => '[a-f0-9]{48}',
        'navira_seo_virtual_preview_' => '[a-f0-9]{48}',
        'navira_rest_flash_' => '[1-9][0-9]*_[1-9][0-9]*',
        'navira_languages_ui_' => '[a-f0-9]{48}',
        'navira_languages_preview_' => '[a-f0-9]{48}',
        'navira_media_ui_' => '[a-f0-9]{48}',
        'navira_media_preview_' => '[a-f0-9]{48}',
        'navira_navigation_ui_' => '[a-f0-9]{48}',
        'navira_navigation_preview_' => '[a-f0-9]{48}',
        'navira_navigation_probe_' => '[a-f0-9]{48}',
        'navira_notify_ui_' => '[a-f0-9]{48}',
        'navira_organization_preview_' => '[a-f0-9]{48}',
        'navira_organization_ui_' => '[a-f0-9]{48}',
        'navira_seo_owner_' => '[a-f0-9]{48}',
        'navira_redirect_ui_' => '[a-f0-9]{48}',
        'navira_redirect_debug_' => '[a-f0-9]{48}',
        'navira_redirect_preview_' => '[a-f0-9]{48}',
        'navira_redirect_probe_' => '[a-f0-9]{48}',
        'navira_schema_ui_' => '[a-f0-9]{48}',
        'navira_schema_preview_' => '[a-f0-9]{48}',
        'navira_store_activation_feedback_' => '[1-9][0-9]*_[1-9][0-9]*',
        'navira_entity_ui_error_' => '[1-9][0-9]*_[1-9][0-9]*_(?:comparisons|settings)',
    );

    private static function marker(): array
    {
        global $wpdb;
        return array('version'=>1, 'site'=>(int)get_current_blog_id(), 'prefix'=>$wpdb->prefix);
    }

    private static function active_marker($state): bool
    {
        $scope = self::marker();
        return is_array($state) && is_int($state['cache_until'] ?? null)
            && $state === $scope + array('cache_until'=>$state['cache_until']);
    }

    private static function canonical(string $legacy): string
    {
        return substr_replace($legacy, 'runevel_', strpos($legacy, 'navira_'), strlen('navira_'));
    }

    private static function matches(string $key, string $prefix, string $suffix): bool
    {
        return str_starts_with($key, $prefix)
            && preg_match('/^' . $suffix . '$/D', substr($key, strlen($prefix))) === 1;
    }

    public static function current(): bool
    {
        return self::active_marker(get_option(self::OPTION, array()));
    }

    public static function invalid_marker(): bool
    {
        $state = get_option(self::OPTION, null);
        return $state !== null && !self::active_marker($state);
    }

    public static function name(string $legacy): string
    {
        if (!in_array($legacy, self::legacy_names(), true)) {
            foreach (self::DYNAMIC as $prefix=>$suffix) {
                if ($legacy === $prefix || self::matches($legacy, $prefix, $suffix)) {
                    return self::current() ? self::canonical($legacy) : $legacy;
                }
            }
            return $legacy;
        }
        return self::current() ? self::canonical($legacy) : $legacy;
    }

    public static function transient_name(string $legacy): string
    {
        if (!self::active_marker(get_option(self::OPTION, array()))) { return $legacy; }
        foreach (self::TRANSIENTS as $prefix=>$suffix) {
            if (self::matches($legacy, $prefix, $suffix)) { return self::canonical($legacy); }
        }
        return $legacy;
    }

    private static function cached_legacy_transient(string $legacy, string $current): bool
    {
        if ($current === $legacy || !wp_using_ext_object_cache()) { return false; }
        $state = get_option(self::OPTION, array());
        return self::active_marker($state) && time() < $state['cache_until'];
    }

    public static function get_transient(string $legacy)
    {
        $current = self::transient_name($legacy);
        $value = get_transient($current);
        return $value === false && self::cached_legacy_transient($legacy, $current) ? get_transient($legacy) : $value;
    }

    public static function set_transient(string $legacy, $value, int $expiration): bool
    {
        $current = self::transient_name($legacy);
        $saved = set_transient($current, $value, $expiration);
        if ($saved && self::cached_legacy_transient($legacy, $current)) { delete_transient($legacy); }
        return $saved;
    }

    public static function delete_transient(string $legacy): bool
    {
        $current = self::transient_name($legacy);
        $removed_legacy = self::cached_legacy_transient($legacy, $current) && delete_transient($legacy);
        return delete_transient($current) || $removed_legacy;
    }

    public static function owned_names(): array
    {
        return array_values(array_unique(array_merge(
            array_map(array(__CLASS__, 'name'), self::legacy_names()),
            array(self::OPTION, Runevel_Table_Namespace::OPTION),
            array_map(array(__CLASS__, 'name'), Runevel_Storage::OWNED_OPTIONS)
        )));
    }

    /** @return true|WP_Error */
    public static function migrate()
    {
        global $wpdb, $wp_user_roles;
        if (self::active_marker(get_option(self::OPTION, array()))) { return true; }
        $scope = self::marker();
        $lock = 'navira:migration:' . substr(hash('sha256', $wpdb->prefix), 0, 40);
        if (Runevel_Database::get_lock($lock, 10) !== '1') {
            return new WP_Error('runevel_client_options_busy', Runevel_Copy::text('error.job_busy'));
        }
        $started = false;
        $connection = null;
        $suppressed = $wpdb->suppress_errors(true);
        try {
            $marker = self::row(self::OPTION);
            if ($marker !== null) {
                if (self::active_marker(maybe_unserialize($marker['option_value']))) {
                    self::flush(self::legacy_names());
                    return true;
                }
                throw new RuntimeException('client_option_namespace_journal');
            }
            $connection = Runevel_Database::connection_identity();
            if ($connection === null || !Runevel_Database::begin_transaction()) {
                throw new RuntimeException('client_option_namespace_transaction');
            }
            $started = true;
            if (!Runevel_Database::transactional_table($wpdb->options)) {
                throw new RuntimeException('client_option_namespace_engine');
            }
            $blog_prefix = $wpdb->get_blog_prefix(get_current_blog_id());
            if ($blog_prefix !== $wpdb->prefix) { throw new RuntimeException('client_option_namespace_scope'); }
            if (is_array($wp_user_roles) && Runevel_Client_WP::project_roles($wp_user_roles) !== $wp_user_roles) {
                throw new RuntimeException('client_option_namespace_external_roles');
            }
            $roles_key = $blog_prefix . 'user_roles';
            self::rewrite($roles_key, array(Runevel_Client_WP::class,'project_roles'), $connection);
            self::rewrite('cron', array(Runevel_Client_WP::class,'project_cron'), $connection);
            $users = Runevel_Client_WP::migrate_user_caps($blog_prefix . 'capabilities', $connection);
            $posts = Runevel_Client_Meta::migrate($connection);
            $names = array_merge(self::legacy_names(), self::dynamic_names());
            foreach ($names as $legacy) {
                $current = self::canonical($legacy);
                if (self::row($current) !== null) { throw new RuntimeException('client_option_namespace_collision'); }
                $before = self::row($legacy);
                if ($before === null) { continue; }
                $changed = is_string($connection)
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Rekey the exact option on the verified connection while preserving its ID, autoload and stored bytes.
                    ? $wpdb->query($wpdb->prepare('UPDATE %i SET option_name=%s WHERE option_id=CAST(%s AS DECIMAL(65,0)) AND option_name=%s AND CONNECTION_ID()=%s',
                        $wpdb->options, $current, (string)$before['option_id'], $legacy, $connection))
                    : $wpdb->update($wpdb->options, array('option_name'=>$current),
                        array('option_id'=>(string)$before['option_id'], 'option_name'=>$legacy), array('%s'), array('%s','%s'));
                if ($changed !== 1 || self::row($current) !== $before || self::row($legacy) !== null) {
                    throw new RuntimeException('client_option_namespace_readback');
                }
            }
            $expected = $scope + array('cache_until'=>time() + 10 * MINUTE_IN_SECONDS);
            $stored = is_string($connection)
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Insert the site marker only on the verified transaction connection without publishing an uncommitted option to the cache.
                ? $wpdb->query($wpdb->prepare('INSERT INTO %i (option_name,option_value,autoload) SELECT %s,%s,%s WHERE CONNECTION_ID()=%s',
                    $wpdb->options, self::OPTION, maybe_serialize($expected), 'off', $connection))
                : $wpdb->insert($wpdb->options, array('option_name'=>self::OPTION,
                    'option_value'=>maybe_serialize($expected), 'autoload'=>'off'), array('%s','%s','%s'));
            if ($stored !== 1
                || (self::row(self::OPTION)['option_value'] ?? null) !== maybe_serialize($expected)
                || Runevel_Database::connection_identity() !== $connection) {
                throw new RuntimeException('client_option_namespace_commit');
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Commit only the transaction begun above on the verified connection.
            if ($wpdb->query('COMMIT') === false) { throw new RuntimeException('client_option_namespace_commit'); }
            $started = false;
            self::flush($names);
            foreach (array('cron', $roles_key) as $name) { wp_cache_delete($name, 'options'); }
            Runevel_Client_Meta::flush($posts);
            Runevel_Client_WP::refresh_access($users);
            if (self::row(self::OPTION)['option_value'] !== maybe_serialize($expected)
                || get_option(self::OPTION, array()) !== $expected) { throw new RuntimeException('client_option_namespace_cache'); }
            return true;
        } catch (Throwable $error) {
            $reason = preg_match('/^client_option_namespace_[a-z_]+$/D', $error->getMessage())
                ? $error->getMessage() : 'client_option_namespace_backend';
            return new WP_Error('runevel_client_options_failed', Runevel_Copy::text('error.migration'), array('reason'=>$reason));
        } finally {
            if ($started && Runevel_Database::connection_identity() === $connection) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Release only our transaction.
                $wpdb->query('ROLLBACK');
            }
            $wpdb->suppress_errors($suppressed);
            Runevel_Database::release_lock($lock);
        }
    }

    private static function rewrite(string $name, callable $project, object|string $connection): void
    {
        global $wpdb;
        $before = self::row($name);
        if ($before === null) { return; }
        $value = Runevel_Client_WP::decode($before['option_value']);
        $updated = $project($value);
        if ($updated === $value) { return; }
        $next = serialize($updated);
        $changed = is_string($connection)
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare the complete native option container on the verified connection to preserve concurrent WordPress writes.
            ? $wpdb->query($wpdb->prepare('UPDATE %i SET option_value=%s WHERE option_id=CAST(%s AS DECIMAL(65,0)) AND option_name=%s AND BINARY option_value=BINARY %s AND CONNECTION_ID()=%s',
                $wpdb->options, $next, (string)$before['option_id'], $name, $before['option_value'], $connection))
            : $wpdb->query($wpdb->prepare('UPDATE %i SET option_value=%s WHERE option_id=CAST(%s AS SIGNED) AND option_name=%s AND BINARY option_value=BINARY %s',
                $wpdb->options, $next, (string)$before['option_id'], $name, $before['option_value']));
        $before['option_value'] = $next;
        if ($changed !== 1 || self::row($name) !== $before) {
            throw new RuntimeException('client_option_namespace_container_write');
        }
    }

    private static function dynamic_names(): array
    {
        global $wpdb;
        $patterns = self::DYNAMIC;
        foreach (self::TRANSIENTS as $key=>$suffix) {
            $patterns['_transient_' . $key] = $suffix;
            $patterns['_transient_timeout_' . $key] = $suffix;
        }
        $names = array();
        foreach ($patterns as $legacy=>$suffix) {
            $current = self::canonical($legacy);
            $names = array_merge($names, self::owned_range($legacy, $legacy, $suffix));
            if (self::owned_range($current, $legacy, $suffix, true) !== array()) {
                throw new RuntimeException('client_option_namespace_collision');
            }
        }
        return $names;
    }

    private static function owned_range(string $prefix, string $legacy, string $suffix, bool $first = false): array
    {
        global $wpdb;
        $names = array();
        $cursor = $prefix;
        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read exact owned option ranges from the same native transaction as the rename.
            $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT option_name FROM %i WHERE option_name LIKE %s AND option_name>%s ORDER BY option_name LIMIT 200',
                $wpdb->options, $wpdb->esc_like($prefix) . '%', $cursor
            ), ARRAY_A);
            if ($wpdb->last_error !== '' || !is_array($rows)) { throw new RuntimeException('client_option_namespace_read'); }
            foreach ($rows as $row) {
                $cursor = $row['option_name'];
                if (!self::matches($cursor, $prefix, $suffix)) { continue; }
                $tail = substr($cursor, strlen($prefix));
                if (preg_match('/^_transient_(?:timeout_)?navira_(?:impact_(?:view|notice)|rest_flash|entity_ui_error|store_activation_feedback)_$/D', $legacy)
                    && (int) strtok($tail, '_') !== get_current_blog_id()) { continue; }
                if (!$first && ($legacy === 'navira_source_name_' || $legacy === '_navira_seo_import_batch_')) {
                    try { $payload = get_object_vars(Runevel_Strict_Json::decode_object(self::row($cursor)['option_value'] ?? '', 48)); }
                    catch (Throwable) { continue; }
                    $owned = $legacy === 'navira_source_name_'
                        ? ($payload['schema'] ?? null) === 'navira.source-name.v1'
                            && ($payload['source_key'] ?? null) === substr($cursor, strlen($prefix))
                        : ($payload['schema'] ?? null) === 'navira.seo-import-batch.v1'
                            && ($payload['blog_id'] ?? null) === get_current_blog_id();
                    if (!$owned) { continue; }
                }
                $names[] = $cursor;
                if ($first) { return $names; }
            }
        } while (count($rows) === 200);
        return $names;
    }

    private static function row(string $name): ?array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify raw option rows and autoload, bypassing caches.
        $row = $wpdb->get_row($wpdb->prepare('SELECT option_id,option_value,autoload FROM %i WHERE option_name=%s', $wpdb->options, $name), ARRAY_A);
        if ($wpdb->last_error !== '') { throw new RuntimeException('client_option_namespace_read'); }
        return $row;
    }

    private static function flush(array $names): void
    {
        foreach ($names as $name) {
            wp_cache_delete($name, 'options');
            wp_cache_delete(self::canonical($name), 'options');
        }
        foreach (array(self::OPTION, 'alloptions', 'notoptions') as $key) { wp_cache_delete($key, 'options'); }
    }
    /** Read one owned option from its physical namespace without cache fallbacks. */
    public static function read_record(string $legacy, $default = null): array
    {
        global $wpdb;
        if (!in_array($legacy, self::legacy_names(), true)) { throw new InvalidArgumentException('client_option_unknown'); }
        $marker = self::row(self::OPTION);
        if ($marker !== null && !self::active_marker(maybe_unserialize($marker['option_value']))) {
            throw new RuntimeException('client_option_namespace_invalid');
        }
        $name = $marker === null ? $legacy : self::canonical($legacy);
        $row = self::row($name);
        return array('name' => $name, 'raw' => $row['option_value'] ?? null,
            'value' => $row === null ? $default : maybe_unserialize($row['option_value']),
            'blog_id' => get_current_blog_id(), 'table' => $wpdb->options);
    }

}

