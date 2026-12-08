<?php

declare(strict_types=1);

if (!defined('ABSPATH')) { exit; }

/** Independently authored format adapter. No vendor implementation is bundled.
 * Field identifiers are factual bindings, not copied algorithms or UI text.
 * Sources: developer.yoast.com/customization/apis/metadata-api/;
 * rankmath.com/docs/filters-and-hooks/frontend/meta-data/;
 * seopress.org/support/guides/list-of-all-post-metas-generated-by-seopress/;
 * github.com/awesomemotive/all-in-one-seo-pack (Common/Models/Post.php).
 * Exact release-format fixtures: Yoast28.4, RankMath1.0.278, AIOSEO5.0.1.1, SEOPress10.2.
 * A format binding alone does not certify a live installation.
 */
final class Runevel_SEO_Import_Model
{
    public const MAX_BYTES = 1048576;
    public const MAX_OBJECTS = 100;
    public const RELEASES = array('yoast' => '28.4', 'rankmath' => '1.0.278', 'aioseo' => '5.0.1.1', 'seopress' => '10.2');
    public const PLUGINS = array('yoast' => 'wordpress-seo/wp-seo.php', 'rankmath' => 'seo-by-rank-math/rank-math.php',
        'aioseo' => 'all-in-one-seo-pack/all_in_one_seo_pack.php', 'seopress' => 'wp-seopress/seopress.php');
    private const TEXT_FIELDS = array(
        'yoast' => array('_yoast_wpseo_title' => 'title_template', '_yoast_wpseo_metadesc' => 'description_template',
            '_yoast_wpseo_canonical' => 'canonical', '_yoast_wpseo_opengraph-title' => 'social_title_template',
            '_yoast_wpseo_opengraph-description' => 'social_description_template'),
        'rankmath' => array('rank_math_title' => 'title_template', 'rank_math_description' => 'description_template',
            'rank_math_canonical_url' => 'canonical', 'rank_math_facebook_title' => 'social_title_template',
            'rank_math_facebook_description' => 'social_description_template'),
        'aioseo' => array('title' => 'title_template', 'description' => 'description_template', 'canonical_url' => 'canonical',
            'og_title' => 'social_title_template', 'og_description' => 'social_description_template'),
        'seopress' => array('_seopress_titles_title' => 'title_template', '_seopress_titles_desc' => 'description_template',
            '_seopress_robots_canonical' => 'canonical', '_seopress_social_fb_title' => 'social_title_template',
            '_seopress_social_fb_desc' => 'social_description_template'),
        'generic' => array('title' => 'title_template', 'description' => 'description_template', 'canonical' => 'canonical',
            'social_title' => 'social_title_template', 'social_description' => 'social_description_template'),
    );

    private static function additional(string $vendor): ?array
    {
        return class_exists('Runevel_SEO_Import_Additional_Sources', false)
            ? (Runevel_SEO_Import_Additional_Sources::SOURCES[$vendor] ?? null) : null;
    }

    public static function vendor_names(): array
    {
        $names = array('yoast' => 'Yoast', 'rankmath' => 'Rank Math', 'aioseo' => 'AIOSEO', 'seopress' => 'SEOPress');
        if (class_exists('Runevel_SEO_Import_Additional_Sources', false)) {
            foreach (Runevel_SEO_Import_Additional_Sources::SOURCES as $vendor => $definition) {
                $names[$vendor] = $definition['name'];
            }
        }
        return $names;
    }

    public static function error(string $field, int $status = 400): WP_Error
    {
        return new WP_Error('navira_seo_import_' . $field, Runevel_Copy::text($status === 403 ? 'error.forbidden' : 'seo.error.validation'),
            array('status' => $status, 'field' => $field));
    }

    public static function digest($value): string { return hash('sha256', wp_json_encode($value, JSON_PRESERVE_ZERO_FRACTION)); }

    /** Keep JSON objects distinct from lists until a specific schema consumes them. */
    private static function json_safe($value, int $depth = 0): bool
    {
        if ($depth > 32) { return false; }
        if (is_string($value)) { return wp_check_invalid_utf8($value, true) === $value; }
        if (is_float($value)) { return is_finite($value); }
        if ($value === null || is_bool($value) || is_int($value)) { return true; }
        if (is_object($value) && get_class($value) !== stdClass::class) { return false; }
        if (!is_array($value) && !$value instanceof stdClass) { return false; }
        foreach ($value as $part) { if (!self::json_safe($part, $depth + 1)) { return false; } }
        return true;
    }

    private static function json_value(string $bytes, int $depth = 32)
    {
        try {
            $object = Runevel_Strict_Json::decode_object('{"value":' . $bytes . '}', $depth + 1);
            if (count(get_object_vars($object)) !== 1) { return self::error('file'); }
            $value = $object->value;
        } catch (JsonException|InvalidArgumentException $error) {
            return self::error('file');
        }
        return self::json_safe($value) ? $value : self::error('file');
    }

