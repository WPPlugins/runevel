<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Indexed, bounded sitemap fragments for public canonical WordPress objects. */
final class Runevel_SEO_Sitemap
{
    public const STATE_OPTION = 'navira_seo_sitemap_state';
    public const BUILD_HOOK = 'runevel_seo_sitemap_build';
    private const HTML_PAGE_ACTION = 'runevel_html_sitemap_save';
    private const HTML_PAGE_SLUG = 'runevel_html_sitemap';
    private const HTML_EXISTING_ACTION = 'runevel_html_sitemap_pages_save';
    private const HTML_EXISTING_PAGES = 'runevel_html_sitemap_pages';
    private const HTML_TITLE_ACTION = 'runevel_html_sitemap_title_save';
    private const HTML_TITLE_MODE = 'runevel_html_sitemap_title_mode';
    private const HTML_LAYOUT_ACTION = 'runevel_html_sitemap_layout_save';
    private const HTML_LAYOUT = 'runevel_html_sitemap_layout';
    private const HTML_GROUPS_ACTION = 'runevel_html_sitemap_groups_save';
    private const HTML_GROUPS = 'runevel_html_sitemap_groups';
    private const HTML_PAGE_IDS_MAX_LENGTH = 2000;
    private const STATE_SCHEMA = 'navira.sitemap-state.v2';
    private const SCHEMA_OPTION = 'navira_seo_sitemap_schema';
    private const PAGE_SIZE = 256; // Also bounds News entries in mixed fragments.
    private const NEWS_PAGE_SIZE = 1000;
    private const MAX_BYTES = 52428800;
    private const MAX_ROW_BYTES = 192 * 1024;
    private const MAX_INDEX_ENTRIES = 50000;
    private const BATCH_SIZE = 100;
    private const BATCH_BUDGET_NS = 2_000_000_000;
    private const GROUP_LABELS = array(
        'p-post-' => 'seo.sitemap.type.posts',
        'p-page-' => 'seo.sitemap.type.pages',
        't-category-' => 'seo.sitemap.type.categories',
        't-post_tag-' => 'seo.sitemap.type.tags',
        't-post_format-' => 'seo.sitemap.type.formats',
    );
    /** @var array<string,bool> Readiness belongs to the current site and table prefix. */
    private static array $schema_ready = array();
    /** @var array<int,array<int,?string>> Post refreshes wait for the owning transaction to close. */
    private static array $deferred_posts = array();
    private static ?string $standalone_navigation = null;

    public static function register(): void
    {
        add_action('init', array(__CLASS__, 'schedule'), 20);
        add_action('init', array(__CLASS__, 'register_block'), 21);
        add_filter('rest_post_search_query', array(__CLASS__, 'html_slug_search'), 10, 2);
        add_action('parse_request', array(__CLASS__, 'route'), 0);
        add_action('init', static function (): void {
            add_action(Runevel_Client_WP::cron_hook(self::BUILD_HOOK), array(__CLASS__, 'build_batch'));
        }, -999);
        add_action('navira_storage_transaction_closed', array(__CLASS__, 'flush_deferred_posts'), 10, 1);
        add_action('runevel_store_content_committed', array(__CLASS__, 'store_content_committed'));
        add_action('save_post', array(__CLASS__, 'post_changed'), 20, 3);
        add_action('navira_execution_post_restored', array(__CLASS__, 'execution_post_restored'), 20, 1);
        add_action('deleted_post', array(__CLASS__, 'post_deleted'), 10, 2);
        add_action('created_term', array(__CLASS__, 'term_changed'), 20, 3);
        add_action('edited_term', array(__CLASS__, 'term_changed'), 20, 3);
        add_action('delete_term', array(__CLASS__, 'term_deleted'), 20, 4);
        add_action('navira_seo_metadata_batch_changed', array(__CLASS__, 'metadata_batch_changed'), 20, 2);
        add_action('updated_post_meta', array(__CLASS__, 'post_meta_changed'), 20, 4);
        add_action('added_post_meta', array(__CLASS__, 'post_meta_changed'), 20, 4);
        add_action('deleted_post_meta', array(__CLASS__, 'post_meta_changed'), 20, 4);
        add_action('updated_option', array(__CLASS__, 'site_option_changed'), 20, 3);
        add_shortcode('runevel_sitemap', array(__CLASS__, 'html'));
        add_shortcode('navira_sitemap', array(__CLASS__, 'html'));
        add_filter('the_content', array(__CLASS__, 'append_to_classic_content'), 20);
        add_filter('render_block_core/post-content', array(__CLASS__, 'append_to_post_content_block'), 10, 3);
        add_filter('template_include', array(__CLASS__, 'standalone_template'), PHP_INT_MAX);
        add_filter('exit_on_http_head', array(__CLASS__, 'standalone_head'), PHP_INT_MAX);
        Runevel_Site::register_client_action('admin_post_' . self::HTML_PAGE_ACTION, array(__CLASS__, 'save_html_page'));
        Runevel_Site::register_client_action('admin_post_' . self::HTML_EXISTING_ACTION, array(__CLASS__, 'save_html_existing_pages'));
        Runevel_Site::register_client_action('admin_post_' . self::HTML_TITLE_ACTION, array(__CLASS__, 'save_html_title_mode'));
        Runevel_Site::register_client_action('admin_post_' . self::HTML_LAYOUT_ACTION, array(__CLASS__, 'save_html_layout'));
        Runevel_Site::register_client_action('admin_post_' . self::HTML_GROUPS_ACTION, array(__CLASS__, 'save_html_groups'));
    }

    /** @return array{rows:string,counters:string,fragments:string} */
    public static function tables(): array
    {
        global $wpdb;
        return array('rows' => Runevel_Table_Namespace::table('seo_sitemap_rows'),
            'counters' => Runevel_Table_Namespace::table('seo_sitemap_counters'),
            'fragments' => Runevel_Table_Namespace::table('seo_sitemap_fragments'));
    }

