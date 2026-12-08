<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Read-only public hierarchy; no guessed primary term or implicit layout writer. */
final class Runevel_Navigation_Model
{
    public const MAX_DEPTH = 32;
    public const MAX_ITEMS = 66;
    public const SELECTION_KEYS = array('breadcrumb_title', 'primary_taxonomy', 'primary_term');

    public static function error(string $field, int $status = 400): WP_Error
    {
        $message = $field === 'php_dom' ? 'error.php_dom' : 'seo.error.validation';
        return new WP_Error('navira_navigation_' . $field, Runevel_Copy::text($message),
            array('status' => $status, 'field' => $field));
    }

    /** @return array<string,mixed>|WP_Error */
    public static function selection(array $input)
    {
        if (array_diff(array_keys($input), self::SELECTION_KEYS) !== array()) {
            return self::error('selection');
        }
        $value = array_merge(array('breadcrumb_title' => '', 'primary_taxonomy' => '', 'primary_term' => 0), $input);
        if (!is_string($value['breadcrumb_title']) || strlen($value['breadcrumb_title']) > 800
            || preg_match('/[\x00-\x1f\x7f]/', $value['breadcrumb_title'])
            || wp_strip_all_tags($value['breadcrumb_title']) !== $value['breadcrumb_title']
            || !is_string($value['primary_taxonomy'])
            || ($value['primary_taxonomy'] !== '' && preg_match('/^[a-z0-9_-]{1,32}$/D', $value['primary_taxonomy']) !== 1)
            || !is_int($value['primary_term']) || $value['primary_term'] < 0
            || (($value['primary_taxonomy'] === '') !== ($value['primary_term'] === 0))) {
            return self::error('selection');
        }
        $value['breadcrumb_title'] = trim($value['breadcrumb_title']);
        return $value;
    }

    public static function public_post($post): bool
    {
        return $post instanceof WP_Post && $post->post_password === ''
            && get_post_status($post) === 'publish' && is_post_type_viewable($post->post_type)
            && apply_filters('navira_breadcrumb_post_visible', true, $post) === true;
    }

    public static function public_term($term): bool
    {
        $taxonomy = $term instanceof WP_Term ? get_taxonomy($term->taxonomy) : null;
        return $term instanceof WP_Term && $taxonomy && $taxonomy->public && $taxonomy->publicly_queryable
            && (!function_exists('is_term_publicly_viewable') || is_term_publicly_viewable($term))
            && apply_filters('navira_breadcrumb_term_visible', true, $term) === true;
    }

    /** Validate the entire parent chain before asking WP for a hierarchical link. */
    public static function term_chain(int $term_id, string $taxonomy)
    {
        $seen = array();
        $chain = array();
        while ($term_id > 0) {
            if (isset($seen[$term_id]) || count($chain) >= self::MAX_DEPTH) {
                return self::error('parent_cycle');
            }
            $seen[$term_id] = true;
            $term = get_term($term_id, $taxonomy);
            if (!self::public_term($term)) {
                return self::error('private_ancestor');
            }
            $tax = get_taxonomy($taxonomy);
            if (!$tax->hierarchical && (int) $term->parent !== 0) {
                return self::error('hierarchy');
            }
            $chain[] = $term;
            $term_id = (int) $term->parent;
        }
        return array_reverse($chain);
    }

    /** @return array<int,WP_Post>|WP_Error */
    public static function post_chain(WP_Post $post)
    {
        $chain = array();
        $seen = array($post->ID => true);
        $id = (int) $post->post_parent;
        while ($id > 0) {
            if (isset($seen[$id]) || count($chain) >= self::MAX_DEPTH) {
                return self::error('parent_cycle');
            }
            $seen[$id] = true;
            $parent = get_post($id);
            if (!self::public_post($parent)) {
                return self::error('private_ancestor');
            }
            if ($post->post_type !== 'attachment' && $parent->post_type !== $post->post_type) {
                return self::error('hierarchy');
            }
            $chain[] = $parent;
            $id = (int) $parent->post_parent;
        }
        return array_reverse($chain);
    }

