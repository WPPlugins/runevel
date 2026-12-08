<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Native public responses and explicit components, observed before any configuration write. */
final class Runevel_Navigation_Preview
{
    private static function pair(array $before, array $after, string $url, string $method, array &$context, bool $wordpress = true)
    {
        $old = Runevel_Navigation_Probe::observe($before, $url, $method, $context, $wordpress);
        $new = Runevel_Navigation_Probe::observe($after, $url, $method, $context, $wordpress);
        return is_wp_error($old) ? $old : (is_wp_error($new) ? $new
            : array('url' => $old['url'], 'before' => $old, 'after' => $new));
    }

    private static function public_response(array $response, string $object = ''): bool
    {
        return $response['status'] === 200 && $response['location'] === ''
            && ($object === '' || $response['queried_object'] === $object);
    }

    private static function component(array $config, int $id): array
    {
        $items = Runevel_Navigation_Model::post_items($id, Runevel_Navigation_Policy::selection($config, $id));
        return is_wp_error($items) ? array('error' => $items->get_error_code(), 'items' => array(), 'html' => '', 'document' => null)
            : array('error' => null, 'items' => $items, 'html' => Runevel_Navigation_Model::html($items),
                'document' => Runevel_Navigation_Model::document($items));
    }

    private static function sample_post(): ?WP_Post
    {
        $posts = get_posts(array('post_type' => array_values(get_post_types(array('public' => true))),
            'post_status' => 'publish', 'has_password' => false, 'posts_per_page' => 1,
            'orderby' => 'ID', 'order' => 'ASC', 'suppress_filters' => false));
        return isset($posts[0]) && Runevel_Navigation_Model::public_post($posts[0]) ? $posts[0] : null;
    }

    private static function row(array $config, string $key, string $id_key, int $id): ?array
    {
        foreach ($config[$key] as $row) {
            if ($row[$id_key] === $id) {
                return $row;
            }
        }
        return null;
    }

    /** Freeze the public sample objects before HTTP; native markers cannot add an unseen object. */
    public static function sample_ids(string $scope): array
    {
        $ids = array();
        if (get_option('show_on_front') === 'page' && (int) get_option('page_on_front') > 0) {
            $ids[] = array('kind' => 'post', 'id' => (int) get_option('page_on_front'), 'taxonomy' => '');
        }
        if ($scope === 'head_cleanup') {
            $post = self::sample_post();
            if ($post) {
                $ids[] = array('kind' => 'post', 'id' => $post->ID, 'taxonomy' => '');
            }
        } elseif (in_array($scope, array('feed_before', 'feed_after'), true)) {
            $posts = get_posts(array('post_type' => 'post', 'post_status' => 'publish', 'has_password' => false,
                'posts_per_page' => min(100, max(1, (int) get_option('posts_per_rss', 10))),
                'orderby' => 'date', 'order' => 'DESC', 'suppress_filters' => false));
            foreach ($posts as $post) {
                $ids[] = array('kind' => 'post', 'id' => $post->ID, 'taxonomy' => '');
            }
        }
        return $ids;
    }

