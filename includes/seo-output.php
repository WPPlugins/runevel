<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** SEO hooks are absent until an individual output group is approved. */
final class Runevel_SEO_Output
{
    /** @var array<string,bool> */
    private static array $active = array();
    private static bool $scope_hook_registered = false;
    private const DOCUMENT_LIMIT = 4 * 1024 * 1024;
    private static bool $document_buffer_started = false;
    private static array $prepared_head = array();

    public static function register(): void
    {
        if (!self::$scope_hook_registered) {
            add_action('switch_blog', array(__CLASS__, 'register'), -1000, 0);
            self::$scope_hook_registered = true;
        }
        self::$prepared_head = array();
        // A request or job can switch sites. Only our callbacks may be replaced.
        foreach (array(
            array('pre_get_document_title', array(__CLASS__, 'title'), 9999),
            array('get_canonical_url', array(__CLASS__, 'canonical'), 9999),
            array('wp_robots', array(__CLASS__, 'robots'), 9999),
            array('robots_txt', array('Runevel_SEO_Indexing', 'render_robots'), 9999),
            array('wp_sitemaps_enabled', array(__CLASS__, 'sitemaps_enabled'), 9999),
            array('wp_sitemaps_post_types', array('Runevel_SEO_Indexing', 'sitemap_post_types'), 9999),
            array('wp_sitemaps_taxonomies', array('Runevel_SEO_Indexing', 'sitemap_taxonomies'), 9999),
            array('wp_sitemaps_posts_query_args', array('Runevel_SEO_Indexing', 'sitemap_posts_query'), 9999),
            array('wp_sitemaps_taxonomies_query_args', array('Runevel_SEO_Indexing', 'sitemap_terms_query'), 9999),
            array('template_include', array(__CLASS__, 'prepare_template'), PHP_INT_MAX),
            array('wp_template_enhancement_output_buffer_started', array(__CLASS__, 'buffer_started'), 10),
            array('wp_template_enhancement_output_buffer', array(__CLASS__, 'enhance_document'), PHP_INT_MAX),
            array('wp_head', array(__CLASS__, 'render_head'), PHP_INT_MAX),
            array('amp_post_template_head', array(__CLASS__, 'render_amp_reader_head'), PHP_INT_MAX),
            array('amp_post_template_data', array(__CLASS__, 'amp_reader_data'), 9999),
            array('template_redirect', array('Runevel_Redirect_Runtime', 'route'), -1000),
            array('shutdown', array('Runevel_Redirect_Runtime', 'log_missing'), PHP_INT_MAX),
            array('pre_post_update', array('Runevel_Redirect_Runtime', 'before_post_update'), 10),
            array('post_updated', array('Runevel_Redirect_Runtime', 'after_post_update'), 20),
        ) as $hook) { remove_filter($hook[0], $hook[1], $hook[2]); }
        global $shortcode_tags;
        foreach (array('runevel_breadcrumbs', 'navira_breadcrumbs') as $shortcode) {
            if (($shortcode_tags[$shortcode] ?? null) === array(__CLASS__, 'breadcrumbs')) {
                remove_shortcode($shortcode);
            }
        }
        self::$active = array_fill_keys(Runevel_SEO_Owner::GROUPS, false);
        // New multisite sites are switched to before their tables are created.
        // Test this exact site without switching recursively, and require the
        // options table too: a partially created posts table is insufficient.
        if (is_multisite()) {
            global $wpdb;
            if (!wp_is_site_initialized(get_current_blog_id())
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ || $wpdb->get_var($wpdb->prepare(
                    'SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->options)
                )) !== $wpdb->options) {
                return;
            }
        }
        $map = Runevel_SEO_Owner::view();
        if (is_wp_error($map)) {
            return;
        }
        foreach (Runevel_SEO_Owner::GROUPS as $group) {
            self::$active[$group] = ($map['groups'][$group]['mode'] ?? 'observe') === 'active';
        }
        if (!in_array(true, self::$active, true)) {
            return;
        }
        if (self::$active['title']) {
            add_filter('pre_get_document_title', array(__CLASS__, 'title'), 9999);
        }
        if (self::$active['canonical']) {
            add_filter('get_canonical_url', array(__CLASS__, 'canonical'), 9999, 2);
        }
        if (self::$active['robots']) {
            add_filter('wp_robots', array(__CLASS__, 'robots'), 9999);
            add_filter('robots_txt', array('Runevel_SEO_Indexing', 'render_robots'), 9999, 2);
        }
        if (self::$active['sitemap']) {
            add_filter('wp_sitemaps_enabled', array(__CLASS__, 'sitemaps_enabled'), 9999);
            add_filter('wp_sitemaps_post_types', array('Runevel_SEO_Indexing', 'sitemap_post_types'), 9999);
            add_filter('wp_sitemaps_taxonomies', array('Runevel_SEO_Indexing', 'sitemap_taxonomies'), 9999);
            add_filter('wp_sitemaps_posts_query_args', array('Runevel_SEO_Indexing', 'sitemap_posts_query'), 9999, 2);
            add_filter('wp_sitemaps_taxonomies_query_args', array('Runevel_SEO_Indexing', 'sitemap_terms_query'), 9999, 2);
        }
        if (self::$active['breadcrumbs']) {
            add_shortcode('runevel_breadcrumbs', array(__CLASS__, 'breadcrumbs'));
            add_shortcode('navira_breadcrumbs', array(__CLASS__, 'breadcrumbs'));
        }
        if (self::$active['redirects']) {
            Runevel_Redirect_Runtime::register();
        }
        if (self::$active['description'] || self::$active['social'] || self::$active['schema']
            || self::$active['canonical'] || (self::$active['robots'] && class_exists('Runevel_News_Sitemap', false))) {
            add_action('wp_head', array(__CLASS__, 'render_head'), PHP_INT_MAX);
            if (defined('AMP__VERSION')) {
                add_action('amp_post_template_head', array(__CLASS__, 'render_amp_reader_head'), PHP_INT_MAX);
                if (self::$active['canonical']) {
                    add_filter('amp_post_template_data', array(__CLASS__, 'amp_reader_data'), 9999, 2);
                }
            }
            if (function_exists('wp_start_template_enhancement_output_buffer')) {
                add_filter('template_include', array(__CLASS__, 'prepare_template'), PHP_INT_MAX);
            }
        }
    }

