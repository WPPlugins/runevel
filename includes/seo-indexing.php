<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Explicit, versioned crawl policy. Rules are data for any public site object. */
final class Runevel_SEO_Indexing
{
    public const OPTION = 'navira_seo_virtual_robots';
    private const PREVIEW = 'navira_seo_virtual_preview_';
    private const POLICY_KEYS = array(
        'index', 'follow', 'max_snippet', 'max_image_preview',
        'max_video_preview', 'canonical_mode',
    );
    private static ?array $preview_state = null;

    private static function error(string $reason, int $status = 400): WP_Error
    {
        return new WP_Error('navira_seo_indexing_' . $reason,
            Runevel_Copy::text($status === 403 ? 'error.forbidden' : 'seo.state.conflict'),
            array('status' => $status));
    }

    /** @return array<string,string>|WP_Error */
    public static function validate_policy($value)
    {
        if (!is_array($value) || array_diff(array_keys($value), self::POLICY_KEYS) !== array()) {
            return self::error('policy_shape');
        }
        $defaults = self::default_policy();
        $policy = array_merge($defaults, $value);
        $allowed = array(
            'index' => array('inherit', 'index', 'noindex'),
            'follow' => array('inherit', 'follow', 'nofollow'),
            'max_image_preview' => array('inherit', 'none', 'standard', 'large'),
            'canonical_mode' => array('inherit', 'self', 'metadata', 'none'),
        );
        foreach ($allowed as $key => $choices) {
            if (!is_string($policy[$key]) || !in_array($policy[$key], $choices, true)) {
                return self::error('policy_' . $key);
            }
        }
        foreach (array('max_snippet', 'max_video_preview') as $key) {
            if ($policy[$key] !== 'inherit' && (!is_int($policy[$key])
                || $policy[$key] < -1 || $policy[$key] > 3600)) {
                return self::error('policy_' . $key);
            }
        }
        return $policy;
    }

    /** @return array<string,mixed> */
    public static function default_policy(): array
    {
        return array_fill_keys(self::POLICY_KEYS, 'inherit');
    }

    /** Object overrides type/taxonomy, then site. No archive kind is closed by default. */
    public static function policy_for(string $kind, string $id, array $overrides = array(), ?int $actor = null): array
    {
        $keys = array(array($kind, $id));
        if ($kind === 'post') {
            $post = get_post((int) $id);
            if ($post instanceof WP_Post) {
                $keys[] = array('post_type', $post->post_type);
            }
        } elseif ($kind === 'term') {
            $term = get_term((int) $id);
            if ($term instanceof WP_Term) {
                $keys[] = array('taxonomy', $term->taxonomy);
            }
        }
        if ($kind !== 'site') {
            $keys[] = array('site', '0');
        }
        $records = array();
        foreach ($keys as $key) {
            $typed = $key[0] . ':' . $key[1];
            $record = array_key_exists($typed, $overrides)
                ? array('payload' => $overrides[$typed]) : Runevel_SEO_Metadata::read($key[0], $key[1], $actor);
            if (is_wp_error($record) && $record->get_error_code() === 'navira_seo_metadata_read') {
                // An unavailable override cannot establish permission to index.
                return array_merge(self::default_policy(), array(
                    'index' => 'noindex', 'follow' => 'nofollow', 'canonical_mode' => 'none'));
            }
            if (!is_wp_error($record)) {
                $records[] = $record['payload'];
            }
        }
        return self::policy_from_records($records);
    }

    /** Merge validated object, fallback and site metadata in precedence order. */
    public static function policy_from_records(array $records): array
    {
        $policy = self::default_policy();
        foreach ($records as $record) {
            if (!is_array($record['indexing'] ?? null)) {
                continue;
            }
            $clean = self::validate_policy($record['indexing']);
            if (is_wp_error($clean)) {
                continue;
            }
            foreach ($clean as $field => $value) {
                if ($policy[$field] === 'inherit' && $value !== 'inherit') {
                    $policy[$field] = $value;
                }
            }
        }
        return $policy;
    }

