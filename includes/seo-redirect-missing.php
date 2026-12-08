<?php

declare(strict_types=1);

if (!defined('ABSPATH')) { exit; }

/** Resolve an approved fallback only after WordPress has classified a request as 404. */
final class Runevel_Redirect_Missing
{
    public const CONFIG = 'missing_redirect';
    public const PROBE_RULE = 'missing';
    public const FALLBACKS = array('none', 'home', 'custom');

    public static function validate(mixed $value, array $allowlist): array|WP_Error
    {
        if ($value === array()) { return array(); }
        if (!is_array($value) || count($value) !== 6 || !is_bool($value['parent'] ?? null)
            || !is_bool($value['products'] ?? null) || !is_bool($value['slug'] ?? null)
            || !in_array($value['fallback'] ?? '', self::FALLBACKS, true)
            || !in_array($value['status'] ?? null, array(301, 302, 307, 308), true)
            || !is_string($value['target'] ?? null) || strlen($value['target']) > 1024) {
            return Runevel_Redirect_Model::error('missing_config');
        }
        $target = '';
        if ($value['fallback'] === 'custom') {
            $endpoint = Runevel_Redirect_Model::literal_destination(trim($value['target']), $allowlist);
            if (is_wp_error($endpoint)) { return Runevel_Redirect_Model::error('missing_target'); }
            $target = $endpoint['url'];
        }
        if (!$value['parent'] && !$value['products'] && !$value['slug'] && $value['fallback'] === 'none') {
            return array();
        }
        return array('parent' => $value['parent'], 'products' => $value['products'], 'slug' => $value['slug'],
            'fallback' => $value['fallback'], 'target' => $target, 'status' => $value['status']);
    }

    public static function allowed_with_origins(array $policy, array $origins): bool
    {
        if (($policy['fallback'] ?? '') !== 'custom' || $origins === array()) { return true; }
        $target = wp_parse_url($policy['target']);
        $authority = $target['scheme'] . '://' . $target['host'] . (isset($target['port']) ? ':' . $target['port'] : '');
        $origin = Runevel_Redirect_Origins::normalize($authority);
        return !in_array($origin, Runevel_Redirect_Origins::sources($origins, Runevel_Redirect_Model::origin()), true);
    }

    public static function eligible(string $path, string $query): bool
    {
        if (Runevel_Redirect_Model::protected_path($path)) { return false; }
        $root = Runevel_Redirect_Model::site_home_path();
        if ($root === null || !str_starts_with($path, $root) || $path === $root) { return false; }
        $segments = explode('/', strtolower(rawurldecode(trim($path, '/'))));
        if (array_intersect($segments, array('.well-known', 'wp-content', 'wp-includes', 'feed', 'trackback', 'embed'))) {
            return false;
        }
        $name = end($segments);
        if (preg_match('/\.[a-z0-9]{1,12}\z/D', $name) === 1 && preg_match('/\.html?\z/D', $name) !== 1) {
            return false;
        }
        if (is_wp_error(Runevel_Redirect_Model::safe_query($query, null, true))) { return false; }
        foreach (explode('&', $query) as $pair) {
            $key = strtolower(urldecode(explode('=', $pair, 2)[0]));
            if (in_array($key, array('rest_route', 'wc-ajax', 'wc-api', 'preview', 'doing_wp_cron', 'feed'), true)) { return false; }
        }
        return true;
    }

    public static function resolve(array $config, string $path, string $query, array $allowlist): ?string
    {
        if ($config === array() || !self::eligible($path, $query)) { return null; }
        $home = Runevel_Redirect_Model::site_home_path();
        $parts = explode('/', trim(substr($path, strlen($home)), '/'));
        $name = array_pop($parts);
        $target = $config['slug'] ? self::current_slug($name) : null;
        if ($target === null && $config['products']) { $target = self::product_category($parts); }
        if ($target === null && $config['parent']) { $target = self::parent($parts, $home); }
        if ($target === null) {
            $target = match ($config['fallback']) {
                'home' => home_url('/'),
                'custom' => $config['target'],
                default => null,
            };
        }
        if ($target === null) { return null; }
        $endpoint = Runevel_Redirect_Model::literal_destination($target, $allowlist);
        if (is_wp_error($endpoint) || (!$endpoint['external'] && self::same_path($endpoint['path'], $path))) {
            return null;
        }
        return $endpoint['url'];
    }

    private static function same_path(string $left, string $right): bool
    {
        return rtrim($left, '/') === rtrim($right, '/');
    }

    private static function public_post(mixed $post): ?string
    {
        if (!$post instanceof WP_Post || $post->post_status !== 'publish' || $post->post_password !== ''
            || $post->post_type === 'attachment' || !is_post_type_viewable($post->post_type)) { return null; }
        $url = get_permalink($post);
        return is_string($url) ? $url : null;
    }

