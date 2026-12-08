<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Per-blog SEO output ownership. No output hook is installed in observe mode. */
final class Runevel_SEO_Owner
{
    public const OPTION = 'navira_seo_owner_map';
    public const GROUPS = array(
        'title', 'description', 'canonical', 'robots', 'social', 'schema',
        'sitemap', 'breadcrumbs', 'redirects',
    );

    /** @return array<string,mixed>|WP_Error */
    public static function read()
    {
        global $wpdb;
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $row = $wpdb->get_row($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s LIMIT 1",
            Runevel_Client_Options::name(self::OPTION)
        ), ARRAY_A);
        if ($wpdb->last_error !== '') {
            return new WP_Error('navira_seo_owner_read', Runevel_Copy::text('error.read_unavailable'), array('status' => 503));
        }
        if ($row === null) {
            return array(
                'schema' => 'navira.seo-owner-map.v1',
                'blog_id' => get_current_blog_id(),
                'version' => 0,
                'groups' => array(),
                '_raw' => null,
            );
        }
        $raw = $row['option_value'] ?? null;
        try {
            $tree = Runevel_Strict_Json::decode_object((string) $raw, 512);
            $map = json_decode((string) $raw, true);
        } catch (JsonException | InvalidArgumentException $exception) {
            $map = null;
        }
        if (!is_array($map)
            || (!($tree->groups ?? null) instanceof stdClass && ($tree->groups ?? null) !== array())
            || ($map['schema'] ?? null) !== 'navira.seo-owner-map.v1'
            || ($map['blog_id'] ?? null) !== get_current_blog_id()
            || !is_int($map['version'] ?? null)
            || $map['version'] < 1
            || !is_array($map['groups'] ?? null)
            || array_diff(array_keys($map['groups']), self::GROUPS) !== array()) {
            return new WP_Error('navira_seo_owner_state', Runevel_Copy::text('seo.state.conflict'), array('status' => 409));
        }
        foreach ($map['groups'] as $group => $entry) {
            if (!is_array($entry)
                || !in_array($entry['mode'] ?? null, array('observe', 'active'), true)
                || !is_int($entry['version'] ?? null)
                || $entry['version'] < 1) {
                return new WP_Error('navira_seo_owner_state', Runevel_Copy::text('seo.state.conflict'), array('status' => 409));
            }
        }
        $map['_raw'] = (string) $raw;
        return $map;
    }

    /** @return array<string,mixed>|WP_Error */
    public static function view()
    {
        $map = self::read();
        if (is_wp_error($map)) {
            return $map;
        }
        unset($map['_raw']);
        foreach (self::GROUPS as $group) {
            if (!isset($map['groups'][$group])) {
                $map['groups'][$group] = array('mode' => 'observe', 'version' => 0);
            }
            // Keep the saved choice intact and expose the effective mode in a conflict.
            if (($map['groups'][$group]['mode'] ?? '') === 'active'
                && self::ownership_conflict($group, self::hook_fingerprint($group)['callbacks'])) {
                $map['groups'][$group]['configured_mode'] = 'active';
                $map['groups'][$group]['mode'] = 'observe';
            }
        }
        return $map;
    }

    /** @return array<string,mixed>|WP_Error */
    public static function preview(string $group, string $target_mode)
    {
        if (!current_user_can('runevel_manage_settings')) {
            return new WP_Error('navira_seo_owner_forbidden', Runevel_Copy::text('error.forbidden'), array('status' => 403));
        }
        if (!in_array($group, self::GROUPS, true)
            || !in_array($target_mode, array('observe', 'active'), true)) {
            return new WP_Error('navira_seo_owner_input', Runevel_Copy::text('error.invalid_transition'), array('status' => 400));
        }
        $map = self::read();
        if (is_wp_error($map)) {
            return $map;
        }
        if ($group === 'sitemap' && $target_mode === 'active'
            && (string) get_option('blog_public', '1') !== '1') {
            return new WP_Error('navira_sitemap_private', Runevel_Copy::text('signal.meta_noindex'), array('status' => 409));
        }
        $observed = self::observe($group);
        if (is_wp_error($observed)) {
            return $observed;
        }
        if ($target_mode === 'active' && self::ownership_conflict($group, $observed['hooks']['callbacks'])) {
            return new WP_Error('navira_seo_owner_conflict', Runevel_Copy::text('seo.error.ownership'), array('status' => 409));
        }
        $current_mode = (string) ($map['groups'][$group]['mode'] ?? 'observe');
        if ($target_mode === $current_mode) {
            return new WP_Error('navira_seo_owner_unchanged', Runevel_Copy::text('error.invalid_transition'), array('status' => 400));
        }
        if ($target_mode === 'active' && $current_mode !== 'active'
            && !self::claimable($group, $observed)) {
            return new WP_Error('navira_seo_owner_conflict', Runevel_Copy::text('seo.error.ownership'), array('status' => 409));
        }
        $after = self::projected_outputs($group, $target_mode, $observed, $map['groups'][$group] ?? array());
        if (is_wp_error($after)) {
            return $after;
        }
        $token = bin2hex(random_bytes(24));
        $preview = array(
            'schema' => 'navira.seo-owner-preview.v1',
            'blog_id' => get_current_blog_id(),
            'actor_id' => get_current_user_id(),
            'group' => $group,
            'target_mode' => $target_mode,
            'current_mode' => $current_mode,
            'map_version' => $map['version'],
            'group_version' => (int) ($map['groups'][$group]['version'] ?? 0),
            'observed' => $observed,
            'current_owner' => $current_mode === 'active' ? 'navira' : self::observed_owner($group, $observed),
            'observation_digest' => self::observation_digest($observed),
            'outputs' => self::output_names($group),
            'diff' => array(
                'before' => array_map(static fn(array $row): array => array('url' => $row['url'], 'output' => $row['output']), $observed['samples']),
                'after' => $after,
            ),
        );
        $preview['impact'] = Runevel_Impact::existing('owner', $preview);
        if (is_wp_error($preview['impact'])) { return $preview['impact']; }
        if (!Runevel_Client_Options::set_transient('navira_seo_owner_' . $token, $preview, 10 * MINUTE_IN_SECONDS)) {
            return new WP_Error('navira_seo_owner_preview_store', Runevel_Copy::text('seo.state.conflict'), array('status' => 409));
        }
        $preview['token'] = $token;
        Runevel_Impact::remember($preview['impact'], array('operation' => 'owner', 'token' => $token, 'preview' => $preview));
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

    private static function preview_payload(array $value): bool
    {
        if (array_diff(array('group', 'target_mode', 'current_mode', 'map_version', 'group_version', 'observed',
                'current_owner', 'observation_digest', 'outputs', 'diff', 'impact'), array_keys($value))
            || !self::preview_value($value) || !in_array($value['group'], self::GROUPS, true)
            || !in_array($value['target_mode'], array('observe', 'active'), true)
            || !in_array($value['current_mode'], array('observe', 'active'), true)
            || !is_int($value['map_version']) || $value['map_version'] < 0
            || !is_int($value['group_version']) || $value['group_version'] < 0
            || !is_string($value['current_owner']) || !is_array($value['observed']) || !is_array($value['impact'])
            || !is_string($value['observation_digest']) || preg_match('/^[a-f0-9]{64}$/D', $value['observation_digest']) !== 1
            || $value['outputs'] !== self::output_names($value['group']) || !is_array($value['diff'])) { return false; }
        foreach (array('before', 'after') as $side) {
            if (!is_array($value['diff'][$side] ?? null) || !array_is_list($value['diff'][$side])) { return false; }
            foreach ($value['diff'][$side] as $row) {
                if (!is_array($row) || !is_string($row['url'] ?? null) || !is_array($row['output'] ?? null)) { return false; }
                foreach ($row['output'] as $output) { if (!is_string($output)) { return false; } }
            }
        }
        return true;
    }

    /** @return array<string,mixed>|WP_Error */
    public static function pending_preview(string $token)
    {
        if (!current_user_can('runevel_manage_settings')) {
            return new WP_Error('navira_seo_owner_forbidden', Runevel_Copy::text('error.forbidden'), array('status' => 403));
        }
        if (preg_match('/^[a-f0-9]{48}$/D', $token) !== 1) {
            return new WP_Error('navira_seo_owner_token', Runevel_Copy::text('seo.state.conflict'), array('status' => 409));
        }
        $preview = Runevel_Client_Options::get_transient('navira_seo_owner_' . $token);
        if (!is_array($preview)
            || ($preview['schema'] ?? null) !== 'navira.seo-owner-preview.v1'
            || ($preview['actor_id'] ?? null) !== get_current_user_id()
            || ($preview['blog_id'] ?? null) !== get_current_blog_id()
            || !in_array($preview['group'] ?? null, self::GROUPS, true)
            || !is_array($preview['diff']['before'] ?? null)
            || !is_array($preview['diff']['after'] ?? null) || !self::preview_payload($preview)) {
            return new WP_Error('navira_seo_owner_preview_stale', Runevel_Copy::text('seo.state.conflict'), array('status' => 409));
        }
        $preview['token'] = $token;
        return $preview;
    }

    /** @return array<string,mixed>|WP_Error */
    public static function confirm(string $token)
    {
        if (!current_user_can('runevel_manage_settings')) {
            return new WP_Error('navira_seo_owner_forbidden', Runevel_Copy::text('error.forbidden'), array('status' => 403));
        }
        if (preg_match('/^[a-f0-9]{48}$/D', $token) !== 1) {
            return new WP_Error('navira_seo_owner_token', Runevel_Copy::text('seo.state.conflict'), array('status' => 409));
        }
        $preview = Runevel_Client_Options::get_transient('navira_seo_owner_' . $token);
        if (!is_array($preview)
            || ($preview['schema'] ?? null) !== 'navira.seo-owner-preview.v1'
            || ($preview['actor_id'] ?? null) !== get_current_user_id()
            || ($preview['blog_id'] ?? null) !== get_current_blog_id() || !self::preview_payload($preview)) {
            return new WP_Error('navira_seo_owner_preview_stale', Runevel_Copy::text('seo.state.conflict'), array('status' => 409));
        }
        $group = (string) $preview['group'];
        $map = self::read();
        if (is_wp_error($map)) {
            return $map;
        }
        if ($map['version'] !== $preview['map_version']
            || (int) ($map['groups'][$group]['version'] ?? 0) !== $preview['group_version']
            || (string) ($map['groups'][$group]['mode'] ?? 'observe') !== $preview['current_mode']) {
            return new WP_Error('navira_seo_owner_version', Runevel_Copy::text('seo.state.conflict'), array('status' => 409));
        }
        if ($map['version'] === PHP_INT_MAX || $preview['group_version'] === PHP_INT_MAX) {
            return new WP_Error('navira_seo_owner_version_limit', Runevel_Copy::text('seo.state.conflict'), array('status' => 409));
        }
        $observed = self::observe($group);
        if (is_wp_error($observed)) {
            return $observed;
        }
        if (!hash_equals((string) $preview['observation_digest'], self::observation_digest($observed))) {
            return new WP_Error('navira_seo_owner_output_changed', Runevel_Copy::text('seo.state.conflict'), array('status' => 409));
        }
        if ($preview['target_mode'] === 'active'
            && $preview['current_mode'] !== 'active'
            && !self::claimable($group, $observed)) {
            return new WP_Error('navira_seo_owner_conflict', Runevel_Copy::text('seo.error.ownership'), array('status' => 409));
        }
        $projected = self::projected_outputs($group, (string) $preview['target_mode'], $observed,
            $map['groups'][$group] ?? array());
        if (is_wp_error($projected)) { return $projected; }
        if (!is_array($preview['diff']['after'] ?? null)
            || !hash_equals(self::digest($preview['diff']['after']), self::digest($projected))) {
            return new WP_Error('navira_seo_owner_output_changed', Runevel_Copy::text('seo.state.conflict'), array('status' => 409));
        }
        $next = $map;
        unset($next['_raw']);
        $next['version'] = $map['version'] + 1;
        $next['groups'][$group] = array(
            'mode' => $preview['target_mode'],
            'version' => (int) $preview['group_version'] + 1,
            'approved_by' => get_current_user_id(),
            'approved_at' => gmdate('c'),
            'before_mode' => $preview['current_mode'],
            'before_observation_digest' => $preview['observation_digest'],
            'preimage_outputs' => $preview['current_mode'] === 'observe'
                ? $preview['diff']['before']
                : ($map['groups'][$group]['preimage_outputs'] ?? array()),
        );
        global $wpdb;
        if (!Runevel_Database::autocommit_enabled() || !Runevel_Database::begin_transaction()) { return Runevel_Impact::error('stale'); }
        $committed = false;
        try {
            $impact = Runevel_Impact::validate_existing('owner', $preview, true);
            if (is_wp_error($impact)) { return $impact; }
            $fresh = self::read();
            if (is_wp_error($fresh) || $fresh['_raw'] !== $map['_raw']) { return Runevel_Impact::error('stale'); }
            if ($group === 'redirects' && $preview['current_mode'] === 'active' && $preview['target_mode'] !== 'active') {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock actual ownership until its Apache gate is closed and the new owner commits. */ $locked = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE", Runevel_Client_Options::name(self::OPTION)));
                if ($locked !== $map['_raw']) { return Runevel_Impact::error('stale'); }
                $stopped = Runevel_Redirect_Apache::disarm();
                if (is_wp_error($stopped)) { return $stopped; }
            }
            $written = self::write_cas($map, $next);
            if (is_wp_error($written)) { return $written; }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if ($wpdb->query('COMMIT') === false) { return Runevel_Impact::error('stale'); }
            $committed = true;
        } finally {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if (!$committed) { $wpdb->query('ROLLBACK'); }
            wp_cache_delete(Runevel_Client_Options::name(self::OPTION), 'options'); wp_cache_delete('alloptions', 'options');
        }
        Runevel_Client_Options::delete_transient('navira_seo_owner_' . $token);
        Runevel_SEO_Metadata::page_cache_site_changed();
        Runevel_Impact::record_applied('owner',$token,$preview['impact'],array('version'=>$next['version']));
        return self::view();
    }

    /** @param array<string,mixed> $old @param array<string,mixed> $next */
    private static function write_cas(array $old, array $next)
    {
        global $wpdb;
        $encoded = wp_json_encode($next, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            return new WP_Error('navira_seo_owner_encode', Runevel_Copy::text('seo.state.conflict'), array('status' => 409));
        }
        if ($old['_raw'] === null) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $count = $wpdb->query($wpdb->prepare(
                "INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,%s)",
                Runevel_Client_Options::name(self::OPTION), $encoded, 'off'
            ));
        } else {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $count = $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND option_value=%s",
                $encoded, Runevel_Client_Options::name(self::OPTION), $old['_raw']
            ));
        }
        if ($count !== 1) {
            return new WP_Error('navira_seo_owner_cas', Runevel_Copy::text('seo.state.conflict'), array('status' => 409));
        }
        wp_cache_delete(Runevel_Client_Options::name(self::OPTION), 'options');
        wp_cache_delete('notoptions', 'options');
        return true;
    }

    /** @return array<string,mixed>|WP_Error */
    private static function observe(string $group)
    {
        $urls = array(home_url('/') => 0);
        $posts = get_posts(array('post_type' => 'any', 'post_status' => 'publish', 'numberposts' => 1, 'orderby' => 'ID', 'order' => 'ASC'));
        if ($posts !== array() && $posts[0] instanceof WP_Post) {
            $urls[(string) get_permalink($posts[0])] = (int) $posts[0]->ID;
        }
        $sitemap_url = '';
        if ($group === 'sitemap') {
            $sitemap_url = function_exists('get_sitemap_url') ? (string) get_sitemap_url('index') : '';
            if ($sitemap_url === '') {
                return new WP_Error('navira_seo_owner_sitemap_url', Runevel_Copy::text('seo.state.conflict'), array('status' => 409));
            }
            $urls[$sitemap_url] = 0;
        }
        $samples = array();
        foreach ($urls as $url => $object_id) {
            if (!self::same_origin((string) $url)) {
                return new WP_Error('navira_seo_owner_origin', Runevel_Copy::text('seo.error.ownership'), array('status' => 409));
            }
            $response = wp_remote_get($url, array(
                'timeout' => 8,
                'redirection' => 0,
                'cookies' => array(),
                'headers' => array('Cache-Control' => 'no-cache'),
                'user-agent' => 'Runevel owner observation',
                'limit_response_size' => 4 * 1024 * 1024,
            ));
            if (is_wp_error($response)) {
                return new WP_Error('navira_seo_owner_http', Runevel_Copy::text('seo.state.conflict'), array('status' => 409));
            }
            $status = (int) wp_remote_retrieve_response_code($response);
            if ($status !== 200) {
                return new WP_Error('navira_seo_owner_http_status', Runevel_Copy::text('seo.state.conflict'), array('status' => 409));
            }
            $body = (string) wp_remote_retrieve_body($response);
            if (strlen($body) >= 4 * 1024 * 1024) {
                return new WP_Error('navira_seo_owner_http_truncated', Runevel_Copy::text('seo.state.conflict'), array('status' => 409));
            }
            $headers = array(
                'location' => (string) wp_remote_retrieve_header($response, 'location'),
                'x-robots-tag' => (string) wp_remote_retrieve_header($response, 'x-robots-tag'),
                'content-type' => (string) wp_remote_retrieve_header($response, 'content-type'),
            );
            $head = '';
            if (preg_match('/<head\b[^>]*>(.*?)<\/head>/is', $body, $match) === 1) {
                $head = $match[1];
            }
            $document_title = preg_match('/<title\b[^>]*>(.*?)<\/title>/is', $head, $title_match) === 1
                ? html_entity_decode(wp_strip_all_tags($title_match[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
            $sample = array(
                'url' => $url,
                'object_id' => $object_id,
                'status' => $status,
                'head_present' => $head !== '',
                'document_title' => $document_title,
                'head_sha256' => hash('sha256', $head),
                'body_sha256' => hash('sha256', $body),
                'headers_sha256' => self::digest($headers),
                'output' => $group === 'sitemap' && $url !== $sitemap_url
                    ? array() : self::extract_output($group, $head, $body, $headers),
            );
            if ($group === 'breadcrumbs') {
                $sample['body_comparison_sha256'] = self::breadcrumb_body_hash($body);
            }
            $samples[] = $sample;
        }
        return array('group' => $group, 'samples' => $samples, 'hooks' => self::hook_fingerprint($group));
    }

    private static function same_origin(string $url): bool
    {
        $target = wp_parse_url($url);
        $home = wp_parse_url(home_url('/'));
        return is_array($target) && is_array($home)
            && strtolower((string) ($target['scheme'] ?? '')) === strtolower((string) ($home['scheme'] ?? ''))
            && strtolower((string) ($target['host'] ?? '')) === strtolower((string) ($home['host'] ?? ''))
            && (int) ($target['port'] ?? 0) === (int) ($home['port'] ?? 0)
            && !isset($target['user']) && !isset($target['pass']);
    }

    /** The runtime writer uses the same detector as the preview. */
    public static function has_output(string $group, string $html): bool
    {
        return self::extract_output($group, $html, $html, array()) !== array();
    }

    /** @return array<int,string> */
    private static function extract_output(string $group, string $head, string $body, array $headers): array
    {
        if ($group === 'sitemap') {
            return preg_match('/<\?xml|<sitemapindex|<urlset/is', $body) === 1
                ? array($body) : array();
        }
        if ($group === 'redirects') {
            return array_values(array_filter(array_map('strval', array(
                $headers['location'] ?? null, $headers['Location'] ?? null,
            ))));
        }
        if ($group === 'title') {
            preg_match_all('/<title\b[^>]*>.*?<\/title>/is', $head, $matches);
            return $matches[0] ?? array();
        }
        if ($group === 'breadcrumbs') {
            preg_match_all('/<nav\b[^>]*breadcrumb[^>]*>.*?<\/nav>/is', $body, $matches);
            return $matches[0] ?? array();
        }
        $html = $body !== '' ? $body : $head;
        $values = array();
        if ($group === 'schema') {
            preg_match_all('~<script\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>.*?</script\s*>~is', $html, $scripts);
            foreach ($scripts[0] ?? array() as $script) {
                preg_match('~^<script\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>~is', $script, $opening);
                if (in_array('application/ld+json', self::attribute_values($opening[0] ?? '', 'type'), true)) {
                    $values[] = $script;
                }
            }
            return $values;
        }
        $element = $group === 'canonical' ? 'link' : 'meta';
        preg_match_all('~<' . $element . '\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>~is', $html, $tags);
        foreach ($tags[0] ?? array() as $tag) {
            $names = self::attribute_values($tag, 'name');
            $properties = self::attribute_values($tag, 'property');
            $rels = self::attribute_values($tag, 'rel');
            $matched = ($group === 'description' && in_array('description', $names, true))
                || ($group === 'robots' && in_array('robots', $names, true))
                || ($group === 'canonical' && in_array('canonical', $rels, true));
            if ($group === 'social') {
                foreach (array_merge($names, $properties) as $value) {
                    if (str_starts_with($value, 'og:') || str_starts_with($value, 'twitter:')) {
                        $matched = true;
                    }
                }
            }
            if ($matched) {
                $values[] = $tag;
            }
        }
        if ($group === 'robots') {
            foreach (array('x-robots-tag', 'X-Robots-Tag') as $key) {
                if (isset($headers[$key]) && trim((string) $headers[$key]) !== '') {
                    $values[] = 'header:' . (string) $headers[$key];
                }
            }
        }
        return $values;
    }

    /** @return array<int,string> */
    private static function attribute_values(string $tag, string $name): array
    {
        preg_match_all('~\s([A-Za-z_:][A-Za-z0-9_:.-]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+))~', $tag, $attributes, PREG_SET_ORDER);
        $values = array();
        foreach ($attributes as $attribute) {
            if (strtolower($attribute[1]) !== $name) {
                continue;
            }
            $value = $attribute[2] !== '' ? $attribute[2]
                : (($attribute[3] ?? '') !== '' ? $attribute[3] : ($attribute[4] ?? ''));
            $values[] = strtolower(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        return $values;
    }

    /** @return array<string,mixed> */
    private static function hook_fingerprint(string $group): array
    {
        global $wp_filter;
        $hooks = array(
            'title' => array('pre_get_document_title', 'document_title_parts', 'wp_head'),
            'description' => array('wp_head'),
            'canonical' => array('get_canonical_url', 'wp_head'),
            'robots' => array('wp_robots', 'wp_head'),
            'social' => array('wp_head'),
            'schema' => array('wp_head', 'wp_footer'),
            'sitemap' => array('wp_sitemaps_enabled', 'template_redirect'),
            'breadcrumbs' => array('the_content', 'wp_head'),
            'redirects' => array('template_redirect'),
        );
        $actual = array();
        foreach ($hooks[$group] ?? array() as $hook) {
            $callbacks = $wp_filter[$hook]->callbacks ?? array();
            foreach ($callbacks as $priority => $bucket) {
                foreach ($bucket as $entry) {
                    $callback = $entry['function'];
                    if (is_string($callback)) {
                        $name = $callback;
                    } elseif (is_array($callback)) {
                        $name = (is_object($callback[0]) ? get_class($callback[0]) : (string) $callback[0]) . '::' . $callback[1];
                    } elseif ($callback instanceof Closure) {
                        $reflection = new ReflectionFunction($callback);
                        $name = 'closure@' . $reflection->getFileName() . ':' . $reflection->getStartLine();
                    } else {
                        $name = get_debug_type($callback);
                    }
                    $actual[] = $hook . ':' . $priority . ':' . $name;
                }
            }
        }
        sort($actual, SORT_STRING);
        return array('callbacks' => $actual, 'digest' => self::digest($actual));
    }

    /** Known providers keep their output on streaming requests. Other conflicts are checked against observed HTML before approval. */
    public static function streaming_head_conflict(): bool
    {
        return defined('WPSEO_VERSION') || defined('RANK_MATH_VERSION')
            || defined('AIOSEO_VERSION') || defined('SEOPRESS_VERSION');
    }

    /** @param array<int,string> $callbacks */
    private static function ownership_conflict(string $group, array $callbacks): bool
    {
        if (self::foreign_core_head($group, $callbacks)) {
            return true;
        }
        $streaming = !function_exists('wp_start_template_enhancement_output_buffer')
            || (did_action('wp_head') && !did_action('wp_template_enhancement_output_buffer_started'));
        return $streaming && in_array($group, array('canonical', 'description', 'social', 'schema'), true)
            && self::streaming_head_conflict();
    }

    /** @param array<int,string> $callbacks */
    private static function foreign_core_head(string $group, array $callbacks): bool
    {
        $native_head = 'AIOSEO\\Plugin\\Common\\Main\\Head';
        if (!in_array($group, array('title', 'canonical', 'robots'), true)
            || !class_exists($native_head, false)) {
            return false;
        }
        foreach ($callbacks as $callback) {
            if (!str_starts_with($callback, 'wp_head:')) { continue; }
            $parts = explode(':', $callback, 3);
            $writer = explode('::', $parts[2] ?? '', 2);
            if (($writer[1] ?? '') === 'wpHead' && class_exists($writer[0], false)
                && is_a($writer[0], $native_head, true)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string,mixed> $observed */
    private static function claimable(string $group, array $observed): bool
    {
        $callbacks = $observed['hooks']['callbacks'];
        if (self::ownership_conflict($group, $callbacks)) { return false; }
        if ($group === 'schema' && class_exists('Runevel_Commerce_Schema', false)
            && Runevel_Commerce_Schema::claimable($observed)) { return true; }
        $filter_hooks = array(
            'title' => array('pre_get_document_title', 'document_title_parts'),
            'canonical' => array('get_canonical_url'),
            'robots' => array('wp_robots'),
            'sitemap' => array('wp_sitemaps_enabled'),
        );
        $core_robots = array(
            'wp_robots_noindex', 'wp_robots_noindex_search',
            'wp_robots_noindex_embeds', 'wp_robots_noindex_paged',
            'wp_robots_max_image_preview_large', 'wp_robots_sensitive_page',
        );
        foreach ($callbacks as $callback) {
            foreach ($filter_hooks[$group] ?? array() as $hook) {
                if (!str_starts_with($callback, $hook . ':')) {
                    continue;
                }
                $parts = explode(':', $callback, 3);
                $name = $parts[2] ?? '';
                if (!str_starts_with($name, 'Runevel_SEO_Owner::')
                    // WooCommerce labels its account endpoints; it does not own ordinary page metadata.
                    && !($group === 'title' && $hook === 'document_title_parts'
                        && $name === 'wc_page_endpoint_document_title_parts'
                        && class_exists('WooCommerce', false)
                        && function_exists('wc_page_endpoint_document_title_parts'))
                    // WooCommerce's native order-confirmation template only labels its active endpoint.
                    && !($group === 'title' && $hook === 'pre_get_document_title'
                        && $name === 'Automattic\\WooCommerce\\Blocks\\Templates\\OrderConfirmationTemplate::page_template_title'
                        && class_exists('Automattic\\WooCommerce\\Blocks\\Templates\\OrderConfirmationTemplate', false)
                        && method_exists('Automattic\\WooCommerce\\Blocks\\Templates\\OrderConfirmationTemplate', 'page_template_title'))
                    // WPML localizes Core's canonical value while Core remains the sole emitter.
                    && !($group === 'canonical' && $hook === 'get_canonical_url'
                        && $name === 'WPML_URL_Filters::get_canonical_url_filter'
                        && defined('ICL_SITEPRESS_VERSION')
                        && class_exists('WPML_URL_Filters', false))
                    && !($hook === 'wp_robots' && in_array($name, $core_robots, true))) {
                    return false;
                }
            }
        }
        foreach ($observed['samples'] as $sample) {
            $output = $sample['output'];
            if ($group !== 'sitemap' && !$sample['head_present']) {
                return false;
            }
            $required_core = array(
                'title' => '_wp_render_title_tag',
                'canonical' => 'rel_canonical',
                'robots' => 'wp_robots',
            );
            if ($output !== array() && isset($required_core[$group])
                && !self::has_head_callback($callbacks, $required_core[$group])) {
                return false;
            }
            if (in_array($group, array('description', 'social', 'schema', 'breadcrumbs', 'redirects'), true)
                && $output !== array()) {
                return false;
            }
            if (in_array($group, array('title', 'canonical', 'robots'), true) && count($output) > 1) {
                return false;
            }
        }
        if ($group === 'sitemap') {
            $last = end($observed['samples']);
            return count($observed['samples']) >= 2
                && is_array($last)
                && $last['url'] === (string) get_sitemap_url('index')
                && $last['output'] !== array();
        }
        return true;
    }

    /** @param array<int,string> $callbacks */
    private static function has_head_callback(array $callbacks, string $name): bool
    {
        foreach ($callbacks as $callback) {
            if (preg_match('/^wp_head:-?[0-9]+:' . preg_quote($name, '/') . '$/D', $callback) === 1) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string,mixed> $observed */
    private static function observed_owner(string $group, array $observed): string
    {
        if (!self::claimable($group, $observed)) {
            return 'other_or_unknown';
        }
        foreach ($observed['samples'] as $sample) {
            if ($sample['output'] !== array()) {
                return in_array($group, array('title', 'canonical', 'robots', 'sitemap'), true)
                    ? 'wordpress_core' : 'other_or_unknown';
            }
        }
        return 'none';
    }

    /** @param array<string,mixed> $observed @param array<string,mixed> $entry
     * @return array<int,array<string,mixed>>|WP_Error
     */
    private static function projected_outputs(string $group, string $target_mode, array $observed, array $entry)
    {
        if ($target_mode === 'observe') {
            $preimage = $entry['preimage_outputs'] ?? null;
            $urls_match = is_array($preimage) && count($preimage) === count($observed['samples']);
            if ($urls_match) {
                foreach ($preimage as $index => $row) {
                    if (($row['url'] ?? null) !== $observed['samples'][$index]['url']) {
                        $urls_match = false;
                        break;
                    }
                }
            }
            return $urls_match
                ? $preimage
                : new WP_Error('navira_seo_owner_preimage', Runevel_Copy::text('seo.state.conflict'), array('status' => 409));
        }
        $after = array();
        foreach ($observed['samples'] as $sample) {
            $url = (string) $sample['url'];
            $object_id = (int) $sample['object_id'];
            $output = $sample['output'];
            $title = (string) $sample['document_title'];
            $metadata = null;
            if (in_array($group, array('title', 'description', 'social'), true)) {
                $metadata = Runevel_SEO_Metadata::resolve($object_id > 0 ? 'post' : 'site',
                    $object_id > 0 ? (string) $object_id : '0', include_preview: false, public_request: true);
                if (is_wp_error($metadata)) { return $metadata; }
            }
            if ($group === 'title') {
                $title = (string) $metadata['title'];
                $output = array('<title>' . esc_html(str_replace('&', '&amp;', (string) ($title))) . '</title>');
            } elseif ($group === 'description') {
                $description = (string) $metadata['description'];
                $output = $description === '' ? array()
                    : array('<meta name="description" content="' . esc_attr(str_replace('&', '&amp;', (string) ($description))) . '">');
            } elseif ($group === 'sitemap' && $url === (string) get_sitemap_url('index')) {
                $xml = Runevel_SEO_Sitemap::preview_index();
                if (is_wp_error($xml)) { return $xml; }
                $output = array($xml);
            } elseif ($group === 'social' || $group === 'schema') {
                if ($title === '') {
                    return new WP_Error('navira_seo_owner_title_unknown', Runevel_Copy::text('seo.state.conflict'), array('status' => 409));
                }
                if ($group === 'social') {
                    $policy = Runevel_SEO_Indexing::policy_for($object_id > 0 ? 'post' : 'site',
                        $object_id > 0 ? (string) $object_id : '0');
                    $social_url = in_array($policy['canonical_mode'], array('self', 'none'), true)
                        ? $url : (string) ($metadata['canonical'] ?? $url);
                    $output = Runevel_SEO_Output::social_tags($object_id, $metadata, $social_url, $title);
                } else {
                    $json = Runevel_SEO_Output::schema_json($object_id, $url, $title);
                    $output = $json === null ? array()
                        : array('<script type="application/ld+json">' . $json . '</script>');
                }
            }
            $after[] = array('url' => $url, 'output' => $output);
        }
        return $after;
    }

    /** @return array<int,string> */
    private static function output_names(string $group): array
    {
        return array(
            'title' => array('HTML title'),
            'description' => array('meta description'),
            'canonical' => array('link rel=canonical'),
            'robots' => array('meta robots', 'X-Robots-Tag'),
            'social' => array('Open Graph', 'X cards'),
            'schema' => array('application/ld+json'),
            'sitemap' => array('XML sitemap'),
            'breadcrumbs' => array('breadcrumb HTML', 'BreadcrumbList'),
            'redirects' => array('HTTP status', 'Location'),
        )[$group] ?? array();
    }

    /** @param mixed $value */
    private static function digest($value): string
    {
        return hash('sha256', (string) wp_json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** @param array<string,mixed> $observed */
    /** Compare the rendered body without the native cache's volatile footer. */
    private static function breadcrumb_body_hash(string $body): string
    {
        if (function_exists('get_supercache_dir')) {
            $body = preg_replace('~\r?\n<!-- Dynamic page generated in [0-9]+(?:\.[0-9]+)? seconds\. -->\r?\n<!-- Cached page generated by WP-Super-Cache on [0-9]{4}(?:-[0-9]{2}){2} [0-9]{2}(?::[0-9]{2}){2} -->(?=(?:\r?\n)*(?:<!-- super cache -->(?:\r?\n)*)?\z)~D', '', $body) ?? $body;
        }
        return hash('sha256', $body);
    }

    private static function observation_digest(array $observed): string
    {
        $group = (string) ($observed['group'] ?? '');
        $relevant = array();
        foreach ($observed['samples'] as $sample) {
            $relevant[] = array(
                'url' => $sample['url'],
                'status' => $sample['status'],
                'head_present' => $sample['head_present'],
                'document_title' => $sample['document_title'],
                'output' => $sample['output'],
                'headers_sha256' => $sample['headers_sha256'],
                'body_sha256' => $group === 'breadcrumbs'
                    ? ($sample['body_comparison_sha256'] ?? $sample['body_sha256'])
                    : (($group === 'sitemap' && $sample['url'] === (string) get_sitemap_url('index'))
                        ? $sample['body_sha256'] : null),
            );
        }
        return self::digest(array('samples' => $relevant, 'hooks' => $observed['hooks']['digest']));
    }
}