    /** Schema setup is kept off the public request path. */
    public static function ensure_schema()
    {
        global $wpdb;
        $schema_key = $wpdb->prefix . ':' . get_current_blog_id();
        if (!empty(self::$schema_ready[$schema_key])) {
            return true;
        }
        $tables = self::tables();
        $previous_schema = (string) get_option(Runevel_Client_Options::name(self::SCHEMA_OPTION), '');
        if ($previous_schema !== '2') {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            $collate = $wpdb->get_charset_collate();
            dbDelta("CREATE TABLE {$tables['rows']} (
                blog_id bigint(20) unsigned NOT NULL,
                object_kind varchar(8) NOT NULL,
                object_id bigint(20) unsigned NOT NULL,
                group_slug varchar(96) NOT NULL,
                page_no bigint(20) unsigned NOT NULL,
                slot_no bigint(20) unsigned NOT NULL,
                url_hash char(64) NOT NULL,
                url text NOT NULL,
                lastmod datetime NULL,
                published_at datetime NULL,
                payload longtext NOT NULL,
                PRIMARY KEY  (blog_id,object_kind,object_id),
                UNIQUE KEY canonical_url (blog_id,url_hash),
                KEY fragment (blog_id,group_slug,page_no,slot_no)
            ) ENGINE=InnoDB {$collate};");
            dbDelta("CREATE TABLE {$tables['counters']} (
                blog_id bigint(20) unsigned NOT NULL,
                group_slug varchar(96) NOT NULL,
                next_slot bigint(20) unsigned NOT NULL,
                PRIMARY KEY  (blog_id,group_slug)
            ) ENGINE=InnoDB {$collate};");
            dbDelta("CREATE TABLE {$tables['fragments']} (
                blog_id bigint(20) unsigned NOT NULL,
                group_slug varchar(96) NOT NULL,
                page_no bigint(20) unsigned NOT NULL,
                url_count int(10) unsigned NOT NULL,
                lastmod datetime NULL,
                PRIMARY KEY  (blog_id,group_slug,page_no)
            ) ENGINE=InnoDB {$collate};");
        }
        foreach ($tables as $table) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like($table)), ARRAY_A);
            if (!is_array($status) || ($status['Name'] ?? '') !== $table
                || strtoupper((string) ($status['Engine'] ?? '')) !== 'INNODB') {
                return new WP_Error('navira_sitemap_schema', 'Sitemap storage is unavailable.');
            }
        }
        if ($previous_schema !== '2') {
            update_option(Runevel_Client_Options::name(self::SCHEMA_OPTION), '2', false);
        }
        self::$schema_ready[$schema_key] = true;
        if ($previous_schema === '1') {
            // Old rows have no materialized fragment summary. Rebuild off the public path.
            self::restart_backfill();
        }
        return true;
    }

    public static function schedule(): void
    {
        if (!is_admin() && !wp_doing_cron() && !(defined('WP_CLI') && WP_CLI)) {
            return;
        }
        if (is_wp_error(self::ensure_schema())) {
            return;
        }
        $state = get_option(Runevel_Client_Options::name(self::STATE_OPTION), null);
        if (!is_array($state) || ($state['schema'] ?? '') !== self::STATE_SCHEMA
            || (int) ($state['blog_id'] ?? 0) !== get_current_blog_id()) {
            // Eligibility changes invalidate materialized rows as well as readiness.
            // Reuse the bounded background build, never a frontend full scan.
            self::restart_backfill();
            $state = get_option(Runevel_Client_Options::name(self::STATE_OPTION), array());
        }
        if (empty($state['ready']) && ($state['phase'] ?? '') !== 'error'
            && !wp_next_scheduled(Runevel_Client_WP::cron_hook(self::BUILD_HOOK))) {
            wp_schedule_single_event(time() + 5, Runevel_Client_WP::cron_hook(self::BUILD_HOOK));
        }
    }

    /** One bounded backfill batch per cron invocation; no frontend full scan. */
    public static function build_batch(): void
    {
        global $wpdb;
        if (is_wp_error(self::ensure_schema())) {
            return;
        }
        $state = get_option(Runevel_Client_Options::name(self::STATE_OPTION), null);
        if (!is_array($state) || ($state['schema'] ?? '') !== self::STATE_SCHEMA || !empty($state['ready'])) {
            return;
        }
        $deadline = hrtime(true) + self::BATCH_BUDGET_NS;
        $processed = 0;
        if (($state['phase'] ?? '') === 'posts') {
            $types = array_keys(get_post_types(array('public' => true), 'names'));
            $types = array_values(array_diff($types, array('attachment')));
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The owned sitemap index uses a bounded database cursor or blog-scoped rebuild; WordPress entity caches cannot replace these index operations. */ $ids = $types === array() ? array() : $wpdb->get_col($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE ID>%d AND post_status='publish'
                 AND post_type IN (" . implode(',', array_fill(0, count($types), '%s')) . ")
                 ORDER BY ID ASC LIMIT %d",
                array_merge(array((int) $state['post_cursor']), $types, array(self::BATCH_SIZE))
            ));
            if (!is_array($ids) || ($types !== array() && $wpdb->last_error !== '')) {
                self::record_error('read', 'post', (int) $state['post_cursor']);
                return;
            }
            foreach ($ids as $id) {
                // Save progress between complete items, including the final URL check.
                if ($processed > 0 && hrtime(true) >= $deadline) { break; }
                $result = self::refresh_post((int) $id);
                if (is_wp_error($result)) {
                    self::record_error($result->get_error_code(), 'post', (int) $id);
                    return;
                }
                $state['post_cursor'] = (int) $id;
                ++$processed;
            }
            if ($processed === count($ids) && $processed < self::BATCH_SIZE) {
                $state['phase'] = 'terms';
            }
        } elseif (($state['phase'] ?? '') === 'terms') {
            $taxonomies = array_keys(get_taxonomies(array('public' => true), 'names'));
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The owned sitemap index uses a bounded database cursor or blog-scoped rebuild; WordPress entity caches cannot replace these index operations. */ $ids = $taxonomies === array() ? array() : $wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT t.term_id FROM {$wpdb->terms} t
                 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id=t.term_id
                 WHERE t.term_id>%d AND tt.taxonomy IN (" . implode(',', array_fill(0, count($taxonomies), '%s')) . ")
                 ORDER BY t.term_id ASC LIMIT %d",
                array_merge(array((int) $state['term_cursor']), $taxonomies, array(self::BATCH_SIZE))
            ));
            if (!is_array($ids) || ($taxonomies !== array() && $wpdb->last_error !== '')) {
                self::record_error('read', 'term', (int) $state['term_cursor']);
                return;
            }
            foreach ($ids as $id) {
                // Save progress between complete items, including the final URL check.
                if ($processed > 0 && hrtime(true) >= $deadline) { break; }
                $result = self::refresh_term((int) $id);
                if (is_wp_error($result)) {
                    self::record_error($result->get_error_code(), 'term', (int) $id);
                    return;
                }
                $state['term_cursor'] = (int) $id;
                ++$processed;
            }
            if ($processed === count($ids) && $processed < self::BATCH_SIZE) {
                $state['phase'] = 'ready';
                $state['ready'] = true;
            }
        }
        update_option(Runevel_Client_Options::name(self::STATE_OPTION), $state, false);
        if (empty($state['ready']) && ($state['phase'] ?? '') !== 'error'
            && !wp_next_scheduled(Runevel_Client_WP::cron_hook(self::BUILD_HOOK))) {
            wp_schedule_single_event(time() + 5, Runevel_Client_WP::cron_hook(self::BUILD_HOOK));
        }
    }

    public static function post_changed(int $post_id, WP_Post $post, bool $update): void
    {
        unset($update);
        $store_write = array(\Runevel\Store\Content\Store::class, 'native_write_in_progress');
        if ($post->post_type === 'revision' || wp_is_post_autosave($post_id)
            || ($post->post_type === 'nav_menu_item' && !get_post_type_object('nav_menu_item')?->public)
            || (is_callable($store_write) && $store_write())) {
            return;
        }
        if ($post->post_type === 'attachment') {
            self::refresh_media_references($post_id);
            return;
        }
        $result = self::refresh_post($post_id);
        if (is_wp_error($result)) {
            self::record_error($result->get_error_code(), 'post', $post_id);
        }
    }

    /** Exact native restoration does not emit save_post; refresh after its transaction closes. */
    public static function execution_post_restored(int $post_id): void
    {
        $result = self::refresh_post($post_id);
        if (is_wp_error($result)) {
            self::record_error($result->get_error_code(), 'post', $post_id);
        }
    }

    public static function store_content_committed(int $post_id): void
    {
        try {
            self::execution_post_restored($post_id);
        } catch (Throwable $error) {
            self::record_error('store_refresh', 'post', $post_id);
        }
    }

    public static function post_deleted(int $post_id, ?WP_Post $post = null): void
    {
        if ($post?->post_type === 'nav_menu_item' && !get_post_type_object('nav_menu_item')?->public) {
            return;
        }
        if (!self::defer_post_refresh($post_id, null)) {
            self::delete_row('post', $post_id);
        }
        if ($post?->post_type === 'attachment' && class_exists('Runevel_Video_Sitemap', false)) {
            self::refresh_media_references($post_id);
        }
    }

    public static function term_changed(int $term_id, int $tt_id, string $taxonomy): void
    {
        unset($tt_id);
        if ($taxonomy === 'nav_menu' && !get_taxonomy('nav_menu')?->public) {
            return;
        }
        $result = self::refresh_term($term_id, gmdate('Y-m-d H:i:s'));
        if (is_wp_error($result)) {
            self::record_error($result->get_error_code(), 'term', $term_id);
        }
    }

    public static function term_deleted(int $term_id, int $tt_id, string $taxonomy, WP_Term $deleted_term): void
    {
        unset($tt_id, $deleted_term);
        if ($taxonomy === 'nav_menu' && !get_taxonomy('nav_menu')?->public) {
            return;
        }
        self::delete_row('term', $term_id);
    }

    public static function metadata_changed(string $kind, string $id): void
    {
        if ($kind === 'post') {
            $result = self::refresh_post((int) $id);
            if (is_wp_error($result)) {
                self::record_error($result->get_error_code(), 'post', (int) $id);
            }
        } elseif ($kind === 'term') {
            $result = self::refresh_term((int) $id);
            if (is_wp_error($result)) {
                self::record_error($result->get_error_code(), 'term', (int) $id);
            }
        } elseif (in_array($kind, array('site', 'post_type', 'taxonomy'), true)) {
            self::restart_backfill();
        }
    }

    /** @param array<int,array<string,mixed>> $changes */
    public static function metadata_batch_changed(array $changes, ?array $impact = null): void
    {
        if (($impact['schema'] ?? '') === Runevel_Impact::SCHEMA
            && ($impact['blog_id'] ?? null) === get_current_blog_id()) {
            foreach ($impact['affected'] as $row) {
                [$kind, $id] = explode(':', $row['id'], 2);
                if (in_array($kind, array('post', 'term'), true)) { self::metadata_changed($kind, $id); }
            }
            return;
        }
        foreach ($changes as $change) {
            if (in_array((string) ($change['kind'] ?? ''), array('site', 'post_type', 'taxonomy'), true)) {
                self::restart_backfill();
                return;
            }
        }
        foreach ($changes as $change) {
            self::metadata_changed((string) ($change['kind'] ?? ''), (string) ($change['id'] ?? ''));
        }
    }

    public static function post_meta_changed($meta_id, int $post_id, string $meta_key, $meta_value): void
    {
        unset($meta_id, $meta_value);
        $meta_keys = array(Runevel_Client_Meta::name('_navira_sitemap_video'), Runevel_Client_Meta::name('_navira_sitemap_news'), '_thumbnail_id');
        if (class_exists('Runevel_Video_Sitemap', false)) {
            $meta_keys[] = Runevel_Video_Sitemap::meta_key();
            $meta_keys[] = Runevel_Video_Sitemap::details_key();
            if (in_array($meta_key, array('_wp_attachment_metadata', '_wp_attached_file'), true)
                && get_post_type($post_id) === 'attachment') {
                self::refresh_media_references($post_id);
                return;
            }
        }
        if (in_array($meta_key, $meta_keys, true)) {
            $result = self::refresh_post($post_id, gmdate('Y-m-d H:i:s'));
            if (is_wp_error($result)) {
                self::record_error($result->get_error_code(), 'post', $post_id);
            }
        }
    }

    /** Available post types, visibility, canonical routes and language affect this blog. */
    public static function site_option_changed(string $option, $old_value, $value): void
    {
        if ($old_value !== $value && in_array($option,
            array('blog_public', 'permalink_structure', 'home', 'siteurl', 'WPLANG', 'active_plugins'), true)) {
            self::restart_backfill();
        }
    }

    private static function restart_backfill(): void
    {
        global $wpdb;
        $tables = self::tables();
        $previous = get_option(Runevel_Client_Options::name(self::STATE_OPTION), array());
        update_option(Runevel_Client_Options::name(self::STATE_OPTION), array('schema' => self::STATE_SCHEMA,
            'phase' => 'posts', 'post_cursor' => 0, 'term_cursor' => 0,
            'ready' => false, 'blog_id' => get_current_blog_id(),
            'generation' => (int) ($previous['generation'] ?? 0) + 1), false);
        if (is_wp_error(self::ensure_schema())
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The owned sitemap index uses a bounded database cursor or blog-scoped rebuild; WordPress entity caches cannot replace these index operations. */ || $wpdb->delete($tables['rows'], array('blog_id' => get_current_blog_id()), array('%d')) === false
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The owned sitemap index uses a bounded database cursor or blog-scoped rebuild; WordPress entity caches cannot replace these index operations. */ || $wpdb->delete($tables['counters'], array('blog_id' => get_current_blog_id()), array('%d')) === false
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The owned sitemap index uses a bounded database cursor or blog-scoped rebuild; WordPress entity caches cannot replace these index operations. */ || $wpdb->delete($tables['fragments'], array('blog_id' => get_current_blog_id()), array('%d')) === false) {
            self::record_error('rebuild_reset', 'site', 0);
            return;
        }
        if (!wp_next_scheduled(Runevel_Client_WP::cron_hook(self::BUILD_HOOK))) {
            wp_schedule_single_event(time() + 5, Runevel_Client_WP::cron_hook(self::BUILD_HOOK));
        }
    }

    private static function defer_post_refresh(int $post_id, ?string $changed_at): bool
    {
        if ($post_id < 1 || !class_exists('Runevel_Storage', false) || !Runevel_Storage::in_transaction()) {
            return false;
        }
        $blog_id = get_current_blog_id();
        $latest = self::$deferred_posts[$blog_id][$post_id] ?? null;
        if ($changed_at !== null && self::valid_gmt($changed_at)
            && ($latest === null || strcmp($changed_at, $latest) > 0)) {
            $latest = $changed_at;
        }
        self::$deferred_posts[$blog_id][$post_id] = $latest;
        return true;
    }

    /** Re-read persisted posts after either commit or rollback; never commit the caller's transaction. */
    public static function flush_deferred_posts(bool $committed = false): void
    {
        if (class_exists('Runevel_Storage', false) && Runevel_Storage::in_transaction()) {
            return;
        }
        $pending = self::$deferred_posts;
        self::$deferred_posts = array();
        foreach ($pending as $blog_id => $posts) {
            $switched = (int) $blog_id !== get_current_blog_id();
            if ($switched) {
                switch_to_blog((int) $blog_id);
            }
            try {
                foreach ($posts as $post_id => $changed_at) {
                    clean_post_cache((int) $post_id);
                    try {
                        $result = self::refresh_post((int) $post_id, $committed ? $changed_at : null);
                        if (is_wp_error($result)) {
                            self::record_error($result->get_error_code(), 'post', (int) $post_id);
                        }
                    } catch (Throwable $exception) {
                        self::record_error('deferred_refresh', 'post', (int) $post_id);
                    }
                }
            } finally {
                if ($switched) {
                    restore_current_blog();
                }
            }
        }
    }

    /** @return true|WP_Error */
    public static function refresh_post(int $post_id, ?string $changed_at = null)
    {
        if (self::defer_post_refresh($post_id, $changed_at)) {
            return true;
        }
        global $wpdb;
        $post = get_post($post_id);
        if (!$post instanceof WP_Post || $post->post_type === 'attachment') {
            return self::delete_row('post', $post_id);
        }
        $projection = Runevel_SEO_Indexing::sitemap_post_data($post);
        if ($wpdb->last_error !== '') { return new WP_Error('navira_sitemap_read', Runevel_Copy::text('error.read_unavailable'), array('status' => 503)); }
        if ($projection === null) {
            return self::delete_row('post', $post_id);
        }
        if (class_exists('Runevel_Commerce', false) && Runevel_Commerce::supports('post:' . $post->post_type)) {
            $commerce = Runevel_Commerce::read($post_id);
            if ($wpdb->last_error !== '') { return new WP_Error('navira_sitemap_read', Runevel_Copy::text('error.read_unavailable'), array('status' => 503)); }
            if ($commerce === null) { return self::delete_row('post', $post_id); }
        }
        $url = $projection['url'];
        $metadata = $projection['metadata'];
        if (!self::canonical_url($url)) {
            return self::delete_row('post', $post_id);
        }
        if (!self::final_url_is_public_200($url)) {
            return self::delete_row('post', $post_id);
        }
        $language = self::language('post', $post_id);
        $group = self::group('p', $post->post_type, $language);
        $image = self::image($post, $metadata);
        $video = self::legacy_video_data($post);
        $news = get_post_meta($post_id, Runevel_Client_Meta::name('_navira_sitemap_news'), true) === '1';
        $modified = self::valid_gmt((string) $post->post_modified_gmt)
            ? (string) $post->post_modified_gmt : (string) $post->post_date_gmt;
        $metadata_modified = self::metadata_modified('post', $post_id);
        if (is_wp_error($metadata_modified)) { return $metadata_modified; }
        if ($metadata_modified !== null && (!self::valid_gmt($modified)
            || strcmp($metadata_modified, $modified) > 0)) {
            $modified = $metadata_modified;
        }
        if ($changed_at !== null && self::valid_gmt($changed_at)
            && (!self::valid_gmt($modified) || strcmp($changed_at, $modified) > 0)) {
            $modified = $changed_at;
        }
        $payload = array('image' => $image, 'video' => $video,
            'news' => $news, 'title' => self::xml_text((string) $post->post_title),
            'language' => $language, 'publication' => self::xml_text(get_bloginfo('name')));
        if (class_exists('Runevel_Video_Sitemap', false)) {
            $size = strlen(self::escape($url)) + 32;
            foreach (Runevel_Video_Sitemap::clips($post, $video) as $clip) {
                $size += strlen(self::video_markup($clip));
                if ($size > self::MAX_ROW_BYTES) {
                    break;
                }
                $payload['videos'][] = $clip;
            }
        }
        return self::upsert('post', $post_id, $group, $url,
            self::valid_gmt($modified) ? $modified : null,
            self::valid_gmt((string) $post->post_date_gmt) ? (string) $post->post_date_gmt : null,
            $payload);
    }

    /** @return true|WP_Error */
    public static function refresh_term(int $term_id, ?string $changed_at = null)
    {
        global $wpdb;
        $term = get_term($term_id);
        $taxonomy = $term instanceof WP_Term ? get_taxonomy($term->taxonomy) : null;
        if (!$term instanceof WP_Term || !$taxonomy || !$taxonomy->public
            || (string) get_option('blog_public', '1') !== '1') {
            return self::delete_row('term', $term_id);
        }
        $policy = Runevel_SEO_Indexing::policy_for('term', (string) $term_id);
        if ($wpdb->last_error !== '') { return new WP_Error('navira_sitemap_read', Runevel_Copy::text('error.read_unavailable'), array('status' => 503)); }
        $metadata = Runevel_SEO_Metadata::resolve('term', (string) $term_id, include_preview: false, public_request: true);
        $url = get_term_link($term);
        if (is_wp_error($metadata)) { return $metadata; }
        if (is_wp_error($url) || $policy['index'] === 'noindex'
            || $policy['canonical_mode'] === 'none' || !self::canonical_url((string) $url)
            || ($policy['canonical_mode'] !== 'self'
                && untrailingslashit((string) $metadata['canonical']) !== untrailingslashit((string) $url))) {
            return self::delete_row('term', $term_id);
        }
        if (!self::final_url_is_public_200((string) $url)) {
            return self::delete_row('term', $term_id);
        }
        $language = self::language('term', $term_id);
        $group = self::group('t', $term->taxonomy, $language);
        $modified = self::metadata_modified('term', $term_id);
        if (is_wp_error($modified)) { return $modified; }
        if ($changed_at !== null && self::valid_gmt($changed_at)
            && ($modified === null || strcmp($changed_at, $modified) > 0)) {
            $modified = $changed_at;
        }
        return self::upsert('term', $term_id, $group, (string) $url, $modified, null,
            array('image' => null, 'video' => null, 'news' => false,
                'title' => self::xml_text($term->name), 'language' => $language,
                'publication' => self::xml_text(get_bloginfo('name'))));
    }

    /** @return true|WP_Error */
    private static function delete_row(string $kind, int $id)
    {
        global $wpdb;
        if (is_wp_error(self::ensure_schema())) {
            return new WP_Error('navira_sitemap_schema', 'Sitemap storage is unavailable.');
        }
        $tables = self::tables();
        $blog_id = get_current_blog_id();
        if (!self::begin_mutation()) {
            return new WP_Error('navira_sitemap_transaction', 'Sitemap row cannot be removed.');
        }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned sitemap materialization uses live slots/counters, publication filters and fragment consistency; custom-table CRUD is intentional and the existing explicit fragment/index cache and invalidations are retained. */ $old = $wpdb->get_row($wpdb->prepare("SELECT group_slug,page_no,slot_no FROM %i
            WHERE blog_id=%d AND object_kind=%s AND object_id=%d FOR UPDATE",
            $tables['rows'], $blog_id, $kind, $id), ARRAY_A);
        if ($wpdb->last_error !== '') {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A failed read does not prove that the row is absent; leave the index unchanged. */ $wpdb->query('ROLLBACK');
            return new WP_Error('navira_sitemap_read', Runevel_Copy::text('error.unknown'));
        }
        if ($old === null) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Even an empty delete must finish its own transaction successfully. */ if ($wpdb->query('COMMIT') === false) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Release this failed read-only transaction rather than report successful completion. */ $wpdb->query('ROLLBACK');
                return new WP_Error('navira_sitemap_delete', Runevel_Copy::text('error.unknown'));
            }
            return true;
        }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned sitemap materialization uses live slots/counters, publication filters and fragment consistency; custom-table CRUD is intentional and the existing explicit fragment/index cache and invalidations are retained. */ if ($wpdb->delete($tables['rows'], array('blog_id' => $blog_id,
            'object_kind' => $kind, 'object_id' => $id), array('%d', '%s', '%d')) !== 1
            || !self::reclaim_tail_locked($tables, $blog_id, (string) $old['group_slug'])
            || !self::sync_fragment_locked($tables, $blog_id,
                (string) $old['group_slug'], (int) $old['page_no'])
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ || $wpdb->query('COMMIT') === false) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
            self::record_error('delete', $kind, $id);
            return new WP_Error('navira_sitemap_delete', 'Sitemap row was not removed.');
        }
        self::invalidate((string) $old['group_slug'], (int) $old['page_no']);
        return true;
    }

    /** @return true|WP_Error */
    private static function upsert(string $kind, int $id, string $group, string $url,
        ?string $lastmod, ?string $published, array $payload)
    {
        global $wpdb;
        $ready = self::ensure_schema();
        if (is_wp_error($ready)) {
            return $ready;
        }
        $tables = self::tables();
        $blog_id = get_current_blog_id();
        $hash = hash('sha256', untrailingslashit($url));
        $encoded = wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $candidate = array('url' => $url, 'lastmod' => $lastmod,
            'published_at' => $published, 'payload' => $encoded);
        $published_time = $published !== null ? strtotime($published . ' UTC') : false;
        $potential_news_time = $published_time !== false ? max(time(), $published_time) : time();
        $rendered = is_string($encoded) ? self::render_row($candidate, $potential_news_time) : null;
        if (is_string($rendered) && strlen($rendered) > self::MAX_ROW_BYTES && !empty($payload['news'])) {
            // Keep the canonical URL; an oversized optional News entry cannot make the file invalid.
            $payload['news'] = false;
            $encoded = wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $candidate['payload'] = $encoded;
            $rendered = is_string($encoded) ? self::render_row($candidate, $potential_news_time) : null;
        }
        if (!is_string($rendered) || strlen($rendered) > self::MAX_ROW_BYTES) {
            return new WP_Error('navira_sitemap_row_size', 'Sitemap URL entry exceeds its file budget.');
        }
        if (!is_string($encoded) || !self::begin_mutation()) {
            return new WP_Error('navira_sitemap_transaction', 'Sitemap row cannot be saved.');
        }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned sitemap materialization uses live slots/counters, publication filters and fragment consistency; custom-table CRUD is intentional and the existing explicit fragment/index cache and invalidations are retained. */ $old = $wpdb->get_row($wpdb->prepare("SELECT group_slug,page_no,slot_no,url_hash,url,lastmod,published_at,payload
            FROM %i WHERE blog_id=%d AND object_kind=%s AND object_id=%d FOR UPDATE",
            $tables['rows'], $blog_id, $kind, $id), ARRAY_A);
        if ($wpdb->last_error !== '') {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Abort this failed materialization before another query can hide the read error. */ $wpdb->query('ROLLBACK');
            return new WP_Error('navira_sitemap_read', Runevel_Copy::text('error.unknown'));
        }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned sitemap materialization uses live slots/counters, publication filters and fragment consistency; custom-table CRUD is intentional and the existing explicit fragment/index cache and invalidations are retained. */ $duplicate = $wpdb->get_row($wpdb->prepare("SELECT object_kind,object_id FROM %i
            WHERE blog_id=%d AND url_hash=%s AND NOT (object_kind=%s AND object_id=%d) LIMIT 1",
            $tables['rows'], $blog_id, $hash, $kind, $id), ARRAY_A);
        if ($wpdb->last_error !== '') {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A failed uniqueness read is not proof that the canonical URL is available. */ $wpdb->query('ROLLBACK');
            return new WP_Error('navira_sitemap_read', Runevel_Copy::text('error.unknown'));
        }
        if ($duplicate !== null) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
            // A second object must not publish the same URL or keep its former URL indexed.
            return self::delete_row($kind, $id);
        }
        $same_group = is_array($old) && (string) $old['group_slug'] === $group;
        if ($same_group) {
            $slot_value = $old['slot_no'];
        } elseif (Runevel_Database::is_sqlite()) {
            // SQLite's BEGIN IMMEDIATE holds the writer lock for this entire upsert/readback pair.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reserve and read the owned counter inside the same live write transaction; cached values cannot allocate unique slots.
            $reserved = $wpdb->query($wpdb->prepare(
                'INSERT INTO %i (blog_id,group_slug,next_slot) VALUES (%d,%s,1) ON DUPLICATE KEY UPDATE next_slot=next_slot+1',
                $tables['counters'], $blog_id, $group));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This readback is protected by the same SQLite writer lock; it replaces unsupported LAST_INSERT_ID(expr), without weakening atomicity.
            $slot_value = $reserved === false ? null : $wpdb->get_var($wpdb->prepare(
                'SELECT next_slot FROM %i WHERE blog_id=%d AND group_slug=%s', $tables['counters'], $blog_id, $group));
            if ($wpdb->last_error !== '') { $slot_value = null; }
        } else {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned sitemap materialization uses live slots/counters, publication filters and fragment consistency; custom-table CRUD is intentional and the existing explicit fragment/index cache and invalidations are retained. */ $reserved = $wpdb->query($wpdb->prepare(
                "INSERT INTO %i (blog_id,group_slug,next_slot)
                 VALUES (%d,%s,LAST_INSERT_ID(1))
                 ON DUPLICATE KEY UPDATE next_slot=LAST_INSERT_ID(next_slot+1)",
                $tables['counters'], $blog_id, $group));
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned sitemap materialization uses live slots/counters, publication filters and fragment consistency; custom-table CRUD is intentional and the existing explicit fragment/index cache and invalidations are retained. */ $slot_value = $reserved === false ? null : $wpdb->get_var('SELECT LAST_INSERT_ID()');
            if ($wpdb->last_error !== '') { $slot_value = null; }
        }
        $slot = filter_var($slot_value, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
        if ($slot === false) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
            return new WP_Error('navira_sitemap_slot', 'Sitemap fragment slot is unavailable.');
        }
        $page = intdiv($slot - 1, self::PAGE_SIZE) + 1;
        $row = array('blog_id' => $blog_id, 'object_kind' => $kind, 'object_id' => $id,
            'group_slug' => $group, 'page_no' => $page, 'slot_no' => $slot,
            'url_hash' => $hash, 'url' => $url, 'lastmod' => $lastmod,
            'published_at' => $published, 'payload' => $encoded);
        if ($old === null) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned sitemap materialization uses live slots/counters, publication filters and fragment consistency; custom-table CRUD is intentional and the existing explicit fragment/index cache and invalidations are retained. */ $written = $wpdb->insert($tables['rows'], $row);
        } else {
            unset($row['blog_id'], $row['object_kind'], $row['object_id']);
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned sitemap materialization uses live slots/counters, publication filters and fragment consistency; custom-table CRUD is intentional and the existing explicit fragment/index cache and invalidations are retained. */ $written = $wpdb->update($tables['rows'], $row,
                array('blog_id' => $blog_id, 'object_kind' => $kind, 'object_id' => $id));
        }
        if ($written === false) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
            // The unique URL index also resolves concurrent writers after the preflight lookup.
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned sitemap materialization uses live slots/counters, publication filters and fragment consistency; custom-table CRUD is intentional and the existing explicit fragment/index cache and invalidations are retained. */ $winner = $wpdb->get_row($wpdb->prepare("SELECT object_kind,object_id FROM %i
                WHERE blog_id=%d AND url_hash=%s AND NOT (object_kind=%s AND object_id=%d) LIMIT 1",
                $tables['rows'], $blog_id, $hash, $kind, $id), ARRAY_A);
            if ($winner !== null) {
                return self::delete_row($kind, $id);
            }
            self::record_error('write', $kind, $id);
            return new WP_Error('navira_sitemap_write', 'Sitemap row cannot be saved.');
        }
        $affected = array(array('group' => $group, 'page' => $page));
        if ($old !== null && (!$same_group || (int) $old['page_no'] !== $page)) {
            $affected[] = array('group' => (string) $old['group_slug'],
                'page' => (int) $old['page_no']);
        }
        usort($affected, static function (array $left, array $right): int {
            return strcmp($left['group'], $right['group']) ?: ($left['page'] <=> $right['page']);
        });
        foreach ($affected as $fragment) {
            if (!self::sync_fragment_locked($tables, $blog_id,
                $fragment['group'], $fragment['page'])) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
                self::record_error('fragment', $kind, $id);
                return new WP_Error('navira_sitemap_fragment', 'Sitemap fragment cannot be updated.');
            }
        }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if ($wpdb->query('COMMIT') === false) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
            self::record_error('write', $kind, $id);
            return new WP_Error('navira_sitemap_write', 'Sitemap row cannot be saved.');
        }
        if ($old !== null && (!$same_group || (int) $old['page_no'] !== $page)) {
            self::invalidate((string) $old['group_slug'], (int) $old['page_no']);
        }
        if ($written !== 0 || $old === null) {
            self::invalidate($group, $page);
        }
        if ($old !== null && !$same_group
            && !self::reclaim_tail((string) $old['group_slug'])) {
            return new WP_Error('navira_sitemap_counter', 'Sitemap fragment counter cannot be reclaimed.');
        }
        return true;
    }

    /** Reuse a removed tail slot without scanning or rewriting frontend fragments. */
    private static function reclaim_tail(string $group): bool
    {
        global $wpdb;
        if (!Runevel_Database::begin_transaction()) {
            return false;
        }
        $ok = self::reclaim_tail_locked(self::tables(), get_current_blog_id(), $group);
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if (!$ok || $wpdb->query('COMMIT') === false) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
            return false;
        }
        return true;
    }

    /** Caller holds a transaction; the counter row serializes new slot allocations. */
    private static function reclaim_tail_locked(array $tables, int $blog_id, string $group): bool
    {
        global $wpdb;
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned sitemap materialization uses live slots/counters, publication filters and fragment consistency; custom-table CRUD is intentional and the existing explicit fragment/index cache and invalidations are retained. */ $current = $wpdb->get_var($wpdb->prepare("SELECT next_slot FROM %i
            WHERE blog_id=%d AND group_slug=%s FOR UPDATE", $tables['counters'], $blog_id, $group));
        if ($wpdb->last_error !== '' || $current === null) {
            return false;
        }
        $current = filter_var($current, FILTER_VALIDATE_INT, array('options' => array('min_range' => 0)));
        if ($current === false) { return false; }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned sitemap materialization uses live slots/counters, publication filters and fragment consistency; custom-table CRUD is intentional and the existing explicit fragment/index cache and invalidations are retained. */ $max = $wpdb->get_var($wpdb->prepare("SELECT MAX(slot_no) FROM %i
            WHERE blog_id=%d AND group_slug=%s", $tables['rows'], $blog_id, $group));
        if ($wpdb->last_error !== '') { return false; }
        $max = $max === null ? 0 : filter_var($max, FILTER_VALIDATE_INT, array('options' => array('min_range' => 0)));
        if ($max === false) { return false; }
        if ($max >= $current) {
            return true;
        }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned sitemap materialization uses live slots/counters, publication filters and fragment consistency; custom-table CRUD is intentional and the existing explicit fragment/index cache and invalidations are retained. */ return $wpdb->update($tables['counters'], array('next_slot' => $max),
            array('blog_id' => $blog_id, 'group_slug' => $group),
            array('%d'), array('%d', '%s')) !== false;
    }

    /** Mutation reads must see rows committed while waiting for a fragment lock. */
    private static function begin_mutation(): bool
    {
        global $wpdb;
        if (!Runevel_Database::autocommit_enabled()) { return false; }
        return Runevel_Database::begin_transaction('READ COMMITTED');
    }

    /** Recompute only the touched page, never the complete URL index on a public request. */
    private static function sync_fragment_locked(array $tables, int $blog_id,
        string $group, int $page): bool
    {
        global $wpdb;
        // The primary key also serializes a fragment that did not exist before this write.
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned sitemap materialization uses live slots/counters, publication filters and fragment consistency; custom-table CRUD is intentional and the existing explicit fragment/index cache and invalidations are retained. */ $locked = $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (blog_id,group_slug,page_no,url_count,lastmod)
             VALUES (%d,%s,%d,0,NULL)
             ON DUPLICATE KEY UPDATE url_count=url_count", $tables['fragments'], $blog_id, $group, $page));
        if ($locked === false) {
            return false;
        }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned sitemap materialization uses live slots/counters, publication filters and fragment consistency; custom-table CRUD is intentional and the existing explicit fragment/index cache and invalidations are retained. */ $actual = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) AS url_count,MAX(lastmod) AS lastmod FROM %i
             WHERE blog_id=%d AND group_slug=%s AND page_no=%d",
            $tables['rows'], $blog_id, $group, $page), ARRAY_A);
        if (!is_array($actual)) {
            return false;
        }
        if ((int) $actual['url_count'] === 0) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned sitemap materialization uses live slots/counters, publication filters and fragment consistency; custom-table CRUD is intentional and the existing explicit fragment/index cache and invalidations are retained. */ return $wpdb->delete($tables['fragments'], array('blog_id' => $blog_id,
                'group_slug' => $group, 'page_no' => $page), array('%d', '%s', '%d')) === 1;
        }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned sitemap materialization uses live slots/counters, publication filters and fragment consistency; custom-table CRUD is intentional and the existing explicit fragment/index cache and invalidations are retained. */ return $wpdb->update($tables['fragments'], array(
            'url_count' => (int) $actual['url_count'], 'lastmod' => $actual['lastmod']),
            array('blog_id' => $blog_id, 'group_slug' => $group, 'page_no' => $page),
            array('%d', '%s'), array('%d', '%s', '%d')) !== false;
    }

    private static function record_error(string $code, string $kind, int $id): void
    {
        $state = get_option(Runevel_Client_Options::name(self::STATE_OPTION), array());
        if (!is_array($state)) {
            $state = array();
        }
        $state['ready'] = false;
        $state['phase'] = 'error';
        $state['error'] = $code . ':' . $kind . ':' . $id;
        update_option(Runevel_Client_Options::name(self::STATE_OPTION), $state, false);
    }

    private static function invalidate(string $group, int $page): void
    {
        wp_cache_delete(self::cache_key('index'), 'navira_sitemap');
        wp_cache_delete(self::cache_key($group . ':' . $page), 'navira_sitemap');
    }

    private static function cache_key(string $part): string
    {
        $state = get_option(Runevel_Client_Options::name(self::STATE_OPTION), array());
        $generation = is_array($state) ? (int) ($state['generation'] ?? 0) : 0;
        return $generation . ':' . $part;
    }

    private static function refresh_media_references(int $attachment_id): void
    {
        global $wpdb;
        if (is_wp_error(self::ensure_schema())) {
            self::record_error('media_schema', 'post', $attachment_id);
            return;
        }
        $table = self::tables()['rows'];
        $needle_image = '%"attachment_id":' . $attachment_id . '%';
        $needle_video = '%"thumbnail_id":' . $attachment_id . '%';
        $needles = array($needle_image, $needle_video);
        if (class_exists('Runevel_Video_Sitemap', false)) {
            $needles[] = '%"content_attachment_id":' . $attachment_id . ',%';
            $needles[] = '%"content_attachment_id":' . $attachment_id . '}%';
        }
        $matches = implode(' OR ', array_fill(0, count($needles), 'payload LIKE %s'));
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The image and video predicates contain only placeholders. All values are bound through the site table and the needle list.
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned sitemap materialization uses live slots and native media references. */ $ids = $wpdb->get_col($wpdb->prepare("SELECT object_id FROM %i
            WHERE blog_id=%d AND object_kind='post' AND ({$matches}) LIMIT 10001",
            array_merge(array($table, get_current_blog_id()), $needles)));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        if ($wpdb->last_error !== '') { self::record_error('media_read', 'post', $attachment_id); return; }
        if (!is_array($ids) || count($ids) > 10000) {
            self::record_error('media_fanout', 'post', $attachment_id);
            return;
        }
        foreach ($ids as $id) {
            $result = self::refresh_post((int) $id, gmdate('Y-m-d H:i:s'));
            if (is_wp_error($result)) {
                self::record_error($result->get_error_code(), 'post', (int) $id);
                return;
            }
        }
    }

    private static function canonical_url(string $url): bool
    {
        return Runevel_SEO_Indexing::same_origin($url)
            && self::xml_text($url) === $url
            && strlen($url) <= 2048;
    }

    /** Verify the final response when indexing changes, never while rendering a sitemap. */
    private static function final_url_is_public_200(string $url): bool
    {
        if (!self::canonical_url($url)) {
            return false;
        }
        $options = array('timeout' => 3, 'redirection' => 0,
            'reject_unsafe_urls' => true, 'limit_response_size' => 1);
        $response = wp_remote_head($url, $options);
        if (is_wp_error($response)) {
            return false;
        }
        $status = wp_remote_retrieve_response_code($response);
        if ($status === 405 || $status === 501) {
            $response = wp_remote_get($url, $options);
            if (is_wp_error($response)) {
                return false;
            }
            $status = wp_remote_retrieve_response_code($response);
        }
        return $status === 200;
    }

    private static function group(string $prefix, string $type, string $language): string
    {
        return $prefix . '-' . sanitize_key($type) . '-' . $language;
    }

    private static function language(string $kind, int $id): string
    {
        $default = str_replace('_', '-', strtolower((string) get_locale()));
        $chosen = apply_filters('navira_sitemap_object_language', $default, $kind, $id);
        if (!is_string($chosen) || preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{2,8}){0,2}$/D', $chosen) !== 1) {
            return $default;
        }
        return $chosen;
    }

    private static function valid_gmt(string $value): bool
    {
        return preg_match('/^[0-9]{4}-[01][0-9]-[0-3][0-9] [0-2][0-9]:[0-5][0-9]:[0-5][0-9]$/D', $value) === 1
            && strtotime($value . ' UTC') !== false;
    }

    private static function metadata_modified(string $kind, int $id): string|WP_Error|null
    {
        global $wpdb;
        $table = Runevel_SEO_Metadata::tables()['records'];
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned sitemap materialization uses live slots/counters, publication filters and fragment consistency; custom-table CRUD is intentional and the existing explicit fragment/index cache and invalidations are retained. */ $value = $wpdb->get_var($wpdb->prepare("SELECT updated_at FROM %i
            WHERE blog_id=%d AND object_kind=%s AND object_id=%s LIMIT 1",
            $table, get_current_blog_id(), $kind, (string) $id));
        if ($wpdb->last_error !== '') { return new WP_Error('navira_sitemap_read', Runevel_Copy::text('error.read_unavailable'), array('status' => 503)); }
        return is_string($value) && self::valid_gmt($value) ? $value : null;
    }

    private static function xml_text(string $text): string
    {
        $text = wp_check_invalid_utf8($text, true);
        return preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text) ?? '';
    }

    /** A media URL is admitted only when the attachment is publicly usable. */
    public static function public_image(int $image_id): string
    {
        if ($image_id < 1 || !wp_attachment_is_image($image_id)) {
            return '';
        }
        $attachment = get_post($image_id);
        if (!$attachment instanceof WP_Post || $attachment->post_status !== 'inherit' || $attachment->post_password !== '') {
            return '';
        }
        if ($attachment->post_parent > 0) {
            $parent = get_post($attachment->post_parent);
            if ($parent instanceof WP_Post && ($parent->post_status !== 'publish' || $parent->post_password !== '')) {
                return '';
            }
        }
        $url = (string) wp_get_attachment_url($image_id);
        return self::canonical_url($url) ? $url : '';
    }

    private static function image(WP_Post $post, array $metadata): ?array
    {
        $id = (int) ($metadata['social_image_id'] ?? 0);
        $url = self::public_image($id);
        if ($url === '') {
            return null;
        }
        $referenced = (int) get_post_thumbnail_id($post->ID) === $id
            || str_contains((string) $post->post_content, $url)
            || (Runevel_SEO_Indexing::owner_active('social')
                && (string) ($metadata['social_image_url'] ?? '') === $url);
        if (!$referenced) {
            return null;
        }
        return array('loc' => $url, 'attachment_id' => $id,
            'title' => self::xml_text((string) get_post_field('post_title', $id, 'raw')));
    }

    /** Video data is opt-in and must point to media actually referenced on the page. */
    public static function legacy_video_data(WP_Post $post): ?array
    {
        $data = get_post_meta($post->ID, Runevel_Client_Meta::name('_navira_sitemap_video'), true);
        if (!is_array($data)) {
            return null;
        }
        foreach (array('content_loc', 'player_loc', 'thumbnail_id', 'title', 'description') as $field) {
            if (isset($data[$field]) && !is_scalar($data[$field])) { return null; }
        }
        $location = (string) ($data['content_loc'] ?? $data['player_loc'] ?? '');
        $thumbnail = self::public_image((int) ($data['thumbnail_id'] ?? 0));
        $title = self::xml_text((string) ($data['title'] ?? ''));
        $description = self::xml_text((string) ($data['description'] ?? ''));
        $parts = wp_parse_url($location);
        $valid_location = is_array($parts)
            && in_array(strtolower((string) ($parts['scheme'] ?? '')), array('http', 'https'), true)
            && !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass'])
            && !isset($parts['fragment']) && preg_match('/[\x00-\x20\x7f]/', $location) !== 1;
        if (!$valid_location || $thumbnail === '' || $title === '' || $description === ''
            || strlen($location) > 2048 || strlen($title) > 2048 || strlen($description) > 4096
            || !str_contains((string) $post->post_content, $location)) {
            return null;
        }
        $tag = isset($data['content_loc']) ? 'content_loc' : 'player_loc';
        $result = array('thumbnail_loc' => $thumbnail,
            'thumbnail_id' => (int) $data['thumbnail_id'], 'title' => $title,
            'description' => $description, $tag => $location);
        if (isset($data['duration']) && is_int($data['duration'])
            && $data['duration'] >= 1 && $data['duration'] <= 28800) {
            $result['duration'] = $data['duration'];
        }
        return $result;
    }

    public static function html_slug_search(array $args, WP_REST_Request $request): array
    {
        $search = $request->get_param('runevel_sitemap_slug');
        if ($search === null) {
            return $args;
        }

        // WordPress strips percent-encoded characters from the standard search parameter.
        $slug = is_string($search) && strlen($search) <= 400 ? sanitize_title(rawurldecode($search)) : '';
        unset($args['s']);
        if ($slug === '') {
            $args['post__in'] = array(0);
        } else {
            $args['post_name__in'] = array($slug);
        }
        $args['has_password'] = false;
        return $args;
    }

    public static function register_block(): void
    {
        if (function_exists('register_block_type')) {
            wp_register_script('runevel-sitemap-block',
                RUNEVEL_URL . 'assets/runevel-sitemap-block.js',
                array('wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-api-fetch', 'wp-html-entities'),
                RUNEVEL_VERSION . '.' . (string) filemtime(RUNEVEL_DIR . 'assets/runevel-sitemap-block.js'), true);
            $label_ids = array('title'=>'field.sitemap', 'description'=>'seo.sitemap.html_block_help');
            $editor_labels = static fn(): array => array_map(array('Runevel_Copy', 'text'), $label_ids) + array(
                'postTypes' => self::html_options(self::html_post_types(), 'p'),
                'taxonomies' => self::html_options(get_taxonomies(array('public' => true), 'objects'), 't'),
                'postTypesLabel' => Runevel_Copy::text('seo.field.include_types'),
                'taxonomiesLabel' => Runevel_Copy::text('field.taxonomies'),
                'sortLabel' => Runevel_Copy::text('seo.sitemap.html_sort'),
                'directionLabel' => Runevel_Copy::text('seo.sitemap.html_direction'),
                'showDatesLabel' => Runevel_Copy::text('seo.related.date'),
                'exclusionsLabel' => Runevel_Copy::text('seo.sitemap.html_exclusions'),
                'excludedPostsLabel' => Runevel_Copy::text('seo.sitemap.html_excluded_posts'),
                'excludedTermsLabel' => Runevel_Copy::text('seo.sitemap.html_excluded_terms'),
                'exclusionHelp' => Runevel_Copy::text('seo.sitemap.html_exclusion_ids'),
                'findPostsLabel' => Runevel_Copy::text('seo.sitemap.html_find_posts'),
                'findTermsLabel' => Runevel_Copy::text('seo.sitemap.html_find_terms'),
                'searchError' => Runevel_Copy::text('error.network'),
                'layoutLabel' => Runevel_Copy::text('seo.sitemap.link_layout'),
                'layoutOptions' => array(
                    array('value' => 'default', 'label' => Runevel_Copy::text('seo.sitemap.link_layout_default')),
                    array('value' => 'flat', 'label' => Runevel_Copy::text('seo.sitemap.link_layout_flat')),
                    array('value' => 'nested', 'label' => Runevel_Copy::text('seo.sitemap.link_layout_nested')),
                ),
                'groupsLabel' => Runevel_Copy::text('seo.sitemap.groups_display'),
                'groupsOptions' => array(
                    array('value' => 'default', 'label' => Runevel_Copy::text('seo.sitemap.link_layout_default')),
                    array('value' => 'combined', 'label' => Runevel_Copy::text('seo.sitemap.groups_combined')),
                    array('value' => 'sections', 'label' => Runevel_Copy::text('seo.sitemap.groups_sections')),
                ),
                'sortOptions' => array(
                    array('value' => 'default', 'label' => Runevel_Copy::text('seo.sitemap.html_sort_default')),
                    array('value' => 'title', 'label' => Runevel_Copy::text('seo.sitemap.html_sort_title')),
                    array('value' => 'published', 'label' => Runevel_Copy::text('seo.article.publication_date')),
                    array('value' => 'modified', 'label' => Runevel_Copy::text('seo.schema.property.datemodified')),
                    array('value' => 'id', 'label' => Runevel_Copy::text('seo.sitemap.html_sort_id')),
                    array('value' => 'menu_order', 'label' => Runevel_Copy::text('seo.sitemap.html_sort_menu_order')),
                ),
                'directionOptions' => array(
                    array('value' => 'default', 'label' => Runevel_Copy::text('seo.sitemap.html_direction_default')),
                    array('value' => 'asc', 'label' => Runevel_Copy::text('seo.sitemap.html_direction_asc')),
                    array('value' => 'desc', 'label' => Runevel_Copy::text('seo.sitemap.html_direction_desc')),
                ),
            );
            $editor = is_admin() || (defined('WP_CLI') && WP_CLI);
            $copy = $editor ? $editor_labels() : array();
            if ($editor) { wp_localize_script('runevel-sitemap-block', 'RunevelSitemapBlockText', $copy); }
            $blocks = Runevel_Locale::register_block_pair('sitemap', $copy + array(
                'api_version' => 3,
                'category' => 'widgets', 'icon' => 'networking',
                'editor_script' => 'runevel-sitemap-block',
                'render_callback' => array(__CLASS__, 'html'),
                'attributes' => array(
                    'page' => array('type' => 'integer', 'default' => 0),
                    'post_types' => array('type' => 'string', 'default' => '*'),
                    'taxonomies' => array('type' => 'string', 'default' => '*'),
                    'sort' => array('type' => 'string', 'default' => 'default'),
                    'direction' => array('type' => 'string', 'default' => 'default'),
                    'show_dates' => array('type' => 'boolean', 'default' => false),
                    'hierarchy' => array('type' => 'string', 'default' => 'default'),
                    'groups' => array('type' => 'string', 'default' => 'default'),
                    'exclude_posts' => array('type' => 'string', 'default' => ''),
                    'exclude_terms' => array('type' => 'string', 'default' => ''),
                ),
            ));
            if (!$editor) { Runevel_Locale::rest_block_labels($blocks, $label_ids); }
        }
    }

    /** Query routes also work when the server has no pretty-permalink rewrites. */
    public static function public_url(?string $group = null, int $page = 1): string
    {
        $name = $group === null ? 'runevel-sitemap'
            : 'runevel-sitemap-' . $group . '-' . $page;
        $structure = (string) get_option('permalink_structure', '');
        if ($structure === '' || str_contains($structure, 'index.php')) {
            return add_query_arg('sitemap', $group === null ? 'index' : $name, home_url('/'));
        }
        return home_url('/' . $name . '.xml');
    }

    public static function route($request): void
    {
        $uri = Runevel_Redirect_Model::decoded_request_uri() ?? '';
        $path = wp_parse_url($uri, PHP_URL_PATH);
        $base = rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        if (!is_string($path) || $path === '' || !str_starts_with($path, $base . '/')) {
            return;
        }
        $relative = substr($path, strlen($base) + 1);
        // WordPress uses query endpoints with plain or index.php permalinks.
        // Apply the same explicitly approved ownership as for its pretty XML URLs.
        $core_query = is_object($request) && is_array($request->query_vars ?? null)
            ? ($request->query_vars['sitemap'] ?? null) : null;
        if ($core_query === 'index') {
            $relative = 'wp-sitemap.xml';
        } elseif (is_string($core_query)
            && preg_match('/^(?:runevel|navira)-sitemap-([a-z0-9_-]{1,96})-([1-9][0-9]{0,11})$/D', $core_query) === 1) {
            $relative = $core_query . '.xml';
        } elseif (is_string($core_query) && in_array($core_query, array('posts', 'taxonomies', 'users'), true)) {
            $relative = 'wp-sitemap-legacy.xml';
        }
        if ($relative !== 'runevel-sitemap.xml' && $relative !== 'navira-sitemap.xml' && $relative !== 'wp-sitemap.xml'
            && preg_match('/^(?:runevel|navira)-sitemap-([a-z0-9_-]{1,96})-([1-9][0-9]{0,11})\.xml$/D', $relative) !== 1
            && preg_match('/^wp-sitemap-[a-z0-9_-]+\.xml$/D', $relative) !== 1) {
            return;
        }
        if (!Runevel_SEO_Indexing::owner_active('sitemap')) {
            return;
        }
        if (str_starts_with($relative, 'wp-sitemap-')) {
            wp_safe_redirect(self::public_url(), 301);
            exit;
        }
        if (!in_array($relative, array('runevel-sitemap.xml', 'navira-sitemap.xml', 'wp-sitemap.xml'), true)) {
            preg_match('/^(?:runevel|navira)-sitemap-([a-z0-9_-]{1,96})-([1-9][0-9]{0,11})\.xml$/D', $relative, $matches);
            self::respond($matches[1], (int) $matches[2]);
        } else {
            self::respond(null, null);
        }
        exit;
    }

    private static function respond(?string $group, ?int $page): void
    {
        $state = get_option(Runevel_Client_Options::name(self::STATE_OPTION), null);
        if (!is_array($state) || ($state['schema'] ?? '') !== self::STATE_SCHEMA || empty($state['ready'])
            || (int) ($state['blog_id'] ?? 0) !== get_current_blog_id()) {
            status_header(503);
            header('Retry-After: 60');
            header('Content-Type: text/plain; charset=UTF-8');
            echo esc_html(Runevel_Copy::text('seo.state.loading'));
            return;
        }
        if ((string) get_option('blog_public', '1') !== '1') {
            status_header(404);
            return;
        }
        if (class_exists('Runevel_News_Sitemap', false) && $group === Runevel_News_Sitemap::GROUP) {
            self::respond_news((int) $page);
            return;
        }
        if (class_exists('Runevel_Video_Sitemap', false) && $group === Runevel_Video_Sitemap::GROUP) {
            self::respond_video((int) $page);
            return;
        }
        $rows = $group === null ? self::index_rows() : self::fragment_rows($group, (int) $page);
        if (is_wp_error($rows)) {
            status_header(503);
            nocache_headers();
            header('Retry-After: 60');
            header('Content-Type: text/plain; charset=UTF-8');
            echo esc_html($rows->get_error_message());
            return;
        }
        if ($rows === array() && $group !== null) {
            status_header(404);
            return;
        }
        $rendered_rows = array();
        if ($group === null) {
            $rendered_rows = self::render_index_rows($rows);
            if (is_wp_error($rendered_rows)) { status_header(503); return; }
        } else {
            if (self::PAGE_SIZE > 1000 || self::PAGE_SIZE * self::MAX_ROW_BYTES + 512 > self::MAX_BYTES) {
                status_header(503);
                return;
            }
            $bytes = 512;
            $now = time();
            $news_visibility = class_exists('Runevel_News_Sitemap', false) && str_starts_with($group, 'p-')
                && Runevel_SEO_Indexing::owner_active('robots');
            if ($news_visibility) {
                update_meta_cache('post', array_column($rows, 'object_id'));
            }
            foreach ($rows as $row) {
                $exclude_news = $news_visibility && str_contains((string) $row['payload'], '"news":true')
                    && get_post_meta((int) $row['object_id'], Runevel_News_Sitemap::visibility_meta_key(), true) === 'exclude';
                $xml = self::render_row($row, $now, $exclude_news);
                if (!is_string($xml) || strlen($xml) > self::MAX_ROW_BYTES
                    || $bytes + strlen($xml) > self::MAX_BYTES) {
                    status_header(503);
                    return;
                }
                $bytes += strlen($xml);
                $rendered_rows[] = $xml;
            }
        }
        status_header(200);
        nocache_headers();
        header('Content-Type: application/xml; charset=UTF-8');
        if ($group === null) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The index writer combines fixed XML tags and individually escaped rows.
            echo self::index_document($rendered_rows);
        } else {
            echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
            self::write_fragment($rendered_rows);
        }
    }

    public static function materialized_videos(int $post_id): array
    {
        global $wpdb;
        $previous = $wpdb->hide_errors();
        try {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The graph uses the same canonical media snapshot as the sitemap. */
            $raw = $wpdb->get_var($wpdb->prepare("SELECT payload FROM %i WHERE blog_id=%d AND object_kind='post' AND object_id=%d",
                self::tables()['rows'], get_current_blog_id(), $post_id));
        } finally {
            $wpdb->show_errors($previous);
        }
        $payload = $wpdb->last_error === '' ? self::stored_payload($raw) : null;
        $clips = $payload['videos'] ?? null;
        return is_array($clips) && array_is_list($clips) ? array_values(array_filter($clips, 'is_array')) : array();
    }

    /** Read only materialized canonical video pages, with live publication and opt-out checks. */
    private static function query_video(?int $page): int|array|WP_Error
    {
        global $wpdb;
        $types = array_keys(Runevel_Video_Sitemap::types());
        if ($types === array() || ($page !== null && ($page < 1 || $page > self::MAX_INDEX_ENTRIES))) {
            return $page === null ? 0 : array();
        }
        $visible = implode(',', array_fill(0, count($types), '%s'));
        $fields = $page === null ? 'COUNT(*)' : 'r.url,r.payload';
        $paging = $page === null ? '' : ' ORDER BY r.object_id ASC LIMIT %d OFFSET %d';
        $args = array_merge(array(self::tables()['rows'], $wpdb->posts, get_current_blog_id(), '%"videos":[{%'), $types,
            array($wpdb->postmeta, Runevel_Video_Sitemap::meta_key()));
        if ($page !== null) {
            array_push($args, self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE);
        }
        $previous = $wpdb->hide_errors();
        try {
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Selected columns and paging clauses are fixed. Post types are bound to individual %s slots and table names to %i; both readers consume the result of prepare().
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The dedicated sitemap combines bounded canonical rows with current native publication and editor opt-outs. */
            $sql = $wpdb->prepare("SELECT {$fields} FROM %i r INNER JOIN %i p ON p.ID=r.object_id
                WHERE r.blog_id=%d AND r.object_kind='post' AND r.payload LIKE %s
                AND p.post_status='publish' AND p.post_password='' AND p.post_type IN ({$visible})
                AND NOT EXISTS (SELECT 1 FROM %i m WHERE m.post_id=p.ID AND m.meta_key=%s AND m.meta_value='0'){$paging}", $args);
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Prepared against exact bounded arguments above. */
            $result = $page === null ? $wpdb->get_var($sql) : $wpdb->get_results($sql, ARRAY_A);
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter
        } finally {
            $wpdb->show_errors($previous);
        }
        if ($wpdb->last_error !== '' || ($page === null ? !ctype_digit((string) $result) : !is_array($result))) {
            return new WP_Error('navira_sitemap_read', Runevel_Copy::text('seo.state.sitemap_error'), array('status' => 503));
        }
        return $page === null ? (int) $result : $result;
    }

    private static function respond_video(int $page): void
    {
        $settings = Runevel_Video_Sitemap::settings();
        if ($settings === null || ($settings['enabled'] && !Runevel_Video_Sitemap::ready($settings))) {
            status_header(503);
            nocache_headers();
            header('Retry-After: 60');
            return;
        }
        if (!$settings['enabled']) {
            status_header(404);
            return;
        }
        $rows = self::query_video($page);
        if (is_wp_error($rows)) {
            status_header(503);
            nocache_headers();
            return;
        }
        if ($rows === array() && $page > 1) {
            status_header(404);
            return;
        }
        $output = array();
        foreach ($rows as $row) {
            $payload = self::stored_payload($row['payload'] ?? null);
            $clips = $payload['videos'] ?? null;
            if (!is_array($clips) || $clips === array() || !array_is_list($clips) || !self::canonical_url((string) $row['url'])) {
                status_header(503);
                nocache_headers();
                return;
            }
            $xml = '<url><loc>' . self::escape((string) $row['url']) . '</loc>';
            foreach ($clips as $clip) {
                if (!is_array($clip) || !is_string($clip['thumbnail_loc'] ?? null) || !is_string($clip['title'] ?? null)
                    || !is_string($clip['description'] ?? null) || is_string($clip['player_loc'] ?? null) === is_string($clip['content_loc'] ?? null)) {
                    status_header(503);
                    nocache_headers();
                    return;
                }
                $xml .= self::video_markup($clip);
            }
            $xml .= '</url>' . "\n";
            if (strlen($xml) > self::MAX_ROW_BYTES) {
                status_header(503);
                nocache_headers();
                return;
            }
            $output[] = $xml;
        }
        status_header(200);
        nocache_headers();
        header('Content-Type: application/xml; charset=UTF-8');
        echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        self::write_fragment($output);
    }

    /** Reuse canonical rows but re-evaluate the publication window on every News request. */
    private static function query_news(array $settings, int $now, ?int $page): int|array|WP_Error
    {
        global $wpdb;
        $visible = array_keys(Runevel_News_Sitemap::types());
        if ($visible === array() || ($page !== null && ($page < 1 || $page > self::MAX_INDEX_ENTRIES))) {
            return $page === null ? 0 : array();
        }
        $automatic = array_values(array_intersect($settings['types'], $visible));
        $types = implode(',', array_fill(0, count($visible), '%s'));
        $excluded = $automatic === array() ? array() : $settings['excluded_terms'];
        $selected = '';
        if ($automatic !== array()) {
            $selected = ' OR (p.post_type IN (' . implode(',', array_fill(0, count($automatic), '%s')) . ')';
            if ($excluded !== array()) {
                $term_ids = implode(',', array_fill(0, count($excluded), '%d'));
                $selected .= ' AND NOT EXISTS (SELECT 1 FROM %i t WHERE t.object_id=p.ID AND t.term_taxonomy_id IN (' . $term_ids . '))';
            }
            $selected .= ')';
        }
        $fields = $page === null ? 'COUNT(*)' : 'r.url,r.published_at,r.payload';
        $paging = $page === null ? '' : ' ORDER BY r.published_at DESC,r.object_id DESC LIMIT %d OFFSET %d';
        $args = array_merge(
            array(self::tables()['rows'], $wpdb->posts, get_current_blog_id(),
                gmdate('Y-m-d H:i:s', $now - 48 * HOUR_IN_SECONDS), gmdate('Y-m-d H:i:s', $now)),
            $visible, array('%"title":""%', '%"news":true%'), $automatic,
            $excluded === array() ? array() : array_merge(array($wpdb->term_relationships), $excluded),
            array($wpdb->postmeta, Runevel_News_Sitemap::meta_key())
        );
        $visibility = '';
        if (Runevel_SEO_Indexing::owner_active('robots')) {
            $visibility = " AND NOT EXISTS (SELECT 1 FROM %i v WHERE v.post_id=p.ID AND v.meta_key=%s AND v.meta_value='exclude')";
            array_push($args, $wpdb->postmeta, Runevel_News_Sitemap::visibility_meta_key());
        }
        if ($page !== null) {
            array_push($args, self::NEWS_PAGE_SIZE, ($page - 1) * self::NEWS_PAGE_SIZE);
        }
        $previous = $wpdb->hide_errors();
        try {
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- The projection, visibility and paging clauses use fixed SQL and placeholder lists. All terms, post types, dates and limits are passed separately to prepare().
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The moving publication window and explicit post opt-outs must use the current sitemap rows and native post state. */
            $sql = $wpdb->prepare("SELECT {$fields} FROM %i r INNER JOIN %i p ON p.ID=r.object_id
                WHERE r.blog_id=%d AND r.object_kind='post' AND r.published_at BETWEEN %s AND %s
                AND p.post_status='publish' AND p.post_password='' AND p.post_type IN ({$types})
                AND r.payload NOT LIKE %s AND (r.payload LIKE %s{$selected})
                AND NOT EXISTS (SELECT 1 FROM %i m WHERE m.post_id=p.ID AND m.meta_key=%s AND m.meta_value='0'){$visibility}{$paging}", $args);
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Prepared above with bounded constants and arguments. */
            $value = $page === null ? $wpdb->get_var($sql) : $wpdb->get_results($sql, ARRAY_A);
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter
        } finally {
            $wpdb->show_errors($previous);
        }
        if ($wpdb->last_error !== '' || ($page === null ? !ctype_digit((string) $value) : !is_array($value))) {
            return new WP_Error('navira_sitemap_read', Runevel_Copy::text('seo.state.sitemap_error'), array('status' => 503));
        }
        return $page === null ? (int) $value : $value;
    }

    private static function respond_news(int $page): void
    {
        $settings = Runevel_News_Sitemap::settings();
        if ($settings === null) {
            status_header(503);
            nocache_headers();
            return;
        }
        if (!$settings['enabled']) {
            status_header(404);
            return;
        }
        $now = time();
        $rows = self::query_news($settings, $now, $page);
        if (is_wp_error($rows)) {
            status_header(503);
            nocache_headers();
            return;
        }
        if ($rows === array() && $page > 1) {
            status_header(404);
            return;
        }
        $name = $settings['publication'] !== '' ? $settings['publication'] : get_bloginfo('name');
        $name = self::xml_text(trim((string) preg_replace('/\s*\([^()]*\)/u', '', $name)));
        $output = array();
        $bytes = 512;
        foreach ($rows as $row) {
            $payload = self::stored_payload($row['payload'] ?? null);
            $news = $payload === null || !self::canonical_url((string) $row['url']) ? ''
                : self::news_markup($payload, (string) $row['published_at'], $now, $name);
            if ($news === '') {
                status_header(503);
                nocache_headers();
                return;
            }
            $xml = '<url><loc>' . self::escape((string) $row['url']) . '</loc>' . $news . '</url>' . "\n";
            $bytes += strlen($xml);
            if ($bytes > self::MAX_BYTES) {
                status_header(503);
                return;
            }
            $output[] = $xml;
        }
        status_header(200);
        nocache_headers();
        header('Content-Type: application/xml; charset=UTF-8');
        echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        self::write_fragment($output);
    }

    /** The owner diff reads the same prepared index and writer as the public route. */
    public static function preview_index()
    {
        $state = get_option(Runevel_Client_Options::name(self::STATE_OPTION), null);
        if (!is_array($state) || ($state['schema'] ?? '') !== self::STATE_SCHEMA || empty($state['ready'])
            || (int) ($state['blog_id'] ?? 0) !== get_current_blog_id()) {
            return new WP_Error('navira_sitemap_not_ready', Runevel_Copy::text('seo.state.loading'), array('status' => 409));
        }
        if ((string) get_option('blog_public', '1') !== '1') {
            return new WP_Error('navira_sitemap_private', Runevel_Copy::text('signal.meta_noindex'), array('status' => 409));
        }
        $source_rows = self::index_rows();
        if (is_wp_error($source_rows)) { return $source_rows; }
        $rows = self::render_index_rows($source_rows);
        if (is_wp_error($rows)) { return $rows; }
        return self::index_document($rows);
    }

    /** @return array<int,string>|WP_Error */
    private static function render_index_rows(array $rows)
    {
        if (class_exists('Runevel_News_Sitemap', false)) {
            $settings = Runevel_News_Sitemap::settings();
            if (!empty($settings['enabled'])) {
                $count = self::query_news($settings, time(), null);
                if (is_wp_error($count)) { return $count; }
                $pages = max(1, (int) ceil($count / self::NEWS_PAGE_SIZE));
                if (count($rows) + $pages > self::MAX_INDEX_ENTRIES) {
                    return new WP_Error('navira_sitemap_index_limit', Runevel_Copy::text('seo.state.conflict'), array('status' => 409));
                }
                for ($page = 1; $page <= $pages; ++$page) {
                    $rows[] = array('group_slug' => Runevel_News_Sitemap::GROUP, 'page_no' => $page, 'lastmod' => '');
                }
            }
        }
        if (class_exists('Runevel_Video_Sitemap', false)) {
            $settings = Runevel_Video_Sitemap::settings();
            if (!empty($settings['enabled']) && Runevel_Video_Sitemap::ready($settings)) {
                $count = self::query_video(null);
                if (is_wp_error($count)) { return $count; }
                $pages = (int) ceil($count / self::PAGE_SIZE);
                if (count($rows) + $pages > self::MAX_INDEX_ENTRIES) {
                    return new WP_Error('navira_sitemap_index_limit', Runevel_Copy::text('seo.state.conflict'), array('status' => 409));
                }
                for ($page = 1; $page <= $pages; ++$page) {
                    $rows[] = array('group_slug' => Runevel_Video_Sitemap::GROUP, 'page_no' => $page, 'lastmod' => '');
                }
            }
        }
        if (count($rows) > self::MAX_INDEX_ENTRIES) {
            return new WP_Error('navira_sitemap_index_limit', Runevel_Copy::text('seo.state.conflict'), array('status' => 409));
        }
        $bytes = 512;
        $rendered = array();
        foreach ($rows as $row) {
            $xml = self::render_index_row($row);
            if ($bytes + strlen($xml) > self::MAX_BYTES) {
                return new WP_Error('navira_sitemap_index_limit', Runevel_Copy::text('seo.state.conflict'), array('status' => 409));
            }
            $bytes += strlen($xml);
            $rendered[] = $xml;
        }
        return $rendered;
    }

    private static function index_document(array $rows): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n"
            . implode('', $rows) . '</sitemapindex>';
    }

    /** @return array<int,array<string,mixed>>|WP_Error */
    private static function index_rows(): array|WP_Error
    {
        global $wpdb;
        $cache_key = self::cache_key('index');
        $cached = wp_cache_get($cache_key, 'navira_sitemap');
        if (is_array($cached)) {
            return $cached;
        }
        $table = self::tables()['fragments'];
        $previous_show_errors = $wpdb->hide_errors();
        try {
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This is the cache-miss read of owned sitemap tables: wp_cache_get/set is already used here, and invalidate() deletes the corresponding index/fragment keys after mutations. */ $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT group_slug,page_no,lastmod FROM %i
             WHERE blog_id=%d ORDER BY group_slug,page_no LIMIT 50001",
            $table, get_current_blog_id()), ARRAY_A);
        } finally { $wpdb->show_errors($previous_show_errors); }
        if ($wpdb->last_error !== '' || !is_array($rows)) {
            return new WP_Error('navira_sitemap_read', Runevel_Copy::text('seo.state.sitemap_error'), array('status' => 503));
        }
        wp_cache_set($cache_key, $rows, 'navira_sitemap', 300);
        return $rows;
    }

    /** @return array<int,array<string,mixed>>|WP_Error */
    private static function fragment_rows(string $group, int $page): array|WP_Error
    {
        global $wpdb;
        $key = self::cache_key($group . ':' . $page);
        $cached = wp_cache_get($key, 'navira_sitemap');
        if (is_array($cached) && ($cached === array() || isset($cached[0]['object_id']))) {
            return $cached;
        }
        $table = self::tables()['rows'];
        $previous_show_errors = $wpdb->hide_errors();
        try {
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This is the cache-miss read of owned sitemap tables: wp_cache_get/set is already used here, and invalidate() deletes the corresponding index/fragment keys after mutations. */ $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT r.object_id,r.url,r.lastmod,r.published_at,r.payload FROM %i r
             LEFT JOIN %i p ON r.object_kind='post' AND p.ID=r.object_id
             WHERE r.blog_id=%d AND r.group_slug=%s AND r.page_no=%d
               AND (r.object_kind='term' OR (p.post_status='publish' AND p.post_password=''))
             ORDER BY r.slot_no ASC LIMIT %d",
            $table, $wpdb->posts, get_current_blog_id(), $group, $page, self::PAGE_SIZE), ARRAY_A);
        } finally { $wpdb->show_errors($previous_show_errors); }
        if ($wpdb->last_error !== '' || !is_array($rows)) {
            return new WP_Error('navira_sitemap_read', Runevel_Copy::text('seo.state.sitemap_error'), array('status' => 503));
        }
        wp_cache_set($key, $rows, 'navira_sitemap', 300);
        return $rows;
    }

    private static function render_index_row(array $row): string
    {
        $url = self::public_url((string) $row['group_slug'], (int) $row['page_no']);
        $xml = '<sitemap><loc>' . self::escape($url) . '</loc>';
        if (self::valid_gmt((string) $row['lastmod'])) {
            $xml .= '<lastmod>' . self::escape(gmdate('c', strtotime((string) $row['lastmod'] . ' UTC'))) . '</lastmod>';
        }
        return $xml . '</sitemap>' . "\n";
    }

    private static function write_fragment(array $rows): void
    {
        echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"'
            . ' xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"'
            . ' xmlns:video="http://www.google.com/schemas/sitemap-video/1.1"'
            . ' xmlns:news="http://www.google.com/schemas/sitemap-news/0.9">' . "\n";
        foreach ($rows as $row) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Private serializers escape every XML field with ENT_XML1 and emit only fixed/allowlisted element names.
            echo $row;
        }
        echo '</urlset>';
    }

    /** Read the stored producer shape without fetching media or changing historical rows. */
    private static function stored_payload($raw): ?array
    {
        if (!is_string($raw)) { return null; }
        try {
            $payload = Runevel_Strict_Json::decode_typed($raw, 512);
            if (array_diff(array('image', 'video', 'news', 'title', 'language', 'publication'), array_keys($payload))
                || !is_bool($payload['news']) || !is_string($payload['title'])
                || !is_string($payload['language']) || !is_string($payload['publication'])) {
                return null;
            }
            if ($payload['image'] !== null) {
                $image = $payload['image'];
                if (!is_array($image) || array_is_list($image)
                    || !is_string($image['loc'] ?? null) || !self::canonical_url($image['loc'])
                    || !is_int($image['attachment_id'] ?? null) || $image['attachment_id'] < 1
                    || !is_string($image['title'] ?? null)) {
                    return null;
                }
            }
            if ($payload['video'] !== null) {
                $video = $payload['video'];
                if (!is_array($video) || array_is_list($video)
                    || !is_string($video['thumbnail_loc'] ?? null) || !self::canonical_url($video['thumbnail_loc'])
                    || !is_int($video['thumbnail_id'] ?? null) || $video['thumbnail_id'] < 1
                    || !is_string($video['title'] ?? null) || $video['title'] === '' || strlen($video['title']) > 2048
                    || !is_string($video['description'] ?? null) || $video['description'] === '' || strlen($video['description']) > 4096) {
                    return null;
                }
                $content = array_key_exists('content_loc', $video);
                $player = array_key_exists('player_loc', $video);
                if ($content === $player) { return null; }
                $location = $video[$content ? 'content_loc' : 'player_loc'];
                if (!is_string($location) || strlen($location) > 2048
                    || preg_match('/[\x00-\x20\x7f]/', $location) === 1) { return null; }
                $parts = wp_parse_url($location);
                if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), array('http', 'https'), true)
                    || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
                    return null;
                }
                if (array_key_exists('duration', $video)
                    && (!is_int($video['duration']) || $video['duration'] < 1 || $video['duration'] > 28800)) {
                    return null;
                }
            }
            return $payload;
        } catch (JsonException | InvalidArgumentException | TypeError $error) {
            return null;
        }
    }

    /** Serialize one URL before sending headers so malformed or oversized data cannot yield partial XML. */
    private static function render_row(array $row, int $now, bool $exclude_news = false): ?string
    {
        $payload = self::stored_payload($row['payload'] ?? null);
        if (!is_array($payload)) {
            return null;
        }
        $xml = '<url><loc>' . self::escape((string) $row['url']) . '</loc>';
        if (self::valid_gmt((string) $row['lastmod'])) {
            $xml .= '<lastmod>' . self::escape(gmdate('c', strtotime((string) $row['lastmod'] . ' UTC'))) . '</lastmod>';
        }
        if (is_array($payload['image'] ?? null)) {
            $xml .= '<image:image><image:loc>' . self::escape((string) $payload['image']['loc'])
                . '</image:loc></image:image>';
        }
        if (is_array($payload['video'] ?? null)) {
            $xml .= self::video_markup($payload['video']);
        }
        if (!$exclude_news && !empty($payload['news'])) {
            $xml .= self::news_markup($payload, (string) $row['published_at'], $now, (string) $payload['publication']);
        }
        return $xml . '</url>' . "\n";
    }

    private static function video_markup(array $video): string
    {
        $xml = '<video:video>';
        foreach ($video as $field => $value) {
            if (in_array($field, array('thumbnail_loc', 'title', 'description', 'content_loc', 'player_loc', 'duration'), true)) {
                $xml .= '<video:' . $field . '>' . self::escape((string) $value) . '</video:' . $field . '>';
            }
        }
        return $xml . '</video:video>';
    }

    private static function news_markup(array $payload, string $published_at, int $now, string $publication): string
    {
        $published = self::valid_gmt($published_at) ? strtotime($published_at . ' UTC') : false;
        $language = self::news_language((string) $payload['language']);
        if ($published === false || $published > $now || $published < $now - 48 * HOUR_IN_SECONDS
            || $language === '' || $publication === '') {
            return '';
        }
        return '<news:news><news:publication><news:name>' . self::escape($publication)
            . '</news:name><news:language>' . self::escape($language)
            . '</news:language></news:publication><news:publication_date>'
            . self::escape(gmdate('c', $published)) . '</news:publication_date><news:title>'
            . self::escape((string) $payload['title']) . '</news:title></news:news>';
    }

    /** News accepts ISO 639 language codes, with the two explicit Chinese exceptions. */
    private static function news_language(string $language): string
    {
        $language = strtolower(str_replace('_', '-', $language));
        if ($language === 'zh-cn' || $language === 'zh-tw') {
            return $language;
        }
        $code = explode('-', $language, 2)[0];
        return preg_match('/^[a-z]{2,3}$/D', $code) === 1 ? $code : '';
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars(self::xml_text($value), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function html_post_types(): array
    {
        $objects = get_post_types(array('public' => true), 'objects');
        unset($objects['attachment']);
        return $objects;
    }

    private static function html_options(array $objects, string $kind): array
    {
        $options = array();
        foreach ($objects as $key => $object) {
            $message = self::GROUP_LABELS[$kind . '-' . $key . '-'] ?? null;
            $options[] = array('value' => $key,
                'label' => $message === null ? $object->labels->name : Runevel_Copy::text($message));
        }
        return $options;
    }

    /** Null leaves a group unrestricted. An empty selection suppresses that group. */
    private static function html_types($configured, array $available): ?array
    {
        if ($configured === '*') {
            return null;
        }
        if (!is_string($configured) || $configured === 'none') {
            return array();
        }
        return array_values(array_intersect($available, array_map('trim', explode(',', $configured))));
    }

    private static function html_exclusions($configured): string
    {
        if (!is_string($configured)) {
            return '';
        }
        $ids = array();
        foreach (explode(',', $configured) as $item) {
            $id = ltrim(trim($item), '0');
            if ($id !== '' && ctype_digit($id)) {
                $ids[] = $id;
            }
        }
        return $ids === array() ? '' : ',' . implode(',', array_unique($ids)) . ',';
    }

    /** Filtering and ordering must happen before the public page window is selected. */
    private static function html_rows(array $attributes, int $page, int $limit): ?array
    {
        global $wpdb;
        $post_types = self::html_types($attributes['post_types'] ?? '*', array_keys(self::html_post_types()));
        $taxonomies = self::html_types($attributes['taxonomies'] ?? '*', array_keys(get_taxonomies(array('public' => true), 'names')));
        $exclude_posts = self::html_exclusions($attributes['exclude_posts'] ?? '');
        $exclude_terms = self::html_exclusions($attributes['exclude_terms'] ?? '');
        $sort = $attributes['sort'] ?? 'default';
        if (!in_array($sort, array('title', 'published', 'modified', 'id', 'menu_order'), true)) {
            $sort = 'default';
        }
        $direction = $attributes['direction'] ?? 'default';
        if (!in_array($direction, array('asc', 'desc'), true)) {
            $direction = in_array($sort, array('published', 'modified'), true) ? 'desc' : 'asc';
        }
        $ascending_sort = $direction === 'asc' ? $sort : '';
        $descending_sort = $direction === 'desc' ? $sort : '';

        $table = self::tables()['rows'];
        $count = $limit + 1;
        $offset = ($page - 1) * $limit;
        $previous_show_errors = $wpdb->hide_errors();
        try {
            if ($post_types === null && $taxonomies === null && $sort === 'default'
                && $exclude_posts === '' && $exclude_terms === '') {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the existing indexed page window with the current publication status. */ $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT r.object_kind,r.object_id,r.url,r.payload,r.published_at,p.post_type,p.post_parent FROM %i r LEFT JOIN %i p
                     ON r.object_kind='post' AND p.ID=r.object_id
                     WHERE r.blog_id=%d AND (r.object_kind='term'
                       OR (p.post_status='publish' AND p.post_password=''))
                     ORDER BY r.group_slug,r.page_no,r.slot_no LIMIT %d OFFSET %d",
                    $table, $wpdb->posts, get_current_blog_id(), $count, $offset), ARRAY_A);
            } else {
                // Both database drivers compare complete keys inside the comma-delimited list.
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the live materialized index with the selected order and page, while filtering current publication status. */ $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT r.object_kind,r.object_id,r.url,r.payload,r.published_at,p.post_type,p.post_parent FROM %i r
                     LEFT JOIN %i p ON r.object_kind='post' AND p.ID=r.object_id
                     LEFT JOIN %i t ON r.object_kind='term' AND t.term_id=r.object_id
                     WHERE r.blog_id=%d AND (
                         (p.post_status='publish' AND p.post_password=''
                           AND (%d=1 OR INSTR(%s,CONCAT(',',p.post_type,','))>0)
                           AND INSTR(%s,CONCAT(',',r.object_id,','))=0)
                         OR (r.object_kind='term' AND (%d=1 OR EXISTS (
                             SELECT 1 FROM %i tt WHERE tt.term_id=r.object_id
                               AND INSTR(%s,CONCAT(',',tt.taxonomy,','))>0
                         )) AND INSTR(%s,CONCAT(',',r.object_id,','))=0))
                     ORDER BY CASE WHEN %s='title' THEN COALESCE(p.post_title,t.name) END ASC,
                         CASE WHEN %s='title' THEN COALESCE(p.post_title,t.name) END DESC,
                         CASE WHEN %s='published' THEN r.published_at IS NULL
                              WHEN %s='modified' THEN r.lastmod IS NULL END ASC,
                         CASE WHEN %s='published' THEN r.published_at END ASC,
                         CASE WHEN %s='published' THEN r.published_at END DESC,
                         CASE WHEN %s='modified' THEN r.lastmod END ASC,
                         CASE WHEN %s='modified' THEN r.lastmod END DESC,
                         CASE WHEN %s='id' THEN r.object_id END ASC,
                         CASE WHEN %s='id' THEN r.object_id END DESC,
                         CASE WHEN %s='menu_order' OR %s='menu_order' THEN p.ID IS NULL END ASC,
                         CASE WHEN %s='menu_order' THEN p.menu_order END ASC,
                         CASE WHEN %s='menu_order' THEN p.menu_order END DESC,
                         CASE WHEN %s='menu_order' THEN COALESCE(p.post_title,t.name) END ASC,
                         CASE WHEN %s='menu_order' THEN COALESCE(p.post_title,t.name) END DESC,
                         r.group_slug,r.page_no,r.slot_no LIMIT %d OFFSET %d",
                    $table, $wpdb->posts, $wpdb->terms, get_current_blog_id(),
                    $post_types === null ? 1 : 0, ',' . implode(',', $post_types ?? array()) . ',', $exclude_posts,
                    $taxonomies === null ? 1 : 0, $wpdb->term_taxonomy,
                    ',' . implode(',', $taxonomies ?? array()) . ',', $exclude_terms,
                    $ascending_sort, $descending_sort, $ascending_sort, $ascending_sort,
                    $ascending_sort, $descending_sort, $ascending_sort, $descending_sort,
                    $ascending_sort, $descending_sort,
                    $ascending_sort, $descending_sort, $ascending_sort, $descending_sort, $ascending_sort, $descending_sort,
                    $count, $offset), ARRAY_A);
            }
        } finally {
            $wpdb->show_errors($previous_show_errors);
        }
        return $wpdb->last_error === '' && is_array($rows) ? $rows : null;
    }

    /** @param array<string,mixed> $attributes */
    public static function html(array $attributes = array()): string
    {
        if (!Runevel_SEO_Indexing::owner_active('sitemap')) {
            return '';
        }
        if (!self::html_ready()) {
            return self::html_notice('seo.state.loading');
        }
        return self::html_navigation($attributes) ?? self::html_notice('seo.state.sitemap_error');
    }

    private static function html_ready(): bool
    {
        $state = get_option(Runevel_Client_Options::name(self::STATE_OPTION), array());
        return is_array($state) && ($state['schema'] ?? '') === self::STATE_SCHEMA && !empty($state['ready'])
            && (int) ($state['blog_id'] ?? 0) === get_current_blog_id()
            && (string) get_option('blog_public', '1') === '1';
    }

    private static function html_notice(string $key): string
    {
        return '<p class="runevel-sitemap-state"' . ($key === 'seo.state.sitemap_error' ? ' role="alert"' : '')
            . '>' . esc_html(Runevel_Copy::text($key)) . '</p>';
    }

    /** Read each inherited scope once for this HTML page. The resolver still checks each entity. */
    private static function html_metadata_overrides(): array
    {
        $scopes = array(
            'site' => array('0'),
            'post_type' => array_keys(self::html_post_types()),
            'taxonomy' => array_values(get_taxonomies(array('public' => true), 'names')),
        );
        $metadata = array();
        foreach ($scopes as $kind => $ids) {
            foreach ($ids as $id) {
                $row = Runevel_SEO_Metadata::read($kind, $id);
                if (!is_wp_error($row)) {
                    $metadata[$kind . ':' . $id] = $row['payload'];
                }
            }
        }
        return $metadata;
    }

    /** Load each visible term once for the HTML map's headings and parent links. */
    private static function html_terms(array $rows, array $taxonomies): array
    {
        $ids = array();
        foreach ($rows as $row) {
            if ($row['object_kind'] === 'term') {
                $ids[] = (int) $row['object_id'];
            }
        }
        if ($ids === array() || $taxonomies === array()) {
            return array();
        }
        $terms = get_terms(array(
            'include' => $ids, 'hide_empty' => false, 'hierarchical' => false, 'update_term_meta_cache' => false,
            'taxonomy' => $taxonomies,
        ));
        $by_id = array();
        if (is_array($terms)) {
            foreach ($terms as $term) {
                if ($term instanceof WP_Term) {
                    $by_id[$term->term_id] = $term;
                }
            }
        }
        return $by_id;
    }

    /** Build the outline from the public window, using the current WordPress parents. */
    private static function html_outline(array $rows, array $links, array $terms): string
    {
        $groups = $parents = $identities = $indexes = array();
        foreach ($rows as $offset => $row) {
            $id = (int) $row['object_id'];
            $key = $row['object_kind'] . ':' . $id;
            $identities[$offset] = $key;
            $indexes[$key] ??= $offset;
            if ($row['object_kind'] === 'post' && is_post_type_hierarchical((string) $row['post_type'])) {
                $groups[$key] = 'post:' . $row['post_type'];
                $parents[$key] = 'post:' . (int) $row['post_parent'];
            } elseif ($row['object_kind'] === 'term' && isset($terms[$id])
                && is_taxonomy_hierarchical($terms[$id]->taxonomy)) {
                $groups[$key] = 'term:' . $terms[$id]->taxonomy;
                $parents[$key] = 'term:' . $terms[$id]->parent;
            }
        }
        $branches = array();
        foreach ($identities as $offset => $key) {
            $parent = $parents[$key] ?? '';
            $branch = $parent !== $key && isset($indexes[$parent], $groups[$parent]) && $groups[$parent] === $groups[$key]
                ? $indexes[$parent] : -1;
            $branches[$branch][] = $offset;
        }
        $html = self::html_outline_level($branches[-1] ?? array(), $branches, $links);
        // Keep links visible even if imported data contains a parent cycle without a root.
        return $html . self::html_outline_level(array_keys($links), $branches, $links);
    }

    private static function html_outline_level(array $keys, array $branches, array &$pending): string
    {
        $html = '';
        foreach ($keys as $key) {
            if (!isset($pending[$key])) {
                continue;
            }
            $link = $pending[$key];
            unset($pending[$key]);
            $children = self::html_outline_level($branches[$key] ?? array(), $branches, $pending);
            $html .= '<li>' . $link . ($children === '' ? '' : '<ul>' . $children . '</ul>') . '</li>';
        }
        return $html;
    }

    private static function html_list(array $rows, array $links, array $terms, bool $nested): string
    {
        $items = $nested ? self::html_outline($rows, $links, $terms)
            : implode('', array_map(static fn(string $link): string => '<li>' . $link . '</li>', $links));
        return '<ul>' . $items . '</ul>';
    }

    /** Partition the existing page window, so grouping cannot change which URLs are reachable. */
    private static function html_sections(array $rows, array $links, bool $nested): string
    {
        $types = self::html_post_types();
        $taxonomies = get_taxonomies(array('public' => true), 'objects');
        $terms = self::html_terms($rows, array_keys($taxonomies));
        $sections = array();
        foreach ($rows as $offset => $row) {
            if ($row['object_kind'] === 'post') {
                $type = $types[$row['post_type']] ?? null;
                $group = $type === null ? 'z-other-' : 'p-' . $type->name . '-';
            } else {
                $term = $terms[(int) $row['object_id']] ?? null;
                $type = $term === null ? null : ($taxonomies[$term->taxonomy] ?? null);
                $group = $type === null ? 'z-other-' : 't-' . $type->name . '-';
            }
            $sections[$group]['type'] = $type;
            $sections[$group]['rows'][$offset] = $row;
        }

        ksort($sections, SORT_STRING);
        $html = '';
        foreach ($sections as $group => $section) {
            $type = $section['type'];
            $message = self::GROUP_LABELS[$group] ?? null;
            $label = $message !== null ? Runevel_Copy::text($message) : ($type->labels->name ?? $type->name ?? '');
            if ($label === '') {
                $label = Runevel_Copy::text('seo.sitemap.groups_other');
            }
            $group_rows = $section['rows'];
            $html .= '<div class="runevel-sitemap-group" data-runevel-sitemap-group="' . esc_attr(rtrim($group, '-'))
                . '"><h2>' . esc_html($label) . '</h2>'
                . self::html_list($group_rows, array_intersect_key($links, $group_rows), $terms, $nested) . '</div>';
        }
        return $html;
    }

    private static function html_navigation(array $attributes): ?string
    {
        $requested_page = Runevel_Site::client_query('navira_sitemap_page');
        $configured_page = $attributes['page'] ?? 0;
        $requested_page = is_scalar($requested_page) ? (int) sanitize_text_field(wp_unslash((string) $requested_page)) : 1;
        $configured_page = is_scalar($configured_page) ? (int) $configured_page : 0;
        $page = max(1, min(100000, $configured_page > 0 ? $configured_page : $requested_page));
        $limit = 200;
        $rows = self::html_rows($attributes, $page, $limit);
        if ($rows === null) {
            return null;
        }
        $has_next = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $seo_titles = self::html_title_mode() === 'seo' && Runevel_SEO_Indexing::owner_active('title');
        $overrides = $seo_titles ? self::html_metadata_overrides() : array();
        $show_dates = in_array($attributes['show_dates'] ?? false, array(true, 1, '1'), true);
        $date_format = $show_dates ? (string) get_option('date_format', 'F j, Y') : '';
        $nested = match ($attributes['hierarchy'] ?? 'default') {
            'nested', '1' => true,
            'flat', '0' => false,
            default => self::html_layout() === 'nested',
        };
        $grouped = match ($attributes['groups'] ?? 'default') {
            'sections' => true,
            'combined' => false,
            default => self::html_groups() === 'sections',
        };
        $links = array();
        $html = '<nav class="runevel-sitemap" data-runevel="sitemap" aria-label="'
            . esc_attr(Runevel_Copy::text('seo.section.sitemaps')) . '">';
        foreach ($rows as $row) {
            $payload = self::stored_payload($row['payload'] ?? null);
            if ($payload === null) {
                return null;
            }
            $title = $payload['title'];
            if ($seo_titles) {
                $metadata = Runevel_SEO_Metadata::resolve((string) $row['object_kind'], (string) $row['object_id'],
                    overrides: $overrides, include_preview: false, public_request: true);
                if (is_array($metadata) && $metadata['title'] !== '') {
                    $title = $metadata['title'];
                }
            }
            $link = '<a href="' . esc_url(str_replace('&', '&amp;', (string) $row['url'])) . '">'
                . esc_html(str_replace('&', '&amp;', (string) ($title !== '' ? $title : (string) $row['url']))) . '</a>';
            $published = $show_dates && is_string($row['published_at']) ? strtotime($row['published_at'] . ' UTC') : false;
            if ($published !== false && $date_format !== '') {
                $link .= ' <time datetime="' . esc_attr(wp_date('Y-m-d', $published)) . '">'
                    . esc_html(wp_date($date_format, $published)) . '</time>';
            }
            $links[] = $link;
        }
        if ($grouped) {
            $html .= self::html_sections($rows, $links, $nested);
        } else {
            $terms = $nested ? self::html_terms($rows, array_values(
                get_taxonomies(array('public' => true, 'hierarchical' => true), 'names'))) : array();
            $html .= self::html_list($rows, $links, $terms, $nested);
        }
        if ($has_next) {
            $html .= '<a href="' . esc_url(add_query_arg('runevel_sitemap_page', $page + 1))
                . '">' . esc_html((string) ($page + 1)) . '</a>';
        }
        return $html . '</nav>';
    }

    private static function normalize_html_slug(string $value): ?string
    {
        $value = trim(rawurldecode($value));
        if ($value === '') {
            return '';
        }
        if (strlen($value) > 160 || preg_match('/^[\p{L}\p{N}\p{M}]+(?:[-_][\p{L}\p{N}\p{M}]+)*$/uD', $value) !== 1) {
            return null;
        }
        $slug = sanitize_title($value);
        return strlen($slug) <= 160 && preg_match('/^(?:[a-z0-9_-]|%[0-9a-f]{2})+$/D', $slug) === 1
            && !ctype_digit($slug) ? $slug : null;
    }

    private static function html_slug(): string
    {
        $slug = get_option(Runevel_Client_Options::name(self::HTML_PAGE_SLUG), '');
        return is_string($slug) ? (self::normalize_html_slug($slug) ?? '') : '';
    }

    private static function html_uses_query(): bool
    {
        $structure = (string) get_option('permalink_structure', '');
        return $structure === '' || str_contains($structure, 'index.php');
    }

    public static function standalone_url(): string
    {
        $slug = self::html_slug();
        return $slug === '' ? '' : self::html_page_url($slug);
    }

    private static function html_page_url(string $slug): string
    {
        return self::html_uses_query() ? home_url('/?' . self::HTML_PAGE_SLUG . '=' . $slug)
            : home_url(user_trailingslashit('/' . $slug, 'page'));
    }

    private static function html_path(string $url): ?string
    {
        $raw = wp_parse_url($url, PHP_URL_PATH);
        $path = is_string($raw) ? Runevel_Redirect_Model::path($raw) : null;
        return is_string($path) ? $path : null;
    }

    private static function html_page_conflict(string $slug): bool
    {
        if (in_array($slug, array('feed', 'comments', 'trackback', 'embed', 'page', 'search', 'author'), true)
            || Runevel_Redirect_Model::protected_path('/' . $slug)) {
            return true;
        }
        $url = self::html_page_url($slug);
        $path = self::html_path($url);
        if ($path === null || (!self::html_uses_query() && url_to_postid($url) !== 0)) {
            return true;
        }
        if (!self::html_uses_query()) {
            foreach (get_post_types(array('public' => true), 'names') as $type) {
                $archive = get_post_type_archive_link($type);
                if (is_string($archive) && self::html_path($archive) === $path) {
                    return true;
                }
            }
        }
        $record = Runevel_Redirect_Store::read();
        if (is_wp_error($record)) {
            return true;
        }
        $query = (string) wp_parse_url($url, PHP_URL_QUERY);
        $rules = Runevel_Redirect_Model::rules_for_viewer($record['rules'], false);
        $at = time();
        return Runevel_Redirect_Model::match($rules, $path, $query, $at) !== null
            || Runevel_Redirect_Model::has_scheduled_source($rules, $path, $at, $query)
            || Runevel_Redirect_Model::has_condition_source($rules, $path, $at, $query);
    }

    public static function save_html_page(): void
    {
        if (Runevel_Site::request_method() !== 'POST' || !current_user_can('runevel_manage_settings')) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
        }
        check_admin_referer(self::HTML_PAGE_ACTION);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate the allowed slug characters and normalize them using WordPress.
        $value = is_string($_POST[self::HTML_PAGE_SLUG] ?? null) ? wp_unslash($_POST[self::HTML_PAGE_SLUG]) : null;
        $slug = $value === null ? null : self::normalize_html_slug($value);
        if ($slug === null) {
            wp_die(esc_html(Runevel_Copy::text('seo.error.validation')), '', array('response' => 422, 'back_link' => true));
        }
        if ($slug !== '' && (!Runevel_SEO_Indexing::owner_active('sitemap') || self::html_page_conflict($slug))) {
            wp_die(esc_html(Runevel_Copy::text('seo.sitemap.page_conflict')), '', array('response' => 409, 'back_link' => true));
        }
        update_option(Runevel_Client_Options::name(self::HTML_PAGE_SLUG), $slug, false);
        if (self::html_slug() !== $slug) {
            wp_die(esc_html(Runevel_Copy::text('seo.reason.save_unconfirmed')), '', array('response' => 503, 'back_link' => true));
        }
        wp_safe_redirect(Runevel_Site::screen_post_url('settings') . '#runevel-sitemap-page', 303);
        exit;
    }

    public static function standalone_template(string $template): string
    {
        $slug = self::html_slug();
        if ($slug === '' || !in_array(Runevel_Site::request_method(), array('GET', 'HEAD'), true)
            || (string) get_option('blog_public', '1') !== '1') {
            return $template;
        }
        $request = Runevel_Redirect_Model::decoded_request_uri() ?? '';
        $requested = self::html_path($request);
        $address = self::html_page_url($slug);
        $configured = self::html_path($address);
        if ($requested === null || $configured === null || rtrim($requested, '/') !== rtrim($configured, '/')) {
            return $template;
        }
        wp_parse_str((string) wp_parse_url($request, PHP_URL_QUERY), $query);
        $pagination = array('runevel_sitemap_page', 'navira_sitemap_page');
        if (self::html_uses_query()) {
            $candidate = $query[self::HTML_PAGE_SLUG] ?? null;
            if (!is_front_page() || !is_string($candidate) || self::normalize_html_slug($candidate) !== $slug) {
                return $template;
            }
            unset($query[self::HTML_PAGE_SLUG]);
        } elseif (!is_404() || url_to_postid($address) !== 0) {
            return $template;
        }
        if (array_diff(array_keys($query), $pagination) || !Runevel_SEO_Indexing::owner_active('sitemap')) {
            return $template;
        }
        self::$standalone_navigation = self::html_ready() ? self::html_navigation(array()) : null;
        status_header(self::$standalone_navigation === null ? 503 : 200);
        if (self::$standalone_navigation === null) {
            nocache_headers();
            header('Retry-After: 60');
        }
        add_filter('pre_get_document_title', static fn(): string => Runevel_Copy::text('seo.sitemap.page_title'), 99);
        return __DIR__ . '/template-html-sitemap.php';
    }

    public static function standalone_head(bool $exit): bool
    {
        if ($exit) {
            self::standalone_template('');
        }
        return $exit;
    }

    public static function standalone_navigation(): string
    {
        return self::$standalone_navigation ?? self::html_notice('seo.state.loading');
    }

    private static function html_existing_pages(): array
    {
        $pages = get_option(Runevel_Client_Options::name(self::HTML_EXISTING_PAGES), array());
        return is_array($pages)
            ? array_values(array_filter($pages, static fn($page_id): bool => is_int($page_id) && $page_id > 0))
            : array();
    }

    private static function html_title_mode(): string
    {
        return get_option(Runevel_Client_Options::name(self::HTML_TITLE_MODE), 'wordpress') === 'seo' ? 'seo' : 'wordpress';
    }

    public static function save_html_title_mode(): void
    {
        if (Runevel_Site::request_method() !== 'POST' || !current_user_can('runevel_manage_settings')
            || !Runevel_SEO_Indexing::owner_active('sitemap')) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
        }
        check_admin_referer(self::HTML_TITLE_ACTION);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate the submitted value against the two supported modes.
        $mode = is_string($_POST[self::HTML_TITLE_MODE] ?? null) ? wp_unslash($_POST[self::HTML_TITLE_MODE]) : null;
        if (!in_array($mode, array('wordpress', 'seo'), true)) {
            wp_die(esc_html(Runevel_Copy::text('seo.error.validation')), '', array('response' => 422, 'back_link' => true));
        }
        update_option(Runevel_Client_Options::name(self::HTML_TITLE_MODE), $mode, false);
        if (get_option(Runevel_Client_Options::name(self::HTML_TITLE_MODE)) !== $mode) {
            wp_die(esc_html(Runevel_Copy::text('seo.reason.save_unconfirmed')), '', array('response' => 503, 'back_link' => true));
        }
        wp_safe_redirect(Runevel_Site::screen_post_url('settings') . '#runevel-sitemap-link-titles', 303);
        exit;
    }

    private static function html_layout(): string
    {
        return get_option(Runevel_Client_Options::name(self::HTML_LAYOUT), 'flat') === 'nested' ? 'nested' : 'flat';
    }

    private static function html_groups(): string
    {
        return get_option(Runevel_Client_Options::name(self::HTML_GROUPS), 'combined') === 'sections' ? 'sections' : 'combined';
    }

    public static function save_html_layout(): void
    {
        self::save_html_display_option(self::HTML_LAYOUT_ACTION, self::HTML_LAYOUT, array('flat', 'nested'), '#runevel-sitemap-layout');
    }

    public static function save_html_groups(): void
    {
        self::save_html_display_option(self::HTML_GROUPS_ACTION, self::HTML_GROUPS, array('combined', 'sections'), '#runevel-sitemap-groups');
    }

    private static function save_html_display_option(string $action, string $key, array $allowed, string $anchor): void
    {
        if (Runevel_Site::request_method() !== 'POST' || !current_user_can('runevel_manage_settings')
            || !Runevel_SEO_Indexing::owner_active('sitemap')) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
        }
        check_admin_referer($action);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate against the supported values.
        $value = is_string($_POST[$key] ?? null) ? wp_unslash($_POST[$key]) : null;
        if (!in_array($value, $allowed, true)) {
            wp_die(esc_html(Runevel_Copy::text('seo.error.validation')), '', array('response' => 422, 'back_link' => true));
        }
        $option = Runevel_Client_Options::name($key);
        update_option($option, $value, false);
        if (get_option($option) !== $value) {
            wp_die(esc_html(Runevel_Copy::text('seo.reason.save_unconfirmed')), '', array('response' => 503, 'back_link' => true));
        }
        wp_safe_redirect(Runevel_Site::screen_post_url('settings') . $anchor, 303);
        exit;
    }

    private static function html_eligible_page(int $page_id): ?WP_Post
    {
        $page = get_post($page_id);
        if ($page instanceof WP_Post && $page->post_type === 'page' && $page->post_status === 'publish'
            && $page->post_password === '' && (get_option('show_on_front') !== 'page'
                || (int) get_option('page_for_posts') !== $page_id)) {
            return $page;
        }
        return null;
    }

    public static function save_html_existing_pages(): void
    {
        if (Runevel_Site::request_method() !== 'POST' || !current_user_can('runevel_manage_settings')) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
        }
        check_admin_referer(self::HTML_EXISTING_ACTION);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate each submitted ID and its published page below.
        $submitted = is_string($_POST[self::HTML_EXISTING_PAGES] ?? null) ? trim(wp_unslash($_POST[self::HTML_EXISTING_PAGES])) : null;
        if ($submitted === null || strlen($submitted) > self::HTML_PAGE_IDS_MAX_LENGTH) {
            wp_die(esc_html(Runevel_Copy::text('seo.sitemap.existing_pages_invalid')), '', array('response' => 422, 'back_link' => true));
        }
        if ($submitted !== '' && !Runevel_SEO_Indexing::owner_active('sitemap')) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
        }
        $pages = array();
        foreach ($submitted === '' ? array() : explode(',', $submitted) as $part) {
            $page_id = filter_var(trim($part), FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
            if ($page_id === false || self::html_eligible_page($page_id) === null) {
                wp_die(esc_html(Runevel_Copy::text('seo.sitemap.existing_pages_invalid')), '', array('response' => 422, 'back_link' => true));
            }
            $pages[$page_id] = $page_id;
        }
        $pages = array_values($pages);
        update_option(Runevel_Client_Options::name(self::HTML_EXISTING_PAGES), $pages, false);
        if (self::html_existing_pages() !== $pages) {
            wp_die(esc_html(Runevel_Copy::text('seo.reason.save_unconfirmed')), '', array('response' => 503, 'back_link' => true));
        }
        wp_safe_redirect(Runevel_Site::screen_post_url('settings') . '#runevel-sitemap-existing-pages', 303);
        exit;
    }

    public static function append_to_classic_content(string $content): string
    {
        return is_main_query() && in_the_loop() ? self::append_existing_page($content, (int) get_the_ID()) : $content;
    }

    public static function append_to_post_content_block(string $content, array $_parsed, WP_Block $block): string
    {
        $page_id = (int) ($block->context['postId'] ?? 0);
        return is_main_query() && (int) get_the_ID() === $page_id ? self::append_existing_page($content, $page_id) : $content;
    }

    private static function append_existing_page(string $content, int $page_id): string
    {
        if ($page_id < 1 || get_queried_object_id() !== $page_id || !is_page()
            || is_preview() || is_feed() || is_embed() || wp_is_json_request()
            || Runevel_Site::request_method() !== 'GET' || !in_array($page_id, self::html_existing_pages(), true)
            || self::html_eligible_page($page_id) === null || (string) get_option('blog_public', '1') !== '1'
            || str_contains($content, 'data-runevel="sitemap"') || str_contains($content, 'class="runevel-sitemap-state"')) {
            return $content;
        }
        return $content . self::html();
    }

    private static function render_html_page_settings(bool $can_manage): void
    {
        $url = self::standalone_url();
        if ($can_manage) {
            echo '<form method="post" id="runevel-sitemap-page" action="' . esc_url(admin_url('admin-post.php')) . '">'
                . '<input type="hidden" name="action" value="' . esc_attr(self::HTML_PAGE_ACTION) . '">';
            wp_nonce_field(self::HTML_PAGE_ACTION);
            echo '<p><label for="runevel-html-sitemap-slug">' . esc_html(Runevel_Copy::text('seo.sitemap.page_title')) . '</label><br>'
                . '<input type="text" class="regular-text" id="runevel-html-sitemap-slug" name="' . esc_attr(self::HTML_PAGE_SLUG)
                . '" value="' . esc_attr(rawurldecode(self::html_slug())) . '" maxlength="160" placeholder="site-map" aria-describedby="runevel-html-sitemap-help"></p>'
                . '<p class="description" id="runevel-html-sitemap-help">' . esc_html(Runevel_Copy::text('seo.sitemap.page_help')) . '</p>';
            submit_button(Runevel_Copy::text('action.save'), 'secondary');
            echo '</form>';
        }
        if ($url !== '') {
            echo '<p><a href="' . esc_url($url) . '">' . esc_html(Runevel_Copy::text('seo.sitemap.page_title')) . '</a></p>';
        }
    }

    private static function render_html_existing_pages_settings(bool $can_manage): void
    {
        $pages = self::html_existing_pages();
        if ($can_manage) {
            echo '<form method="post" id="runevel-sitemap-existing-pages" action="' . esc_url(admin_url('admin-post.php')) . '">'
                . '<input type="hidden" name="action" value="' . esc_attr(self::HTML_EXISTING_ACTION) . '">';
            wp_nonce_field(self::HTML_EXISTING_ACTION);
            echo '<p><label for="runevel-html-sitemap-existing-pages">' . esc_html(Runevel_Copy::text('seo.sitemap.existing_pages')) . '</label><br>'
                . '<input type="text" class="regular-text" id="runevel-html-sitemap-existing-pages" name="' . esc_attr(self::HTML_EXISTING_PAGES)
                . '" value="' . esc_attr(implode(', ', $pages)) . '" maxlength="' . esc_attr((string) self::HTML_PAGE_IDS_MAX_LENGTH)
                . '" aria-describedby="runevel-html-sitemap-existing-help"></p>'
                . '<p class="description" id="runevel-html-sitemap-existing-help">'
                . esc_html(Runevel_Copy::text('seo.sitemap.existing_pages_help')) . '</p>';
            submit_button(Runevel_Copy::text('action.save'), 'secondary');
            echo '</form>';
        }
        $links = array();
        foreach ($pages as $page_id) {
            $page = self::html_eligible_page($page_id);
            if ($page !== null) {
                $url = get_permalink($page);
                if ($url) {
                    $title = get_the_title($page);
                    $links[] = '<li><a href="' . esc_url($url) . '">' . esc_html($title !== '' ? $title : $url) . '</a></li>';
                }
            }
        }
        if ($links !== array()) {
            echo '<ul>' . implode('', $links) . '</ul>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each link is escaped when constructed.
        }
    }

    private static function render_html_title_settings(): void
    {
        $mode = self::html_title_mode();
        echo '<form method="post" id="runevel-sitemap-link-titles" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::HTML_TITLE_ACTION) . '">';
        wp_nonce_field(self::HTML_TITLE_ACTION);
        echo '<p><label for="runevel-html-sitemap-title-mode">' . esc_html(Runevel_Copy::text('seo.sitemap.link_titles')) . '</label><br>'
            . '<select id="runevel-html-sitemap-title-mode" name="' . esc_attr(self::HTML_TITLE_MODE)
            . '" aria-describedby="runevel-html-sitemap-title-help">'
            . '<option value="wordpress"' . selected($mode, 'wordpress', false) . '>'
            . esc_html(Runevel_Copy::text('seo.sitemap.link_titles_wordpress')) . '</option>'
            . '<option value="seo"' . selected($mode, 'seo', false) . '>'
            . esc_html(Runevel_Copy::text('seo.article.seo_title')) . '</option></select></p>'
            . '<p class="description" id="runevel-html-sitemap-title-help">'
            . esc_html(Runevel_Copy::text('seo.sitemap.link_titles_help')) . '</p>';
        submit_button(Runevel_Copy::text('action.save'), 'secondary');
        echo '</form>';
    }

    private static function render_html_layout_settings(): void
    {
        $layout = self::html_layout();
        echo '<form method="post" id="runevel-sitemap-layout" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::HTML_LAYOUT_ACTION) . '">';
        wp_nonce_field(self::HTML_LAYOUT_ACTION);
        echo '<p><label for="runevel-html-sitemap-layout">' . esc_html(Runevel_Copy::text('seo.sitemap.link_layout')) . '</label><br>'
            . '<select id="runevel-html-sitemap-layout" name="' . esc_attr(self::HTML_LAYOUT)
            . '" aria-describedby="runevel-html-sitemap-layout-help">'
            . '<option value="flat"' . selected($layout, 'flat', false) . '>'
            . esc_html(Runevel_Copy::text('seo.sitemap.link_layout_flat')) . '</option>'
            . '<option value="nested"' . selected($layout, 'nested', false) . '>'
            . esc_html(Runevel_Copy::text('seo.sitemap.link_layout_nested')) . '</option></select></p>'
            . '<p class="description" id="runevel-html-sitemap-layout-help">'
            . esc_html(Runevel_Copy::text('seo.sitemap.link_layout_help')) . '</p>';
        submit_button(Runevel_Copy::text('action.save'), 'secondary');
        echo '</form>';
    }

    private static function render_html_groups_settings(): void
    {
        $mode = self::html_groups();
        echo '<form method="post" id="runevel-sitemap-groups" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::HTML_GROUPS_ACTION) . '">';
        wp_nonce_field(self::HTML_GROUPS_ACTION);
        echo '<p><label for="runevel-html-sitemap-groups">' . esc_html(Runevel_Copy::text('seo.sitemap.groups_display')) . '</label><br>'
            . '<select id="runevel-html-sitemap-groups" name="' . esc_attr(self::HTML_GROUPS)
            . '" aria-describedby="runevel-html-sitemap-groups-help">'
            . '<option value="combined"' . selected($mode, 'combined', false) . '>'
            . esc_html(Runevel_Copy::text('seo.sitemap.groups_combined')) . '</option>'
            . '<option value="sections"' . selected($mode, 'sections', false) . '>'
            . esc_html(Runevel_Copy::text('seo.sitemap.groups_sections')) . '</option></select></p>'
            . '<p class="description" id="runevel-html-sitemap-groups-help">'
            . esc_html(Runevel_Copy::text('seo.sitemap.groups_help')) . '</p>';
        submit_button(Runevel_Copy::text('action.save'), 'secondary');
        echo '</form>';
    }

    /** Show the real sitemap state on both editions' settings screens. */
    public static function render_settings(): void
    {
        if (!current_user_can('runevel_read') && !current_user_can('manage_options')) {
            return;
        }
        $owner = Runevel_SEO_Owner::view();
        $state = get_option(Runevel_Client_Options::name(self::STATE_OPTION), array());
        $can_manage = current_user_can('runevel_manage_settings');
        $active = is_array($owner)
            && ($owner['groups']['sitemap']['mode'] ?? '') === 'active';
        $public = (string) get_option('blog_public', '1') === '1';
        $ready = is_array($state) && ($state['schema'] ?? '') === self::STATE_SCHEMA && !empty($state['ready'])
            && (int) ($state['blog_id'] ?? 0) === get_current_blog_id();
        $error = is_wp_error($owner) || (is_array($state) && ($state['phase'] ?? '') === 'error');
        $groups = array();
        if (!$error && $active && $public && $ready) {
            global $wpdb;
            $table = self::tables()['fragments'];
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned sitemap materialization uses live slots/counters, publication filters and fragment consistency; custom-table CRUD is intentional and the existing explicit fragment/index cache and invalidations are retained. */ $groups = $wpdb->get_results($wpdb->prepare(
                "SELECT group_slug,SUM(url_count) AS url_count FROM %i
                 WHERE blog_id=%d GROUP BY group_slug ORDER BY group_slug",
                $table, get_current_blog_id()), ARRAY_A);
            if (!is_array($groups)) {
                $error = true;
                $groups = array();
            }
        }
        $view_state = $error ? 'error' : (!$can_manage ? 'readonly'
            : (!$active || !$public ? 'empty' : (!$ready ? 'loading'
                : ($groups === array() ? 'empty' : 'success'))));
        $message = array('error' => 'seo.state.sitemap_error', 'readonly' => 'seo.state.readonly',
            'empty' => 'seo.state.empty', 'loading' => 'seo.state.loading',
            'success' => 'seo.state.sitemap_ready')[$view_state];
        echo '<section class="runevel-section runevel-sitemap-settings" id="runevel-sitemaps" data-runevel-section="sitemaps" data-runevel-state="'
            . esc_attr($view_state) . '">';
        echo '<h2 data-runevel-copy="seo.section.sitemaps">'
            . esc_html(Runevel_Copy::text('seo.section.sitemaps')) . '</h2>';
        echo '<p class="runevel-state" data-runevel-slot="sitemap-status" data-runevel-copy="'
            . esc_attr($message) . '" role="status">'
            . esc_html(Runevel_Copy::text($message)) . '</p>';
        if (!$active && $can_manage && !$error) {
            echo '<p><a href="#runevel-seo-owner" data-runevel-copy="seo.section.ownership">'
                . esc_html(Runevel_Copy::text('seo.section.ownership')) . '</a></p>';
        }
        if (!$error && $active && $public) {
            self::render_html_page_settings($can_manage);
            self::render_html_existing_pages_settings($can_manage);
            if ($can_manage) {
                self::render_html_title_settings();
                self::render_html_layout_settings();
                self::render_html_groups_settings();
            }
        }
        if (!$error && $active && $public && $ready) {
            echo '<dl class="runevel-preview"><div><dt data-runevel-copy="seo.field.sitemap_kind">'
                . esc_html(Runevel_Copy::text('seo.field.sitemap_kind'))
                . '</dt><dd><span>XML</span> · <span>HTML</span> <code>[runevel_sitemap]</code></dd></div>';
            echo '<div><dt data-runevel-copy="seo.field.include_types">'
                . esc_html(Runevel_Copy::text('seo.field.include_types')) . '</dt><dd>';
            if ($groups === array()) {
                echo '<span data-runevel-copy="seo.state.empty">'
                    . esc_html(Runevel_Copy::text('seo.state.empty')) . '</span>';
            } else {
                echo '<ul class="runevel-sitemap-groups">';
                foreach ($groups as $group) {
                    echo '<li>' . esc_html(self::admin_group_label((string) $group['group_slug']))
                        . ' <strong>' . esc_html(number_format_i18n((int) $group['url_count']))
                        . '</strong></li>';
                }
                echo '</ul>';
            }
            echo '</dd></div></dl>';
            echo '<p data-runevel-slot="sitemap-html-help" data-runevel-copy="seo.sitemap.html_help">'
                . esc_html(Runevel_Copy::text('seo.sitemap.html_help'))
                . ' <code>[runevel_sitemap post_types="page" taxonomies="none" sort="title"]</code></p>';
            echo '<p><a href="' . esc_url(self::public_url())
                . '" data-runevel-copy="seo.action.source">'
                . esc_html(Runevel_Copy::text('seo.action.source')) . '</a></p>';
        }
        if (class_exists('Runevel_News_Sitemap', false)) {
            Runevel_News_Sitemap::render_settings();
        }
        if (class_exists('Runevel_Video_Sitemap', false)) {
            Runevel_Video_Sitemap::render_settings();
        }
        echo '</section>';
    }

    /** Use registered content labels while preserving any custom type and language. */
    private static function admin_group_label(string $slug): string
    {
        $best = '';
        $label = $slug;
        $objects = str_starts_with($slug, 'p-')
            ? get_post_types(array(), 'objects') : get_taxonomies(array(), 'objects');
        foreach ($objects as $object) {
            $prefix = (str_starts_with($slug, 'p-') ? 'p-' : 't-') . $object->name . '-';
            if (strlen($prefix) > strlen($best) && str_starts_with($slug, $prefix)) {
                $best = $prefix;
                $label = (string) ($object->labels->name ?? $object->name);
            }
        }
        if ($best === '') {
            return Runevel_Copy::text('common.technical_details') . ': ' . $slug;
        }
        if (isset(self::GROUP_LABELS[$best])) {
            $label = Runevel_Copy::text(self::GROUP_LABELS[$best]);
        }
        return $label . ' - ' . Runevel_Copy::text('common.site_language')
            . ': ' . substr($slug, strlen($best));
    }
}