    private static function name(string $text, bool $decode_entities = true): string
    {
        $plain = wp_strip_all_tags($text, true);
        return trim($decode_entities ? html_entity_decode($plain, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $plain);
    }

    private static function node(string $kind, int $id, string $name, $url, bool $current = false, bool $literal_name = false)
    {
        if (is_wp_error($url) || !is_string($url) || $url === ''
            || !Runevel_SEO_Indexing::same_origin($url)) {
            return self::error('url');
        }
        $checked = Runevel_Redirect_Model::literal_destination($url);
        $name = self::name($name, !$literal_name);
        if (is_wp_error($checked) || $name === '' || strlen($name) > 4096) {
            return self::error('url');
        }
        return array('kind' => $kind, 'id' => $id, 'name' => $name, 'url' => $checked['url'], 'current' => $current);
    }

    private static function home()
    {
        if (get_option('show_on_front', 'posts') === 'page'
            && !self::public_post(get_post((int) get_option('page_on_front', 0)))) {
            return self::error('private_ancestor');
        }
        return self::node('home', 0, Runevel_Copy::text('public.home'), home_url('/'));
    }

    /** @return array<int,array<string,mixed>>|WP_Error */
    public static function post_items(int $post_id, array $selection = array())
    {
        $selected = self::selection($selection);
        $post = get_post($post_id);
        if (is_wp_error($selected) || !self::public_post($post)) {
            return is_wp_error($selected) ? $selected : self::error('private_post');
        }
        $parents = self::post_chain($post);
        $home = self::home();
        if (is_wp_error($parents) || is_wp_error($home)) {
            return is_wp_error($parents) ? $parents : $home;
        }
        $items = array($home);
        $tax = $selected['primary_taxonomy'];
        if ($tax !== '') {
            $object = get_taxonomy($tax);
            $assigned = $object ? wp_get_object_terms($post->ID, $tax, array('fields' => 'ids')) : null;
            if (!$object || !$object->public || !is_object_in_taxonomy($post->post_type, $tax)
                || !is_array($assigned) || !in_array($selected['primary_term'], array_map('intval', $assigned), true)) {
                return self::error('primary_term');
            }
            $terms = self::term_chain($selected['primary_term'], $tax);
            if (is_wp_error($terms)) {
                return $terms;
            }
            // A parent page placed in an unrelated term archive is not a real hierarchy.
            foreach ($parents as $parent) {
                $parent_terms = wp_get_object_terms($parent->ID, $tax, array('fields' => 'ids'));
                if (!is_array($parent_terms) || !in_array($selected['primary_term'], array_map('intval', $parent_terms), true)) {
                    return self::error('hierarchy');
                }
            }
            foreach ($terms as $term) {
                $node = self::node('term', (int) $term->term_id, $term->name, get_term_link($term));
                if (is_wp_error($node)) {
                    return $node;
                }
                $items[] = $node;
            }
        } else {
            foreach (get_object_taxonomies($post->post_type, 'objects') as $object) {
                if ($object->public && $object->publicly_queryable && $object->hierarchical) {
                    return self::error('primary_term');
                }
            }
        }
        foreach ($parents as $parent) {
            $node = self::node('post', $parent->ID, (string) get_the_title($parent), get_permalink($parent));
            if (is_wp_error($node)) {
                return $node;
            }
            $items[] = $node;
        }
        $name = $selected['breadcrumb_title'] !== '' ? $selected['breadcrumb_title'] : (string) get_the_title($post);
        $node = self::node('post', $post->ID, $name, get_permalink($post), true, $selected['breadcrumb_title'] !== '');
        if (is_wp_error($node)) {
            return $node;
        }
        if ($node['url'] === $home['url']) {
            $items = array();
        }
        $items[] = $node;
        return count($items) <= self::MAX_ITEMS ? $items : self::error('hierarchy');
    }

    public static function term_items(int $term_id, string $taxonomy)
    {
        $terms = self::term_chain($term_id, $taxonomy);
        $home = self::home();
        if (is_wp_error($terms) || is_wp_error($home) || $terms === array()) {
            return is_wp_error($terms) ? $terms : (is_wp_error($home) ? $home : self::error('term'));
        }
        $items = array($home);
        foreach ($terms as $index => $term) {
            $node = self::node('term', (int) $term->term_id, $term->name, get_term_link($term), $index === count($terms) - 1);
            if (is_wp_error($node)) {
                return $node;
            }
            $items[] = $node;
        }
        return $items;
    }

    public static function archive_items(string $post_type)
    {
        $type = get_post_type_object($post_type);
        $home = self::home();
        if (!$type || !$type->has_archive || !is_post_type_viewable($type) || is_wp_error($home)) {
            return is_wp_error($home) ? $home : self::error('archive');
        }
        $node = self::node('archive', 0, $type->labels->name, get_post_type_archive_link($post_type), true);
        return is_wp_error($node) ? $node : array($home, $node);
    }

    /** Both renderers consume exactly the same already validated item list. */
    public static function document(array $items): array
    {
        $list = array();
        foreach ($items as $index => $item) {
            $list[] = array('@type' => 'ListItem', 'position' => $index + 1,
                'name' => $item['name'], 'item' => $item['url']);
        }
        return array('@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $list);
    }

    /** Microdata stays inside the explicitly requested component; no second JSON-LD script. */
    public static function html(array $items): string
    {
        if ($items === array() || count($items) > self::MAX_ITEMS) {
            return '';
        }
        $html = '<nav class="runevel-breadcrumbs" data-runevel="breadcrumbs" aria-label="' . esc_attr(Runevel_Copy::text('public.breadcrumbs'))
            . '"><ol itemscope itemtype="https://schema.org/BreadcrumbList">';
        foreach ($items as $index => $item) {
            $html .= '<li itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
            if ($index > 0) {
                $html .= '<span class="runevel-breadcrumb-separator" aria-hidden="true"> › </span>';
            }
            $name = '<span itemprop="name">' . esc_html(str_replace('&', '&amp;', (string) ($item['name']))) . '</span>';
            $html .= $item['current'] ? '<span aria-current="page">' . $name . '</span><meta itemprop="item" content="' . esc_url(str_replace('&', '&amp;', (string) ($item['url']))) . '">'
                : '<a itemprop="item" href="' . esc_url(str_replace('&', '&amp;', (string) ($item['url']))) . '">' . $name . '</a>';
            $html .= '<meta itemprop="position" content="' . (string) ($index + 1) . '"></li>';
        }
        return $html . '</ol></nav>';
    }
}
