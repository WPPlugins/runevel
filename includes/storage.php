<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class Runevel_Storage
{
    public const SCHEMA_VERSION = 3;
    public const CAPABILITY_VERSION = 1;
    public const PURGE_OWNER_MARKER = 'NAVIRA_OWNER_CONFIRMED_PURGE';
    public const MIGRATION_CHECKSUM_OPTION = 'navira_schema_migration_checksum';
    public const MIGRATION_ERROR_OPTION = 'navira_migration_last_error';
    private const SOURCE_NAME_PREFIX = 'navira_source_name_';
    private const SOURCE_NAME_SCHEMA = 'navira.source-name.v1';

    public static function source_name_value(mixed $name): ?string
    {
        if ($name === null || $name === '') { return null; }
        if (!is_string($name) || preg_match('//u', $name) !== 1 || mb_strlen($name, 'UTF-8') > 2000
            || preg_match('/[\x00-\x1F\x7F]/u', $name) === 1) {
            throw new InvalidArgumentException('validation');
        }
        return trim($name) === '' ? null : $name;
    }

    private static function source_name_record(string $option, string $bytes): ?array
    {
        try { $record = get_object_vars(Runevel_Strict_Json::decode_object($bytes)); }
        catch (Throwable) { return null; }
        if (!is_array($record) || array_keys($record) !== array('name', 'schema', 'source_key')
            || $record['schema'] !== self::SOURCE_NAME_SCHEMA || !is_string($record['source_key'])
            || preg_match('/^[a-f0-9]{64}$/D', $record['source_key']) !== 1
            || $option !== Runevel_Client_Options::name(self::SOURCE_NAME_PREFIX) . $record['source_key']) { return null; }
        try { return self::source_name_value($record['name']) === null ? null : $record; }
        catch (Throwable) { return null; }
    }

    /** Read only the names belonging to the current page, rather than a site-wide map. */
    public static function source_names(array $keys): array
    {
        if ($keys === array()) { return array(); }
        if (count($keys) > 50) { throw new InvalidArgumentException('source_name_page'); }
        $options = array();
        foreach ($keys as $key) {
            if (!is_string($key) || preg_match('/^[a-f0-9]{64}$/D', $key) !== 1) { throw new InvalidArgumentException('source_name_key'); }
            $options[] = Runevel_Client_Options::name(self::SOURCE_NAME_PREFIX) . $key;
        }
        global $wpdb;
        $placeholders = implode(',', array_fill(0, count($options), '%s'));
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One %i plus one generated %s per validated option; prepare() binds the table and every option in the 1-to-50-item list. Only the generated placeholder structure is interpolated.
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Owned raw JSON/source records, transactional name pairing or explicit owner purge require current native rows and database error/ownership checks; existing option-cache invalidation remains in place. */ $rows = $wpdb->get_results($wpdb->prepare("SELECT option_name,option_value FROM %i WHERE option_name IN ({$placeholders})", $wpdb->options, ...$options), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($rows)) { throw new RuntimeException('storage'); }
        $names = array();
        foreach ($rows as $row) {
            $record = self::source_name_record((string)$row['option_name'], (string)$row['option_value']);
            if ($record === null) { throw new RuntimeException('storage'); }
            $names[$record['source_key']] = $record['name'];
        }
        return $names;
    }

    /** Called inside the same native transaction as the completed snapshot. */
    public static function store_source_names(array $sources, ?string $name): void
    {
        $name = self::source_name_value($name);
        if ($name === null) { return; }
        if ($sources === array()) { throw new InvalidArgumentException('validation'); }
        global $wpdb;
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name=%s', $wpdb->options), ARRAY_A);
        if (!is_array($status) || strtoupper((string)($status['Engine'] ?? '')) !== 'INNODB') { throw new RuntimeException('storage'); }
        $table = self::table_names()['sources'];
        foreach ($sources as $source) {
            $key = $source['source_fingerprint'] ?? null;
            if (!is_string($key) || preg_match('/^[a-f0-9]{64}$/D', $key) !== 1
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned raw JSON/source records, transactional name pairing or explicit owner purge require current native rows and database error/ownership checks; existing option-cache invalidation remains in place. */ || $wpdb->get_var($wpdb->prepare('SELECT source_key FROM %i WHERE source_key=%s', $table, $key)) !== $key) { throw new RuntimeException('storage'); }
            $option = Runevel_Client_Options::name(self::SOURCE_NAME_PREFIX) . $key;
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned raw JSON/source records, transactional name pairing or explicit owner purge require current native rows and database error/ownership checks; existing option-cache invalidation remains in place. */ $existing = $wpdb->get_row($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE", $option), ARRAY_A);
            if ($wpdb->last_error !== '' || ($existing !== null && (!is_string($existing['option_value'] ?? null)
                || self::source_name_record($option, $existing['option_value']) === null))) { throw new RuntimeException('storage'); }
            $bytes = Runevel_Data_Contract::canonical_json(array('schema'=>self::SOURCE_NAME_SCHEMA,'source_key'=>$key,'name'=>$name));
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned raw JSON/source records, transactional name pairing or explicit owner purge require current native rows and database error/ownership checks; existing option-cache invalidation remains in place. */ if ($wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'off') ON DUPLICATE KEY UPDATE option_value=VALUES(option_value),autoload='off'", $option, $bytes)) === false) { throw new RuntimeException('storage'); }
            wp_cache_delete($option, 'options');
            wp_cache_delete('notoptions', 'options');
        }
    }

    private static function source_name_options(): array
    {
        global $wpdb;
        $options = array();
        $cursor = '';
        do {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned raw JSON/source records, transactional name pairing or explicit owner purge require current native rows and database error/ownership checks; existing option-cache invalidation remains in place. */ $rows = $wpdb->get_results($wpdb->prepare("SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name>%s ORDER BY option_name LIMIT 200", $wpdb->esc_like(Runevel_Client_Options::name(self::SOURCE_NAME_PREFIX)) . '%', $cursor), ARRAY_A);
            if ($wpdb->last_error !== '' || !is_array($rows)) { throw new RuntimeException('storage'); }
            foreach ($rows as $row) {
                $cursor = (string)$row['option_name'];
                if (self::source_name_record($cursor, (string)$row['option_value']) !== null) { $options[] = $cursor; }
            }
        } while (count($rows) === 200);
        return $options;
    }

    /** @var array<int,string> */
    public const OWNED_OPTIONS = array(
        'runevel_site_tags_v1',
        'runevel_webmaster_verification_v1',
        'runevel_market_editorial_profiles_v1',
        'runevel_product_feeds_v1',
        'runevel_html_sitemap',
        'runevel_html_sitemap_pages',
        'runevel_html_sitemap_title_mode',
        'runevel_html_sitemap_layout',
        'runevel_html_sitemap_groups',
        'runevel_pilot_consent_v1',
        'runevel_page_movement_weekly_v1',
        'runevel_conversion_trials_v1', 'runevel_seo_title_trial_v1', 'runevel_seo_title_trial_history_v1',
        'runevel_order_collection_v1',
        'navira_schema',
        'navira_schema_version',
        self::MIGRATION_CHECKSUM_OPTION,
        self::MIGRATION_ERROR_OPTION,
        'navira_migration_002',
        'navira_migration_003',
        'navira_settings',
        'navira_entitlement',
        'navira_entitlement_verified_cache',
        'navira_entitlement_replay_v1',
        'navira_capabilities_version',
        'navira_seo_owner_map',
        'navira_seo_metadata_schema',
        'navira_seo_sitemap_schema',
        'navira_seo_sitemap_state',
        'navira_seo_news_sitemap',
        'navira_seo_video_sitemap',
        'navira_seo_video_sitemap_progress',
        'navira_seo_languages',
        'navira_link_sets_schema',
        'navira_seo_link_audit',
        'navira_seo_demand_profile',
        'navira_seo_wordstat_catalog',
        'navira_seo_auto_links',
        'navira_seo_query_positions',
        'navira_index_notify',
        'navira_index_notify_credentials',
        'navira_llms_public',
        'navira_client_ai',
        'navira_store_licence_binding',
        'runevel_client_table_names_v1',
        'runevel_locale_cache_pending',
    );

    public const OWNED_POSTMETA_MARKER = 'navira_';
    public const OWNED_USERMETA_MARKER = 'navira_';

    /** @var array<int,string> */
    public const CRON_HOOKS = array('runevel_registry_tick', 'runevel_import_tick',
        'runevel_update_tick', 'runevel_seo_sitemap_build', 'runevel_redirect_log_retention',
        'runevel_import_preview_cleanup', 'runevel_seo_link_audit', 'runevel_query_position_tick', 'runevel_lead_repair_due', 'runevel_connection_collection_tick', 'runevel_pilot_report_due', 'runevel_conversion_trial_tick', 'runevel_seo_title_trial_tick', 'runevel_order_collection_tick', 'runevel_page_movement_tick');

    /** @var array<int,string> */
    public const RETIRED_CAPABILITIES = array('runevel_review', 'runevel_execute');

    /** @var array<int,string> */
    public const CAPABILITIES = array(
        'runevel_read',
        'runevel_plan',
        'runevel_export',
        'runevel_propose',
        'runevel_approve',
        'runevel_apply',
        'runevel_rollback',
        'runevel_manage_sources',
        'runevel_manage_settings',
        'runevel_purge',
    );

    private const LEGACY_SUFFIXES = array(
        'snapshots', 'registry', 'signals', 'recommendations', 'decisions', 'audit',
        'query_groups', 'query_members', 'page_plans', 'comparison_blocks',
        'link_proposals', 'index_observations', 'funnel_rows',
    );

    private const SCHEMA_2_SUFFIXES = array(
        'sources', 'jobs', 'import_rows', 'contexts', 'record_contexts', 'changes',
    );

    private static int $transaction_depth = 0;

    /** @var array<string,bool> */
    private static array $transaction_locks = array();

    /** @return array<string,string> */
    public static function table_names(): array
    {
        $tables = array();
        foreach (array_keys(self::legacy_table_names()) as $suffix) {
            $tables[$suffix] = Runevel_Table_Namespace::table($suffix);
        }
        return $tables;
    }

    /** @return array<string,string> The original schema-2/3 names in authenticated preimages. */
    public static function legacy_table_names(): array
    {
        global $wpdb;
        $suffixes = array_merge(self::LEGACY_SUFFIXES, self::SCHEMA_2_SUFFIXES);
        $tables = array();
        foreach ($suffixes as $suffix) {
            $tables[$suffix] = $wpdb->prefix . 'navira_' . $suffix;
        }
        return $tables;
    }

    /** @return array<string,string> */
    public static function v3_table_names(): array
    {
        global $wpdb;
        $tables = array();
        foreach (array('shadow_rows', 'entity_records', 'field_schemas', 'entity_types', 'measurement_records') as $suffix) {
            $tables[$suffix] = Runevel_Table_Namespace::table($suffix);
        }
        return $tables;
    }

    /** @return array<string,string> */
    public static function seo_metadata_table_names(): array
    {
        global $wpdb;
        return array(
            'seo_metadata_records' => Runevel_Table_Namespace::table('seo_metadata_records'),
            'seo_metadata_batches' => Runevel_Table_Namespace::table('seo_metadata_batches'),
        );
    }

    /** @return array<string,string> */
    public static function sitemap_table_names(): array
    {
        global $wpdb;
        return array('sitemap_rows' => Runevel_Table_Namespace::table('seo_sitemap_rows'),
            'sitemap_counters' => Runevel_Table_Namespace::table('seo_sitemap_counters'),
            'sitemap_fragments' => Runevel_Table_Namespace::table('seo_sitemap_fragments'));
    }

    /** @return array<string,array<int,string>> */
    private static function required_columns(): array
    {
        return array(
            'snapshots' => array('id', 'digest', 'schema_version', 'received_at', 'actor_id', 'payload', 'rows_count', 'complete'),
            'registry' => array('url_hash', 'url', 'kind', 'object_id', 'payload', 'revision', 'observed_at'),
            'signals' => array('fingerprint', 'url_hash', 'rule', 'severity', 'snapshot_digest', 'payload', 'created_at'),
            'recommendations' => array('id', 'fingerprint', 'url_hash', 'state', 'version', 'payload', 'created_at', 'updated_at'),
            'decisions' => array('id', 'recommendation_id', 'request_key', 'old_version', 'new_version', 'actor_id', 'decision', 'reason', 'created_at'),
            'audit' => array('id', 'request_key', 'action', 'object_key', 'actor_id', 'happened_at', 'payload', 'previous_digest', 'digest'),
            'query_groups' => array('id', 'group_key', 'topic_key', 'intent', 'label', 'primary_url_hash', 'primary_url', 'version', 'source_digest', 'state', 'payload', 'updated_at'),
            'query_members' => array('query_hash', 'group_id', 'normalized_query', 'display_query', 'version', 'payload'),
            'page_plans' => array('id', 'fingerprint', 'group_id', 'kind', 'target_url', 'source_version', 'preimage_digest', 'state', 'payload', 'created_at', 'updated_at'),
            'comparison_blocks' => array('id', 'fingerprint', 'group_id', 'target_url_hash', 'target_url', 'source_digest', 'revision', 'payload', 'refreshed_at'),
            'link_proposals' => array('fingerprint', 'group_id', 'source_url_hash', 'target_url_hash', 'source_url', 'target_url', 'anchor', 'placement', 'preimage_digest', 'state', 'payload', 'updated_at'),
            'index_observations' => array('id', 'fingerprint', 'url_hash', 'observed_at', 'provider', 'kind', 'status', 'payload'),
            'funnel_rows' => array('id', 'identity_digest', 'snapshot_digest', 'provider', 'start_date', 'end_date', 'landing_url', 'payload'),
            'sources' => array('id', 'source_key', 'provider', 'context_json', 'version', 'status', 'updated_at'),
            'jobs' => array('id', 'job_key', 'kind', 'state', 'cursor_json', 'attempts', 'lease_owner', 'lease_until', 'payload', 'created_at', 'updated_at'),
            'import_rows' => array('job_id', 'row_no', 'row_hash', 'payload'),
            'contexts' => array('context_key', 'schema_version', 'payload'),
            'record_contexts' => array('record_type', 'record_key', 'context_key'),
            'changes' => array('id', 'request_key', 'object_id', 'object_kind', 'proposal_key', 'before_hash', 'after_hash', 'before_payload', 'after_payload', 'state', 'version', 'actor_id', 'created_at', 'updated_at'),
        );
    }

    /** @return array<string,string> */
    private static function create_statements(): array
    {
        global $wpdb;
        $tables = self::table_names();
        $charset = $wpdb->get_charset_collate();
        $engine = ' ENGINE=InnoDB ' . $charset;
        return array(
            'snapshots' => "CREATE TABLE {$tables['snapshots']} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                digest char(64) NOT NULL,
                schema_version int(11) NOT NULL,
                received_at datetime NOT NULL,
                actor_id bigint(20) unsigned NOT NULL,
                payload longtext NOT NULL,
                rows_count int(11) NOT NULL,
                complete tinyint(1) NOT NULL DEFAULT 0,
                PRIMARY KEY  (id),
                UNIQUE KEY digest (digest)
            ){$engine};",
            'registry' => "CREATE TABLE {$tables['registry']} (
                url_hash char(64) NOT NULL,
                url text NOT NULL,
                kind varchar(24) NOT NULL,
                object_id bigint(20) unsigned NULL,
                payload longtext NOT NULL,
                revision bigint(20) unsigned NOT NULL,
                observed_at datetime NOT NULL,
                PRIMARY KEY  (url_hash),
                KEY kind (kind)
            ){$engine};",
            'signals' => "CREATE TABLE {$tables['signals']} (
                fingerprint char(64) NOT NULL,
                url_hash char(64) NOT NULL,
                rule varchar(32) NOT NULL,
                severity varchar(16) NOT NULL,
                snapshot_digest char(64) NOT NULL,
                payload longtext NOT NULL,
                created_at datetime NOT NULL,
                PRIMARY KEY  (fingerprint),
                KEY url_hash (url_hash)
            ){$engine};",
            'recommendations' => "CREATE TABLE {$tables['recommendations']} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                fingerprint char(64) NOT NULL,
                url_hash char(64) NOT NULL,
                state varchar(16) NOT NULL,
                version bigint(20) unsigned NOT NULL DEFAULT 1,
                payload longtext NOT NULL,
                created_at datetime NOT NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY fingerprint (fingerprint),
                KEY state (state)
            ){$engine};",
            'decisions' => "CREATE TABLE {$tables['decisions']} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                recommendation_id bigint(20) unsigned NOT NULL,
                request_key char(64) NOT NULL,
                old_version bigint(20) unsigned NOT NULL,
                new_version bigint(20) unsigned NOT NULL,
                actor_id bigint(20) unsigned NOT NULL,
                decision varchar(16) NOT NULL,
                reason text NOT NULL,
                created_at datetime NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY request_key (request_key),
                KEY recommendation_id (recommendation_id)
            ){$engine};",
            'audit' => "CREATE TABLE {$tables['audit']} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                request_key char(64) NOT NULL,
                action varchar(32) NOT NULL,
                object_key varchar(128) NOT NULL,
                actor_id bigint(20) unsigned NOT NULL,
                happened_at datetime NOT NULL,
                payload longtext NOT NULL,
                previous_digest char(64) NOT NULL,
                digest char(64) NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY action_request (action,request_key),
                KEY object_key (object_key)
            ){$engine};",
            'query_groups' => "CREATE TABLE {$tables['query_groups']} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                group_key char(64) NOT NULL,
                topic_key varchar(191) NOT NULL,
                intent varchar(32) NOT NULL,
                label varchar(191) NOT NULL,
                primary_url_hash char(64) NULL,
                primary_url text NULL,
                version bigint(20) unsigned NOT NULL DEFAULT 1,
                source_digest char(64) NOT NULL,
                state varchar(24) NOT NULL,
                payload longtext NOT NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY group_key (group_key),
                KEY topic_intent (topic_key,intent)
            ){$engine};",
            'query_members' => "CREATE TABLE {$tables['query_members']} (
                query_hash char(64) NOT NULL,
                group_id bigint(20) unsigned NOT NULL,
                normalized_query text NOT NULL,
                display_query text NOT NULL,
                version bigint(20) unsigned NOT NULL DEFAULT 1,
                payload longtext NOT NULL,
                PRIMARY KEY  (query_hash),
                KEY group_id (group_id)
            ){$engine};",
            'page_plans' => "CREATE TABLE {$tables['page_plans']} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                fingerprint char(64) NOT NULL,
                group_id bigint(20) unsigned NOT NULL,
                kind varchar(32) NOT NULL,
                target_url text NOT NULL,
                source_version bigint(20) unsigned NOT NULL,
                preimage_digest char(64) NOT NULL,
                state varchar(24) NOT NULL,
                payload longtext NOT NULL,
                created_at datetime NOT NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY fingerprint (fingerprint),
                KEY group_id (group_id),
                KEY kind_state (kind,state)
            ){$engine};",
            'comparison_blocks' => "CREATE TABLE {$tables['comparison_blocks']} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                fingerprint char(64) NOT NULL,
                group_id bigint(20) unsigned NOT NULL,
                target_url_hash char(64) NOT NULL,
                target_url text NOT NULL,
                source_digest char(64) NOT NULL,
                revision bigint(20) unsigned NOT NULL DEFAULT 1,
                payload longtext NOT NULL,
                refreshed_at datetime NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY fingerprint (fingerprint),
                KEY group_id (group_id),
                KEY target_url_hash (target_url_hash)
            ){$engine};",
            'link_proposals' => "CREATE TABLE {$tables['link_proposals']} (
                fingerprint char(64) NOT NULL,
                group_id bigint(20) unsigned NOT NULL,
                source_url_hash char(64) NOT NULL,
                target_url_hash char(64) NOT NULL,
                source_url text NOT NULL,
                target_url text NOT NULL,
                anchor varchar(191) NOT NULL,
                placement varchar(64) NOT NULL,
                preimage_digest char(64) NOT NULL,
                state varchar(24) NOT NULL,
                payload longtext NOT NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (fingerprint),
                KEY group_id (group_id),
                KEY source_target (source_url_hash,target_url_hash)
            ){$engine};",
            'index_observations' => "CREATE TABLE {$tables['index_observations']} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                fingerprint char(64) NOT NULL,
                url_hash char(64) NOT NULL,
                observed_at datetime NOT NULL,
                provider varchar(24) NOT NULL,
                kind varchar(32) NOT NULL,
                status varchar(24) NOT NULL,
                payload longtext NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY fingerprint (fingerprint),
                KEY url_hash (url_hash)
            ){$engine};",
            'funnel_rows' => "CREATE TABLE {$tables['funnel_rows']} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                identity_digest char(64) NOT NULL,
                snapshot_digest char(64) NOT NULL,
                provider varchar(24) NOT NULL,
                start_date date NOT NULL,
                end_date date NOT NULL,
                landing_url text NULL,
                payload longtext NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY identity_digest (identity_digest),
                KEY snapshot_digest (snapshot_digest),
                KEY provider_period (provider,start_date,end_date)
            ){$engine};",
        );
    }

    public static function activate(): void
    {
        $result = self::install_schema();
        if (is_wp_error($result)) {
            deactivate_plugins(plugin_basename(RUNEVEL_FILE), true);
            wp_die(esc_html($result->get_error_message()));
        }
    }

    public static function maybe_upgrade(): void
    {
        if (Runevel_Client_Options::invalid_marker()) {
            wp_die(esc_html(Runevel_Copy::text('error.migration')), '', array('response'=>503));
        }
        $previous_error = get_option(Runevel_Client_Options::name(self::MIGRATION_ERROR_OPTION), array());
        $retry_protection = is_array($previous_error) && ($previous_error['code'] ?? '') === 'navira_backup_protection';
        $protected = Runevel_Migration_002::protect_preimages($retry_protection);
        if (is_wp_error($protected)) {
            update_option(Runevel_Client_Options::name(self::MIGRATION_ERROR_OPTION), array(
                'code' => $protected->get_error_code(), 'message' => $protected->get_error_message(),
                'observed_at' => gmdate('c'),
            ), false);
            return;
        }
        if ($retry_protection) { delete_option(Runevel_Client_Options::name(self::MIGRATION_ERROR_OPTION)); }
        $current = max((int) get_option(Runevel_Client_Options::name('navira_schema_version'), 0), (int) get_option(Runevel_Client_Options::name('navira_schema'), 0));
        $checksum = (string) get_option(Runevel_Client_Options::name(self::MIGRATION_CHECKSUM_OPTION), '');
        if ($current === self::SCHEMA_VERSION && hash_equals(Runevel_Migration_003::CHECKSUM, $checksum)) {
            $moved = Runevel_Table_Namespace::migrate();
            if (is_wp_error($moved)) {
                self::record_namespace_error($moved);
                return;
            }
            $options = Runevel_Client_Options::migrate();
            if (is_wp_error($options)) {
                self::record_namespace_error($options);
                return;
            }
            if (!is_wp_error(Runevel_Migration_003::verify_v3_schema(true))) {
                self::install_capabilities();
                if (in_array($previous_error['code'] ?? '', array('runevel_table_namespace_failed','runevel_table_namespace_busy',
                    'runevel_client_options_failed','runevel_client_options_busy'), true)) {
                    delete_option(Runevel_Client_Options::name(self::MIGRATION_ERROR_OPTION));
                }
                return;
            }
        }
        // A populated v2 installation remains readable until its explicit mappings are complete.
        if ($current === 2 && hash_equals(Runevel_Migration_002::CHECKSUM, $checksum)
            && !is_wp_error(self::verify_schema())) {
            self::install_capabilities();
            return;
        }

        $result = self::install_schema();
        if (is_wp_error($result)) {
            update_option(Runevel_Client_Options::name(self::MIGRATION_ERROR_OPTION), array(
                'code' => $result->get_error_code(),
                'message' => $result->get_error_message(),
                'observed_at' => gmdate('c'),
            ), false);
            return;
        }
        delete_option(Runevel_Client_Options::name(self::MIGRATION_ERROR_OPTION));
    }

    private static function record_namespace_error(WP_Error $error): void
    {
        update_option(Runevel_Client_Options::name(self::MIGRATION_ERROR_OPTION), array(
            'code'=>$error->get_error_code(), 'message'=>$error->get_error_message(), 'observed_at'=>gmdate('c'),
        ), false);
        if (Runevel_Table_Namespace::moving()) {
            wp_die(esc_html($error->get_error_message()), '', array('response'=>503));
        }
    }

    /** @return true|WP_Error */
    public static function install_schema(?int $interrupt_after_step = null)
    {
        global $wpdb;
        $current = max((int) get_option(Runevel_Client_Options::name('navira_schema_version'), 0), (int) get_option(Runevel_Client_Options::name('navira_schema'), 0));
        if ($current > self::SCHEMA_VERSION) {
            return new WP_Error('navira_schema_downgrade', Runevel_Copy::text('error.newer_schema'));
        }
        if (!class_exists('Runevel_Migration_002', false) || !class_exists('Runevel_Migration_003', false)) {
            return new WP_Error('navira_migration_missing', Runevel_Copy::text('error.migration'));
        }
        $lock_name = 'navira:migration:' . substr(hash('sha256', $wpdb->prefix), 0, 40);
        if ((int) Runevel_Database::get_lock($lock_name, 10) !== 1) {
            return new WP_Error('navira_migration_lock', Runevel_Copy::text('error.job_busy'));
        }
        try {
            if ($current === self::SCHEMA_VERSION && $interrupt_after_step === null) {
                $moved = Runevel_Table_Namespace::migrate();
                if (is_wp_error($moved)) { return $moved; }
                $options = Runevel_Client_Options::migrate();
                if (is_wp_error($options)) { return $options; }
            }
            $required = self::required_columns();
            foreach (self::table_names() as $key => $table) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
                if ($wpdb->last_error !== '') { return new WP_Error('navira_schema_read', Runevel_Copy::text('error.read_unavailable'), array('status' => 503)); }
                if ($found !== $table) {
                    continue;
                }
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name = %s', $table), ARRAY_A);
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ $columns = $wpdb->get_col('SHOW COLUMNS FROM `' . esc_sql($table) . '`', 0);
                if (is_array($status) && strtoupper((string) ($status['Engine'] ?? '')) !== 'INNODB') {
                    return new WP_Error('navira_schema_conflict', Runevel_Copy::text('error.activation_storage_engine'));
                }
                if (!is_array($status) || array_diff($required[$key], $columns)) {
                    return new WP_Error('navira_schema_conflict', Runevel_Copy::text('error.activation_table_schema'));
                }
            }

            if ($current === self::SCHEMA_VERSION && $interrupt_after_step === null) {
                $verified = self::verify_schema();
                if (is_wp_error($verified)) {
                    return $verified;
                }
                if (!hash_equals(Runevel_Migration_003::CHECKSUM,
                    (string) get_option(Runevel_Client_Options::name(self::MIGRATION_CHECKSUM_OPTION), ''))) {
                    return new WP_Error('navira_migration_v3_checksum', Runevel_Copy::text('error.migration'));
                }
                $verified = Runevel_Migration_003::verify_v3_schema(true);
                if (is_wp_error($verified)) {
                    return $verified;
                }
                self::install_capabilities();
                return true;
            }
            if ($current === 2 && $interrupt_after_step === null
                && hash_equals(Runevel_Migration_002::CHECKSUM,
                    (string) get_option(Runevel_Client_Options::name(self::MIGRATION_CHECKSUM_OPTION), ''))) {
                $verified = self::verify_schema();
                if (is_wp_error($verified)) {
                    return $verified;
                }
                self::install_capabilities();
                return true;
            }
            $prepared = Runevel_Migration_002::prepare_schema();
            if (is_wp_error($prepared)) {
                return $prepared;
            }
            if ($current < 1) {
                require_once ABSPATH . 'wp-admin/includes/upgrade.php';
                $statements = self::create_statements();
                foreach (self::LEGACY_SUFFIXES as $key) {
                    $created = Runevel_Database::apply_schema_statement($statements[$key]);
                    if (is_wp_error($created)) {
                        return $created;
                    }
                }
            }
            $legacy = self::verify_legacy_schema();
            if (is_wp_error($legacy)) {
                return $legacy;
            }
            update_option(Runevel_Client_Options::name('navira_schema'), max(1, $current), false);
            $migrated = Runevel_Migration_002::migrate($interrupt_after_step);
            if (is_wp_error($migrated)) {
                return $migrated;
            }
            $verified = self::verify_schema();
            if (is_wp_error($verified)) {
                return $verified;
            }
            if ($interrupt_after_step === null) {
                $nonempty = false;
                foreach (self::table_names() as $table) {
                    /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned raw JSON/source records, transactional name pairing or explicit owner purge require current native rows and database error/ownership checks; existing option-cache invalidation remains in place. */ $count = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table));
                    if ($wpdb->last_error !== '' || (!is_int($count) && !is_string($count)) || !ctype_digit((string) $count)) { return new WP_Error('navira_schema_read', Runevel_Copy::text('error.read_unavailable'), array('status' => 503)); }
                    if ((int) $count > 0) {
                        $nonempty = true;
                        break;
                    }
                }
                if (!$nonempty) {
                    $switched = Runevel_Migration_003::commit_switch(array('schema' => 'navira.explicit_projection.v3',
                        'source_count' => 0, 'mapped_count' => 0, 'rows' => array(), 'sums' => array()));
                    if (is_wp_error($switched)) {
                        return $switched;
                    }
                    $moved = Runevel_Table_Namespace::migrate();
                    if (is_wp_error($moved)) { return $moved; }
                    $options = Runevel_Client_Options::migrate();
                    if (is_wp_error($options)) { return $options; }
                }
            }
            self::install_capabilities();
            return true;
        } finally {
            Runevel_Database::release_lock($lock_name);
        }
    }

    /** @return true|WP_Error */
    private static function verify_legacy_schema()
    {
        global $wpdb;
        $required = self::required_columns();
        $tables = self::legacy_table_names();
        foreach (self::LEGACY_SUFFIXES as $key) {
            $table = $tables[$key];
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name = %s', $table), ARRAY_A);
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ $columns = $wpdb->get_col('SHOW COLUMNS FROM `' . esc_sql($table) . '`', 0);
            if ($found !== $table || !is_array($status) || strtoupper((string) ($status['Engine'] ?? '')) !== 'INNODB' || array_diff($required[$key], $columns)) {
                return new WP_Error('navira_schema_missing', Runevel_Copy::text('error.migration'));
            }
        }
        return true;
    }

    /** @return true|WP_Error */
    public static function verify_schema(bool $historical = false)
    {
        global $wpdb;
        $required = self::required_columns();
        foreach (($historical ? self::legacy_table_names() : self::table_names()) as $key => $table) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
            if ($found !== $table) {
                return new WP_Error('navira_schema_missing', Runevel_Copy::text('error.migration'));
            }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name = %s', $table), ARRAY_A);
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ $columns = $wpdb->get_col('SHOW COLUMNS FROM `' . esc_sql($table) . '`', 0);
            if (!is_array($status) || strtoupper((string) ($status['Engine'] ?? '')) !== 'INNODB') {
                return new WP_Error('navira_storage_engine', Runevel_Copy::text('error.migration'));
            }
            if (array_diff($required[$key], $columns)) {
                return new WP_Error('navira_schema_columns', Runevel_Copy::text('error.migration'));
            }
        }
        return true;
    }

    public static function install_capabilities(): void
    {
        $version = Runevel_Client_Options::name('navira_capabilities_version');
        if ((int)get_option($version, 0) >= self::CAPABILITY_VERSION) { return; }
        $defaults = array(
            'administrator' => self::CAPABILITIES,
            'editor' => array('runevel_read', 'runevel_propose', 'runevel_plan'),
        );
        $current = Runevel_Client_Options::current();
        foreach ($defaults as $name=>$granted) {
            $role = get_role($name);
            if (!$role instanceof WP_Role) { continue; }
            foreach ($granted as $capability) {
                $key = $current ? $capability : 'navira_' . substr($capability, 8);
                if (!array_key_exists($key, $role->capabilities)) { $role->add_cap($key); }
            }
        }
        update_option($version, self::CAPABILITY_VERSION, false);
    }

    /** @return array<string,mixed> */
    public static function purge_inventory(): array
    {
        global $wpdb;
        $present = array();
        foreach (array_merge(self::table_names(), self::v3_table_names(),
            self::seo_metadata_table_names(), self::sitemap_table_names(),
            class_exists('Runevel_Link_Sets', false) ? Runevel_Link_Sets::tables() : array(),
            Runevel_Redirect_Stats::owned_tables(),
            class_exists('Runevel_Conversion_Trial_Store', false) ? Runevel_Conversion_Trial_Store::owned_tables() : array()) as $table) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
            if ($wpdb->last_error !== '') { throw new RuntimeException('storage_inventory_read'); }
            if ($found === $table) { $present[] = $table; }
        }
        return array(
            'tables' => $present,
            'options' => array_merge(Runevel_Client_Options::owned_names(), self::source_name_options(),
                class_exists('Runevel_Conversion_Purchase_Store', false) ? Runevel_Conversion_Purchase_Store::owned_options() : array()),
            'postmeta_owner_marker' => self::OWNED_POSTMETA_MARKER,
            'usermeta_owner_marker' => self::OWNED_USERMETA_MARKER,
            'cron_hooks' => self::CRON_HOOKS,
            'capabilities' => array_values(array_unique(array_merge(self::CAPABILITIES, self::RETIRED_CAPABILITIES))),
        );
    }

    /** @return true|WP_Error */
    public static function purge_all(string $owner_marker)
    {
        global $wpdb;
        if (!hash_equals(self::PURGE_OWNER_MARKER, $owner_marker)) {
            return new WP_Error('navira_purge_confirmation', Runevel_Copy::text('error.purge_confirm'));
        }
        try {
            $owned_options = array_merge(Runevel_Client_Options::owned_names(), self::source_name_options(),
                class_exists('Runevel_Conversion_Purchase_Store', false) ? Runevel_Conversion_Purchase_Store::owned_options() : array());
            $redirect_stats = Runevel_Redirect_Stats::owned_tables();
            $conversion_trials = class_exists('Runevel_Conversion_Trial_Store', false) ? Runevel_Conversion_Trial_Store::owned_tables() : array();
        } catch (Throwable $error) {
            return new WP_Error('navira_purge_failed', Runevel_Copy::text('error.unknown'));
        }
        foreach (array_merge(self::sitemap_table_names(), self::seo_metadata_table_names(),
            self::v3_table_names(), self::table_names(),
            class_exists('Runevel_Link_Sets', false) ? Runevel_Link_Sets::tables() : array(), $redirect_stats, $conversion_trials) as $table) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Explicit owner-marker purge removes only the closed owned table set; the authorized nonced UI is the entry point, and a cached/high-level entity operation cannot perform this intentional schema cleanup. */ if ($wpdb->query('DROP TABLE IF EXISTS `' . esc_sql($table) . '`') === false) {
                return new WP_Error('navira_purge_failed', Runevel_Copy::text('error.unknown'));
            }
        }
        [$postmeta_filter, $postmeta_args] = Runevel_Client_Meta::storage_filter();
        // Network user metadata is shared and has no site ownership marker.
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- The fixed metadata predicate matches the same owned keys as backup and binds every identifier and value. */ if ($wpdb->query($wpdb->prepare('DELETE FROM %i' . $postmeta_filter, array_merge(array($wpdb->postmeta), $postmeta_args))) === false
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned raw JSON/source records, transactional name pairing or explicit owner purge require current native rows and database error/ownership checks; existing option-cache invalidation remains in place. */ || (!is_multisite() && $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like(self::OWNED_USERMETA_MARKER) . '%')) === false)) {
            return new WP_Error('navira_purge_failed', Runevel_Copy::text('error.unknown'));
        }
        foreach ($owned_options as $option) {
            delete_option($option);
        }
        foreach (self::CRON_HOOKS as $hook) {
            $legacy = 'navira_' . substr($hook, 8);
            if (in_array($hook, array('runevel_lead_repair_due', 'runevel_connection_collection_tick', 'runevel_page_movement_tick'), true)) {
                // Every queued approval has its own arguments.
                wp_unschedule_hook($hook);
                wp_unschedule_hook($legacy);
                continue;
            }
            wp_clear_scheduled_hook($hook);
            wp_clear_scheduled_hook($legacy);
        }
        $roles = function_exists('wp_roles') ? wp_roles() : null;
        foreach (($roles instanceof WP_Roles ? array_keys($roles->roles) : array('administrator', 'editor', 'subscriber')) as $role_name) {
            $role = get_role($role_name);
            if ($role instanceof WP_Role) {
                foreach (array_merge(self::CAPABILITIES, self::RETIRED_CAPABILITIES, Runevel_Client_WP::legacy_caps()) as $capability) {
                    $role->remove_cap($capability);
                }
            }
        }
        return true;
    }

    public static function in_transaction(): bool
    {
        return self::$transaction_depth > 0;
    }

    public static function acquire_transaction_lock(string $name, int $timeout = 5): bool
    {
        global $wpdb;
        if (!self::in_transaction() || $name === '' || strlen($name) > 64 || $timeout < 0 || $timeout > 30) {
            return false;
        }
        if (isset(self::$transaction_locks[$name])) {
            return true;
        }
        $locked = (int) Runevel_Database::get_lock($name, $timeout);
        if ($locked !== 1) {
            return false;
        }
        self::$transaction_locks[$name] = true;
        return true;
    }

    private static function release_transaction_locks(): void
    {
        global $wpdb;
        foreach (array_keys(self::$transaction_locks) as $name) {
            Runevel_Database::release_lock($name);
        }
        self::$transaction_locks = array();
    }

    /**
     * @template T
     * @param callable():T $callback
     * @return T|WP_Error
     */
    public static function transaction(callable $callback)
    {
        global $wpdb;
        if (self::in_transaction()) {
            return new WP_Error('navira_storage_nested', Runevel_Copy::text('error.unknown'));
        }
        $schema = self::verify_schema();
        if (is_wp_error($schema)) {
            return $schema;
        }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if (!Runevel_Database::begin_transaction()) {
            return new WP_Error('navira_storage', Runevel_Copy::text('error.unknown'));
        }
        self::$transaction_depth = 1;
        self::$transaction_locks = array();
        $committed = false;
        try {
            $value = $callback();
            if ($value instanceof WP_Error) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
                return $value;
            }
            if ($wpdb->last_error !== '') {
                throw new RuntimeException('storage_error');
            }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if ($wpdb->query('COMMIT') === false) {
                throw new RuntimeException('commit_error');
            }
            $committed = true;
            return $value;
        } catch (Throwable $exception) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
            return new WP_Error('navira_storage', Runevel_Copy::text('error.unknown'));
        } finally {
            self::$transaction_depth = 0;
            self::release_transaction_locks();
            if (function_exists('do_action')) {
                do_action('navira_storage_transaction_closed', $committed);
            }
        }
    }
}