    /** Core remains the one title emitter; Navira owns its value only after approval. */
    public static function title(string $title): string
    {
        if (self::native_commerce_title()) {
            return $title;
        }
        $metadata = self::current_metadata();
        if (is_array($metadata) && $metadata['title'] !== '') {
            $resolved = (string) $metadata['title'];
            if (class_exists('Runevel_SEO_Title_Trial', false)) {
                $resolved = Runevel_SEO_Title_Trial::public_title($resolved);
            }
            // Core emits the short-circuit title directly; escape owned text at this boundary.
            return esc_html(str_replace('&', '&amp;', $resolved));
        }
        if ($title !== '') {
            return $title;
        }
        if (is_singular()) {
            $post = get_queried_object();
            if ($post instanceof WP_Post) {
                return esc_html(get_the_title($post) . ' | ' . get_bloginfo('name'));
            }
        }
        return esc_html(get_bloginfo('name'));
    }

    /** Preserve a native account-endpoint label until an explicit title template is chosen. */
    private static function native_commerce_title(): bool
    {
        if (!class_exists('WooCommerce', false) || !function_exists('is_wc_endpoint_url')
            || is_admin() || !is_main_query() || !is_page() || !is_wc_endpoint_url()) {
            return false;
        }
        $post = get_queried_object();
        if (!$post instanceof WP_Post) {
            return false;
        }
        foreach (array(array('post', (string) $post->ID), array('post_type', $post->post_type), array('site', '0')) as $key) {
            $row = Runevel_SEO_Metadata::read($key[0], $key[1]);
            if (is_wp_error($row)) {
                return true;
            }
            $template = $row['payload']['title_template'] ?? null;
            if (is_string($template) && $template !== '') {
                return false;
            }
        }
        return true;
    }