    public static function current_policy(): array
    {
        $context = Runevel_SEO_Metadata::current_context();
        return is_array($context)
            ? self::policy_for((string) $context['kind'], (string) $context['id'])
            : self::default_policy();
    }

    public static function owner_active(string $group): bool
    {
        $map = Runevel_SEO_Owner::view();
        return is_array($map) && ($map['groups'][$group]['mode'] ?? '') === 'active';
    }

    /** Never remove a safety noindex already supplied by core or another owner. */
    public static function robots(array $directives): array
    {
        $policy = self::current_policy();
        if ($policy['index'] === 'noindex') {
            unset($directives['index']);
            $directives['noindex'] = true;
        } elseif ($policy['index'] === 'index' && empty($directives['noindex'])) {
            $directives['index'] = true;
        }
        if ($policy['follow'] === 'nofollow') {
            unset($directives['follow']);
            $directives['nofollow'] = true;
        } elseif ($policy['follow'] === 'follow' && empty($directives['nofollow'])) {
            $directives['follow'] = true;
        }
        foreach (array('max_snippet' => 'max-snippet', 'max_image_preview' => 'max-image-preview',
            'max_video_preview' => 'max-video-preview') as $field => $name) {
            if ($policy[$field] !== 'inherit') {
                $directives[$name] = (string) $policy[$field];
            }
        }
        return $directives;
    }

    /** The original request is retained unless its exact URL has an approved mapping. */
    public static function canonical(string $core_url, ?array $metadata): string
    {
        $request = self::request_url();
        // A paired AMP endpoint represents the same publication. Preserve its other URL parameters.
        if ($request !== '' && did_action('wp') && function_exists('amp_is_request') && function_exists('amp_is_canonical')
            && function_exists('amp_remove_paired_endpoint') && amp_is_request() && !amp_is_canonical()) {
            $request = amp_remove_paired_endpoint($request);
        }
        $page = max((int) get_query_var('page', 0), (int) get_query_var('paged', 0));
        if ($page > 1) {
            return $request !== '' ? $request
                : ($core_url !== '' ? $core_url : get_pagenum_link($page, false));
        }
        $virtual = self::virtual_state();
        if ($request !== '' && isset($virtual['query_map'][$request])) {
            return (string) $virtual['query_map'][$request];
        }
        $context = Runevel_SEO_Metadata::current_context();
        $parts = $request !== '' ? wp_parse_url($request) : false;
        // Plain WordPress permalinks use a query as the object's own URL.
        // Additional or unrecognized parameters still require an exact map.
        if (is_array($parts) && isset($parts['query']) && $parts['query'] !== ''
            && (!is_array($context) || $request !== (string) $context['url'])) {
            return $request;
        }
        $policy = self::current_policy();
        if ($policy['canonical_mode'] === 'none') {
            return '';
        }
        if ($policy['canonical_mode'] === 'self') {
            return $request !== '' ? $request : $core_url;
        }
        if (is_array($context) && $context['kind'] === 'archive' && $context['id'] !== 'home') {
            $row = Runevel_SEO_Metadata::read('archive', (string) $context['id']);
            if (is_array($row) && empty($row['payload']['canonical'])) {
                return $request !== '' ? $request : $core_url;
            }
        }
        if (is_array($metadata) && (string) ($metadata['canonical'] ?? '') !== '') {
            return (string) $metadata['canonical'];
        }
        return $core_url;
    }

