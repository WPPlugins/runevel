<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Typed opt-ins. Each edit changes exactly one declared output scope. */
final class Runevel_Navigation_Policy
{
    public const LIMIT = 100;
    public const HEAD = array(
        'generator' => 'wp_generator',
        'rsd' => 'rsd_link',
        'shortlink' => 'wp_shortlink_wp_head',
        'rest_discovery' => 'rest_output_link_wp_head',
        'feed_links' => 'feed_links',
        'extra_feed_links' => 'feed_links_extra',
        'oembed_discovery' => 'wp_oembed_add_discovery_links',
        'rest_header' => 'rest_output_link_header',
        'shortlink_header' => 'wp_shortlink_header',
    );
    private const KEYS = array('breadcrumbs', 'feed_before', 'feed_after', 'head_cleanup', 'attachments', 'category_map');

    public static function empty_config(): array
    {
        return array('breadcrumbs' => array(), 'feed_before' => array('enabled' => false, 'template' => ''),
            'feed_after' => array('enabled' => false, 'template' => ''),
            'head_cleanup' => array_fill_keys(array_keys(self::HEAD), false),
            'attachments' => array(), 'category_map' => array());
    }

    private static function keys(array $value, array $expected): bool
    {
        return count($value) === count($expected) && array_diff(array_keys($value), $expected) === array();
    }