    /** Core remains the one canonical emitter; no second link is appended. */
    public static function canonical(string $url, $post): string
    {
        // Core calls this filter before our streaming head renderer.
        if (!self::$document_buffer_started && Runevel_SEO_Owner::streaming_head_conflict()) {
            return $url;
        }
        $metadata = self::current_metadata();
        if ($post instanceof WP_Post && is_array($metadata) && defined('ICL_SITEPRESS_VERSION')
            && class_exists('WPML_URL_Filters', false)) {
            $configured = false;
            foreach (array(array('post', (string) $post->ID), array('post_type', $post->post_type), array('site', '0')) as $key) {
                $row = Runevel_SEO_Metadata::read($key[0], $key[1]);
                if (is_wp_error($row)) {
                    $metadata = null;
                    break;
                }
                if (is_string($row['payload']['canonical'] ?? null) && $row['payload']['canonical'] !== '') {
                    $configured = true;
                    break;
                }
            }
            if (!$configured && is_array($metadata)) {
                $metadata['canonical'] = $url;
            }
        }
        return Runevel_SEO_Indexing::canonical($url, $metadata);
    }

    /** Core remains the one robots emitter; later policy controls use this hook. */
    public static function robots(array $directives): array
    {
        return Runevel_SEO_Indexing::robots($directives);
    }

    /** Core remains the one sitemap emitter until an approved replacement owns its route. */
    public static function sitemaps_enabled(bool $enabled): bool
    {
        return $enabled;
    }

    /** @param array<string,mixed> $attributes */
    public static function breadcrumbs(array $attributes = array()): string
    {
        return Runevel_Navigation_Output::breadcrumbs($attributes);
    }

    /** Only approved rules redirect; ownership alone never redirects a request. */
    public static function redirects(): void
    {
        Runevel_Redirect_Runtime::route();
    }

    private static function eligible_head(): bool
    {
        if (is_admin() || is_feed() || is_404() || is_embed()) { return false; }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- HTTP methods are matched against two exact literals and are never output or stored.
        if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', array('GET', 'HEAD'), true)) { return false; }
        foreach (headers_list() as $header) {
            if (stripos($header, 'Content-Type:') === 0) {
                return in_array(strtolower(trim(explode(';', substr($header, 13), 2)[0])),
                    array('text/html', 'application/xhtml+xml'), true);
            }
        }
        return true;
    }

    public static function prepare_template(string $template): string
    {
        if (self::eligible_head()) {
            add_action('wp_template_enhancement_output_buffer_started', array(__CLASS__, 'buffer_started'));
            add_filter('wp_template_enhancement_output_buffer', array(__CLASS__, 'enhance_document'), PHP_INT_MAX);
        }
        return $template;
    }

    public static function buffer_started(): void
    {
        self::$document_buffer_started = true;
    }

    public static function render_head(): void
    {
        self::render_owned_head(false);
    }

    public static function render_amp_reader_head(): void
    {
        // Legacy Reader omits wp_head. Its title, robots and canonical have separate native emitters.
        if (!did_action('wp_head')) { self::render_owned_head(true); }
    }

    public static function amp_reader_data(array $data, WP_Post $post): array
    {
        if (self::eligible_head() && (int) get_queried_object_id() === $post->ID) {
            $canonical = wp_get_canonical_url($post);
            if (is_string($canonical) && $canonical !== '') { $data['canonical_url'] = $canonical; }
        }
        return $data;
    }