    public static function request_url(): string
    {
        $uri = Runevel_Redirect_Model::decoded_request_uri() ?? '';
        if ($uri === '' || $uri[0] !== '/' || str_starts_with($uri, '//')
            || preg_match('/[\x00-\x20\x7f#]/', $uri) === 1 || strlen($uri) > 4096) {
            return '';
        }
        $origin = wp_parse_url(home_url('/'));
        if (!is_array($origin) || empty($origin['host'])) {
            return '';
        }
        $base_path = rtrim((string) ($origin['path'] ?? ''), '/');
        if ($base_path !== '' && $uri !== $base_path && !str_starts_with($uri, $base_path . '/')) {
            return '';
        }
        return strtolower((string) $origin['scheme']) . '://' . strtolower((string) $origin['host'])
            . (isset($origin['port']) ? ':' . (int) $origin['port'] : '') . $uri;
    }

    public static function same_origin(string $url): bool
    {
        $target = wp_parse_url($url);
        $home = wp_parse_url(home_url('/'));
        return is_array($target) && is_array($home)
            && in_array(strtolower((string) ($target['scheme'] ?? '')), array('http', 'https'), true)
            && strtolower((string) ($target['scheme'] ?? '')) === strtolower((string) ($home['scheme'] ?? ''))
            && strtolower((string) ($target['host'] ?? '')) === strtolower((string) ($home['host'] ?? ''))
            && (int) ($target['port'] ?? 0) === (int) ($home['port'] ?? 0)
            && !isset($target['user']) && !isset($target['pass']) && !isset($target['fragment'])
            && preg_match('/[\x00-\x20\x7f]/', $url) !== 1;
    }

    /** @return array<string,mixed> */
    public static function virtual_state(): array
    {
        $raw = get_option(Runevel_Client_Options::name(self::OPTION), null);
        if (!is_array($raw) || ($raw['schema'] ?? '') !== 'navira.seo-virtual-robots.v1'
            || !self::preview_value($raw) || !self::virtual_policy($raw)) {
            return array('schema' => 'navira.seo-virtual-robots.v1', 'version' => 0,
                'mode' => 'observe', 'text' => '', 'query_map' => array());
        }
        return $raw;
    }

