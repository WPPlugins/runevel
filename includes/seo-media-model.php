<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Local image facts and explicit content occurrences; never infer descriptions from names. */
final class Runevel_Media_Model
{
    public const MAX_BATCH = 100;
    public const FIELDS = array('alt', 'title', 'caption', 'description');

    public static function error(string $field, int $status = 400): WP_Error
    {
        return new WP_Error('navira_media_' . $field, Runevel_Copy::text('seo.error.validation'), array('status' => $status, 'field' => $field));
    }

    public static function text($value): bool
    {
        return is_string($value) && strlen($value) <= 8192 && wp_check_invalid_utf8($value) === $value
            && !preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)
            && wp_strip_all_tags($value) === $value;
    }

    public static function edit_source($value): ?array
    {
        if (!is_array($value) || !in_array($value['kind'] ?? null, array('editor', 'ai'), true)
            || ($value['verified'] ?? null) !== true) {
            return null;
        }
        return array('kind' => $value['kind'], 'verified' => true);
    }

    public static function digest($value): string { return hash('sha256', wp_json_encode($value)); }

    public static function image(int $id)
    {
        global $wpdb;
        clean_post_cache($id);
        $post = get_post($id);
        if (!$post instanceof WP_Post || $post->post_type !== 'attachment' || !wp_attachment_is_image($id)
            || !current_user_can('runevel_read') || !current_user_can('read_post', $id)) { return self::error('attachment', 404); }
        $uploads = wp_get_upload_dir();
        $base = realpath($uploads['basedir']);
        $declared = get_attached_file($id, true);
        $file = is_string($declared) ? realpath($declared) : false;
        if (!$base || !$file || !str_starts_with($file, $base . DIRECTORY_SEPARATOR) || !is_file($file)
            || !is_readable($file) || filesize($file) > 104857600) { return self::error('file', 409); }
        for ($part = $declared; strlen($part) >= strlen($base); $part = dirname($part)) {
            if (is_link($part)) { return self::error('file', 409); }
            if ($part === dirname($part)) { break; }
        }
        $size = wp_getimagesize($file);
        if (!is_array($size) || $size[0] < 1 || $size[1] < 1) { return self::error('file', 409); }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The media approval records current attachment/source rows and bounded candidate references before native parsing; fresh bytes are required for revision and occurrence checks. */ $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $id), ARRAY_A);
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The media approval records current attachment/source rows and bounded candidate references before native parsing; fresh bytes are required for revision and occurrence checks. */ $meta = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->postmeta} WHERE post_id=%d ORDER BY meta_id", $id), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($row) || !is_array($meta)) { return self::error('read', 409); }
        $alt_rows = array_values(array_filter($meta, static fn($v) => $v['meta_key'] === '_wp_attachment_image_alt'));
        if (count($alt_rows) > 1) { return self::error('version', 409); }
        $facts = array('attachment_id' => $id, 'post' => $row, 'meta' => $meta,
            'file_sha256' => hash_file('sha256', $file), 'file_bytes' => filesize($file),
            'width' => (int) $size[0], 'height' => (int) $size[1], 'filename' => basename($file),
            'alt_present' => count($alt_rows) === 1, 'alt' => $alt_rows[0]['meta_value'] ?? '',
            'title' => $post->post_title, 'caption' => $post->post_excerpt, 'description' => $post->post_content);
        $facts['version'] = self::digest($facts);
        return $facts;
    }

    private static function attachment(WP_HTML_Processor $html): int
    {
        $class = $html->get_attribute('class');
        $id = is_string($class) && preg_match('/(?:^|\s)wp-image-([1-9][0-9]*)(?:\s|$)/', $class, $match) === 1 ? (int) $match[1] : 0;
        $src = $html->get_attribute('src');
        if (!is_string($src) || $src === '') { return 0; }
        if ($id === 0) { $id = attachment_url_to_postid($src); }
        if ($id < 1) { return 0; }
        // A copied class alone does not establish that this is the selected local image.
        $urls = array(wp_get_attachment_url($id));
        $metadata = wp_get_attachment_metadata($id);
        if (is_array($metadata)) {
            foreach (array_keys($metadata['sizes'] ?? array()) as $name) {
                $image = wp_get_attachment_image_src($id, $name);
                if (is_array($image)) { $urls[] = $image[0]; }
            }
        }
        return in_array($src, $urls, true) ? $id : 0;
    }

    public static function occurrences(int $post_id)
    {
        clean_post_cache($post_id);
        $post = get_post($post_id);
        if (!$post instanceof WP_Post || in_array($post->post_type, array('attachment', 'revision'), true)
            || !current_user_can('read_post', $post_id)) { return self::error('context', 403); }
        $html = WP_HTML_Processor::create_fragment($post->post_content);
        if (!$html) { return self::error('html', 409); }
        $rows = array(); $index = 0; $anchor = null;
        while ($html->next_tag()) {
            $breadcrumbs = $html->get_breadcrumbs();
            if ($html->get_tag() === 'A') {
                $anchor = array('href' => $html->get_attribute('href'), 'label' => $html->get_attribute('aria-label'),
                    'labelledby' => $html->get_attribute('aria-labelledby'), 'title' => $html->get_attribute('title'));
            }
            if (!in_array('A', $breadcrumbs, true)) { $anchor = null; }
            if ($html->get_tag() !== 'IMG') { continue; }
            $alt = $html->get_attribute('alt');
            $row = array('post_id' => $post_id, 'index' => $index++, 'attachment_id' => self::attachment($html),
                'alt' => $alt, 'title' => $html->get_attribute('title'), 'src' => $html->get_attribute('src'),
                'decorative' => $alt === '', 'linked' => $anchor !== null, 'anchor' => $anchor,
                'context' => $post->post_title, 'context_url' => get_permalink($post),
                'content_version' => hash('sha256', $post->post_content));
            $row['version'] = self::digest($row); $rows[] = $row;
        }
        if ($html->get_last_error() !== null || $html->paused_at_incomplete_token()) { return self::error('html', 409); }
        return $rows;
    }

    /** Read-only admin inventory, paginated for installations of any size. */
    public static function inventory(int $offset = 0, int $limit = 25)
    {
        if (!current_user_can('runevel_read')) { return self::error('forbidden', 403); }
        if ($offset < 0 || $limit < 1 || $limit > 100) { return self::error('input'); }
        $ids = get_posts(array('post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image',
            'numberposts' => $limit, 'offset' => $offset, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ids'));
        $result = array();
        foreach ($ids as $id) {
            $image = self::image((int) $id);
            if (is_wp_error($image)) {
                if ($image->get_error_code() === 'navira_media_attachment') { continue; }
                return $image;
            }
            $usages = self::usages((int) $id);
            if (is_wp_error($usages)) { return $usages; }
            $result[] = array_merge(self::public_image($image), array('occurrences' => $usages));
        }
        return array('offset' => $offset, 'next_offset' => count($ids) === $limit ? $offset + $limit : null, 'items' => $result);
    }

    public static function public_image(array $image): array
    {
        return array_intersect_key($image, array_flip(array('attachment_id', 'version', 'filename', 'width', 'height',
            'alt_present', 'alt', 'title', 'caption', 'description')));
    }

    public static function usages(int $attachment_id, bool $lock = false)
    {
        global $wpdb;
        $image = self::image($attachment_id);
        if (is_wp_error($image)) { return $image; }
        $urls = array((string) wp_get_attachment_url($attachment_id));
        $metadata = wp_get_attachment_metadata($attachment_id);
        foreach (array_keys(is_array($metadata) ? ($metadata['sizes'] ?? array()) : array()) as $size) {
            $source = wp_get_attachment_image_src($attachment_id, $size);
            if (is_array($source)) { $urls[] = $source[0]; }
        }
        $predicates = array('post_content LIKE %s', 'post_content LIKE %s');
        $values = array('%' . $wpdb->esc_like('wp-image-' . $attachment_id) . '%', '%' . $wpdb->esc_like('[gallery') . '%');
        foreach (array_unique($urls) as $url) {
            $predicates[] = 'post_content LIKE %s'; $values[] = '%' . $wpdb->esc_like($url) . '%';
        }
        $predicates[] = "EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id={$wpdb->posts}.ID AND m.meta_key='_thumbnail_id' AND m.meta_value=%s)";
        $values[] = (string) $attachment_id;
        $result = array(); $after = 0; $seen = 0;
        // Read only candidate references; native parsing below excludes copied classes and unrelated galleries.
        while (true) {
            $query = "SELECT ID FROM {$wpdb->posts} WHERE ID>%d AND post_type NOT IN ('attachment','revision') AND ("
                . implode(' OR ', $predicates) . ') ORDER BY ID LIMIT 100' . ($lock ? ' FOR UPDATE' : '');
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Predicates are fixed SQL fragments with placeholders; all LIKE/data operands are supplied to prepare().
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- The media approval records current attachment/source rows and bounded candidate references before native parsing; fresh bytes are required for revision and occurrence checks. */ $ids = $wpdb->get_col($wpdb->prepare($query, array_merge(array($after), $values)));
            if ($wpdb->last_error !== '') { return self::error('read', 409); }
            foreach ($ids as $id) {
                $after = (int) $id;
                if (++$seen > 10000) { return self::error('inventory_limit', 409); }
                if (!current_user_can('read_post', $after)) { continue; }
                $rows = self::occurrences($after);
                if (is_wp_error($rows)) { return $rows; }
                foreach ($rows as $row) {
                    if ($row['attachment_id'] === $attachment_id) { $result[] = $row; }
                }
                $references = self::references($after, $attachment_id);
                if (is_wp_error($references)) { return $references; }
                foreach ($references as $reference) { $result[] = $reference; }
            }
            if (count($ids) < 100) { break; }
        }
        return $result;
    }

    /** Configured native references are facts, not proof of a theme's rendered attributes. */
    private static function references(int $post_id, int $attachment_id)
    {
        $post = get_post($post_id); $kinds = array();
        $thumbnail = (int) get_post_thumbnail_id($post_id);
        if ($thumbnail === $attachment_id) { $kinds[] = 'featured'; }
        if (has_shortcode($post->post_content, 'gallery')) {
            preg_match_all('/' . get_shortcode_regex(array('gallery')) . '/s', $post->post_content, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                if ($match[1] === '[' && $match[6] === ']') { continue; }
                $attrs = shortcode_parse_atts($match[3]);
                if (!is_array($attrs)) { return self::error('context', 409); }
                $include = wp_parse_id_list(!empty($attrs['ids']) ? $attrs['ids'] : ($attrs['include'] ?? ''));
                if ($include !== array()) { $present = in_array($attachment_id, $include, true); }
                else {
                    $parent = isset($attrs['id']) ? (int) $attrs['id'] : $post_id;
                    $attachment = get_post($attachment_id);
                    $present = $attachment instanceof WP_Post && $attachment->post_status === 'inherit'
                        && (int) $attachment->post_parent === $parent
                        && !in_array($attachment_id, wp_parse_id_list($attrs['exclude'] ?? ''), true);
                }
                if ($present) { $kinds[] = 'gallery'; }
            }
        }
        $rows = array();
        foreach ($kinds as $index => $kind) {
            $row = array('post_id' => $post_id, 'index' => -1 - $index, 'attachment_id' => $attachment_id,
                'editable' => false, 'kind' => $kind, 'alt' => null, 'title' => null, 'src' => null,
                'decorative' => false, 'linked' => false, 'anchor' => null,
                'context' => $post->post_title, 'context_url' => get_permalink($post),
                'content_version' => hash('sha256', $post->post_content), 'thumbnail_id' => $thumbnail);
            $row['version'] = self::digest($row); $rows[] = $row;
        }
        return $rows;
    }

    private static function rewrite_fragment(string $content, array $edits, int &$index)
    {
        $html = WP_HTML_Processor::create_fragment($content);
        if (!$html) { return self::error('html', 409); }
        while ($html->next_tag('IMG')) {
            $edit = $edits[$index++] ?? null;
            if ($edit === null) { continue; }
            if (self::attachment($html) !== $edit['attachment_id']) { return self::error('context', 409); }
            foreach (array('alt', 'title') as $key) {
                if (array_key_exists($key, $edit['fields'])) { $html->set_attribute($key, $edit['fields'][$key]); }
            }
        }
        return $html->get_last_error() !== null || $html->paused_at_incomplete_token()
            ? self::error('html', 409) : $html->get_updated_html();
    }

    private static function blocks(array $blocks, array $edits, int &$index)
    {
        foreach ($blocks as &$block) {
            $inner = 0; $start = $index;
            foreach ($block['innerContent'] as &$fragment) {
                if ($fragment === null) {
                    $child = self::blocks(array($block['innerBlocks'][$inner]), $edits, $index);
                    if (is_wp_error($child)) { return $child; }
                    $block['innerBlocks'][$inner++] = $child[0];
                } else {
                    $value = self::rewrite_fragment($fragment, $edits, $index);
                    if (is_wp_error($value)) { return $value; }
                    $fragment = $value;
                }
            }
            unset($fragment);
            $block['innerHTML'] = implode('', array_filter($block['innerContent'], 'is_string'));
            if ($block['blockName'] === 'core/image' && $index === $start + 1 && isset($edits[$start])) {
                foreach (array('alt', 'title') as $key) {
                    if (isset($block['attrs'][$key]) && array_key_exists($key, $edits[$start]['fields'])) {
                        $block['attrs'][$key] = $edits[$start]['fields'][$key];
                    }
                }
            }
        }
        unset($block);
        return $blocks;
    }

    public static function rewrite(string $content, array $edits)
    {
        $index = 0;
        $blocks = self::blocks(parse_blocks($content), $edits, $index);
        return is_wp_error($blocks) ? $blocks : serialize_blocks($blocks);
    }

    /** Validate all requested objects before creating any approval or writing author content. */
    public static function candidate(array $requests)
    {
        global $wpdb;
        if (!array_is_list($requests) || count($requests) < 1 || count($requests) > self::MAX_BATCH) { return self::error('input'); }
        $images = array(); $posts = array(); $edits = array(); $cards = array();
        foreach ($requests as $request) {
            if (!is_array($request) || array_diff(array_keys($request), array('attachment_id', 'version', 'fields', 'source', 'occurrences')) !== array()
                || !is_int($request['attachment_id'] ?? null) || isset($images[$request['attachment_id']])
                || !is_array($request['fields'] ?? null) || !is_array($request['occurrences'] ?? null)
                || !array_is_list($request['occurrences']) || count($request['occurrences']) > 100) { return self::error('input'); }
            $id = $request['attachment_id']; $image = self::image($id);
            if (is_wp_error($image)) { return $image; }
            if (!current_user_can('edit_post', $id)) { return self::error('forbidden', 403); }
            if (($request['version'] ?? null) !== $image['version']) { return self::error('version', 409); }
            if (array_diff(array_keys($request['fields']), self::FIELDS) !== array()) { return self::error('field'); }
            foreach ($request['fields'] as $field => $value) {
                if (!self::text($value)) { return self::error($field); }
                if ($field === 'alt' && $image['alt'] !== '' && $value !== $image['alt']) { return self::error('existing_alt', 409); }
            }
            if (self::edit_source($request['source'] ?? null) === null) { return self::error('source_verified'); }
            $usages = self::usages($id); if (is_wp_error($usages)) { return $usages; }
            $selected = array();
            foreach ($request['occurrences'] as $occurrence) {
                if (!is_array($occurrence) || !is_int($occurrence['post_id'] ?? null) || !is_int($occurrence['index'] ?? null)
                    || !is_array($occurrence['fields'] ?? null) || !is_bool($occurrence['decorative'] ?? null)
                    || array_diff(array_keys($occurrence), array('post_id', 'index', 'version', 'fields', 'decorative')) !== array()
                    || array_diff(array_keys($occurrence['fields']), array('alt', 'title')) !== array()) { return self::error('occurrence'); }
                $key = $occurrence['post_id'] . ':' . $occurrence['index'];
                $rows = array_values(array_filter($usages, static fn($row) => $row['post_id'] === $occurrence['post_id'] && $row['index'] === $occurrence['index']));
                if (count($rows) !== 1 || isset($selected[$key]) || isset($edits[$occurrence['post_id']][$occurrence['index']])) { return self::error('context', 409); }
                $before = $rows[0];
                if (($before['editable'] ?? true) !== true) { return self::error('context_conflict', 409); }
                if (!current_user_can('edit_post', $occurrence['post_id'])) { return self::error('forbidden', 403); }
                if (($occurrence['version'] ?? null) !== $before['version']) { return self::error('version', 409); }
                foreach ($occurrence['fields'] as $field => $value) {
                    if (!self::text($value)) { return self::error($field); }
                    if ($field === 'alt' && is_string($before['alt']) && $before['alt'] !== '' && $before['alt'] !== $value) { return self::error('existing_alt', 409); }
                }
                $alt = $occurrence['fields']['alt'] ?? $before['alt'];
                if ($occurrence['decorative'] !== ($alt === '') || !is_string($alt)) { return self::error('decorative'); }
                if ($before['linked'] && ($alt === '' || $before['anchor']['labelledby'] !== null
                    || (is_string($before['anchor']['label']) && $before['anchor']['label'] !== $alt))) { return self::error('accessible_name', 409); }
                $selected[$key] = true;
                $edits[$occurrence['post_id']][$occurrence['index']] = array('attachment_id' => $id, 'fields' => $occurrence['fields']);
                if (!isset($posts[$occurrence['post_id']])) {
                    /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The media approval records current attachment/source rows and bounded candidate references before native parsing; fresh bytes are required for revision and occurrence checks. */ $posts[$occurrence['post_id']] = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $occurrence['post_id']), ARRAY_A);
                }
                $cards[] = array('attachment_id' => $id, 'occurrence' => $before, 'before' => array('alt' => $before['alt'], 'title' => $before['title']),
                    'after' => array_merge(array('alt' => $before['alt'], 'title' => $before['title']), $occurrence['fields']));
            }
            $contexts = array_unique(array_column($usages, 'post_id'));
            if (isset($request['fields']['alt']) && $request['fields']['alt'] !== $image['alt']) {
                foreach ($usages as $usage) {
                    if (($usage['editable'] ?? true) !== true) { return self::error('context_conflict', 409); }
                }
            }
            if (isset($request['fields']['alt']) && $request['fields']['alt'] !== $image['alt'] && count($contexts) > 1) {
                foreach ($usages as $usage) {
                    if (!isset($selected[$usage['post_id'] . ':' . $usage['index']])) { return self::error('context_conflict', 409); }
                }
            }
            $after_image = array_merge(self::public_image($image), $request['fields']);
            if (array_key_exists('alt', $request['fields'])) { $after_image['alt_present'] = true; }
            // The new database revision exists only after apply; do not advertise the old hash as its revision.
            unset($after_image['version']);
            $cards[] = array('attachment_id' => $id, 'before' => self::public_image($image),
                'after' => $after_image, 'occurrence' => null);
            $images[$id] = $image;
        }
        $after_posts = $posts;
        foreach ($posts as $id => $row) {
            if (!is_array($row) || $wpdb->last_error !== '') { return self::error('read', 409); }
            $content = self::rewrite($row['post_content'], $edits[$id]);
            if (is_wp_error($content)) { return $content; }
            $after_posts[$id]['post_content'] = $content;
        }
        ksort($images); ksort($posts); ksort($after_posts);
        return array('images' => $images, 'posts' => $posts, 'after_posts' => $after_posts, 'cards' => $cards);
    }
}