    private static function render_owned_head(bool $amp_reader): void
    {
        if (!self::eligible_head() || self::$prepared_head !== array()) { return; }
        $metadata = self::current_metadata();
        $post_id = is_singular() ? (int) get_queried_object_id() : 0;
        $streaming = $amp_reader || !self::$document_buffer_started;
        $provider_conflict = $streaming && Runevel_SEO_Owner::streaming_head_conflict();
        $title = html_entity_decode(wp_strip_all_tags(wp_get_document_title()), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $head = array('canonical' => '', 'description' => '', 'social' => '', 'schema' => '', 'languages' => '', 'url' => '',
            'news_robots' => self::$active['robots'] && class_exists('Runevel_News_Sitemap', false)
                ? Runevel_News_Sitemap::robots_tag($post_id) : '');
        $canonical_url = '';
        if (!$provider_conflict && (self::$active['canonical'] || self::$active['social'])) {
            if ($post_id > 0 && ($amp_reader || has_action('wp_head', 'rel_canonical') !== false)) {
                $canonical_url = (string) wp_get_canonical_url($post_id);
            } elseif (!$amp_reader && self::$active['canonical'] && is_array($metadata)) {
                $canonical_url = Runevel_SEO_Indexing::canonical('', $metadata);
                if ($canonical_url !== '') {
                    $head['canonical'] = '<link rel="canonical" href="' . esc_url(str_replace('&', '&amp;', $canonical_url)) . '">' . "\n";
                }
            }
        }
        if (!$provider_conflict && self::$active['description']) {
            $description = is_array($metadata) ? (string) $metadata['description'] : self::description();
            if ($description !== '') {
                $head['description'] = '<meta name="description" content="' . esc_attr(str_replace('&', '&amp;', $description)) . '">' . "\n";
            }
        }
        if (!$provider_conflict && self::$active['social']) {
            $social_url = $canonical_url !== '' ? $canonical_url
                : (is_array($metadata) ? (string) $metadata['url'] : self::current_url());
            $social = self::social_tags($post_id, $metadata, $social_url, $title);
            if ($social !== array()) { $head['social'] = implode("\n", $social) . "\n"; }
        }
        if (!$provider_conflict && self::$active['schema']) {
            $json = self::schema_json($post_id, self::current_url(), $title);
            if ($json !== null) { $head['schema'] = '<script type="application/ld+json">' . $json . '</script>' . "\n"; }
        }
        if (self::$active['canonical']) {
            $head['languages'] = Runevel_Languages_Output::tags();
            $head['url'] = Runevel_SEO_Indexing::request_url();
        }
        self::$prepared_head = $head;
        if (!$streaming) { return; }

        // These tags contain only fixed markup and the escaped values of the SEO producers above.
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaping the complete tags would turn them into visible text.
        echo $head['canonical'] . $head['description'] . $head['social'] . $head['schema'] . $head['news_robots'];
        if ($head['languages'] !== '' && self::can_emit_languages()) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- tags() returns only escaped hreflang link markup.
            echo $head['languages'];
        }
    }

    public static function can_emit_languages(): bool
    {
        if (!self::eligible_head()) { return false; }
        if (self::$document_buffer_started) { return true; }
        if (Runevel_SEO_Owner::streaming_head_conflict()) { return false; }
        $post_id = is_singular() ? (int) get_queried_object_id() : 0;
        $request_url = Runevel_SEO_Indexing::request_url();
        if ($post_id < 1 || $request_url === '' || has_action('wp_head', 'rel_canonical') === false) { return false; }
        $canonical = wp_get_canonical_url($post_id);
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Use Core's robots filter to match its active indexing policy in a streaming response.
        $robots = apply_filters('wp_robots', array());
        return is_string($canonical) && untrailingslashit($canonical) === untrailingslashit($request_url)
            && empty($robots['noindex']) && empty($robots['none']) && Runevel_Languages_Output::header_allows_indexing();
    }