    /** Empty arrays are the existing empty-map representation in native/CSV exports. */
    private static function object_map($value): ?array
    {
        return $value instanceof stdClass ? (array) $value : ($value === array() ? array() : null);
    }

    private static function export_shape($value)
    {
        if (!$value instanceof stdClass) { return self::error('file'); }
        $data = (array) $value;
        if (!is_array($data['objects'] ?? null) || !array_is_list($data['objects'])) { return self::error('export'); }
        $options = self::object_map($data['options'] ?? null);
        if ($options === null) { return self::error('export'); }
        $data['options'] = $options;
        foreach ($data['objects'] as $index => $row) {
            if (!$row instanceof stdClass) { return self::error('object'); }
            $row = (array) $row;
            $fields = self::object_map($row['fields'] ?? null);
            if ($fields === null) { return self::error('object'); }
            $row['fields'] = $fields; $data['objects'][$index] = $row;
        }
        if (isset($data['native_source'])) {
            $native = self::object_map($data['native_source']);
            if ($native === null || !is_array($native['ids'] ?? null) || !array_is_list($native['ids'])) { return self::error('source'); }
            foreach ($native['ids'] as $index => $id) {
                if (!$id instanceof stdClass) { return self::error('source'); }
                $native['ids'][$index] = (array) $id;
            }
            $hashes = self::object_map($native['option_hashes'] ?? null);
            if ($hashes === null) { return self::error('source'); }
            $native['option_hashes'] = $hashes; $data['native_source'] = $native;
        }
        return $data;
    }

    /** Read only the public formatting leaf from JSON or native PHP maps. */
    private static function map_path($value, array $keys)
    {
        foreach ($keys as $key) {
            if ($value instanceof stdClass) { $value = (array) $value; }
            if (!is_array($value) || !array_key_exists($key, $value)) { return null; }
            $value = $value[$key];
        }
        return $value;
    }


    private static function plain($value): bool
    {
        return is_string($value) && strlen($value) <= 8192 && wp_check_invalid_utf8($value, true) === $value
            && !preg_match('/[\x00-\x1f\x7f]/', $value) && wp_strip_all_tags($value) === $value;
    }

    public const GENERIC_SOURCE_VERSION = 'runevel.v1';

