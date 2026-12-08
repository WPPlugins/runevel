<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** A site object's identity never depends on its URL, display label or database prefix. */
final class Runevel_Entity_Model
{
    private const FIELD_TYPES = array('string', 'integer', 'decimal', 'boolean', 'url');

    /** @return array{blog_id:int,entity_type:string,entity_id:string} */
    public static function reference(int $blog_id, string $entity_type, string $entity_id): array
    {
        if ($blog_id < 1 || preg_match('/^[a-z][a-z0-9_:-]{0,63}$/D', $entity_type) !== 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $entity_id) !== 1) {
            throw new InvalidArgumentException('navira_entity_reference');
        }
        return array('blog_id' => $blog_id, 'entity_type' => $entity_type, 'entity_id' => $entity_id);
    }

    public static function checked_reference(array $reference): array
    {
        if (!is_int($reference['blog_id'] ?? null) || !is_string($reference['entity_type'] ?? null)
            || !is_string($reference['entity_id'] ?? null) || strlen($reference['entity_type']) > 64
            || strlen($reference['entity_id']) > 128) {
            throw new InvalidArgumentException('navira_entity_reference');
        }
        return self::reference($reference['blog_id'], $reference['entity_type'], $reference['entity_id']);
    }

    /** @param array<string,mixed> $reference */
    public static function selector(array $reference): string
    {
        $ref = self::checked_reference($reference);
        $json = wp_json_encode($ref, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new InvalidArgumentException('navira_entity_reference_encoding');
        }
        return 'n3.' . rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /** @return array{blog_id:int,entity_type:string,entity_id:string}|null */
    public static function parse_selector(string $selector, bool $current_blog_only = true): ?array
    {
        if (!str_starts_with($selector, 'n3.') || strlen($selector) > 512) {
            return null;
        }
        $encoded = substr($selector, 3);
        if ($encoded === '' || preg_match('/^[A-Za-z0-9_-]+$/D', $encoded) !== 1) {
            return null;
        }
        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);
        $value = is_string($decoded) ? json_decode($decoded, true) : null;
        if (!is_array($value) || array_keys($value) !== array('blog_id', 'entity_type', 'entity_id')
            || !is_int($value['blog_id']) || !is_string($value['entity_type']) || !is_string($value['entity_id'])) {
            return null;
        }
        try {
            $ref = self::reference($value['blog_id'], $value['entity_type'], $value['entity_id']);
        } catch (InvalidArgumentException $exception) {
            return null;
        }
        if ($current_blog_only && $ref['blog_id'] !== (int) get_current_blog_id()) {
            return null;
        }
        return hash_equals(self::selector($ref), $selector) ? $ref : null;
    }

    /** @return array<string,array{blog_id:int,entity_type:string,label:string,kind:string}> */
    public static function native_types(): array
    {
        $blog_id = (int) get_current_blog_id();
        $types = array();
        foreach (get_post_types(array('public' => true), 'objects') as $slug => $object) {
            $key = 'post:' . sanitize_key((string) $slug);
            if (preg_match('/^post:[a-z0-9_:-]+$/D', $key) !== 1) {
                continue;
            }
            $types[$key] = array('blog_id' => $blog_id, 'entity_type' => $key, 'label' => (string) $object->label, 'kind' => 'post');
        }
        foreach (get_taxonomies(array('public' => true), 'objects') as $slug => $object) {
            $key = 'term:' . sanitize_key((string) $slug);
            if (preg_match('/^term:[a-z0-9_:-]+$/D', $key) !== 1) {
                continue;
            }
            $types[$key] = array('blog_id' => $blog_id, 'entity_type' => $key, 'label' => (string) $object->label, 'kind' => 'term');
        }
        if (class_exists('Runevel_Commerce', false) && function_exists('wc_get_product') && post_type_exists('product_variation')) {
            $types['post:product_variation'] = array('blog_id' => $blog_id, 'entity_type' => 'post:product_variation',
                'label' => Runevel_Copy::text('seo.commerce.variation'), 'kind' => 'post');
        }
        ksort($types, SORT_STRING);
        return $types;
    }

    /** @param array<string,mixed> $reference @param array<int,array<string,mixed>> $schemas @return array<string,mixed>|null */
    public static function native_record(array $reference, array $schemas): ?array
    {
        $ref = self::checked_reference($reference);
        if (class_exists('Runevel_Commerce', false) && Runevel_Commerce::supports($ref['entity_type'])) {
            return Runevel_Commerce::native_record($ref, $schemas);
        }
        if ($ref['blog_id'] !== (int) get_current_blog_id() || !isset(self::native_types()[$ref['entity_type']])) {
            return null;
        }
        $opaque_id = $ref['entity_id'];
        if (!ctype_digit($opaque_id) || (string) (int) $opaque_id !== $opaque_id || (int) $opaque_id < 1) {
            return null;
        }
        [$kind, $slug] = explode(':', $ref['entity_type'], 2);
        $id = (int) $opaque_id;
        $object = $kind === 'post' ? get_post($id) : get_term($id, $slug);
        if (!is_object($object) || is_wp_error($object)) {
            return null;
        }
        if ($kind === 'post' && ((int) ($object->ID ?? 0) !== $id || (string) ($object->post_type ?? '') !== $slug)) {
            return null;
        }
        if ($kind === 'term' && ((int) ($object->term_id ?? 0) !== $id || (string) ($object->taxonomy ?? '') !== $slug)) {
            return null;
        }
        $source = array();
        foreach ($schemas as $raw_schema) {
            $schema = self::field_schema($raw_schema);
            if ($schema['entity_type'] !== $ref['entity_type']) {
                throw new InvalidArgumentException('navira_field_entity_type');
            }
            $field = $schema['source_field'];
            if (str_starts_with($field, 'meta:')) {
                $meta_key = substr($field, 5);
                if ($meta_key === '' || preg_match('/^[\p{L}_][\p{L}\p{N}_.:-]{0,127}$/Du', $meta_key) !== 1) {
                    throw new InvalidArgumentException('navira_field_source');
                }
                if (metadata_exists($kind, $id, $meta_key)) {
                    $value = get_metadata_raw($kind, $id, $meta_key, true);
                    if ($schema['field_type'] === 'boolean' && is_string($value)) {
                        $value = match ($value) { '1' => true, '', '0' => false, default => $value };
                    }
                    $source[$field] = $value;
                }
            } elseif (property_exists($object, $field) && (is_scalar($object->$field) || $object->$field === null)) {
                $source[$field] = $object->$field;
            }
        }
        $attributes = self::map_attributes($source, $schemas);
        $status = $kind === 'term' ? 'public' : match ((string) ($object->post_status ?? '')) {
            'publish' => empty($object->post_password) ? 'public' : 'private',
            'private' => 'private', 'trash' => 'deleted', default => 'draft',
        };
        $title = trim(wp_strip_all_tags((string) ($kind === 'post' ? $object->post_title : $object->name)));
        $link = $kind === 'post' ? get_permalink($id) : get_term_link($object, $slug);
        $url = is_string($link) ? Runevel_Site::canonical_url($link) : '';
        $record = array(
            'blog_id' => $ref['blog_id'], 'entity_type' => $ref['entity_type'], 'entity_id' => $opaque_id,
            'title' => $title, 'url' => $url === '' ? null : $url, 'status' => $status,
            'locale' => str_replace('_', '-', (string) get_locale()), 'version' => '',
            'source_service' => 'wordpress', 'related_entity_ref' => null, 'attributes' => $attributes,
        );
        $record['version'] = hash('sha256', wp_json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $record;
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public static function field_schema(array $input): array
    {
        $required = array('entity_type', 'field_key', 'source_field', 'display_label', 'field_type', 'nullable', 'unit');
        $actual = array_keys($input);
        sort($actual, SORT_STRING);
        sort($required, SORT_STRING);
        if ($actual !== $required) {
            throw new InvalidArgumentException('navira_field_schema_keys');
        }
        foreach (array('entity_type' => 64, 'field_key' => 64, 'source_field' => 512, 'display_label' => 800, 'field_type' => 16) as $field => $bytes) {
            if (!is_string($input[$field]) || strlen($input[$field]) > $bytes) {
                throw new InvalidArgumentException('navira_field_schema_value');
            }
        }
        $entity_type = $input['entity_type'];
        $field_key = $input['field_key'];
        $source_field = $input['source_field'];
        $label = trim(wp_strip_all_tags($input['display_label']));
        $field_type = $input['field_type'];
        $unit = $input['unit'];
        self::reference(1, $entity_type, '1');
        if (preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $field_key) !== 1
            || preg_match('/^[\p{L}_][\p{L}\p{N}_.:-]{0,127}$/Du', $source_field) !== 1
            || $label === '' || mb_strlen($label, 'UTF-8') > 200
            || !in_array($field_type, self::FIELD_TYPES, true) || !is_bool($input['nullable'])
            || ($unit !== null && (!is_string($unit) || preg_match('/^[a-z][a-z0-9_.-]{0,31}$/D', $unit) !== 1))) {
            throw new InvalidArgumentException('navira_field_schema_value');
        }
        return array(
            'entity_type' => $entity_type, 'field_key' => $field_key, 'source_field' => $source_field,
            'display_label' => $label, 'field_type' => $field_type, 'nullable' => $input['nullable'], 'unit' => $unit,
        );
    }

    /** @param array<string,mixed> $source @param array<int,array<string,mixed>> $schemas @return array<string,mixed> */
    public static function map_attributes(array $source, array $schemas): array
    {
        $result = array();
        $seen = array();
        foreach ($schemas as $raw_schema) {
            $schema = self::field_schema($raw_schema);
            if (isset($seen[$schema['field_key']])) {
                throw new InvalidArgumentException('navira_duplicate_field_schema');
            }
            $seen[$schema['field_key']] = true;
            $field = $schema['source_field'];
            if (!array_key_exists($field, $source)) {
                if (!$schema['nullable']) {
                    throw new InvalidArgumentException('navira_required_field_missing');
                }
                continue;
            }
            $value = $source[$field];
            if ($value === null) {
                if (!$schema['nullable']) {
                    throw new InvalidArgumentException('navira_required_field_null');
                }
                $result[$schema['field_key']] = null;
                continue;
            }
            $type = $schema['field_type'];
            if ($type === 'string' && is_string($value)) {
                // Preserve the original string; consumers escape it for their output context.
            } elseif ($type === 'integer' && (is_int($value) || (is_string($value)
                && strlen($value) <= strlen((string) PHP_INT_MIN)
                && preg_match('/^-?(?:0|[1-9][0-9]*)$/D', $value) === 1))) {
                $integer = filter_var($value, FILTER_VALIDATE_INT);
                if ($integer === false) {
                    throw new InvalidArgumentException('navira_field_value');
                }
                $value = $integer;
            } elseif ($type === 'decimal' && (is_int($value) || is_float($value) || (is_string($value) && preg_match('/^-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $value) === 1))) {
                $value = (float) $value;
                if (!is_finite($value)) {
                    throw new InvalidArgumentException('navira_field_value');
                }
            } elseif ($type === 'boolean' && is_bool($value)) {
                // Preserve the boolean type.
            } elseif ($type === 'url' && is_string($value)) {
                $value = Runevel_Site::canonical_url($value);
                if ($value === '') {
                    throw new InvalidArgumentException('navira_field_value');
                }
            } else {
                throw new InvalidArgumentException('navira_field_value');
            }
            $result[$schema['field_key']] = $value;
        }
        return $result;
    }
}