    /** Core owns the output buffer. This filter only reads markup and adds prepared tags. */
    public static function enhance_document(string $html): string
    {
        if (self::$prepared_head === array() || strlen($html) >= self::DOCUMENT_LIMIT) { return $html; }
        $parser = new class($html) extends WP_HTML_Tag_Processor {
            public function closing_tag_offset(): ?int
            {
                if (!$this->is_tag_closer() || !$this->set_bookmark('runevel-head-end')) { return null; }
                return $this->bookmarks['runevel-head-end']->start;
            }
        };
        $inside_head = false;
        $foreign = array();
        $canonical_links = array();
        $offset = null;
        $inert_depth = 0;
        while ($parser->next_tag(array('tag_closers' => 'visit'))) {
            $tag = $parser->get_tag();
            if ($tag === 'TEMPLATE') {
                $inert_depth = max(0, $inert_depth + ($parser->is_tag_closer() ? -1 : 1));
                continue;
            }
            if ($inert_depth > 0) { continue; }
            if ($tag === 'HEAD') {
                if ($parser->is_tag_closer() && $inside_head) {
                    $offset = $parser->closing_tag_offset();
                    break;
                }
                $inside_head = !$parser->is_tag_closer();
                continue;
            }
            if (!$inside_head || $parser->is_tag_closer()) { continue; }
            if ($tag === 'LINK' && in_array('canonical', preg_split('/\s+/', strtolower((string) $parser->get_attribute('rel'))), true)) {
                $foreign['canonical'] = true;
                $canonical_links[] = $parser->get_attribute('href');
            } elseif ($tag === 'META') {
                $name = strtolower((string) $parser->get_attribute('name'));
                $property = strtolower((string) $parser->get_attribute('property'));
                if ($name === 'description') { $foreign['description'] = true; }
                if ($name === 'googlebot-news') {
                    $directives = array_map('trim', explode(',', strtolower((string) $parser->get_attribute('content'))));
                    if (in_array('none', $directives, true)
                        || (in_array('noindex', $directives, true) && in_array('nofollow', $directives, true))) {
                        $foreign['news_robots'] = true;
                    }
                }
                if (str_starts_with($property, 'og:') || str_starts_with($name, 'twitter:')) { $foreign['social'] = true; }
            }
        }
        if ($offset === null) { return $html; }
        $head = self::$prepared_head;
        if (count($canonical_links) === 1 && is_string($canonical_links[0]) && $head['social'] !== '' && empty($foreign['social'])) {
            $url = esc_url_raw($canonical_links[0], array('http', 'https'));
            $parts = wp_parse_url($url);
            if (is_array($parts) && isset($parts['scheme'], $parts['host']) && !isset($parts['user']) && !isset($parts['pass'])) {
                $social = new WP_HTML_Tag_Processor($head['social']);
                while ($social->next_tag(array('tag_name' => 'META'))) {
                    if ($social->get_attribute('property') === 'og:url') {
                        $social->set_attribute('content', $url);
                        break;
                    }
                }
                $head['social'] = $social->get_updated_html();
            }
        }
        $addition = '';
        foreach (array('canonical', 'description', 'social', 'news_robots') as $group) {
            if (empty($foreign[$group])) { $addition .= $head[$group]; }
        }
        if ($head['schema'] !== '') {
            $scripts = new WP_HTML_Tag_Processor($html);
            $foreign_schema = false;
            $inert_depth = 0;
            while ($scripts->next_tag(array('tag_closers' => 'visit'))) {
                if ($scripts->get_tag() === 'TEMPLATE') {
                    $inert_depth = max(0, $inert_depth + ($scripts->is_tag_closer() ? -1 : 1));
                } elseif ($inert_depth === 0 && $scripts->get_tag() === 'SCRIPT' && !$scripts->is_tag_closer()
                    && strtolower(trim((string) $scripts->get_attribute('type'))) === 'application/ld+json') {
                    $foreign_schema = true;
                    break;
                }
            }
            if (!$foreign_schema) { $addition .= $head['schema']; }
        }
        if ($head['languages'] !== '') {
            $with_canonical = !empty($foreign['canonical']) ? $html : substr_replace($html, $head['canonical'], $offset, 0);
            if (Runevel_Languages_Output::final_allowed($with_canonical, $head['url'])) {
                $addition .= $head['languages'];
            }
        }
        if ($addition === '') { return $html; }
        return substr_replace($html, $addition, $offset, 0);
    }

    /** The owner preview and native head use exactly the same social tag producer. */
    public static function social_tags(int $post_id, ?array $metadata, string $url, string $fallback_title): array
    {
        $tags = array();
        $title = is_array($metadata) ? (string) $metadata['social_title'] : $fallback_title;
        if ($url !== '' && $title !== '') {
            $tags[] = '<meta property="og:title" content="' . esc_attr(str_replace('&', '&amp;', (string) ($title))) . '">';
            $tags[] = '<meta property="og:url" content="' . esc_url(str_replace('&', '&amp;', (string) ($url))) . '">';
            $description = is_array($metadata) ? (string) $metadata['social_description'] : '';
            if ($description !== '') {
                $tags[] = '<meta property="og:description" content="' . esc_attr(str_replace('&', '&amp;', (string) ($description))) . '">';
                $tags[] = '<meta name="twitter:description" content="' . esc_attr(str_replace('&', '&amp;', (string) ($description))) . '">';
            }
            $tags[] = '<meta name="twitter:title" content="' . esc_attr(str_replace('&', '&amp;', (string) ($title))) . '">';
            $image = is_array($metadata) ? (string) $metadata['social_image_url'] : '';
            if ($image !== '') {
                $tags[] = '<meta property="og:image" content="' . esc_url(str_replace('&', '&amp;', (string) ($image))) . '">';
                $tags[] = '<meta name="twitter:image" content="' . esc_url(str_replace('&', '&amp;', (string) ($image))) . '">';
                $alt = (string) $metadata['social_image_alt'];
                if ($alt !== '') {
                    $tags[] = '<meta property="og:image:alt" content="' . esc_attr(str_replace('&', '&amp;', (string) ($alt))) . '">';
                    $tags[] = '<meta name="twitter:image:alt" content="' . esc_attr(str_replace('&', '&amp;', (string) ($alt))) . '">';
                }
            }
            $tags[] = '<meta name="twitter:card" content="' . ($image !== '' ? 'summary_large_image' : 'summary') . '">';
            $tags = apply_filters('navira_social_tags', $tags, $post_id);
        }
        return $tags;
    }