    private static function current_slug(string $name): ?string
    {
        $slug = sanitize_title(rawurldecode(preg_replace('/\.html?\z/iD', '', $name)));
        if ($slug === '') { return null; }
        $types = array_filter(get_post_types(array('public' => true), 'objects'), 'is_post_type_viewable');
        unset($types['attachment']);
        if ($types === array()) { return null; }
        $posts = get_posts(array('post_type' => array_keys($types), 'post_status' => 'publish', 'name' => $slug,
            'has_password' => false, 'numberposts' => 2, 'update_post_meta_cache' => false, 'update_post_term_cache' => false));
        return count($posts) === 1 ? self::public_post($posts[0]) : null;
    }

    private static function parent(array $parts, string $root): ?string
    {
        if (!$parts) { return null; }
        $relative = implode('/', $parts);
        $wanted = $root . $relative;
        $types = array_filter(get_post_types(array('public' => true, 'hierarchical' => true), 'objects'), 'is_post_type_viewable');
        $page = $types === array() ? null : self::public_post(get_page_by_path($relative, OBJECT, array_keys($types)));
        if ($page !== null && self::canonical_at($page, $wanted)) { return $page; }

        $taxonomies = get_taxonomies(array('public' => true, 'hierarchical' => true));
        unset($taxonomies['product_cat']);
        if (!$taxonomies) { return null; }
        $terms = self::terms(array_values($taxonomies), end($parts));
        return self::unique_term_url($terms, static fn(WP_Term $term, string $url): bool => self::canonical_at($url, $wanted));
    }

    private static function product_category(array $parts): ?string
    {
        $type = get_post_type_object('product');
        $taxonomy = get_taxonomy('product_cat');
        if (!$type || !is_post_type_viewable($type) || !$taxonomy || !$taxonomy->public || !$parts) { return null; }
        $parent = Runevel_Redirect_Model::site_home_path() . implode('/', $parts);
        $leaf = end($parts);
        $direct = self::unique_term_url(self::terms(array('product_cat'), $leaf),
            static fn(WP_Term $term, string $url): bool => self::canonical_at($url, $parent));
        if ($direct !== null) { return $direct; }

        $rewrite = is_array($type->rewrite) ? ($type->rewrite['slug'] ?? '') : '';
        if (substr_count($rewrite, '%product_cat%') !== 1) { return null; }
        [$before, $after] = explode('%product_cat%', $rewrite, 2);
        $prefix = self::slug_segments($before);
        $suffix = self::slug_segments($after);
        $parts = self::slug_segments(implode('/', $parts));
        if (count($parts) <= count($prefix) + count($suffix) || array_slice($parts, 0, count($prefix)) !== $prefix
            || ($suffix !== array() && array_slice($parts, -count($suffix)) !== $suffix)) { return null; }
        $category = array_slice($parts, count($prefix), count($parts) - count($prefix) - count($suffix));
        return self::unique_term_url(self::terms(array('product_cat'), end($category)),
            static fn(WP_Term $term, string $url): bool => self::term_path($term) === $category);
    }

    private static function slug_segments(string $path): array
    {
        $trimmed = trim($path, '/');
        return $trimmed === '' ? array() : array_map(
            static fn(string $slug): string => sanitize_title(rawurldecode($slug)), explode('/', $trimmed));
    }

    private static function terms(array $taxonomies, string $slug): array
    {
        $terms = get_terms(array('taxonomy' => $taxonomies, 'slug' => sanitize_title(rawurldecode($slug)),
            'hide_empty' => false, 'number' => 41, 'update_term_meta_cache' => false));
        return is_array($terms) && count($terms) <= 40 ? $terms : array();
    }

    private static function term_path(WP_Term $term): array
    {
        $path = array($term->slug);
        foreach (get_ancestors($term->term_id, $term->taxonomy, 'taxonomy') as $id) {
            $ancestor = get_term($id, $term->taxonomy);
            if (!$ancestor instanceof WP_Term) { return array(); }
            $path[] = $ancestor->slug;
        }
        return array_reverse($path);
    }

    private static function canonical_at(string $url, string $path): bool
    {
        $endpoint = Runevel_Redirect_Model::literal_destination($url);
        return !is_wp_error($endpoint) && !$endpoint['external'] && self::same_path($endpoint['path'], $path);
    }

    private static function unique_term_url(array $terms, callable $accept): ?string
    {
        $matches = array();
        foreach ($terms as $term) {
            $url = get_term_link($term);
            if (is_string($url) && $accept($term, $url)) { $matches[$url] = true; }
        }
        return count($matches) === 1 ? array_key_first($matches) : null;
    }
}