    public static function physical_path(): string
    {
        if (!function_exists('get_home_path')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        return get_home_path() . 'robots.txt';
    }

    /** @return array<string,mixed>|WP_Error */
    public static function preview_virtual(string $mode, string $text, string $map_text, int $version)
    {
        if (!current_user_can('runevel_manage_settings')) {
            return self::error('forbidden', 403);
        }
        $path = self::physical_path();
        if (is_file($path) || is_link($path)) {
            return self::error('physical_robots', 409);
        }
        $current = self::virtual_state();
        if ($version !== $current['version'] || $current['version'] === PHP_INT_MAX
            || !in_array($mode, array('observe', 'append', 'replace'), true)) {
            return self::error('version', 409);
        }
        $rules = self::validate_robots_text($text);
        $map = self::validate_query_map($map_text);
        if (is_wp_error($rules) || is_wp_error($map)) {
            return is_wp_error($rules) ? $rules : $map;
        }
        if ($mode !== 'observe' && !self::owner_active('robots')) {
            return self::error('owner', 409);
        }
        $after = array('schema' => 'navira.seo-virtual-robots.v1', 'version' => $version + 1,
            'mode' => $mode, 'text' => $rules, 'query_map' => $map);
        $token = bin2hex(random_bytes(24));
        $preview = array('before' => $current, 'after' => $after, 'actor' => get_current_user_id(),
            'blog' => get_current_blog_id(), 'physical_path' => $path,
            'rendered_before' => self::preview_robots_output($current),
            'rendered_after' => self::preview_robots_output($after));
        $preview['impact'] = Runevel_Impact::existing('robots', $preview);
        if (is_wp_error($preview['impact'])) { return $preview['impact']; }
        if (!Runevel_Client_Options::set_transient(self::PREVIEW . $token, $preview, 10 * MINUTE_IN_SECONDS)) {
            return self::error('preview_store', 409);
        }
        $preview['token'] = $token;
        Runevel_Impact::remember($preview['impact'], array('operation' => 'robots', 'token' => $token, 'preview' => $preview));
        return $preview;
    }

    private static function preview_value($value, int $depth = 0): bool
    {
        if ($depth > 64) { return false; }
        if (is_string($value)) { return wp_check_invalid_utf8($value, true) === $value; }
        if (is_float($value)) { return is_finite($value); }
        if ($value === null || is_int($value) || is_bool($value)) { return true; }
        if (!is_array($value) && (!is_object($value) || get_class($value) !== stdClass::class)) { return false; }
        foreach ($value as $part) { if (!self::preview_value($part, $depth + 1)) { return false; } }
        return true;
    }

    private static function virtual_policy($value): bool
    {
        if (!is_array($value) || ($value['schema'] ?? null) !== 'navira.seo-virtual-robots.v1'
            || !is_int($value['version'] ?? null) || $value['version'] < 0
            || !in_array($value['mode'] ?? null, array('observe', 'append', 'replace'), true)
            || !is_string($value['text'] ?? null) || !is_array($value['query_map'] ?? null)
            || count($value['query_map']) > 100 || is_wp_error(self::validate_robots_text($value['text']))) { return false; }
        foreach ($value['query_map'] as $source => $target) {
            if (!is_string($source) || !is_string($target) || !str_contains($source, '?')
                || !self::same_origin($source) || !self::same_origin($target)) { return false; }
        }
        return true;
    }

    private static function preview_payload(array $value): bool
    {
        return self::preview_value($value) && self::virtual_policy($value['before'] ?? null)
            && self::virtual_policy($value['after'] ?? null)
            && $value['after']['version'] === $value['before']['version'] + 1
            && is_string($value['physical_path'] ?? null) && $value['physical_path'] === self::physical_path()
            && is_string($value['rendered_before'] ?? null) && is_string($value['rendered_after'] ?? null)
            && is_array($value['impact'] ?? null);
    }

    /** @return array<string,mixed>|WP_Error */
    public static function confirm_virtual(string $token)
    {
        global $wpdb;
        if (!current_user_can('runevel_manage_settings')) {
            return self::error('forbidden', 403);
        }
        if (preg_match('/^[a-f0-9]{48}$/D', $token) !== 1) {
            return self::error('token', 409);
        }
        $preview = Runevel_Client_Options::get_transient(self::PREVIEW . $token);
        if (!is_array($preview) || ($preview['actor'] ?? null) !== get_current_user_id()
            || ($preview['blog'] ?? null) !== get_current_blog_id()
            || !is_array($preview['before'] ?? null) || !is_array($preview['after'] ?? null) || !self::preview_payload($preview)
            || $preview['physical_path'] !== self::physical_path()
            || is_file($preview['physical_path']) || is_link($preview['physical_path'])) {
            return self::error('stale', 409);
        }
        $before = self::virtual_state();
        if ($before !== $preview['before'] || ($preview['after']['mode'] !== 'observe'
            && !self::owner_active('robots'))) {
            return self::error('conflict', 409);
        }
        if (!Runevel_Database::autocommit_enabled() || !Runevel_Database::begin_transaction()) { return self::error('conflict',409); }
        $committed = false;
        try {
        $impact = Runevel_Impact::validate_existing('robots', $preview, true);
        if (is_wp_error($impact)) { return $impact; }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE", Runevel_Client_Options::name(self::OPTION)));
        wp_cache_delete(Runevel_Client_Options::name(self::OPTION), 'options'); wp_cache_delete('alloptions', 'options');
        if ($wpdb->last_error !== '' || self::virtual_state() !== $before || is_file($preview['physical_path']) || is_link($preview['physical_path'])) { return self::error('conflict',409); }
        $after = $preview['after'];
        if ($before['version'] === 0) {
            $written = add_option(Runevel_Client_Options::name(self::OPTION), $after, '', false);
        } else {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $written = $wpdb->update($wpdb->options,
                array('option_value' => maybe_serialize($after)),
                array('option_name' => Runevel_Client_Options::name(self::OPTION), 'option_value' => maybe_serialize($before)),
                array('%s'), array('%s', '%s')) === 1;
            wp_cache_delete(Runevel_Client_Options::name(self::OPTION), 'options');
        }
        if (!$written || self::virtual_state() !== $after) {
            return self::error('cas', 409);
        }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if ($wpdb->query('COMMIT') === false) { return self::error('cas',409); }
        $committed = true;
        } finally {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if (!$committed) { $wpdb->query('ROLLBACK'); }
            wp_cache_delete(Runevel_Client_Options::name(self::OPTION), 'options'); wp_cache_delete('alloptions', 'options');
        }
        Runevel_Client_Options::delete_transient(self::PREVIEW . $token);
        Runevel_Impact::record_applied('robots',$token,$preview['impact'],array('version'=>$after['version']));
        return $after;
    }

    public static function pending_virtual(string $token)
    {
        if (!current_user_can('runevel_manage_settings') || preg_match('/^[a-f0-9]{48}$/D', $token) !== 1) {
            return self::error('token', 409);
        }
        $preview = Runevel_Client_Options::get_transient(self::PREVIEW . $token);
        if (!is_array($preview) || ($preview['actor'] ?? null) !== get_current_user_id()
            || ($preview['blog'] ?? null) !== get_current_blog_id() || !self::preview_payload($preview)) {
            return self::error('stale', 409);
        }
        $preview['token'] = $token;
        return $preview;
    }

    public static function render_robots(string $output, bool $public): string
    {
        $state = self::$preview_state ?? self::virtual_state();
        if (!$public || $state['mode'] === 'observe' || is_file(self::physical_path())
            || is_link(self::physical_path()) || !self::owner_active('robots')) {
            return $output;
        }
        return ($state['mode'] === 'append' ? rtrim($output) . "\n" : '')
            . rtrim((string) $state['text']) . "\n";
    }

    private static function preview_robots_output(array $state): string
    {
        $base = "User-agent: *\n";
        $base .= 'Disallow: ' . wp_parse_url(admin_url(), PHP_URL_PATH) . "\n";
        $base .= 'Allow: ' . wp_parse_url(admin_url('admin-ajax.php'), PHP_URL_PATH) . "\n";
        $previous = self::$preview_state;
        self::$preview_state = $state;
        try {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core robots_txt filter must retain its documented external name, including when previewing the native handler.
            return (string) apply_filters('robots_txt', $base, (bool) get_option('blog_public'));
        } finally {
            self::$preview_state = $previous;
        }
    }

    private static function validate_robots_text(string $text)
    {
        $text = str_replace("\r\n", "\n", $text);
        if (strlen($text) > 16384 || preg_match('/[\x00-\x09\x0b-\x1f\x7f]/', $text) === 1) {
            return self::error('robots_text');
        }
        $lines = explode("\n", trim($text));
        if (count($lines) > 500) {
            return self::error('robots_size');
        }
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (preg_match('/^(User-agent):\s*([A-Za-z0-9*._-]{1,100})$/i', $line) === 1) {
                continue;
            }
            if (preg_match('/^(Allow|Disallow):\s*(\/[^\r\n]{0,1024})?$/i', $line) === 1) {
                continue;
            }
            if (preg_match('/^Sitemap:\s*(https?:\/\/\S+)$/i', $line, $match) === 1
                && self::same_origin($match[1])) {
                continue;
            }
            return self::error('robots_directive');
        }
        return trim($text);
    }