    public static function feed(array $value)
    {
        if (!self::keys($value, array('enabled', 'template')) || !is_bool($value['enabled'])
            || !is_string($value['template']) || strlen($value['template']) > 2000
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value['template'])
            || wp_strip_all_tags($value['template']) !== $value['template']
            || preg_match('~(?:https?://|www\.|mailto:|javascript:)~i', $value['template'])) {
            return Runevel_Navigation_Model::error('feed');
        }
        $literal = str_replace(array('{title}', '{url}'), '', $value['template']);
        if (str_contains($literal, '{') || str_contains($literal, '}')
            || ($value['enabled'] && trim($value['template']) === '')) {
            return Runevel_Navigation_Model::error('feed');
        }
        return $value;
    }

    public static function path(string $value)
    {
        $path = Runevel_Redirect_Model::path($value);
        return !is_wp_error($path) && $path === $value && $path !== '/'
            && !Runevel_Redirect_Model::protected_path($path)
            && !str_contains($path, '?') && !str_contains($path, '#')
            ? $path : Runevel_Navigation_Model::error('map_path');
    }

    /** Storage validation never performs HTTP or mutates WordPress state. */
    public static function validate(array $value)
    {
        if (!self::keys($value, self::KEYS) || !is_array($value['head_cleanup'])
            || !self::keys($value['head_cleanup'], array_keys(self::HEAD))) {
            return Runevel_Navigation_Model::error('config');
        }
        foreach ($value['head_cleanup'] as $enabled) {
            if (!is_bool($enabled)) {
                return Runevel_Navigation_Model::error('config');
            }
        }
        foreach (array('feed_before', 'feed_after') as $key) {
            if (!is_array($value[$key]) || is_wp_error(self::feed($value[$key]))) {
                return Runevel_Navigation_Model::error('feed');
            }
        }
        foreach (array('breadcrumbs', 'attachments', 'category_map') as $key) {
            if (!is_array($value[$key]) || !array_is_list($value[$key]) || count($value[$key]) > self::LIMIT) {
                return Runevel_Navigation_Model::error('config_limit');
            }
        }
        $seen = array();
        foreach ($value['breadcrumbs'] as $row) {
            if (!is_array($row) || !self::keys($row, array('post_id', 'selection'))
                || !is_int($row['post_id']) || $row['post_id'] < 1 || isset($seen[$row['post_id']])
                || !is_array($row['selection'])) {
                return Runevel_Navigation_Model::error('breadcrumbs');
            }
            $selection = Runevel_Navigation_Model::selection($row['selection']);
            if (is_wp_error($selection) || $selection !== $row['selection']) {
                return Runevel_Navigation_Model::error('breadcrumbs');
            }
            $seen[$row['post_id']] = true;
        }
        $seen = array();
        foreach ($value['attachments'] as $row) {
            if (!is_array($row) || !self::keys($row, array('attachment_id', 'policy', 'target'))
                || !is_int($row['attachment_id']) || $row['attachment_id'] < 1 || isset($seen[$row['attachment_id']])
                || !in_array($row['policy'], array('parent', 'file', 'gone'), true)
                || !is_string($row['target']) || ($row['policy'] === 'gone' && $row['target'] !== '')
                || ($row['policy'] !== 'gone' && (!Runevel_SEO_Indexing::same_origin($row['target'])
                    || is_wp_error(Runevel_Redirect_Model::literal_destination($row['target']))))) {
                return Runevel_Navigation_Model::error('attachment');
            }
            $seen[$row['attachment_id']] = true;
        }
        $seen = array();
        $paths = array();
        foreach ($value['category_map'] as $row) {
            if (!is_array($row) || !self::keys($row, array('term_id', 'old_path', 'new_path'))
                || !is_int($row['term_id']) || $row['term_id'] < 1 || isset($seen[$row['term_id']])
                || !is_string($row['old_path']) || !is_string($row['new_path'])
                || is_wp_error(self::path($row['old_path'])) || is_wp_error(self::path($row['new_path']))
                || $row['old_path'] === $row['new_path']
                || isset($paths[$row['old_path']]) || isset($paths[$row['new_path']])) {
                return Runevel_Navigation_Model::error('category_map');
            }
            $seen[$row['term_id']] = true;
            $paths[$row['old_path']] = $paths[$row['new_path']] = true;
        }
        return $value;
    }

    public static function selection(array $config, int $post_id): array
    {
        foreach ($config['breadcrumbs'] as $row) {
            if ($row['post_id'] === $post_id) {
                return $row['selection'];
            }
        }
        return array();
    }

    /** Apply one declared edit; all unselected configuration remains byte-for-byte equivalent. */
    public static function edit(array $config, string $scope, array $input)
    {
        if (is_wp_error(self::validate($config))) {
            return Runevel_Navigation_Model::error('config', 409);
        }
        $next = $config;
        if ($scope === 'breadcrumb') {
            if (!self::keys($input, array('post_id', 'selection')) || !is_int($input['post_id']) || $input['post_id'] < 1
                || ($input['selection'] !== null && !is_array($input['selection']))) {
                return Runevel_Navigation_Model::error('breadcrumbs');
            }
            $next['breadcrumbs'] = array_values(array_filter($config['breadcrumbs'],
                static fn($row) => $row['post_id'] !== $input['post_id']));
            if ($input['selection'] !== null) {
                $selected = Runevel_Navigation_Model::selection($input['selection']);
                if (is_wp_error($selected)) {
                    return $selected;
                }
                $next['breadcrumbs'][] = array('post_id' => $input['post_id'], 'selection' => $selected);
            }
        } elseif (in_array($scope, array('feed_before', 'feed_after'), true)) {
            $next[$scope] = self::feed($input);
            if (is_wp_error($next[$scope])) {
                return $next[$scope];
            }
        } elseif ($scope === 'head_cleanup') {
            if (!self::keys($input, array('option', 'enabled')) || !is_string($input['option'])
                || !array_key_exists($input['option'], self::HEAD) || !is_bool($input['enabled'])) {
                return Runevel_Navigation_Model::error('head_option');
            }
            $next['head_cleanup'][$input['option']] = $input['enabled'];
        } elseif ($scope === 'attachment') {
            if (!self::keys($input, array('attachment_id', 'policy')) || !is_int($input['attachment_id'])
                || $input['attachment_id'] < 1 || !in_array($input['policy'], array('keep', 'parent', 'file', 'gone'), true)) {
                return Runevel_Navigation_Model::error('attachment');
            }
            $next['attachments'] = array_values(array_filter($config['attachments'],
                static fn($row) => $row['attachment_id'] !== $input['attachment_id']));
            if ($input['policy'] !== 'keep') {
                $post = get_post($input['attachment_id']);
                if (!$post instanceof WP_Post || $post->post_type !== 'attachment'
                    || !Runevel_Navigation_Model::public_post($post)
                    || is_wp_error(Runevel_Navigation_Model::post_chain($post))) {
                    return Runevel_Navigation_Model::error('attachment');
                }
                $parent = get_post((int) $post->post_parent);
                if ($input['policy'] === 'parent' && !Runevel_Navigation_Model::public_post($parent)) {
                    return Runevel_Navigation_Model::error('private_ancestor');
                }
                $target = $input['policy'] === 'gone' ? '' : ($input['policy'] === 'parent'
                    ? get_permalink($parent) : wp_get_attachment_url($post->ID));
                $next['attachments'][] = array_merge($input, array('target' => $target));
            }
        } elseif ($scope === 'category_map') {
            if (!self::keys($input, array('rows')) || !is_array($input['rows']) || !array_is_list($input['rows'])) {
                return Runevel_Navigation_Model::error('category_map');
            }
            $next['category_map'] = $input['rows'];
            foreach ($next['category_map'] as &$row) {
                if (!is_array($row) || !is_string($row['old_path'] ?? null) || !is_string($row['new_path'] ?? null)) {
                    return Runevel_Navigation_Model::error('category_map');
                }
                foreach (array('old_path', 'new_path') as $key) {
                    $normalized = Runevel_Redirect_Model::path($row[$key]);
                    if (is_wp_error($normalized)) {
                        return $normalized;
                    }
                    $row[$key] = $normalized;
                }
            }
            unset($row);
        } else {
            return Runevel_Navigation_Model::error('scope');
        }
        $valid = self::validate($next);
        if (is_wp_error($valid)) {
            return $valid;
        }
        foreach (array('breadcrumbs' => 'post_id', 'attachments' => 'attachment_id', 'category_map' => 'term_id') as $key => $id_key) {
            // A repeated edit does not manufacture a new revision by moving a row.
            usort($next[$key], static fn($left, $right) => ($left[$id_key] ?? 0) <=> ($right[$id_key] ?? 0));
        }
        return $next;
    }

    /** Public source objects and versions are frozen by hash, never copied into a public preview. */
    public static function dependencies(string $scope, array $input, array $candidate)
    {
        $valid = self::validate($candidate);
        $owner = Runevel_SEO_Owner::read();
        if (is_wp_error($valid) || is_wp_error($owner)) {
            return Runevel_Navigation_Model::error('dependencies', 409);
        }
        $objects = array();
        if ($scope === 'breadcrumb') {
            if (($owner['groups']['breadcrumbs']['mode'] ?? '') !== 'active') {
                return Runevel_Navigation_Model::error('ownership', 409);
            }
            $id = $input['post_id'];
            $post = get_post($id);
            $items = Runevel_Navigation_Model::post_items($id, self::selection($candidate, $id));
            if (is_wp_error($items)) {
                // Removing a saved primary is allowed only if the real post remains public.
                if ($input['selection'] !== null || !Runevel_Navigation_Model::public_post($post)) {
                    return $items;
                }
                $parents = Runevel_Navigation_Model::post_chain($post);
                if (is_wp_error($parents)) {
                    return $parents;
                }
                $items = array_map(static fn($parent) => array('kind' => 'post', 'id' => $parent->ID), $parents);
                $items[] = array('kind' => 'post', 'id' => $id);
            }
            foreach ($items as $item) {
                if ($item['kind'] === 'post') {
                    $actual = get_post($item['id']);
                    $objects['post:' . $item['id']] = array('post' => $actual->to_array(),
                        'terms' => wp_get_object_terms($item['id'], get_object_taxonomies($actual->post_type)));
                } elseif ($item['kind'] === 'term') {
                    $selected = self::selection($candidate, $id);
                    $objects['term:' . $item['id']] = get_term($item['id'], $selected['primary_taxonomy'])->to_array();
                }
            }
        } elseif ($scope === 'attachment') {
            $post = get_post($input['attachment_id']);
            if (!$post instanceof WP_Post || $post->post_type !== 'attachment'
                || !Runevel_Navigation_Model::public_post($post)
                || is_wp_error(Runevel_Navigation_Model::post_chain($post))) {
                return Runevel_Navigation_Model::error('attachment');
            }
            $parent = get_post((int) $post->post_parent);
            if ($input['policy'] === 'parent' && !Runevel_Navigation_Model::public_post($parent)) {
                return Runevel_Navigation_Model::error('private_ancestor');
            }
            $url = $input['policy'] === 'parent' ? get_permalink($parent) : wp_get_attachment_url($post->ID);
            if (in_array($input['policy'], array('parent', 'file'), true)
                && (!is_string($url) || !Runevel_SEO_Indexing::same_origin($url)
                    || is_wp_error(Runevel_Redirect_Model::literal_destination($url)))) {
                return Runevel_Navigation_Model::error('attachment_url');
            }
            $objects['attachment:' . $post->ID] = array('post' => $post->to_array(),
                'parent' => $parent instanceof WP_Post ? $parent->to_array() : null,
                'metadata' => wp_get_attachment_metadata($post->ID), 'file_url' => wp_get_attachment_url($post->ID));
        } elseif ($scope === 'category_map') {
            if (($owner['groups']['redirects']['mode'] ?? '') !== 'active') {
                return Runevel_Navigation_Model::error('ownership', 409);
            }
            foreach ($candidate['category_map'] as $row) {
                $chain = Runevel_Navigation_Model::term_chain($row['term_id'], 'category');
                if (is_wp_error($chain)) {
                    return $chain;
                }
                $url = Runevel_Navigation_Output::core_term_link($row['term_id'], 'category');
                if (is_wp_error($url) || !is_string($url) || !Runevel_SEO_Indexing::same_origin($url)
                    || is_wp_error(Runevel_Redirect_Model::literal_destination($url))
                    || Runevel_Redirect_Model::path((string) wp_parse_url($url, PHP_URL_PATH)) !== $row['old_path']) {
                    return Runevel_Navigation_Model::error('map_source', 409);
                }
                foreach ($chain as $term) {
                    $objects['term:' . $term->term_id] = $term->to_array();
                }
            }
        } elseif (!in_array($scope, array('feed_before', 'feed_after', 'head_cleanup'), true)) {
            return Runevel_Navigation_Model::error('scope');
        }
        $environment = array();
        foreach (array('home', 'siteurl', 'permalink_structure', 'category_base', 'show_on_front', 'page_on_front',
            'wp_attachment_pages_enabled', 'blogname') as $key) {
            $environment[$key] = get_option($key);
        }
        $schema = array();
        foreach (get_post_types(array(), 'objects') as $name => $type) {
            $schema['post_type:' . $name] = array($type->public, $type->publicly_queryable, $type->hierarchical, $type->rewrite);
        }
        foreach (get_taxonomies(array(), 'objects') as $name => $tax) {
            $schema['taxonomy:' . $name] = array($tax->public, $tax->publicly_queryable, $tax->hierarchical, $tax->rewrite, $tax->object_type);
        }
        $typed_ids = array();
        foreach ($objects as $key => $object) {
            list($kind, $id) = explode(':', $key, 2);
            $typed_ids[] = array('kind' => $kind === 'attachment' ? 'post' : $kind,
                'id' => (int) $id, 'taxonomy' => $kind === 'term' ? $object['taxonomy'] : '');
            if ($kind === 'attachment' && is_array($object['parent']) && (int) $object['parent']['ID'] > 0) {
                $typed_ids[] = array('kind' => 'post', 'id' => (int) $object['parent']['ID'], 'taxonomy' => '');
            }
        }
        return array('blog_id' => get_current_blog_id(), 'origin' => Runevel_Redirect_Model::origin(),
            'typed_ids' => $typed_ids,
            'content_sha256' => hash('sha256', wp_json_encode($objects)),
            'schema_sha256' => hash('sha256', wp_json_encode($schema)),
            'environment_sha256' => hash('sha256', wp_json_encode($environment)),
            'owner_sha256' => hash('sha256', $owner['_raw'] ?? ''));
    }
}