    /** Complete raw observations stay private; the UI renders escaped fragments from this result. */
    public static function observe(string $scope, array $input, array $before, array $after)
    {
        if (!current_user_can('runevel_manage_settings') || get_current_user_id() < 1) {
            return Runevel_Navigation_Model::error('forbidden', 403);
        }
        $edited = Runevel_Navigation_Policy::edit($before, $scope, $input);
        if (is_wp_error($edited) || $edited !== $after) {
            return Runevel_Navigation_Model::error('candidate', 409);
        }
        $context = Runevel_Navigation_Probe::context();
        $requests = array();
        $components = array();
        $ids = array();
        if ($scope === 'breadcrumb') {
            $id = $input['post_id'];
            $post = get_post($id);
            if (!Runevel_Navigation_Model::public_post($post)) {
                return Runevel_Navigation_Model::error('private_post');
            }
            $old = self::component($before, $id);
            $new = self::component($after, $id);
            if ($new['error'] !== null && $input['selection'] !== null) {
                return Runevel_Navigation_Model::error('breadcrumb_preview', 409);
            }
            $components = array('before' => $old, 'after' => $new);
            $urls = array(get_permalink($post) => 'post:' . $id);
            foreach ($new['items'] as $item) {
                $object = $item['kind'] === 'post' ? 'post:' . $item['id'] : ($item['kind'] === 'term'
                    ? 'term:' . ($input['selection']['primary_taxonomy'] ?? '') . ':' . $item['id'] : '');
                $urls[$item['url']] = $object;
            }
            foreach ($urls as $url => $object) {
                $pair = self::pair($before, $after, $url, 'HEAD', $context);
                if (is_wp_error($pair)) {
                    return $pair;
                }
                if (!self::public_response($pair['before'], $object) || !self::public_response($pair['after'], $object)) {
                    return Runevel_Navigation_Model::error('permalink_conflict', 409);
                }
                $requests[] = $pair;
            }
        } elseif (in_array($scope, array('feed_before', 'feed_after'), true)) {
            if (!class_exists('DOMDocument', false) || !class_exists('DOMXPath', false)) {
                return Runevel_Navigation_Model::error('php_dom', 503);
            }
            $pair = self::pair($before, $after, get_feed_link('rss2'), 'GET', $context);
            if (is_wp_error($pair)) {
                return $pair;
            }
            if (!self::public_response($pair['before']) || !self::public_response($pair['after'])
                || !self::rss_only_selected($pair['before']['body'], $pair['after']['body'], $scope, $before[$scope], $after[$scope])) {
                return Runevel_Navigation_Model::error('feed_output_conflict', 409);
            }
            $requests[] = $pair;
            $posts = get_posts(array('post_type' => 'post', 'post_status' => 'publish', 'has_password' => false,
                'posts_per_page' => min(100, max(1, (int) get_option('posts_per_rss', 10))),
                'orderby' => 'date', 'order' => 'DESC', 'suppress_filters' => false));
            foreach ($posts as $post) {
                $ids[] = array('kind' => 'post', 'id' => $post->ID, 'taxonomy' => '');
            }
        } elseif ($scope === 'head_cleanup') {
            $post = self::sample_post();
            $urls = array(home_url('/') => '');
            if ($post) {
                $urls[get_permalink($post)] = 'post:' . $post->ID;
                $ids[] = array('kind' => 'post', 'id' => $post->ID, 'taxonomy' => '');
            }
            foreach ($urls as $url => $object) {
                $pair = self::pair($before, $after, $url, 'GET', $context);
                if (is_wp_error($pair)) {
                    return $pair;
                }
                if (!self::public_response($pair['before'], $object) || !self::public_response($pair['after'], $object)
                    || !self::head_only_selected($pair['before'], $pair['after'], $input['option'])) {
                    return Runevel_Navigation_Model::error('head_output_conflict', 409);
                }
                $requests[] = $pair;
            }
        } elseif ($scope === 'attachment') {
            $id = $input['attachment_id'];
            $pair = self::pair($before, $after, get_attachment_link($id), 'HEAD', $context);
            if (is_wp_error($pair)) {
                return $pair;
            }
            $row = self::row($after, 'attachments', 'attachment_id', $id);
            if ($row !== null && (($row['policy'] === 'gone'
                    && ($pair['after']['status'] !== 410 || $pair['after']['location'] !== ''))
                || ($row['policy'] !== 'gone' && ($pair['after']['status'] !== 301 || $pair['after']['location'] !== $row['target'])))) {
                return Runevel_Navigation_Model::error('attachment_output_conflict', 409);
            }
            $requests[] = $pair;
            if ($row !== null && $row['policy'] !== 'gone') {
                $target = self::pair($before, $after, $row['target'], 'HEAD', $context, $row['policy'] === 'parent');
                if (is_wp_error($target)) {
                    return $target;
                }
                $post = get_post($id);
                $object = $row['policy'] === 'parent' ? 'post:' . (int) $post->post_parent : '';
                if (!self::public_response($target['before'], $object) || !self::public_response($target['after'], $object)) {
                    return Runevel_Navigation_Model::error('attachment_target', 409);
                }
                $requests[] = $target;
            }
        } elseif ($scope === 'category_map') {
            $terms = array_unique(array_merge(array_column($before['category_map'], 'term_id'), array_column($after['category_map'], 'term_id')));
            foreach ($terms as $id) {
                $old = self::row($before, 'category_map', 'term_id', $id);
                $new = self::row($after, 'category_map', 'term_id', $id);
                $paths = array_unique(array_filter(array($old['old_path'] ?? null, $old['new_path'] ?? null,
                    $new['old_path'] ?? null, $new['new_path'] ?? null)));
                foreach ($paths as $path) {
                    $pair = self::pair($before, $after, Runevel_Redirect_Model::origin() . $path, 'HEAD', $context);
                    if (is_wp_error($pair)) {
                        return $pair;
                    }
                    // A new mapping must start at the real public archive so its inverse remains restorable.
                    if ($new && !$old && $path === $new['old_path']
                        && !self::public_response($pair['before'], 'term:category:' . $id)) {
                        return Runevel_Navigation_Model::error('map_source', 409);
                    }
                    // A newly claimed destination must be an actual native 404, never another archive/page.
                    if ($new && $path === $new['new_path'] && (!$old || $path !== $old['new_path'])
                        && ($pair['before']['status'] !== 404 || $pair['before']['location'] !== '')) {
                        return Runevel_Navigation_Model::error('map_collision', 409);
                    }
                    if ($new && $path === $new['new_path']
                        && !self::public_response($pair['after'], 'term:category:' . $id)) {
                        return Runevel_Navigation_Model::error('map_archive', 409);
                    }
                    if ($new && $path === $new['old_path'] && ($pair['after']['status'] !== 301
                        || $pair['after']['location'] !== Runevel_Redirect_Model::origin() . $new['new_path'])) {
                        return Runevel_Navigation_Model::error('map_redirect', 409);
                    }
                    if (!$new && $path === $old['old_path']
                        && !self::public_response($pair['after'], 'term:category:' . $id)) {
                        return Runevel_Navigation_Model::error('map_restore', 409);
                    }
                    if ($old && $path === $old['new_path'] && (!$new || $path !== $new['new_path'])
                        && ($pair['after']['status'] !== 404 || $pair['after']['location'] !== '')) {
                        return Runevel_Navigation_Model::error('map_restore', 409);
                    }
                    $requests[] = $pair;
                }
            }
            if ($terms === array()) {
                $pair = self::pair($before, $after, home_url('/'), 'HEAD', $context);
                if (is_wp_error($pair)) {
                    return $pair;
                }
                $requests[] = $pair;
            }
        } else {
            return Runevel_Navigation_Model::error('scope');
        }
        foreach ($requests as $pair) {
            foreach (array('before', 'after') as $side) {
                if (preg_match('/^post:([1-9][0-9]*)$/D', $pair[$side]['queried_object'], $match)) {
                    $ids[] = array('kind' => 'post', 'id' => (int) $match[1], 'taxonomy' => '');
                } elseif (preg_match('/^term:([a-z0-9_-]+):([1-9][0-9]*)$/D', $pair[$side]['queried_object'], $match)) {
                    $ids[] = array('kind' => 'term', 'id' => (int) $match[2], 'taxonomy' => $match[1]);
                }
            }
        }
        $unique = array();
        foreach ($ids as $id) {
            $unique[$id['kind'] . ':' . $id['id'] . ':' . $id['taxonomy']] = $id;
        }
        ksort($unique);
        return array('scope' => $scope, 'components' => $components, 'requests' => $requests, 'typed_ids' => array_values($unique));
    }