    /** Exact request URL to confirmed canonical URL. No parameter-wide rewrite. */
    private static function validate_query_map(string $text)
    {
        if (strlen($text) > 16384) {
            return self::error('query_map_size');
        }
        $map = array();
        foreach (preg_split('/\r?\n/', trim($text)) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $parts = explode(' => ', trim($line));
            if (count($parts) !== 2 || !self::same_origin($parts[0]) || !self::same_origin($parts[1])
                || !str_contains($parts[0], '?') || isset($map[$parts[0]]) || count($map) >= 100) {
                return self::error('query_map');
            }
            $map[$parts[0]] = $parts[1];
        }
        return $map;
    }

    public static function sitemap_post_types(array $types): array
    {
        foreach ($types as $name => $_) {
            $policy = self::policy_for('post_type', (string) $name);
            if ($policy['index'] === 'noindex' || $policy['canonical_mode'] === 'none') {
                unset($types[$name]);
            }
        }
        return $types;
    }

    public static function sitemap_taxonomies(array $types): array
    {
        foreach ($types as $name => $_) {
            $policy = self::policy_for('taxonomy', (string) $name);
            if ($policy['index'] === 'noindex' || $policy['canonical_mode'] === 'none') {
                unset($types[$name]);
            }
        }
        return $types;
    }

