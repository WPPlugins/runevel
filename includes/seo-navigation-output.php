<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Explicit reusable navigation and individually approved public output hooks. */
final class Runevel_Navigation_Output
{
    private static ?array $config = null;
    private static bool $core_links = false;

    public static function config(): array
    {
        if (self::$config !== null) {
            return self::$config;
        }
        $projection = Runevel_Navigation_Probe::request_config();
        if ($projection !== null) {
            return self::$config = $projection;
        }
        $record = Runevel_Navigation_Store::read();
        return self::$config = is_wp_error($record) ? Runevel_Navigation_Policy::empty_config() : $record['config'];
    }

    public static function invalidate(): void
    {
        self::$config = null;
    }

    public static function register(): void
    {
        add_action('init', array(__CLASS__, 'register_block'), 21);
        $config = self::config();
        if (in_array(true, $config['head_cleanup'], true)) {
            add_action('wp_head', array(__CLASS__, 'head_cleanup'), -1000001);
            add_action('template_redirect', array(__CLASS__, 'header_cleanup'), -1000001);
        }
        if ($config['feed_before']['enabled'] || $config['feed_after']['enabled']) {
            add_filter('the_content_feed', array(__CLASS__, 'feed'), 9999, 2);
            add_filter('the_excerpt_rss', array(__CLASS__, 'feed_excerpt'), 9999);
        }
        if ($config['attachments'] !== array()) {
            add_action('template_redirect', array(__CLASS__, 'attachment_route'), -10);
        }
        $owner = Runevel_SEO_Owner::read();
        if ($config['category_map'] !== array() && !is_wp_error($owner)
            && ($owner['groups']['redirects']['mode'] ?? '') === 'active') {
            add_filter('term_link', array(__CLASS__, 'term_link'), 9999, 3);
            add_action('parse_request', array(__CLASS__, 'category_query'), -10);
            add_action('template_redirect', array(__CLASS__, 'category_redirect'), -11);
        }
        if (Runevel_Navigation_Probe::is_request()) {
            if (!defined('DONOTCACHEPAGE')) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WP Super Cache reads this shared opt-out constant before writing the response.
                define('DONOTCACHEPAGE', true);
            }
            nocache_headers();
            Runevel_Site::send_protocol_header('Navigation-Projection', (string) hash('sha256', wp_json_encode($config)));
            add_action('wp', array(__CLASS__, 'probe_object'), PHP_INT_MAX);
        }
    }

    public static function register_block(): void
    {
        wp_register_style('runevel-breadcrumbs', RUNEVEL_URL . 'assets/runevel-breadcrumbs.css', array(), RUNEVEL_VERSION);
        wp_register_script('runevel-breadcrumb-block', RUNEVEL_URL . 'assets/runevel-breadcrumb-block.js',
            array('wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render'), RUNEVEL_VERSION, true);
        $label_ids = array(
            'title' => 'seo.navigation_editor.breadcrumbs',
            'description' => 'seo.navigation_editor.block_description',
        );
        $editor = is_admin() || (defined('WP_CLI') && WP_CLI);
        $copy = $editor ? array_map(array('Runevel_Copy', 'text'), $label_ids) : array();
        if ($editor) {
            wp_localize_script('runevel-breadcrumb-block', 'RunevelBreadcrumbBlockText', $copy + array(
                'empty' => Runevel_Copy::text('seo.navigation_editor.block_empty'),
                'note' => Runevel_Copy::text('seo.navigation_editor.block_note'),
                'settings' => Runevel_Copy::text('seo.navigation_editor.block_settings'),
                'loading' => Runevel_Copy::text('common.loading'), 'error' => Runevel_Copy::text('seo.state.error'),
                'settingsUrl' => add_query_arg(array('page' => 'runevel', 'view' => 'pages', 'runevel_navigation_open' => '1'), admin_url('admin.php')),
            ));
        }
        $blocks = Runevel_Locale::register_block_pair('breadcrumbs', $copy + array('api_version' => 3,
            'category' => 'widgets', 'icon' => 'menu-alt', 'editor_script' => 'runevel-breadcrumb-block',
            'editor_style' => 'runevel-breadcrumbs',
            'uses_context' => array('postId', 'postType'), 'supports' => array('html' => false),
            'attributes' => array('post_id' => array('type' => 'integer', 'default' => 0),
                'breadcrumb_title' => array('type' => 'string', 'default' => ''),
                'primary_taxonomy' => array('type' => 'string', 'default' => ''),
                'primary_term' => array('type' => 'integer', 'default' => 0)),
            'render_callback' => array(__CLASS__, 'block')));
        if (!$editor) { Runevel_Locale::rest_block_labels($blocks, $label_ids); }
    }

    /** The editor and frontend must resolve the same post inside a query loop. */
    public static function block(array $attributes, string $content = '', ?WP_Block $block = null): string
    {
        if (($attributes['post_id'] ?? 0) === 0 && $block !== null && isset($block->context['postId'])) {
            $attributes['post_id'] = $block->context['postId'];
        }
        return self::breadcrumbs($attributes);
    }

    /** Numeric shortcode strings are accepted only in their canonical non-negative form. */
    public static function items(array $attributes = array())
    {
        $owner = Runevel_SEO_Owner::read();
        if (is_wp_error($owner) || ($owner['groups']['breadcrumbs']['mode'] ?? '') !== 'active') {
            return Runevel_Navigation_Model::error('ownership', 409);
        }
        $keys = array('post_id', 'term_id', 'taxonomy', 'post_type', 'breadcrumb_title', 'primary_taxonomy', 'primary_term');
        if (array_diff(array_keys($attributes), $keys) !== array()) {
            return Runevel_Navigation_Model::error('attributes');
        }
        foreach (array('post_id', 'term_id', 'primary_term') as $key) {
            if (isset($attributes[$key]) && is_string($attributes[$key])
                && preg_match('/^(?:0|[1-9][0-9]{0,9})$/D', $attributes[$key]) === 1) {
                $attributes[$key] = (int) $attributes[$key];
            }
            if (isset($attributes[$key]) && (!is_int($attributes[$key]) || $attributes[$key] < 0)) {
                return Runevel_Navigation_Model::error('attributes');
            }
        }
        foreach (array('taxonomy', 'post_type', 'primary_taxonomy', 'breadcrumb_title') as $key) {
            if (isset($attributes[$key]) && !is_string($attributes[$key])) {
                return Runevel_Navigation_Model::error('attributes');
            }
        }
        $post_id = $attributes['post_id'] ?? 0;
        $term_id = $attributes['term_id'] ?? 0;
        $post_type = $attributes['post_type'] ?? '';
        if (($post_id > 0 ? 1 : 0) + ($term_id > 0 ? 1 : 0) + ($post_type !== '' ? 1 : 0) > 1) {
            return Runevel_Navigation_Model::error('attributes');
        }
        if ($post_id === 0 && $term_id === 0 && $post_type === '') {
            $object = get_queried_object();
            if (is_singular() && $object instanceof WP_Post) {
                $post_id = $object->ID;
            } elseif ((is_category() || is_tag() || is_tax()) && $object instanceof WP_Term) {
                $term_id = (int) $object->term_id;
                $attributes['taxonomy'] = $object->taxonomy;
            } elseif (is_post_type_archive()) {
                $post_type = get_query_var('post_type');
                if (!is_string($post_type)) {
                    return Runevel_Navigation_Model::error('archive');
                }
            } else {
                return Runevel_Navigation_Model::error('context');
            }
        }
        if ($term_id > 0) {
            return Runevel_Navigation_Model::term_items($term_id, $attributes['taxonomy'] ?? 'category');
        }
        if ($post_type !== '') {
            return Runevel_Navigation_Model::archive_items($post_type);
        }
        $selection = Runevel_Navigation_Policy::selection(self::config(), $post_id);
        foreach (Runevel_Navigation_Model::SELECTION_KEYS as $key) {
            // Block defaults do not erase a separately confirmed per-post selection.
            if (array_key_exists($key, $attributes) && $attributes[$key] !== '' && $attributes[$key] !== 0) {
                $selection[$key] = $attributes[$key];
            }
        }
        return Runevel_Navigation_Model::post_items($post_id, $selection);
    }

    public static function breadcrumbs(array $attributes = array()): string
    {
        $items = self::items($attributes);
        if (is_wp_error($items)) {
            return '';
        }
        // Assets follow an explicit successful component call, never a global layout hook.
        wp_enqueue_style('runevel-breadcrumbs');
        return Runevel_Navigation_Model::html($items);
    }

    public static function document(array $attributes = array())
    {
        $items = self::items($attributes);
        return is_wp_error($items) ? $items : Runevel_Navigation_Model::document($items);
    }

    private static function attribute(string $markup, string $name): string
    {
        // Parse complete pairs once; data-name and name= text inside another
        // quoted value are not the name attribute of this element.
        $pattern = '~([a-z_:][a-z0-9_.:-]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s;>"\'=<>]+))~i';
        preg_match_all($pattern, $markup, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            if (strtolower($match[1]) === $name) {
                return strtolower(html_entity_decode(($match[2] ?? '') !== '' ? $match[2]
                    : (($match[3] ?? '') !== '' ? $match[3] : ($match[4] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }
        }
        return '';
    }

    /** Delete only declared tags; keep all other bytes from core and its filters. */
    public static function clean_head_fragment(string $fragment, string $option): string
    {
        $attributes = '(?:[^"\'<>]|"[^"]*"|\'[^\']*\')*';
        $pattern = '~<!--(?:.*?-->|.*\z)|<(script|style|textarea|title|noscript|template|pre|code)\b' . $attributes
            . '>(?:.*?</\1\s*>|.*\z)|<(meta|link)\b' . $attributes . '/?>~is';
        $result = preg_replace_callback($pattern,
            static function (array $match) use ($option): string {
                if (($match[2] ?? '') === '') {
                    return $match[0]; // Raw text, comments and inert markup are foreign bytes.
                }
                $tag = strtolower($match[2]);
                $rel = self::attribute($match[0], 'rel');
                $type = self::attribute($match[0], 'type');
                $remove = false;
                if ($option === 'generator') {
                    $remove = $tag === 'meta' && self::attribute($match[0], 'name') === 'generator';
                } elseif ($tag === 'link') {
                    $remove = match ($option) {
                        'rsd' => $rel === 'edituri' && $type === 'application/rsd+xml',
                        'shortlink' => $rel === 'shortlink',
                        'rest_discovery' => $rel === 'https://api.w.org/' || ($rel === 'alternate' && $type === 'application/json'),
                        'feed_links', 'extra_feed_links' => $rel === 'alternate' && in_array($type, array('application/rss+xml', 'application/atom+xml'), true),
                        'oembed_discovery' => $rel === 'alternate' && in_array($type, array('application/json+oembed', 'text/xml+oembed'), true),
                        default => false,
                    };
                }
                return $remove ? '' : $match[0];
            }, $fragment);
        return is_string($result) ? $result : $fragment;
    }

    private static function selected_link_header(string $header, string $option): bool
    {
        if (stripos($header, 'Link:') !== 0) {
            return false;
        }
        $end = strpos($header, '>');
        if ($end === false) {
            return false;
        }
        $parameters = substr($header, $end + 1);
        $rel = self::attribute($parameters, 'rel');
        return $option === 'shortlink_header' ? $rel === 'shortlink'
            : ($option === 'rest_header' && ($rel === 'https://api.w.org/'
                || ($rel === 'alternate' && self::attribute($parameters, 'type') === 'application/json')));
    }

    private static function call_header_filtered(string $callback, string $option, array $args): void
    {
        $before = array_count_values(headers_list());
        call_user_func_array($callback, $args);
        $retained = array();
        $removed = false;
        foreach (headers_list() as $header) {
            if (stripos($header, 'Link:') !== 0) {
                continue;
            }
            if (($before[$header] ?? 0) > 0) {
                $before[$header]--;
                $retained[] = $header;
            } elseif (self::selected_link_header($header, $option)) {
                $removed = true;
            } else {
                $retained[] = $header;
            }
        }
        if ($removed) {
            header_remove('Link');
            foreach ($retained as $header) {
                header($header, false);
            }
        }
    }

    public static function head_cleanup(): void
    {
        $cleanup = self::config()['head_cleanup'];
        foreach (Runevel_Navigation_Policy::HEAD as $key => $callback) {
            if (!$cleanup[$key] || str_ends_with($key, '_header')) { continue; }
            if ($key === 'generator') {
                add_filter('the_generator', array(__CLASS__, 'clean_generator'), PHP_INT_MAX);
            } elseif ($key === 'oembed_discovery') {
                add_filter('oembed_discovery_links', array(__CLASS__, 'clean_oembed'), PHP_INT_MAX);
            } else {
                $priority = has_action('wp_head', $callback);
                while ($priority !== false) {
                    remove_action('wp_head', $callback, $priority);
                    $priority = has_action('wp_head', $callback);
                }
            }
        }
    }

    public static function clean_generator(string $markup): string
    {
        return doing_action('wp_head') ? self::clean_head_fragment($markup, 'generator') : $markup;
    }

    public static function clean_oembed(string $markup): string
    {
        return doing_action('wp_head') ? self::clean_head_fragment($markup, 'oembed_discovery') : $markup;
    }

    public static function header_cleanup(): void
    {
        global $wp_filter;
        $hook = 'template_redirect';
        $cleanup = self::config()['head_cleanup'];
        foreach (Runevel_Navigation_Policy::HEAD as $key => $callback) {
            if (!$cleanup[$key] || !str_ends_with($key, '_header') || !isset($wp_filter[$hook])) { continue; }
            foreach ($wp_filter[$hook]->callbacks as $priority => $callbacks) {
                foreach ($callbacks as $id => $entry) {
                    if ($entry['function'] !== $callback) { continue; }
                    $wp_filter[$hook]->callbacks[$priority][$id]['function'] = static function (...$args) use ($callback, $key): void {
                        self::call_header_filtered($callback, $key, $args);
                    };
                }
            }
        }
    }

    public static function feed_excerpt(string $text): string
    {
        return self::feed($text, 'rss2');
    }

    public static function feed(string $text, string $feed_type = ''): string
    {
        $post = get_post();
        $url = $post instanceof WP_Post ? get_permalink($post) : false;
        if (!Runevel_Navigation_Model::public_post($post) || !is_string($url)
            || !Runevel_SEO_Indexing::same_origin($url) || is_wp_error(Runevel_Redirect_Model::literal_destination($url))) {
            return $text;
        }
        $config = self::config();
        $fragments = array();
        $title = esc_html(str_replace('&', '&amp;', (string) (wp_strip_all_tags(html_entity_decode(get_the_title_rss(), ENT_QUOTES | ENT_XML1, 'UTF-8')))));
        foreach (array('feed_before', 'feed_after') as $key) {
            $value = $config[$key];
            $fragments[$key] = $value['enabled'] ? '<p class="runevel-feed-attribution ' . $key . '">'
                . strtr(esc_html(str_replace('&', '&amp;', (string) ($value['template']))), array('{title}' => $title,
                    '{url}' => '<a href="' . esc_url(str_replace('&', '&amp;', (string) ($url))) . '">' . esc_html(str_replace('&', '&amp;', (string) ($url))) . '</a>')) . '</p>' : '';
        }
        return $fragments['feed_before'] . $text . $fragments['feed_after'];
    }

    public static function attachment_route(): void
    {
        if (!is_attachment() || !in_array($_SERVER['REQUEST_METHOD'] ?? '', array('GET', 'HEAD'), true)
            || !self::route_available()) {
            return;
        }
        $post = get_queried_object();
        if (!$post instanceof WP_Post || !Runevel_Navigation_Model::public_post($post)
            || is_wp_error(Runevel_Navigation_Model::post_chain($post))) {
            return;
        }
        foreach (self::config()['attachments'] as $row) {
            if ($row['attachment_id'] !== $post->ID) {
                continue;
            }
            $parent = get_post((int) $post->post_parent);
            $target = $row['policy'] === 'parent' ? (Runevel_Navigation_Model::public_post($parent) ? get_permalink($parent) : false)
                : ($row['policy'] === 'file' ? wp_get_attachment_url($post->ID) : '');
            if ($target !== $row['target']) {
                return; // A later editorial/file change does not silently approve a new destination.
            }
            if ($row['policy'] === 'gone') {
                $gone_guard = static fn($header, $code, $description, $protocol) => $protocol . ' 410 Gone';
                add_filter('status_header', $gone_guard, PHP_INT_MAX, 4);
                try {
                    status_header(410);
                } finally {
                    remove_filter('status_header', $gone_guard, PHP_INT_MAX);
                }
                nocache_headers();
                header('Content-Type: text/plain; charset=UTF-8');
                echo '410 Gone';
                exit;
            }
            if (is_string($target) && Runevel_SEO_Indexing::same_origin($target)
                && !is_wp_error(Runevel_Redirect_Model::literal_destination($target))) {
                if (self::redirect($target)) {
                    exit;
                }
            }
            return;
        }
    }

    public static function core_term_link(int $id, string $taxonomy)
    {
        $previous = self::$core_links;
        self::$core_links = true;
        try {
            return get_term_link($id, $taxonomy);
        } finally {
            self::$core_links = $previous;
        }
    }

    private static function live_map_row(array $row): bool
    {
        $owner = Runevel_SEO_Owner::read();
        if (is_wp_error($owner) || ($owner['groups']['redirects']['mode'] ?? '') !== 'active') {
            return false;
        }
        $chain = Runevel_Navigation_Model::term_chain($row['term_id'], 'category');
        if (is_wp_error($chain)) {
            return false;
        }
        $url = self::core_term_link($row['term_id'], 'category');
        return is_string($url) && Runevel_SEO_Indexing::same_origin($url)
            && !is_wp_error(Runevel_Redirect_Model::literal_destination($url))
            && Runevel_Redirect_Model::path((string) wp_parse_url($url, PHP_URL_PATH)) === $row['old_path']
            && url_to_postid(Runevel_Redirect_Model::origin() . $row['new_path']) === 0;
    }

    public static function term_link(string $url, WP_Term $term, string $taxonomy): string
    {
        if (self::$core_links || $taxonomy !== 'category') {
            return $url;
        }
        foreach (self::config()['category_map'] as $row) {
            if ($row['term_id'] === (int) $term->term_id && self::live_map_row($row)) {
                return Runevel_Redirect_Model::origin() . $row['new_path'];
            }
        }
        return $url;
    }

    private static function request_path(): ?string
    {
        $uri = Runevel_Redirect_Model::decoded_request_uri();
        if (!is_string($uri) || !in_array($_SERVER['REQUEST_METHOD'] ?? '', array('GET', 'HEAD'), true)) {
            return null;
        }
        $parts = explode('?', $uri, 2);
        $query = Runevel_Redirect_Model::safe_query($parts[1] ?? '', null, true);
        $path = Runevel_Redirect_Model::path($parts[0]);
        return !is_wp_error($path) && !is_wp_error($query) ? $path : null;
    }

    public static function category_query($wp): void
    {
        $path = self::request_path();
        foreach (self::config()['category_map'] as $row) {
            if ($path !== $row['new_path'] || !self::live_map_row($row)) {
                continue;
            }
            foreach (array('error', 'name', 'pagename', 'page_id', 'attachment', 'attachment_id', 'category_name', 'post_type') as $key) {
                unset($wp->query_vars[$key]);
            }
            $wp->query_vars['cat'] = $row['term_id'];
            $wp->matched_rule = 'runevel-category-map';
            $wp->matched_query = 'cat=' . $row['term_id'];
            return;
        }
    }

    public static function category_redirect(): void
    {
        if (!self::route_available()) {
            return;
        }
        $path = self::request_path();
        foreach (self::config()['category_map'] as $row) {
            if ($path !== $row['old_path'] || !self::live_map_row($row)) {
                continue;
            }
            $request_uri = Runevel_Redirect_Model::decoded_request_uri();
            if (!is_string($request_uri)) { return; }
            $query = Runevel_Redirect_Model::safe_query(explode('?', $request_uri, 2)[1] ?? '', null, true);
            if (is_wp_error($query)) {
                return;
            }
            if (self::redirect(Runevel_Redirect_Model::origin() . $row['new_path'] . ($query === '' ? '' : '?' . $query))) {
                exit;
            }
            return;
        }
    }

    private static function route_available(): bool
    {
        if (headers_sent()) {
            return false;
        }
        foreach (headers_list() as $header) {
            if (stripos($header, 'Location:') === 0) {
                return false;
            }
        }
        return true;
    }

    /** Preserve foreign routing decisions and reject a filter's unapproved destination. */
    private static function redirect(string $location): bool
    {
        if (!self::route_available() || !Runevel_SEO_Indexing::same_origin($location)
            || is_wp_error(Runevel_Redirect_Model::literal_destination($location))) {
            return false;
        }
        $location_guard = static fn($filtered, $status) => $filtered === $location ? $location : false;
        $status_guard = static fn($filtered, $target) => 301;
        add_filter('wp_redirect', $location_guard, PHP_INT_MAX, 2);
        add_filter('wp_redirect_status', $status_guard, PHP_INT_MAX, 2);
        try {
            return wp_safe_redirect($location, 301, 'Runevel') === true;
        } finally {
            remove_filter('wp_redirect', $location_guard, PHP_INT_MAX);
            remove_filter('wp_redirect_status', $status_guard, PHP_INT_MAX);
        }
    }

    public static function probe_object(): void
    {
        $object = get_queried_object();
        if ($object instanceof WP_Term && Runevel_Navigation_Model::public_term($object)) {
            Runevel_Site::send_protocol_header('Navigation-Object', 'term:' . $object->taxonomy . ':' . $object->term_id);
        } elseif ($object instanceof WP_Post && Runevel_Navigation_Model::public_post($object)) {
            Runevel_Site::send_protocol_header('Navigation-Object', 'post:' . $object->ID);
        }
    }
}

/** Theme integration is explicit; calling the PHP API never writes a foreign layout. */
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- runevel_ is the public brand API; navira_ compatibility aliases below intentionally retain the legacy prefix.
function runevel_breadcrumbs(array $attributes = array(), bool $echo = false): string
{
    $html = Runevel_Navigation_Output::breadcrumbs($attributes);
    if ($echo) {
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- breadcrumbs() delegates to the HTML serializer: names use esc_html, URLs esc_url, index is integer; retain schema meta tags.
        echo $html;
    }
    return $html;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Public runevel_ theme API; the checker infers only the dominant legacy navira_ prefix.
function runevel_breadcrumb_items(array $attributes = array())
{
    return Runevel_Navigation_Output::items($attributes);
}

function runevel_breadcrumb_document(array $attributes = array())
{
    return Runevel_Navigation_Output::document($attributes);
}

/** Compatibility aliases for existing themes and stored integrations. */
function navira_breadcrumbs(array $attributes = array(), bool $echo = false): string
{
    return runevel_breadcrumbs($attributes, $echo);
}

function navira_breadcrumb_items(array $attributes = array())
{
    return runevel_breadcrumb_items($attributes);
}

function navira_breadcrumb_document(array $attributes = array())
{
    return runevel_breadcrumb_document($attributes);
}