    private static function head_only_selected(array $old, array $new, string $option): bool
    {
        if ($old['content_type'] !== $new['content_type'] || $old['headers']['x-robots-tag'] !== $new['headers']['x-robots-tag']) {
            return false;
        }
        if (str_ends_with($option, '_header')) {
            return $old['body'] === $new['body']
                && self::other_links($old['headers']['link'], $option) === self::other_links($new['headers']['link'], $option);
        }
        if ($old['headers'] !== $new['headers']) {
            return false;
        }
        // Only the real head may differ; literal lookalikes inside a body remain exact bytes.
        if (!preg_match('~\A(.*?<head\b[^>]*>)(.*?)(</head\s*>.*)\z~is', $old['body'], $left)
            || !preg_match('~\A(.*?<head\b[^>]*>)(.*?)(</head\s*>.*)\z~is', $new['body'], $right)) {
            return $old['body'] === $new['body'];
        }
        return $left[1] === $right[1] && $left[3] === $right[3]
            && Runevel_Navigation_Output::clean_head_fragment($left[2], $option)
                === Runevel_Navigation_Output::clean_head_fragment($right[2], $option);
    }

    private static function other_links(array $links, string $option): array
    {
        return array_values(array_filter($links, static function (string $value) use ($option): bool {
            $parameters = strpos($value, '>') === false ? '' : substr($value, strpos($value, '>') + 1);
            if ($option === 'shortlink_header') {
                return !preg_match('~;\s*rel=["\']?shortlink(?:["\']|\s|;|$)~i', $parameters);
            }
            return !preg_match('~;\s*rel=["\']?https://api\.w\.org/(?:["\']|\s|;|$)~i', $parameters)
                && !(preg_match('~;\s*rel=["\']?alternate(?:["\']|\s|;|$)~i', $parameters)
                    && preg_match('~;\s*type=["\']?application/json(?:["\']|\s|;|$)~i', $parameters));
        }));
    }

