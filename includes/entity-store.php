<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Typed, blog-scoped records and field bindings. All public reads require the v3 pointer. */
final class Runevel_Entity_Store
{
    public static function active(): bool
    {
        static $schema_verified = null;
        if ((int) get_option(Runevel_Client_Options::name('navira_schema_version'), 0) !== 3
            || !hash_equals(Runevel_Migration_003::CHECKSUM,
                (string) get_option(Runevel_Client_Options::name(Runevel_Storage::MIGRATION_CHECKSUM_OPTION), ''))) {
            return false;
        }
        if ($schema_verified === null) {
            $schema_verified = !is_wp_error(Runevel_Migration_003::verify_v3_schema(true));
        }
        return $schema_verified;
    }

    /** @return array<string,array<string,mixed>> */
    public static function registered_types(): array
    {
        global $wpdb;
        $types = Runevel_Entity_Model::native_types();
        if (!self::active()) {
            return $types;
        }
        $table = Runevel_Table_Namespace::table('entity_types');
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned blog-scoped typed entity/field storage requires current schema revisions and compare-and-swap results; wpdb CRUD is the native custom-table API and cannot be replaced by cached post APIs. */ $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT blog_id,entity_type,display_label,kind FROM %i WHERE blog_id=%d',
            $table, (int) get_current_blog_id()
        ), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($rows)) { return array(); }
        foreach ($rows as $row) {
            $type = (string) $row['entity_type'];
            if (!isset($types[$type])) {
                $types[$type] = array('blog_id' => (int) $row['blog_id'], 'entity_type' => $type,
                    'label' => (string) $row['display_label'], 'kind' => (string) $row['kind']);
            }
        }
        ksort($types, SORT_STRING);
        return $types;
    }

    /** @return array<string,mixed>|WP_Error */
    public static function register_import_type(string $entity_type, string $display_label)
    {
        global $wpdb;
        $label = trim(wp_strip_all_tags($display_label));
        if (!self::active() || !str_starts_with($entity_type, 'import:') || $label === ''
            || mb_strlen($label, 'UTF-8') > 200) {
            return new WP_Error('navira_entity_type_input', Runevel_Copy::text('error.schema'));
        }
        try {
            Runevel_Entity_Model::reference((int) get_current_blog_id(), $entity_type, '1');
        } catch (InvalidArgumentException $exception) {
            return new WP_Error('navira_entity_type_input', Runevel_Copy::text('error.schema'));
        }
        $table = Runevel_Table_Namespace::table('entity_types');
        $blog_id = (int) get_current_blog_id();
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned blog-scoped typed entity/field storage requires current schema revisions and compare-and-swap results; wpdb CRUD is the native custom-table API and cannot be replaced by cached post APIs. */ $stored = $wpdb->get_row($wpdb->prepare(
            'SELECT display_label,kind FROM %i WHERE blog_id=%d AND entity_type=%s',
            $table, $blog_id, $entity_type
        ), ARRAY_A);
        if ($wpdb->last_error !== '') { return new WP_Error('navira_entity_type_storage', Runevel_Copy::text('error.read_unavailable'), array('status' => 503)); }
        if (is_array($stored)) {
            if ($stored['kind'] !== 'import') {
                return new WP_Error('navira_entity_type_conflict', Runevel_Copy::text('error.version'));
            }
            if ($stored['display_label'] === $label) {
                return array('unchanged' => true, 'entity_type' => $entity_type);
            }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned blog-scoped typed entity/field storage requires current schema revisions and compare-and-swap results; wpdb CRUD is the native custom-table API and cannot be replaced by cached post APIs. */ $updated = $wpdb->update($table,
                array('display_label' => $label, 'updated_at' => current_time('mysql', true)),
                array('blog_id' => $blog_id, 'entity_type' => $entity_type, 'kind' => 'import'));
            return $updated === 1
                ? array('unchanged' => false, 'entity_type' => $entity_type)
                : new WP_Error('navira_entity_type_storage', Runevel_Copy::text('error.unknown'));
        }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned blog-scoped typed entity/field storage requires current schema revisions and compare-and-swap results; wpdb CRUD is the native custom-table API and cannot be replaced by cached post APIs. */ $inserted = $wpdb->insert($table, array('blog_id' => $blog_id, 'entity_type' => $entity_type,
            'display_label' => $label, 'kind' => 'import', 'updated_at' => current_time('mysql', true)));
        return $inserted === 1
            ? array('unchanged' => false, 'entity_type' => $entity_type)
            : new WP_Error('navira_entity_type_storage', Runevel_Copy::text('error.unknown'));
    }

    /** @param array<string,mixed> $input @return array<string,mixed>|WP_Error */
    public static function bind_field(array $input, int $expected_revision = 0)
    {
        global $wpdb;
        if (!self::active() || $expected_revision < 0) {
            return new WP_Error('navira_field_schema_version', Runevel_Copy::text('error.schema'));
        }
        try {
            $schema = Runevel_Entity_Model::field_schema($input);
        } catch (InvalidArgumentException $exception) {
            return new WP_Error('navira_field_schema_input', Runevel_Copy::text('error.schema'));
        }
        $types = self::registered_types();
        if ($wpdb->last_error !== '') { return new WP_Error('navira_field_schema_storage', Runevel_Copy::text('error.read_unavailable'), array('status' => 503)); }
        if (!isset($types[$schema['entity_type']])) {
            return new WP_Error('navira_field_entity_type', Runevel_Copy::text('error.schema'));
        }
        $table = Runevel_Table_Namespace::table('field_schemas');
        $blog_id = (int) get_current_blog_id();
        $values = array('source_field' => $schema['source_field'], 'display_label' => $schema['display_label'],
            'field_type' => $schema['field_type'], 'nullable' => $schema['nullable'] ? 1 : 0,
            'unit' => $schema['unit'], 'updated_at' => current_time('mysql', true));
        if ($expected_revision === 0) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned blog-scoped typed entity/field storage requires current schema revisions and compare-and-swap results; wpdb CRUD is the native custom-table API and cannot be replaced by cached post APIs. */ $inserted = $wpdb->insert($table, array_merge(array('blog_id' => $blog_id,
                'entity_type' => $schema['entity_type'], 'field_key' => $schema['field_key']),
                $values, array('revision' => 1)));
            return $inserted === 1
                ? array('revision' => 1, 'unchanged' => false)
                : new WP_Error('navira_field_schema_conflict', Runevel_Copy::text('error.version'));
        }
        $values['revision'] = $expected_revision + 1;
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned blog-scoped typed entity/field storage requires current schema revisions and compare-and-swap results; wpdb CRUD is the native custom-table API and cannot be replaced by cached post APIs. */ $updated = $wpdb->update($table, $values,
            array('blog_id' => $blog_id, 'entity_type' => $schema['entity_type'],
                'field_key' => $schema['field_key'], 'revision' => $expected_revision));
        return $updated === 1
            ? array('revision' => $expected_revision + 1, 'unchanged' => false)
            : new WP_Error('navira_field_schema_conflict', Runevel_Copy::text('error.version'));
    }

    /** @return array<int,array<string,mixed>> */
    public static function field_schemas(string $entity_type): array
    {
        global $wpdb;
        if (!self::active()) { return array(); }
        $types = self::registered_types();
        if ($wpdb->last_error !== '' || !isset($types[$entity_type])) { return array(); }
        $table = Runevel_Table_Namespace::table('field_schemas');
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned blog-scoped typed entity/field storage requires current schema revisions and compare-and-swap results; wpdb CRUD is the native custom-table API and cannot be replaced by cached post APIs. */ $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT entity_type,field_key,source_field,display_label,field_type,nullable,unit FROM %i WHERE blog_id=%d AND entity_type=%s ORDER BY field_key',
            $table, (int) get_current_blog_id(), $entity_type
        ), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($rows)) { return array(); }
        $schemas = array();
        foreach (is_array($rows) ? $rows : array() as $row) {
            $row['nullable'] = (int) $row['nullable'] === 1;
            $schemas[] = Runevel_Entity_Model::field_schema($row);
        }
        return class_exists('Runevel_Commerce', false) ? Runevel_Commerce::schemas($entity_type, $schemas) : $schemas;
    }

    /** @param array<string,mixed> $input @return array<string,mixed>|WP_Error */
    public static function import_record(array $input, string $expected_version = '')
    {
        global $wpdb;
        if (!self::active() || !is_string($input['entity_type'] ?? null)
            || !str_starts_with($input['entity_type'], 'import:')
            || !is_string($input['entity_id'] ?? null)
            || !is_array($input['source_fields'] ?? null)
            || !is_string($input['title'] ?? null)
            || ($expected_version !== '' && preg_match('/^[a-f0-9]{64}$/D', $expected_version) !== 1)) {
            return new WP_Error('navira_entity_import_input', Runevel_Copy::text('error.schema'));
        }
        $types = self::registered_types();
        if ($wpdb->last_error !== '') { return new WP_Error('navira_entity_import_storage', Runevel_Copy::text('error.read_unavailable'), array('status' => 503)); }
        if (!isset($types[$input['entity_type']])) { return new WP_Error('navira_entity_import_input', Runevel_Copy::text('error.schema')); }
        try {
            $ref = Runevel_Entity_Model::reference((int) get_current_blog_id(),
                $input['entity_type'], $input['entity_id']);
            $schemas = self::field_schemas($ref['entity_type']);
            if ($wpdb->last_error !== '') { return new WP_Error('navira_entity_import_storage', Runevel_Copy::text('error.read_unavailable'), array('status' => 503)); }
            if (!$schemas) {
                throw new InvalidArgumentException('schema_missing');
            }
            $allowed = array_fill_keys(array_column($schemas, 'source_field'), true);
            if (array_diff_key($input['source_fields'], $allowed)) {
                throw new InvalidArgumentException('unmapped_input_fields');
            }
            $attributes = Runevel_Entity_Model::map_attributes($input['source_fields'], $schemas);
            $title = trim(wp_strip_all_tags((string) ($input['title'] ?? '')));
            $status = $input['status'] ?? null;
            $locale = $input['locale'] ?? null;
            $service = $input['source_service'] ?? null;
            $url = $input['url'] ?? null;
            $related = $input['related_entity_ref'] ?? null;
            if ($title === '' || mb_strlen($title, 'UTF-8') > 1000
                || !in_array($status, array('public', 'private', 'draft', 'deleted'), true)
                || ($locale !== null && (!is_string($locale) || strlen($locale) > 20
                    || preg_match('/^[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*$/D', $locale) !== 1))
                || !is_string($service) || $service === '' || strlen($service) > 191) {
                throw new InvalidArgumentException('record_value');
            }
            if ($url !== null) {
                if (!is_string($url) || !in_array(wp_parse_url($url, PHP_URL_SCHEME), array('http', 'https'), true)
                    || wp_parse_url($url, PHP_URL_USER) !== null || wp_parse_url($url, PHP_URL_PASS) !== null
                    || !is_string(wp_parse_url($url, PHP_URL_HOST))) {
                    throw new InvalidArgumentException('record_url');
                }
                $url = esc_url_raw($url, array('http', 'https'));
                if ($url === '') {
                    throw new InvalidArgumentException('record_url');
                }
            }
            if ($related !== null) {
                if (!is_array($related)) {
                    throw new InvalidArgumentException('related_reference');
                }
                $related = Runevel_Entity_Model::checked_reference($related);
                if ($related['blog_id'] !== $ref['blog_id']) {
                    throw new InvalidArgumentException('related_blog');
                }
            }
            $source_digest = hash('sha256', Runevel_Data_Contract::canonical_json($input));
            $attributes_json = $attributes === array() ? '{}' : Runevel_Data_Contract::canonical_json($attributes);
            $mapped_digest = hash('sha256', Runevel_Data_Contract::canonical_json(array(
                'reference' => $ref, 'title' => $title, 'url' => $url, 'status' => $status,
                'locale' => $locale, 'source_service' => $service, 'related_entity_ref' => $related,
                'attributes' => $attributes,
            )));
        } catch (InvalidArgumentException | JsonException $exception) {
            $data = $exception instanceof InvalidArgumentException && $exception->getMessage() === 'navira_field_value'
                ? array('field' => 'source_fields_json') : null;
            return new WP_Error('navira_entity_import_input', Runevel_Copy::text('error.schema'), $data);
        }
        $table = Runevel_Table_Namespace::table('entity_records');
        return Runevel_Storage::transaction(static function () use ($wpdb, $table, $ref, $expected_version,
            $title, $url, $status, $locale, $service, $related, $attributes_json, $source_digest, $mapped_digest) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned blog-scoped typed entity/field storage requires current schema revisions and compare-and-swap results; wpdb CRUD is the native custom-table API and cannot be replaced by cached post APIs. */ $old = $wpdb->get_row($wpdb->prepare(
                'SELECT title,url,status,locale,version,source_service,related_entity_ref,attributes_json,source_digest,mapped_digest FROM %i WHERE blog_id=%d AND entity_type=%s AND entity_id=%s FOR UPDATE',
                $table, $ref['blog_id'], $ref['entity_type'], $ref['entity_id']
            ), ARRAY_A);
            if ($wpdb->last_error !== '') {
                return new WP_Error('navira_entity_import_storage', Runevel_Copy::text('error.unknown'));
            }
            if (is_array($old) && self::stored_record($old, $ref) === null) {
                return new WP_Error('navira_entity_record_conflict', Runevel_Copy::text('error.version'));
            }
            $actual_version = is_array($old) ? (string) $old['version'] : '';
            if (!hash_equals($actual_version, $expected_version)) {
                return new WP_Error('navira_entity_version', Runevel_Copy::text('error.version'));
            }
            if (is_array($old) && hash_equals((string) $old['mapped_digest'], $mapped_digest)) {
                return array('unchanged' => true, 'version' => $actual_version, 'reference' => $ref);
            }
            $values = array('title' => $title, 'url' => $url, 'status' => $status, 'locale' => $locale,
                'version' => $mapped_digest, 'source_service' => $service,
                'related_entity_ref' => $related === null ? null : Runevel_Data_Contract::canonical_json($related),
                'attributes_json' => $attributes_json, 'source_digest' => $source_digest,
                'mapped_digest' => $mapped_digest, 'updated_at' => current_time('mysql', true));
            $written = is_array($old)
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned blog-scoped typed entity/field storage requires current schema revisions and compare-and-swap results; wpdb CRUD is the native custom-table API and cannot be replaced by cached post APIs. */ ? $wpdb->update($table, $values, array_merge($ref, array('version' => $actual_version)))
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned blog-scoped typed entity/field storage requires current schema revisions and compare-and-swap results; wpdb CRUD is the native custom-table API and cannot be replaced by cached post APIs. */ : $wpdb->insert($table, array_merge($ref, $values));
            return $written === 1
                ? array('unchanged' => false, 'version' => $mapped_digest, 'reference' => $ref)
                : new WP_Error('navira_entity_import_storage', Runevel_Copy::text('error.unknown'));
        });
    }


    /** Decode a stored object without coercing scalars or hiding a JSON failure as null. */
    private static function stored_object($raw): array
    {
        if (!is_string($raw) || !str_starts_with(ltrim($raw), '{')) {
            throw new InvalidArgumentException('navira_entity_stored_object');
        }
        $value = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        if (!($value instanceof stdClass)) {
            throw new InvalidArgumentException('navira_entity_stored_object');
        }
        Runevel_Data_Contract::canonical_json($value);
        return (array) $value;
    }

    /** The import digest covers the physical record; migration versions retain their source digest. */
    private static function stored_record(array $row, array $ref): ?array
    {
        try {
            $attributes = self::stored_object($row['attributes_json'] ?? null);
            $related = $row['related_entity_ref'] === null ? null : self::stored_object($row['related_entity_ref']);
            if ($related !== null) {
                $keys = array_keys($related);
                sort($keys, SORT_STRING);
                if ($keys !== array('blog_id', 'entity_id', 'entity_type')
                    || Runevel_Entity_Model::checked_reference($related)['blog_id'] !== $ref['blog_id']) {
                    return null;
                }
            }
            foreach (array('version', 'source_digest', 'mapped_digest') as $key) {
                if (!is_string($row[$key] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $row[$key]) !== 1) {
                    return null;
                }
            }
            if (!is_string($row['title'] ?? null) || trim($row['title']) === ''
                || mb_strlen($row['title'], 'UTF-8') > 1000
                || !in_array($row['status'] ?? null, array('public', 'private', 'draft', 'deleted'), true)
                || ($row['url'] !== null && !is_string($row['url']))
                || ($row['locale'] !== null && (!is_string($row['locale']) || strlen($row['locale']) > 20))
                || ($row['source_service'] !== null && (!is_string($row['source_service'])
                    || $row['source_service'] === '' || strlen($row['source_service']) > 191))) {
                return null;
            }
            $record = array_merge($ref, array('title' => $row['title'], 'url' => $row['url'],
                'status' => $row['status'], 'locale' => $row['locale'], 'version' => $row['version'],
                'source_service' => $row['source_service'], 'related_entity_ref' => $related, 'attributes' => $attributes));
            // A dense integer-key map is still an object, regardless of property order.
            $attribute_count = count($attributes);
            $numeric_object = $attribute_count > 0;
            foreach ($attributes as $key => $unused) {
                if (!is_int($key) || $key < 0 || $key >= $attribute_count) {
                    $numeric_object = false;
                    break;
                }
            }
            if ($numeric_object) { $record['attributes'] = (object) $attributes; }
            if ($row['version'] === $row['mapped_digest']) {
                $digest = hash('sha256', Runevel_Data_Contract::canonical_json(array(
                    'reference' => $ref, 'title' => $record['title'], 'url' => $record['url'], 'status' => $record['status'],
                    'locale' => $record['locale'], 'source_service' => $record['source_service'],
                    'related_entity_ref' => $related, 'attributes' => $record['attributes'],
                )));
                if (!hash_equals($row['mapped_digest'], $digest)) {
                    return null;
                }
            } elseif ($row['version'] !== $row['source_digest']) {
                return null;
            }
            return $record;
        } catch (Throwable $exception) {
            return null;
        }
    }

    /** @param array<string,mixed> $reference @return array<string,mixed>|null */
    public static function find(array $reference): ?array
    {
        global $wpdb;
        if (!self::active()) {
            return null;
        }
        try {
            $ref = Runevel_Entity_Model::checked_reference($reference);
        } catch (InvalidArgumentException $exception) {
            return null;
        }
        if ($ref['blog_id'] !== (int) get_current_blog_id()) { return null; }
        $types = self::registered_types();
        if ($wpdb->last_error !== '' || !isset($types[$ref['entity_type']])) { return null; }
        if (class_exists('Runevel_Commerce', false) && Runevel_Commerce::supports($ref['entity_type'])) {
            $schemas = self::field_schemas($ref['entity_type']);
            if ($wpdb->last_error !== '') { return null; }
            return Runevel_Entity_Model::native_record($ref, $schemas);
        }
        $table = Runevel_Table_Namespace::table('entity_records');
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned blog-scoped typed entity/field storage requires current schema revisions and compare-and-swap results; wpdb CRUD is the native custom-table API and cannot be replaced by cached post APIs. */ $row = $wpdb->get_row($wpdb->prepare(
            'SELECT title,url,status,locale,version,source_service,related_entity_ref,attributes_json,source_digest,mapped_digest FROM %i WHERE blog_id=%d AND entity_type=%s AND entity_id=%s',
            $table, $ref['blog_id'], $ref['entity_type'], $ref['entity_id']
        ), ARRAY_A);
        if ($wpdb->last_error !== '') {
            return null;
        }
        if (is_array($row)) {
            return self::stored_record($row, $ref);
        }
        $schemas = self::field_schemas($ref['entity_type']);
        if ($wpdb->last_error !== '') { return null; }
        return Runevel_Entity_Model::native_record($ref, $schemas);
    }

    /** @param array<string,mixed> $reference @return array<string,mixed>|null */
    public static function comparison_entity(array $reference): ?array
    {
        $record = self::find($reference);
        if ($record === null) {
            return null;
        }
        // This consumer performs key lookups and emits fields, not the original attributes object.
        $record['attributes'] = (array) $record['attributes'];
        global $wpdb;
        $schemas = self::field_schemas((string) $record['entity_type']);
        if ($wpdb->last_error !== '') { return null; }
        if (isset(Runevel_Entity_Model::native_types()[$record['entity_type']])) {
            try {
                $live = Runevel_Entity_Model::native_record($reference, $schemas);
            } catch (InvalidArgumentException $exception) {
                return null;
            }
            if ($live === null || $live['status'] !== 'public') {
                return null;
            }
            foreach ($live['attributes'] as $key => $value) {
                if (!array_key_exists($key, $record['attributes'])) {
                    $record['attributes'][$key] = $value;
                }
            }
            $record['title'] = $live['title'];
            $record['url'] = $live['url'];
            $record['status'] = $live['status'];
        }
        if ($record['status'] !== 'public') {
            return null;
        }
        $fields = array();
        foreach ($schemas as $schema) {
            $key = $schema['field_key'];
            $fields[] = array(
                'key' => $key,
                'label' => $schema['display_label'],
                'value' => array_key_exists($key, $record['attributes']) ? $record['attributes'][$key] : null,
                'type' => $key === 'price' && class_exists('Runevel_Commerce', false)
                    && Runevel_Commerce::supports((string) $record['entity_type']) ? 'decimal' : $schema['field_type'],
                'unit' => $key === 'price' && class_exists('Runevel_Commerce', false)
                    && Runevel_Commerce::supports((string) $record['entity_type']) ? null : $schema['unit'],
                'currency' => $key === 'price' && class_exists('Runevel_Commerce', false)
                    && Runevel_Commerce::supports((string) $record['entity_type'])
                    ? ($record['attributes']['currency'] ?? 'unknown') : 'unknown',
                'source_timestamp' => null,
            );
        }
        if (!$fields) {
            return null;
        }
        $ref = array_intersect_key($record, array_flip(array('blog_id', 'entity_type', 'entity_id')));
        $parts = explode(':', (string) $record['entity_type'], 2);
        return array(
            'entity_id' => (string) $record['entity_id'],
            'type' => $parts[1] ?? $parts[0],
            'label' => (string) $record['title'],
            'source_url' => $record['url'],
            'fields' => $fields,
            'reference' => $ref,
            'source_service' => $record['source_service'],
            'related_entity_ref' => $record['related_entity_ref'],
        );
    }
}