    /** JSON envelope or CSV with an explicit source identity; no inferred columns. */
    public static function parse(string $bytes, string $format, string $vendor = 'generic', string $version = self::GENERIC_SOURCE_VERSION)
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES || wp_check_invalid_utf8($bytes, true) !== $bytes
            || str_contains($bytes, "\0")) { return self::error('file'); }
        $input_sha = hash('sha256', $bytes);
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) { $bytes = substr($bytes, 3); }
        if ($format === 'json') {
            $decoded = self::json_value($bytes);
            if (is_wp_error($decoded)) { return $decoded; }
            $data = self::export_shape($decoded);
            if (is_wp_error($data)) { return $data; }
        } elseif (in_array($format, array('csv_comma', 'csv_semicolon'), true)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local php://temp CSV stream for native parsing/serialization; this is not a plugin-directory or remote filesystem write.
            $stream = fopen('php://temp', 'w+');
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Local php://temp CSV stream for native parsing/serialization; this is not a plugin-directory or remote filesystem write.
            if (!$stream || fwrite($stream, $bytes) !== strlen($bytes)) { return self::error('file'); }
            rewind($stream); $delimiter = $format === 'csv_comma' ? ',' : ';';
            $header = fgetcsv($stream, null, $delimiter, '"', ''); $objects = array();
            if ($header !== array('object_kind', 'object_id', 'source_field', 'source_value_json')) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local php://temp CSV stream for native parsing/serialization; this is not a plugin-directory or remote filesystem write.
                fclose($stream); return self::error('columns');
            }
            while (($row = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local php://temp CSV stream for native parsing/serialization; this is not a plugin-directory or remote filesystem write.
                if (count($row) !== 4 || count($objects) > self::MAX_OBJECTS) { fclose($stream); return self::error('columns'); }
                $key = $row[0] . ':' . $row[1]; $value = self::json_value($row[3], 24);
                if (is_wp_error($value) || array_key_exists($row[2], $objects[$key]['fields'] ?? array())) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local php://temp CSV stream for native parsing/serialization; this is not a plugin-directory or remote filesystem write.
                    fclose($stream); return self::error('duplicate');
                }
                $objects[$key] ??= array('kind' => $row[0], 'id' => $row[1], 'fields' => array());
                $objects[$key]['fields'][$row[2]] = $value;
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local php://temp CSV stream for native parsing/serialization; this is not a plugin-directory or remote filesystem write.
            fclose($stream);
            $data = array('schema' => 'navira.seo-import.v1', 'vendor' => $vendor, 'source_version' => $version,
                'objects' => array_values($objects), 'options' => array());
        } else { return self::error('format'); }
        $valid = self::validate_export($data);
        if (is_wp_error($valid)) { return $valid; }
        $data['input_sha256'] = $input_sha;
        return $data;
    }

    public static function validate_export(array $data)
    {
        if (!self::json_safe($data)) { return self::error('export'); }
        $encoded = wp_json_encode($data, JSON_PRESERVE_ZERO_FRACTION);
        if (($data['schema'] ?? '') !== 'navira.seo-import.v1' || !is_string($data['vendor'] ?? null)
            || (!isset(self::TEXT_FIELDS[$data['vendor']]) && self::additional($data['vendor']) === null)
            || !self::plain($data['source_version'] ?? null) || strlen($data['source_version']) > 64
            || $data['source_version'] === '' || !is_array($data['objects'] ?? null) || !array_is_list($data['objects'])
            || count($data['objects']) < 1 || count($data['objects']) > self::MAX_OBJECTS
            || !is_array($data['options'] ?? null) || ($data['options'] !== array() && array_is_list($data['options']))
            || !is_string($encoded) || strlen($encoded) > self::MAX_BYTES) { return self::error('export'); }
        if (isset($data['native_source']) && (!is_array($data['native_source']) || !is_array($data['native_source']['ids'] ?? null)
            || !array_is_list($data['native_source']['ids']) || !is_string($data['native_source']['plugin_sha256'] ?? null)
            || !preg_match('/^[a-f0-9]{64}$/D', $data['native_source']['plugin_sha256'])
            || !is_array($data['native_source']['option_hashes'] ?? null))) { return self::error('source'); }
        $seen = array();
        foreach ($data['objects'] as $row) {
            if (!is_array($row) || array_diff(array_keys($row), array('kind', 'id', 'fields')) !== array()
                || !is_string($row['kind'] ?? null) || !is_string($row['id'] ?? null)
                || !is_array($row['fields'] ?? null) || count($row['fields']) > 200
                || is_wp_error(Runevel_SEO_Metadata::validate_target($row['kind'], $row['id']))) { return self::error('object'); }
            if (in_array($row['kind'], array('post','term'), true) && (string) (int) $row['id'] !== $row['id']) { return self::error('object'); }
            $key = $row['kind'] . ':' . $row['id'];
            if (isset($seen[$key])) { return self::error('duplicate'); } $seen[$key] = true;
            foreach ($row['fields'] as $field => $value) {
                $encoded_value = wp_json_encode($value);
                if (!is_string($field) || !preg_match('/^[A-Za-z0-9_.:-]{1,191}$/D', $field)
                    || !is_string($encoded_value) || strlen($encoded_value) > 524288) { return self::error('field'); }
            }
        }
        return true;
    }

    /** Only semantically identical replacements; unsupported tokens survive as unmapped. */
    public static function translate(string $value, string $vendor, array $options)
    {
        if (!self::plain($value)) { return self::error('text'); }
        $maps = array(
            'yoast' => array('%%title%%' => '{title}', '%%sitename%%' => '{site_name}', '%%term_title%%' => '{term_name}'),
            'rankmath' => array('%title%' => '{title}', '%sitename%' => '{site_name}', '%term%' => '{term_name}'),
            'seopress' => array('%%post_title%%' => '{title}', '%%title%%' => '{title}', '%%sitetitle%%' => '{site_name}',
                '%%sitename%%' => '{site_name}', '%%term_title%%' => '{term_name}'),
            'aioseo' => array('#post_title' => '{title}', '#site_title' => '{site_name}'), 'generic' => array(),
        );
        if (!isset($maps[$vendor])) { return self::error('vendor'); }
        if ($vendor === 'aioseo') {
            if (self::plain($options['separator'] ?? null)) { $maps[$vendor]['#separator_sa'] = $options['separator']; }
            $value = preg_replace_callback('/#[A-Za-z][A-Za-z0-9_]*/', static fn($m) => $maps[$vendor][$m[0]] ?? $m[0], $value);
        } else { $value = strtr($value, $maps[$vendor]); }
        $separator_tokens = array('yoast' => '%%sep%%', 'rankmath' => '%sep%', 'seopress' => '%%sep%%', 'aioseo' => '#separator_sa');
        $token = $separator_tokens[$vendor] ?? '';
        if ($vendor !== 'aioseo' && $token !== '' && str_contains($value, $token) && self::plain($options['separator'] ?? null)) {
            $value = str_replace($token, $options['separator'], $value);
        }
        if (preg_match('/%%[^%]+%%|%[A-Za-z][^%]*%|#[A-Za-z][A-Za-z0-9_]*/', $value)) { return self::error('unknown_macro'); }
        return $value;
    }

    private static function boolean($value): ?bool
    {
        if (in_array($value, array(true, 1, '1', 'yes'), true)) { return true; }
        if (in_array($value, array(false, 0, '0', '', 'no'), true)) { return false; }
        return null;
    }

    /** Native reads use core SQL and header parsing, never load a source plugin implementation. */
    public static function native_export(string $vendor, array $ids, bool $lock = false)
    {
        global $wpdb;
        if (!current_user_can('runevel_manage_settings')) { return self::error('forbidden', 403); }
        $additional = self::additional($vendor);
        if ((!isset(self::PLUGINS[$vendor]) && $additional === null) || !array_is_list($ids) || count($ids) < 1 || count($ids) > self::MAX_OBJECTS) {
            return self::error('source');
        }
        $path = WP_PLUGIN_DIR . '/' . (self::PLUGINS[$vendor] ?? $additional['plugin']);
        if (!is_file($path) || is_link($path)) { return self::error('source_unavailable', 409); }
        $header = get_file_data($path, array('Version' => 'Version'), 'plugin');
        $options_keys = array('yoast' => array('wpseo_titles'), 'rankmath' => array('rank-math-options-titles'),
            'aioseo' => array('aioseo_options', 'aioseo_options_dynamic'), 'seopress' => array('seopress_titles_option_name'));
        $options = array(); $option_hashes = array(); $suffix = $lock ? ' FOR UPDATE' : '';
        $keys = $additional === null ? $options_keys[$vendor] : Runevel_SEO_Import_Additional_Sources::option_keys($vendor, $ids);
        foreach ($keys as $key) {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- The approved import snapshots native vendor rows and raw option/meta bytes, optionally with row locks; cached or unserialized values cannot prove the source revision. */ $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s" . $suffix, $key));
            if ($wpdb->last_error !== '') { return self::error('source_read', 503); }
            if (is_string($raw) && strlen($raw) > self::MAX_BYTES) { return self::error('source_size'); }
            $option_hashes[$key] = $raw === null ? null : hash('sha256', $raw);
            $value = self::source_value($raw);
            if (is_wp_error($value)) { return $value; }
            if ($vendor === 'aioseo' && is_string($value)) {
                $value = self::json_value($value);
                if (is_wp_error($value) || self::object_map($value) === null) { return self::error('source_value'); }
            }
            if (!self::json_safe($value)) { return self::error('source_value'); }
            if (is_array($value) || $value instanceof stdClass) { $options[$key] = $value; }
        }
        // Only a public formatting value enters the export; credential-bearing options never do.
        $separator = match ($vendor) {
            'rankmath' => $options['rank-math-options-titles']['title_separator'] ?? null,
            'seopress' => $options['seopress_titles_option_name']['seopress_titles_sep'] ?? null,
            'aioseo' => self::map_path($options['aioseo_options'] ?? null, array('searchAppearance', 'global', 'separator')),
            default => null,
        };
        if ($vendor === 'yoast') {
            // Stored punctuation identifiers are format data, not executable vendor logic.
            $punctuation = array('sc-dash' => '-', 'sc-ndash' => '–', 'sc-mdash' => '—', 'sc-colon' => ':',
                'sc-middot' => '·', 'sc-bull' => '•', 'sc-star' => '*', 'sc-smstar' => '⋆', 'sc-pipe' => '|',
                'sc-tilde' => '~', 'sc-laquo' => '«', 'sc-raquo' => '»', 'sc-lt' => '>', 'sc-gt' => '<');
            $separator = $punctuation[$options['wpseo_titles']['separator'] ?? ''] ?? null;
        }
        if (is_string($separator)) { $separator = html_entity_decode($separator, ENT_QUOTES | ENT_HTML5, 'UTF-8'); }
        $objects = array();
        foreach ($ids as $item) {
            if (!is_array($item) || array_diff(array_keys($item), array('kind', 'id')) || !is_string($item['id'] ?? null)
                || !in_array($item['kind'] ?? '', array('post', 'term'), true)
                || is_wp_error(Runevel_SEO_Metadata::validate_target($item['kind'], $item['id']))
                || !current_user_can($item['kind'] === 'post' ? 'edit_post' : 'edit_term', (int) $item['id'])) {
                return self::error('object', 403);
            }
            $fields = $additional !== null && $item['kind'] === 'term'
                ? Runevel_SEO_Import_Additional_Sources::native_term_fields($vendor, $options, (int) $item['id']) : null;
            if ($fields !== null) {
                $objects[] = array_merge($item, array('fields' => $fields));
                continue;
            }
            $fields = array();
            if ($vendor === 'aioseo') {
                $table = $wpdb->prefix . ($item['kind'] === 'post' ? 'aioseo_posts' : 'aioseo_terms');
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
                    return self::error('source_table', 409);
                }
                $id_column = $item['kind'] === 'post' ? 'post_id' : 'term_id';
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- The approved import snapshots native vendor rows and raw option/meta bytes, optionally with row locks; cached or unserialized values cannot prove the source revision. */ $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE %i=%d LIMIT 2" . $suffix, $table, $id_column, (int) $item['id']), ARRAY_A);
                if ($wpdb->last_error !== '' || !is_array($rows)) { return self::error('source_read', 503); }
                if (count($rows) > 1) { return self::error('source_duplicate', 409); }
                foreach (($rows[0] ?? array()) as $key => $value) {
                    if (!in_array($key, array('id', $id_column, 'created', 'updated'), true) && $value !== null) { $fields[$key] = $value; }
                }
            } else {
                $table = $item['kind'] === 'post' ? $wpdb->postmeta : $wpdb->termmeta;
                $column = $item['kind'] === 'post' ? 'post_id' : 'term_id';
                if ($additional === null) {
                    $prefix = array('yoast' => '_yoast_wpseo_', 'rankmath' => 'rank_math_', 'seopress' => '_seopress_')[$vendor];
                    /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Bind the native key prefix and object before capturing the live source revision. */ $rows = $wpdb->get_results($wpdb->prepare("SELECT meta_key,meta_value FROM %i WHERE %i=%d AND meta_key LIKE %s ORDER BY meta_id LIMIT 201" . $suffix,
                        $table, $column, (int) $item['id'], $wpdb->esc_like($prefix) . '%'), ARRAY_A);
                } else {
                    $native_keys = Runevel_SEO_Import_Additional_Sources::metadata_keys($vendor, $item['kind']);
                    $placeholders = implode(',', array_fill(0, count($native_keys), '%s'));
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Only generated placeholders and a closed lock suffix are interpolated. All source keys and identifiers are bound.
                    $rows = $wpdb->get_results($wpdb->prepare("SELECT meta_key,meta_value FROM %i WHERE %i=%d AND meta_key IN ({$placeholders}) ORDER BY meta_id LIMIT 201" . $suffix,
                        $table, $column, (int) $item['id'], ...$native_keys), ARRAY_A);
                }
                if ($wpdb->last_error !== '' || !is_array($rows)) { return self::error('source_read', 503); }
                if (count($rows) > 200) { return self::error('source_size'); }
                foreach ($rows as $row) {
                    if (array_key_exists($row['meta_key'], $fields)) { return self::error('source_duplicate', 409); }
                    $value = self::source_value($row['meta_value']); if (is_wp_error($value)) { return $value; }
                    $fields[$row['meta_key']] = $value;
                }
            }
            $objects[] = array_merge($item, array('fields' => $fields));
        }
        $export_options = $additional === null
            ? (self::plain($separator) ? array('separator' => $separator) : array())
            : Runevel_SEO_Import_Additional_Sources::export_options($vendor, $options);
        $data = array('schema' => 'navira.seo-import.v1', 'vendor' => $vendor, 'source_version' => $header['Version'],
            'objects' => $objects, 'options' => $export_options,
            'native_source' => array('ids' => $ids, 'plugin_sha256' => hash_file('sha256', $path), 'option_hashes' => $option_hashes));
        $valid = self::validate_export($data);
        return is_wp_error($valid) ? $valid : $data;
    }

    private static function source_value($raw)
    {
        if ($raw === null || !is_string($raw)) { return $raw; }
        if (strlen($raw) > self::MAX_BYTES) { return self::error('source_size'); }
        $value = is_serialized($raw) ? @unserialize($raw, array('allowed_classes' => false)) : $raw;
        $safe = static function ($item, int $depth = 0) use (&$safe): bool {
            if ($depth > 24) { return false; }
            if (is_object($item) || is_resource($item)) { return false; }
            if (is_array($item)) { foreach ($item as $child) { if (!$safe($child, $depth + 1)) { return false; } } }
            return true;
        };
        return $safe($value) ? $value : self::error('source_value');
    }

    /** Map one source value, retaining every rejected value in the dry-run row. */
    public static function map_field(string $vendor, string $key, $value, array $object, array $options)
    {
        if (self::additional($vendor) !== null) {
            return Runevel_SEO_Import_Additional_Sources::map($vendor, $key, $value, $object, $options);
        }
        if (isset(self::TEXT_FIELDS[$vendor][$key])) {
            $target = self::TEXT_FIELDS[$vendor][$key];
            if ($value === null) { return array('domain' => 'inherit', 'fields' => array()); }
            if (!is_string($value)) { return self::error('value'); }
            if ($object['kind'] !== 'term' && preg_match('/%%term_title%%|%term%/', $value)) { return self::error('unknown_macro'); }
            $mapped = $target === 'canonical' ? $value : self::translate($value, $vendor, $options);
            if (is_wp_error($mapped)) { return $mapped; }
            // Empty source values mean inheritance, not destruction of a target override.
            return $mapped === '' ? array('domain' => 'inherit', 'fields' => array())
                : array('domain' => 'metadata', 'fields' => array($target => $mapped));
        }
        if ($vendor === 'generic' && in_array($key, array('robots', 'social_image_id', 'social_image_alt'), true)) {
            if ($key === 'robots' && $value instanceof stdClass) { $value = (array) $value; }
            $fields = array($key === 'robots' ? 'indexing' : $key => $value);
            $valid = Runevel_SEO_Metadata::validate_fields($fields);
            return is_wp_error($valid) ? $valid : array('domain' => 'metadata', 'fields' => $fields);
        }
        $robot_keys = array('yoast' => array('_yoast_wpseo_meta-robots-noindex' => 'index', '_yoast_wpseo_meta-robots-nofollow' => 'follow'),
            'aioseo' => array('robots_noindex' => 'index', 'robots_nofollow' => 'follow'),
            'seopress' => array('_seopress_robots_index' => 'index', '_seopress_robots_follow' => 'follow'));
        if (isset($robot_keys[$vendor][$key])) {
            if ($value === '' || $value === null || ($vendor === 'aioseo' && self::boolean($object['fields']['robots_default'] ?? null) === true)) {
                return array('domain' => 'inherit', 'fields' => array());
            }
            $field = $robot_keys[$vendor][$key]; $flag = self::boolean($value);
            if ($vendor === 'yoast' && $field === 'index') {
                if (!is_scalar($value)) { return self::error('robots'); }
                $policy = match ((string) $value) { '0' => 'inherit', '1' => 'noindex', '2' => 'index', default => null };
            } else { $policy = $flag === null ? null : ($flag ? 'no' . $field : $field); }
            return $policy === null ? self::error('robots') : array('domain' => 'metadata', 'fields' => array('indexing' => array($field => $policy)));
        }
        if ($vendor === 'aioseo' && $key === 'robots_default' && self::boolean($value) !== null) {
            return array('domain' => 'inherit', 'fields' => array());
        }
        $images = array('yoast' => '_yoast_wpseo_opengraph-image-id', 'rankmath' => 'rank_math_facebook_image_id',
            'seopress' => '_seopress_social_fb_img_attachment_id');
        $image_urls = array('yoast' => '_yoast_wpseo_opengraph-image', 'rankmath' => 'rank_math_facebook_image',
            'aioseo' => 'og_image_custom_url', 'seopress' => '_seopress_social_fb_img');
        if (($images[$vendor] ?? '') === $key || ($image_urls[$vendor] ?? '') === $key) {
            $id = ($images[$vendor] ?? '') === $key ? $value : (is_string($value) ? attachment_url_to_postid($value) : 0);
            $clean = Runevel_SEO_Metadata::validate_fields(array('social_image_id' => $id));
            return is_wp_error($clean) || (int) $id < 1 ? self::error('image', 409)
                : array('domain' => 'metadata', 'fields' => $clean);
        }
        if ($vendor === 'rankmath' && $key === 'rank_math_robots') {
            if (!is_array($value) || !array_is_list($value) || count(array_filter($value, 'is_string')) !== count($value)
                || array_diff($value, array('index', 'noindex', 'follow', 'nofollow'))
                || (in_array('index', $value, true) && in_array('noindex', $value, true))
                || (in_array('follow', $value, true) && in_array('nofollow', $value, true))) { return self::error('robots'); }
            return array('domain' => 'metadata', 'fields' => array('indexing' => array(
                'index' => in_array('noindex', $value, true) ? 'noindex' : (in_array('index', $value, true) ? 'index' : 'inherit'),
                'follow' => in_array('nofollow', $value, true) ? 'nofollow' : (in_array('follow', $value, true) ? 'follow' : 'inherit'))));
        }
        $prefix = $vendor === 'yoast' ? '_yoast_wpseo_primary_' : ($vendor === 'rankmath' ? 'rank_math_primary_' : '');
        $primary = $vendor === 'generic' && $key === 'primary_term';
        if (($prefix !== '' && str_starts_with($key, $prefix)) || ($vendor === 'seopress' && $key === '_seopress_robots_primary_cat')
            || ($vendor === 'aioseo' && $key === 'primary_term') || $primary) {
            $pairs = $primary || $vendor === 'aioseo' ? $value : array($prefix !== '' ? substr($key, strlen($prefix)) : 'category' => $value);
            if (is_string($pairs)) { $pairs = self::json_value($pairs); }
            if ($pairs instanceof stdClass) { $pairs = (array) $pairs; }
            if (!is_array($pairs) || count($pairs) !== 1 || $object['kind'] !== 'post') { return self::error('taxonomy'); }
            $taxonomy = (string) array_key_first($pairs); $term = reset($pairs);
            if ((!is_int($term) && !(is_string($term) && ctype_digit($term))) || (int) $term < 1
                || !is_object_in_taxonomy(get_post_type((int) $object['id']), $taxonomy)
                || !has_term((int) $term, $taxonomy, (int) $object['id'])
                || is_wp_error(Runevel_Navigation_Model::term_chain((int) $term, $taxonomy))) { return self::error('taxonomy', 409); }
            return array('domain' => 'navigation', 'fields' => array('primary_taxonomy' => $taxonomy, 'primary_term' => (int) $term));
        }
        if (($vendor === 'generic' && $key === 'schema') || ($vendor === 'rankmath' && str_starts_with($key, 'rank_math_schema_'))
            || ($vendor === 'aioseo' && $key === 'schema') || ($vendor === 'seopress' && $key === '_seopress_schemas_manual')) {
            if (is_string($value)) { $value = self::json_value($value); }
            if ($value instanceof stdClass) { $value = (array) $value; }
            if ($vendor === 'rankmath' && is_array($value) && isset($value['@type']) && !isset($value['@context'])) {
                $value = array_merge(array('@context' => 'https://schema.org'), $value);
            }
            if ($object['kind'] !== 'post' || !is_array($value) || !self::json_safe($value)) { return self::error('schema'); }
            $json = wp_json_encode($value, JSON_PRESERVE_ZERO_FRACTION);
            if (!is_string($json)) { return self::error('schema'); }
            $document = Runevel_Schema_Graph::import_candidate((int) $object['id'], $json);
            if (is_wp_error($document)) { return $document; }
            $own = Runevel_Schema_Graph::check_own_content((int) $object['id'], $document);
            return is_wp_error($own) ? $own : array('domain' => 'schema', 'fields' => $document);
        }
        if ($vendor === 'yoast' && in_array($key, array('_yoast_wpseo_schema_article_type', '_yoast_wpseo_schema_page_type'), true)) {
            $snapshot = Runevel_Schema_Store::source_snapshot((int) $object['id']);
            $post = !is_wp_error($snapshot) ? $snapshot['post'] : null;
            if ($object['kind'] !== 'post' || !$post instanceof WP_Post
                || !in_array($value, array('Article', 'BlogPosting', 'NewsArticle', 'WebPage', 'CollectionPage'), true)) {
                return self::error('schema_type');
            }
            $node = array('@type' => $value);
            if (in_array($value, array('Article', 'BlogPosting', 'NewsArticle'), true)) { $node['headline'] = $post->post_title; }
            else { $node['name'] = $post->post_title; $node['url'] = get_permalink($post); }
            return self::map_field('generic', 'schema', array_merge(array('@context' => 'https://schema.org'), $node), $object, array());
        }
        if ($vendor === 'seopress' && in_array($key, array('_seopress_redirections_enabled', '_seopress_redirections_type'), true)) {
            return (($key === '_seopress_redirections_enabled' && self::boolean($value) !== null)
                || ($key === '_seopress_redirections_type' && (is_string($value) || is_int($value))
                    && in_array((string) $value, array('301', '302', '307', '308'), true)))
                ? array('domain' => 'inherit', 'fields' => array()) : self::error('redirect');
        }
        if (($vendor === 'generic' && $key === 'redirect') || ($vendor === 'yoast' && $key === '_yoast_wpseo_redirect')
            || ($vendor === 'seopress' && $key === '_seopress_redirections_value')) {
            if ($object['kind'] !== 'post') { return self::error('redirect'); }
            if ($value === '' || $value === null) { return array('domain' => 'inherit', 'fields' => array()); }
            if ($vendor === 'seopress' && self::boolean($object['fields']['_seopress_redirections_enabled'] ?? null) !== true) {
                return self::error('redirect_disabled');
            }
            $rule = is_string($value) ? array('mode' => 'exact', 'source' => wp_parse_url(get_permalink((int) $object['id']), PHP_URL_PATH),
                'target' => $value, 'status' => $vendor === 'seopress' ? (int) ($object['fields']['_seopress_redirections_type'] ?? 0) : 301) : $value;
            if ($rule instanceof stdClass) { $rule = (array) $rule; }
            if (!is_array($rule)) { return self::error('redirect'); }
            $valid = Runevel_Redirect_Model::validate(array($rule), array());
            return is_wp_error($valid) ? $valid : array('domain' => 'redirects', 'fields' => $valid['rules'][0]);
        }
        return self::error('unknown_field');
    }

    /** Complete per-field classification; nothing unmapped is silently discarded. */
    public static function dry_run(array $data, ?array $selection = null)
    {
        if (!current_user_can('runevel_manage_settings')) { return self::error('forbidden', 403); }
        $valid = self::validate_export($data); if (is_wp_error($valid)) { return $valid; }
        $vendor = $data['vendor'];
        $additional = self::additional($vendor);
        $version_known = $vendor === 'generic' ? in_array($data['source_version'], array(self::GENERIC_SOURCE_VERSION, 'navira.v1'), true)
            : $data['source_version'] === (self::RELEASES[$vendor] ?? $additional['version']);
        $rows = array(); $targets = array();
        $navigation = Runevel_Navigation_Store::read(); $redirects = Runevel_Redirect_Store::read();
        if (is_wp_error($navigation) || is_wp_error($redirects)) { return self::error('record', 409); }
        foreach ($data['objects'] as $object) {
            if ($additional !== null) {
                $expanded = Runevel_SEO_Import_Additional_Sources::expand_fields($vendor, $object['fields']);
                if (is_wp_error($expanded) || count($expanded) > 200) { return self::error('source_value'); }
                $object['fields'] = $expanded;
            }
            $kind = $object['kind']; $id = $object['id'];
            if (($kind === 'post' && !current_user_can('edit_post', (int) $id))
                || ($kind === 'term' && !current_user_can('edit_term', (int) $id))) { return self::error('forbidden', 403); }
            $before = Runevel_SEO_Metadata::read($kind, $id); if (is_wp_error($before)) { return $before; }
            $target = array('kind' => $kind, 'id' => $id, 'metadata' => array(), 'navigation' => null, 'schema' => null, 'redirects' => array(),
                'before_metadata' => $before, 'before_navigation_raw' => $navigation['_raw'], 'before_redirects_raw' => $redirects['_raw']);
            foreach ($object['fields'] as $field => $value) {
                $collect = $selection === null || in_array(count($rows), $selection, true);
                $mapped = $version_known ? self::map_field($vendor, $field, $value, $object, $data['options']) : self::error('source_version');
                $row = array('kind' => $kind, 'id' => $id, 'source_field' => $field, 'source_value' => $value,
                    'target_value' => null, 'current_target_value' => null, 'state' => 'unmapped', 'reason' => null);
                if (is_wp_error($mapped)) { $row['reason'] = $mapped->get_error_code(); }
                else {
                    $row['target_value'] = $mapped; $row['state'] = 'understood';
                    if ($mapped['domain'] === 'metadata') {
                        $row['current_target_value'] = array_intersect_key($before['payload'], $mapped['fields']);
                        $merged = $target['metadata'];
                        foreach ($mapped['fields'] as $key => $new) {
                            $existing = $before['payload'][$key] ?? null;
                            if ($key === 'indexing') {
                                $existing = is_array($existing) ? array_intersect_key($existing, $new) : null;
                                $previous = array_intersect_key($merged[$key] ?? array(), $new);
                                if ($previous && $previous !== array_intersect_key($new, $previous)) { $row['state'] = 'conflict'; $row['reason'] = 'duplicate_target'; }
                                $merged[$key] = array_merge($merged[$key] ?? array(), $new);
                            } else {
                                if (array_key_exists($key, $merged) && $merged[$key] !== $new) { $row['state'] = 'conflict'; $row['reason'] = 'duplicate_target'; }
                                $merged[$key] = $new;
                            }
                            if ($existing !== null && $existing !== '' && $existing !== $new) {
                                $row['state'] = 'conflict'; $row['reason'] = 'manual_override';
                            }
                        }
                        $clean = Runevel_SEO_Metadata::validate_fields($merged);
                        if (is_wp_error($clean)) { $row['state'] = 'conflict'; $row['reason'] = $clean->get_error_code(); }
                        if (!is_wp_error($clean)) {
                            $payload = array_replace($before['payload'], $clean);
                            $resolved = Runevel_SEO_Metadata::resolve($kind, $id, $payload);
                            if (is_wp_error($resolved)) { $row['state'] = 'conflict'; $row['reason'] = $resolved->get_error_code(); }
                        }
                        if ($row['state'] === 'understood' && $collect) { $target['metadata'] = $merged; }
                    } elseif ($mapped['domain'] === 'navigation') {
                        $existing = Runevel_Navigation_Policy::selection($navigation['config'], (int) $id);
                        $row['current_target_value'] = $existing;
                        if (($existing && array_intersect_key($existing, $mapped['fields']) !== $mapped['fields'])
                            || ($target['navigation'] !== null && $target['navigation'] !== $mapped['fields'])) {
                            $row['state'] = 'conflict'; $row['reason'] = 'manual_override';
                        } elseif ($collect) { $target['navigation'] = $mapped['fields']; }
                    } elseif ($mapped['domain'] === 'schema') {
                        $existing = Runevel_Schema_Store::read((int) $id);
                        $row['current_target_value'] = is_wp_error($existing) ? null : $existing['graph'];
                        $target['before_schema'] = $existing;
                        if (is_wp_error($existing) || ($existing['graph'] !== null && $existing['graph'] !== $mapped['fields'])
                            || ($target['schema'] !== null && $target['schema'] !== $mapped['fields'])) {
                            $row['state'] = 'conflict'; $row['reason'] = 'manual_override';
                        } elseif ($collect) { $target['schema'] = $mapped['fields']; }
                    } elseif ($mapped['domain'] === 'redirects') {
                        $row['current_target_value'] = array_values(array_filter($redirects['rules'], static fn($r) => $r['source'] === $mapped['fields']['source']));
                        foreach (array_merge($redirects['rules'], $target['redirects']) as $existing) {
                            if ($existing['source'] === $mapped['fields']['source'] && $existing !== $mapped['fields']) {
                                $row['state'] = 'conflict'; $row['reason'] = 'manual_override';
                            }
                        }
                        if ($row['state'] === 'understood' && $collect) { $target['redirects'][] = $mapped['fields']; }
                    }
                }
                $rows[] = $row;
            }
            $targets[] = $target;
        }
        return array('source' => $data, 'source_sha256' => self::digest($data), 'source_version_known' => $version_known,
            'compatibility_certified' => false, 'rows' => $rows, 'targets' => $targets);
    }
}