    /** Compare feed structure and item output after removing only the selected own prefix/suffix. */
    private static function rss_only_selected(string $old, string $new, string $scope, array $before, array $after): bool
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $documents = array();
            foreach (array($old, $new) as $index => $xml) {
                if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
                    return false;
                }
                $document = new DOMDocument();
                if (!$document->loadXML($xml, LIBXML_NONET) || $document->documentElement->tagName !== 'rss') {
                    return false;
                }
                $xpath = new DOMXPath($document);
                foreach ($xpath->query('/rss/channel/item') as $item) {
                    $title = $xpath->evaluate('string(title)', $item);
                    $url = $xpath->evaluate('string(link)', $item);
                    if (!Runevel_SEO_Indexing::same_origin($url) || is_wp_error(Runevel_Redirect_Model::literal_destination($url))) {
                        return false;
                    }
                    $config = $index === 0 ? $before : $after;
                    $fragment = $config['enabled'] ? '<p class="runevel-feed-attribution ' . $scope . '">'
                        . strtr(esc_html(str_replace('&', '&amp;', (string) ($config['template']))), array('{title}' => esc_html(str_replace('&', '&amp;', (string) (wp_strip_all_tags($title)))),
                            '{url}' => '<a href="' . esc_url(str_replace('&', '&amp;', (string) ($url))) . '">' . esc_html($url) . '</a>')) . '</p>' : '';
                    foreach ($xpath->query('description|*[local-name()="encoded" and namespace-uri()="http://purl.org/rss/1.0/modules/content/"]', $item) as $node) {
                        $content = $node->textContent;
                        if ($fragment !== '') {
                            if ($scope === 'feed_before' && str_starts_with($content, $fragment)) {
                                $content = substr($content, strlen($fragment));
                            } elseif ($scope === 'feed_after' && str_ends_with($content, $fragment)) {
                                $content = substr($content, 0, -strlen($fragment));
                            } else {
                                return false;
                            }
                        }
                        while ($node->firstChild) {
                            $node->removeChild($node->firstChild);
                        }
                        $node->appendChild($document->createTextNode($content));
                    }
                }
                $documents[] = $document->C14N();
            }
            return is_string($documents[0]) && $documents[0] === $documents[1];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