    /** Shared by the real head writer and its owner preview; no second schema writer. */
    public static function schema_json(int $post_id, string $url, string $title): ?string
    {
        $articles = array();
        $videos = array();
        if ($post_id > 0) {
            $record = Runevel_Schema_Store::read($post_id);
            if (is_wp_error($record)) {
                return null;
            }
            if ($record['version'] > 0) {
                $document = Runevel_Schema_Store::output_document($post_id);
                // An explicit clear or stale source must not resurrect a default graph.
                return $document === null ? null : self::serialize_schema($document, $post_id);
            }
            $resolved = apply_filters('navira_default_schema', array('handled' => false, 'document' => null), $post_id);
            if ($resolved['handled']) {
                $document = $resolved['document'];
                return $document === null ? null : self::serialize_schema($document, $post_id);
            }
            $source = Runevel_Schema_Store::source_snapshot($post_id);
            if (is_wp_error($source) || $source['post']->post_status !== 'publish'
                || $source['post']->post_password !== '' || !is_post_type_viewable($source['post']->post_type)) {
                return null;
            }
            if (class_exists('Runevel_News_Sitemap', false)) {
                $news = Runevel_News_Sitemap::schema_node($source['post'], $url);
                if ($news !== null) {
                    $articles[] = $news;
                }
            }
            if (class_exists('Runevel_Video_Sitemap', false)) {
                $videos = Runevel_Video_Sitemap::schema_nodes($source['post']);
            }
        }
        if ($url === '' || $title === '') {
            return null;
        }
        $id = $post_id > 0 ? Runevel_Schema_Graph::stable_id($post_id, 'page')
            : home_url('/') . '#runevel-schema-page';
        $page = array('@type' => 'WebPage', '@id' => $id, 'url' => $url, 'name' => $title);
        $document = array('@context' => 'https://schema.org', '@graph' => array_merge(array($page), $articles, $videos));
        return self::serialize_schema($document, $post_id);
    }

    private static function serialize_schema(array $document, int $post_id): ?string
    {
        $document = Runevel_Organization_Public::compose($document, $post_id);
        return $document === null ? null : Runevel_Schema_Graph::serialize($document);
    }

    private static function description(): string
    {
        if (is_singular()) {
            $post = get_queried_object();
            if ($post instanceof WP_Post && $post->post_status === 'publish') {
                return trim(wp_strip_all_tags((string) $post->post_excerpt));
            }
        }
        if (is_front_page() || is_home()) {
            return trim(wp_strip_all_tags((string) get_bloginfo('description')));
        }
        return '';
    }

    /** @return array<string,mixed>|null */
    private static function current_metadata(): ?array
    {
        static $cache = null;
        static $context_key = '';
        $context = Runevel_SEO_Metadata::current_context();
        if ($context === null) {
            return null;
        }
        $key = get_current_blog_id() . ':' . $context['kind'] . ':' . $context['id'];
        if ($context_key !== $key) {
            $value = Runevel_SEO_Metadata::resolve($context['kind'], $context['id'], include_preview: false, public_request: true);
            $cache = is_wp_error($value) ? null : $value;
            $context_key = $key;
        }
        return $cache;
    }

    private static function current_url(): string
    {
        if (is_singular()) {
            $post = get_queried_object();
            if ($post instanceof WP_Post && $post->post_status === 'publish') {
                return esc_url_raw((string) get_permalink($post));
            }
        }
        if (is_home() && !is_front_page()) {
            $url = get_post_type_archive_link('post');
            return is_string($url) ? esc_url_raw($url) : '';
        }
        return is_front_page() || is_home() ? esc_url_raw(home_url('/')) : '';
    }
}