    public static function sitemap_posts_query(array $args, string $post_type): array
    {
        global $wpdb;
        $table = Runevel_SEO_Metadata::tables()['records'];
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Sitemap eligibility combines current owned metadata with native publication/canonical state; a stale independent query cache can expose excluded URLs and core APIs do not model the custom policy table. */ $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT m.object_id,m.payload FROM %i m INNER JOIN %i p ON p.ID=m.object_id
             WHERE m.blog_id=%d AND m.object_kind='post' AND p.post_type=%s
             AND (m.payload LIKE %s OR m.payload LIKE %s)",
            $table, $wpdb->posts, get_current_blog_id(), $post_type, '%"indexing"%', '%"canonical"%'
        ), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($rows)) {
            status_header(503);
            nocache_headers();
            // Core adds the homepage or replaces an empty provider with 404; stop this unavailable sitemap response before that fallback.
            if (get_query_var('sitemap')) {
                wp_die(esc_html(Runevel_Copy::text('error.read_unavailable')), '', array('response' => 503));
            }
            $args['post__in'] = array(0);
            return $args;
        }
        $excluded = array();
        foreach ($rows as $row) {
            $id = (int) $row['object_id'];
            $post = get_post($id);
            if (!$post instanceof WP_Post || !self::sitemap_post_eligible($post)) {
                $excluded[] = $id;
            }
        }
        // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Core sitemap eligibility must exclude the current site/type-wide policy IDs before pagination; skipping URLs afterwards would break native page windows and totals.
        $args['post__not_in'] = array_values(array_unique(array_merge(
            wp_parse_id_list($args['post__not_in'] ?? array()), $excluded, self::commerce_noindex_ids()
        )));
        $args['has_password'] = false;
        return $args;
    }

    /** Native commerce service pages have noindex independently of our metadata. */
    private static function commerce_noindex_ids(): array
    {
        $ids = array();
        if (function_exists('wc_get_page_id')
            && (has_filter('wp_robots', 'wc_page_no_robots') !== false
                || (!function_exists('wp_robots_no_robots') && has_action('wp_head', 'wc_page_noindex') !== false))) {
            foreach (array('cart', 'checkout', 'myaccount') as $page) {
                $ids[] = (int) wc_get_page_id($page);
            }
        }
        if (function_exists('edd_get_option') && has_action('wp_head', 'edd_checkout_meta_tags') !== false) {
            foreach (array('purchase_page', 'success_page', 'failure_page', 'purchase_history_page') as $page) {
                $ids[] = (int) edd_get_option($page);
            }
        }
        return array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
    }

    public static function sitemap_post_eligible(WP_Post $post): bool
    {
        return self::sitemap_post_data($post) !== null;
    }

    /** @return array{url:string,metadata:array}|null */
    public static function sitemap_post_data(WP_Post $post): ?array
    {
        $policy = self::policy_for('post', (string) $post->ID);
        if ($post->post_status !== 'publish' || $post->post_password !== ''
            || !(get_post_type_object($post->post_type)->public ?? false)
            || $policy['index'] === 'noindex' || $policy['canonical_mode'] === 'none') {
            return null;
        }
        if (in_array((int) $post->ID, self::commerce_noindex_ids(), true)
            || (function_exists('edd_get_option') && has_action('wp_head', 'edd_checkout_meta_tags') !== false
                && (has_block('edd/checkout', $post) || has_shortcode((string) $post->post_content, 'download_checkout')))) {
            return null;
        }
        $resolved = Runevel_SEO_Metadata::resolve('post', (string) $post->ID, include_preview: false, public_request: true);
        if (is_wp_error($resolved)) {
            return null;
        }
        $permalink = (string) get_permalink($post);
        $canonical = $policy['canonical_mode'] === 'self' ? $permalink
            : (string) ($resolved['canonical'] ?? '');
        return $canonical !== '' && self::same_origin($canonical)
            && untrailingslashit($canonical) === untrailingslashit($permalink)
            ? array('url' => $permalink, 'metadata' => $resolved) : null;
    }

    /** Preserve the Core short-circuit contract for lists and counts, including WordPress 6.6. */
    public static function unavailable_sitemap_terms($terms, WP_Term_Query $query)
    {
        if (($query->query_vars['runevel_sitemap_read_unavailable'] ?? false) !== true) { return $terms; }
        return ($query->query_vars['fields'] ?? '') === 'count' ? '0' : array();
    }

    public static function sitemap_terms_query(array $args, string $taxonomy): array
    {
        unset($args['runevel_sitemap_read_unavailable']);
        global $wpdb;
        $table = Runevel_SEO_Metadata::tables()['records'];
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Sitemap eligibility combines current owned metadata with native publication/canonical state; a stale independent query cache can expose excluded URLs and core APIs do not model the custom policy table. */ $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT object_id,payload FROM %i WHERE blog_id=%d AND object_kind='term'
             AND (payload LIKE %s OR payload LIKE %s)",
            $table, get_current_blog_id(), '%"indexing"%', '%"canonical"%'
        ), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($rows)) {
            status_header(503);
            nocache_headers();
            // Core adds the homepage or replaces an empty provider with 404; stop this unavailable sitemap response before that fallback.
            if (get_query_var('sitemap')) {
                wp_die(esc_html(Runevel_Copy::text('error.read_unavailable')), '', array('response' => 503));
            }
            $args['runevel_sitemap_read_unavailable'] = true;
            add_filter('terms_pre_query', array(__CLASS__, 'unavailable_sitemap_terms'), PHP_INT_MAX, 2);
            return $args;
        }
        $excluded = array();
        foreach ($rows as $row) {
            $term = get_term((int) $row['object_id']);
            if ($term instanceof WP_Term && $term->taxonomy === $taxonomy) {
                $policy = self::policy_for('term', (string) $term->term_id);
                $resolved = Runevel_SEO_Metadata::resolve('term', (string) $term->term_id, include_preview: false, public_request: true);
                $link = get_term_link($term);
                $canonical = $policy['canonical_mode'] === 'self' && !is_wp_error($link)
                    ? (string) $link : (string) (is_wp_error($resolved) ? '' : ($resolved['canonical'] ?? ''));
                if ($policy['index'] === 'noindex' || $policy['canonical_mode'] === 'none'
                    || is_wp_error($resolved) || is_wp_error($link) || !self::same_origin($canonical)
                    || untrailingslashit($canonical) !== untrailingslashit((string) $link)) {
                    $excluded[] = $term->term_id;
                }
            }
        }
        // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Native taxonomy sitemap pagination/counts require policy exclusions in the query; this taxonomy-wide list is stable across visited posts and preserves other plugins' exclusions.
        $args['exclude'] = array_values(array_unique(array_merge(
            wp_parse_id_list($args['exclude'] ?? array()), $excluded
        )));
        return $args;
    }
}
