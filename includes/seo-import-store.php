<?php

declare(strict_types=1);

if (!defined('ABSPATH')) { exit; }

/** Own shadow publication: one SQL transaction across the existing typed consumers. */
final class Runevel_SEO_Import_Store
{
    private const PREVIEW = 'navira_seo_import_preview_';
    private const BATCH = '_navira_seo_import_batch_';
    private const MAX_BATCH_BYTES = 4194304;

    private static function authorized(): bool
    {
        return get_current_user_id() > 0 && current_user_can('runevel_manage_settings');
    }

    private static function encode($value): string
    {
        return (string) wp_json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }



    private static function json_value_tree($value, int $depth = 0): bool
    {
        if ($depth > 48) { return false; }
        if (is_string($value)) { return wp_check_invalid_utf8($value, true) === $value; }
        if (is_float($value)) { return is_finite($value); }
        if ($value === null || is_int($value) || is_bool($value)) { return true; }
        if (!is_array($value) && (!$value instanceof stdClass || get_class($value) !== stdClass::class)) { return false; }
        foreach ($value as $part) { if (!self::json_value_tree($part, $depth + 1)) { return false; } }
        return true;
    }

    /** Native diff consumers use PHP maps; original SQL JSON strings remain authoritative. */
    private static function php_value($value)
    {
        if ($value instanceof stdClass) { $value = (array) $value; }
        if (is_array($value)) { foreach ($value as $key => $part) { $value[$key] = self::php_value($part); } }
        return $value;
    }

    public static function impact_resource(array $resource, bool $lock = false): ?array
    {
        if (!self::json_value_tree($resource)) { return null; }
        $object = self::object_json(self::encode($resource));
        $checked = $object === null ? null : self::resource($object);
        if ($checked === null || self::raw($checked, $lock) !== $checked['before']) { return null; }
        $column = match ($checked['type']) { 'metadata' => 'payload', 'postmeta' => 'meta_value', default => 'option_value' };
        $after = self::object_json($checked['after'][$column]);
        $before = $checked['before'] === null ? null : self::object_json($checked['before'][$column]);
        if ($after === null || ($checked['before'] !== null && $before === null)) { return null; }
        $r = self::php_value($checked); $a = self::php_value($after);
        $b = $before === null ? ($r['before_record'] ?? null) : self::php_value($before);
        if ($r['type'] === 'postmeta') {
            if (!is_array($a['graph']) || is_wp_error(Runevel_Schema_Graph::validate($a['graph']))) { return null; }
        } elseif ($r['type'] === 'option') {
            if ($r['key'] === Runevel_Navigation_Store::OPTION) {
                if (!is_array($a['config']) || is_wp_error(Runevel_Navigation_Policy::validate($a['config']))) { return null; }
            } elseif (is_wp_error(Runevel_Redirect_Model::validate($a['rules'], $a['allowlist']))) { return null; }
        }
        return array('resource' => $r, 'before' => $b, 'after' => $a);
    }

    private static function object_json($raw): ?stdClass
    {
        if (!is_string($raw) || $raw === '' || strlen($raw) > self::MAX_BATCH_BYTES) { return null; }
        try { $value = json_decode($raw, false, 48, JSON_THROW_ON_ERROR); }
        catch (JsonException $error) { return null; }
        $finite = static function ($item) use (&$finite): bool {
            if (is_float($item) && !is_finite($item)) { return false; }
            if (is_array($item) || $item instanceof stdClass) {
                foreach ($item as $part) { if (!$finite($part)) { return false; } }
            }
            return true;
        };
        return $value instanceof stdClass && $finite($value) ? $value : null;
    }

    private static function keys(array $value, array $required, array $optional = array()): bool
    {
        return array_diff($required, array_keys($value)) === array()
            && array_diff(array_keys($value), array_merge($required, $optional)) === array();
    }

    private static function stamp($value, string $format): bool
    {
        if (!is_string($value) || strlen($value) > 35 || str_contains($value, "\0")) { return false; }
        $date = DateTimeImmutable::createFromFormat('!' . $format, $value);
        return $date !== false && $date->format($format) === $value;
    }

    private static function hex($value, int $length = 64): bool
    {
        return is_string($value) && strlen($value) === $length && ctype_xdigit($value) && strtolower($value) === $value;
    }

    private static function sql_version($value): ?int
    {
        if (!is_string($value) || !ctype_digit($value) || (string) (int) $value !== $value) { return null; }
        $number = (int) $value;
        return $number > 0 && $number < PHP_INT_MAX ? $number : null;
    }

    private static function metadata_payload(stdClass $value): bool
    {
        $fields = (array) $value;
        if (($fields['schema_version'] ?? null) !== 1) { return false; }
        unset($fields['schema_version']);
        if (array_diff(array_keys($fields), Runevel_SEO_Metadata::FIELDS)) { return false; }
        foreach ($fields as $key => $item) {
            if ($key === 'indexing') {
                $policy = $item instanceof stdClass ? (array) $item : ($item === array() ? array() : null);
                if ($policy === null || is_wp_error(Runevel_SEO_Indexing::validate_policy($policy))) { return false; }
            } elseif ($key === 'watermark_enabled') {
                if (!is_bool($item)) { return false; }
            } elseif ($key === 'social_image_id') {
                if ((!is_int($item) || $item < 0) && !(is_string($item) && ctype_digit($item))) { return false; }
            } elseif (!is_string($item) || strlen($item) > 4096) { return false; }
        }
        return true;
    }

    /** Validate raw SQL packets without changing their stored content. */
    private static function packet(array $resource, $value): ?array
    {
        if (!$value instanceof stdClass) { return null; }
        $packet = (array) $value;
        if ($resource['type'] === 'metadata') {
            if (!self::keys($packet, array('version', 'payload', 'updated_at'))
                || self::sql_version($packet['version']) === null
                || !self::stamp($packet['updated_at'], 'Y-m-d H:i:s')) { return null; }
            $payload = self::object_json($packet['payload']);
            if ($payload === null || !self::metadata_payload($payload)) { return null; }
            return array('version' => $packet['version'], 'payload' => $packet['payload'], 'updated_at' => $packet['updated_at']);
        }
        $option = $resource['type'] === 'option'; $column = $option ? 'option_value' : 'meta_value';
        if (!self::keys($packet, $option ? array($column, 'autoload') : array($column))
            || ($option && !in_array($packet['autoload'], array('yes', 'no', 'on', 'off', 'auto', 'auto-on', 'auto-off'), true))) { return null; }
        $record = self::object_json($packet[$column]);
        if ($record === null || ($record->blog_id ?? null) !== get_current_blog_id()
            || !is_int($record->version ?? null) || $record->version < 1 || $record->version >= PHP_INT_MAX
            || !property_exists($record, 'last_batch')
            || ($record->last_batch !== null && !self::hex($record->last_batch, 48))) { return null; }
        if (!$option) {
            if (($record->schema ?? '') !== 'navira.schema-record.v1' || ($record->post_id ?? null) !== (int) $resource['id']
                || !property_exists($record, 'graph') || ($record->graph !== null && !$record->graph instanceof stdClass)
                || !self::hex($record->source_revision ?? null)) { return null; }
        } else {
            if (($record->origin ?? null) !== Runevel_Redirect_Model::origin()
                || !is_array($record->history ?? null) || !array_is_list($record->history)) { return null; }
            if ($resource['key'] === Runevel_Navigation_Store::OPTION) {
                if (($record->schema ?? '') !== 'navira.navigation-record.v1' || !($record->config ?? null) instanceof stdClass) { return null; }
            } elseif (($record->schema ?? '') !== 'navira.redirect-record.v1' || !is_bool($record->log_enabled ?? null)
                || !is_array($record->rules ?? null) || !array_is_list($record->rules)
                || !is_array($record->allowlist ?? null) || !array_is_list($record->allowlist)
                || !Runevel_Redirect_Store::valid_rule_creation(self::php_value($record))) { return null; }
        }
        return $option ? array($column => $packet[$column], 'autoload' => $packet['autoload']) : array($column => $packet[$column]);
    }


    private static function default_identity($value): string
    {
        $sort = static function ($item) use (&$sort) {
            if ($item instanceof stdClass) {
                $properties = get_object_vars($item); ksort($properties, SORT_STRING);
                $result = new stdClass();
                foreach ($properties as $key => $part) { $result->{$key} = $sort($part); }
                return $result;
            }
            if (is_array($item)) {
                if (!array_is_list($item)) { ksort($item, SORT_STRING); }
                foreach ($item as $key => $part) { $item[$key] = $sort($part); }
            }
            return $item;
        };
        return self::encode($sort($value));
    }

    private static function empty_record(array $resource): array
    {
        if ($resource['type'] === 'postmeta') {
            return array('version' => 0, 'graph' => null, 'editor_labels' => array(), 'editor_fields' => array(),
                'last_batch' => null, 'source_revision' => null);
        }
        $common = array('schema' => $resource['key'] === Runevel_Navigation_Store::OPTION ? 'navira.navigation-record.v1' : 'navira.redirect-record.v1',
            'blog_id' => get_current_blog_id(), 'origin' => Runevel_Redirect_Model::origin(), 'version' => 0);
        return $resource['key'] === Runevel_Navigation_Store::OPTION
            ? $common + array('config' => Runevel_Navigation_Policy::empty_config(), 'history' => array(), 'last_batch' => null)
            : $common + array('rules' => array(), 'allowlist' => array(), 'log_enabled' => false, 'history' => array(), 'last_batch' => null);
    }

    private static function resource($value): ?array
    {
        if (!$value instanceof stdClass) { return null; }
        $r = (array) $value; $type = $r['type'] ?? null;
        $required = match ($type) {
            'metadata' => array('type', 'kind', 'id', 'before', 'after'),
            'postmeta' => array('type', 'id', 'key', 'before_record', 'before', 'after'),
            'option' => array('type', 'key', 'before_record', 'before', 'after'), default => array(),
        };
        if (!$required || !self::keys($r, $required)) { return null; }
        if ($type === 'option') {
            if (!in_array($r['key'], array(Runevel_Navigation_Store::OPTION, Runevel_Redirect_Store::OPTION), true)) { return null; }
        } else {
            if (!is_string($r['id']) || $r['id'] === '' || strlen($r['id']) > 64) { return null; }
            if ($type === 'postmeta') {
                if ($r['key'] !== Runevel_Schema_Store::RECORD || self::sql_version($r['id']) === null) { return null; }
            } else {
                $valid = match ($r['kind']) {
                    'post', 'term' => self::sql_version($r['id']) !== null,
                    'site' => $r['id'] === '0',
                    'post_type', 'taxonomy' => preg_match('/^[a-z0-9_-]{1,32}$/D', $r['id']) === 1,
                    'archive' => in_array($r['id'], array('home', 'author', 'date'), true), default => false,
                };
                if (!$valid) { return null; }
            }
        }
        $after = self::packet($r, $r['after']);
        $before = $r['before'] === null ? null : self::packet($r, $r['before']);
        if ($after === null || ($r['before'] !== null && $before === null)) { return null; }
        if ($type === 'metadata') {
            if ((int) $after['version'] !== ($before === null ? 0 : (int) $before['version']) + 1) { return null; }
        } else {
            $column = $type === 'option' ? 'option_value' : 'meta_value';
            $after_value = self::object_json($after[$column]);
            $before_value = $before === null ? null : self::object_json($before[$column]);
            if (!$r['before_record'] instanceof stdClass) { return null; }
            $record = (array) $r['before_record'];
            if (!array_key_exists('_raw', $record) || $record['_raw'] !== ($before[$column] ?? null)
                || ($record['version'] ?? null) !== ($before_value->version ?? 0)
                || $after_value->version !== ($before_value->version ?? 0) + 1) { return null; }
            if ($before === null) {
                $plain = $record; unset($plain['_raw'], $plain['_meta_id']);
                if (self::default_identity($plain) !== self::default_identity(self::empty_record($r))) { return null; }
            }
            $r['before_record'] = $record;
        }
        $r['before'] = $before; $r['after'] = $after;
        return $r;
    }

    private static function stored_batch($raw, ?int $actor = null): ?array
    {
        $object = self::object_json($raw);
        if ($object === null) { return null; }
        $b = (array) $object;
        if (!self::keys($b, array('schema', 'blog_id', 'actor_id', 'state', 'created_at', 'source_sha256', 'selection', 'owner_raw', 'resources'), array('rolled_back_at'))
            || $b['schema'] !== 'navira.seo-import-batch.v1' || $b['blog_id'] !== get_current_blog_id()
            || $b['actor_id'] !== ($actor ?? get_current_user_id()) || !in_array($b['state'], array('applied', 'rolled_back'), true)
            || !self::stamp($b['created_at'], 'Y-m-d\TH:i:sP') || !self::hex($b['source_sha256'])
            || !is_array($b['selection']) || !array_is_list($b['selection']) || !$b['selection'] || count($b['selection']) > 20000
            || !is_array($b['resources']) || !array_is_list($b['resources']) || !$b['resources'] || count($b['resources']) > 202) { return null; }
        if (($b['state'] === 'rolled_back' && !self::stamp($b['rolled_back_at'] ?? null, 'Y-m-d\TH:i:sP'))
            || ($b['state'] === 'applied' && array_key_exists('rolled_back_at', $b))) { return null; }
        $owner = self::object_json($b['owner_raw']);
        if ($owner === null || ($owner->schema ?? '') !== 'navira.seo-owner-map.v1' || ($owner->blog_id ?? null) !== get_current_blog_id()) { return null; }
        $previous = -1;
        foreach ($b['selection'] as $index) {
            if (!is_int($index) || $index <= $previous || $index >= 20000) { return null; } $previous = $index;
        }
        $seen = array();
        foreach ($b['resources'] as $index => $item) {
            $resource = self::resource($item);
            if ($resource === null) { return null; }
            $identity = $resource['type'] . ':' . ($resource['kind'] ?? '') . ':' . ($resource['id'] ?? '') . ':' . ($resource['key'] ?? '');
            if (isset($seen[$identity])) { return null; } $seen[$identity] = true;
            $b['resources'][$index] = $resource;
        }
        return $b;
    }


    /** Minimal read-only status; the mutation paths retain their current-actor validation. */
    public static function impact_state(string $token, int $actor)
    {
        if ((!current_user_can('runevel_read') && !current_user_can('manage_options')) || $actor < 1
            || preg_match('/^[a-f0-9]{48}$/D',$token)!==1) { return Runevel_SEO_Import_Model::error('forbidden',403); }
        $raw=self::raw(array('type'=>'option','key'=>self::BATCH.$token),false);
        if (is_wp_error($raw) || $raw===null) { return $raw; }
        $batch=self::stored_batch($raw['option_value'],$actor);
        if ($batch===null) { return Runevel_SEO_Import_Model::error('batch',409); }
        return array('state'=>$batch['state'],'receipt'=>array('batch_id'=>$token));
    }

    private static function resources_with_rule_creation(array $resources, int $now, bool $stamp_new): array
    {
        foreach ($resources as &$resource) {
            if ($resource['type'] !== 'option' || $resource['key'] !== Runevel_Redirect_Store::OPTION) { continue; }
            $record = self::object_json($resource['after']['option_value']);
            $before = self::php_value($resource['before_record']);
            $after = self::php_value($record);
            $stamped = Runevel_Redirect_Store::with_rule_creation($before, $after, $record->version, $now, $stamp_new);
            if (($stamped['rule_creation'] ?? null) !== ($after['rule_creation'] ?? null)) {
                if (isset($stamped['rule_creation'])) {
                    $record->rule_creation = $stamped['rule_creation'];
                } else {
                    unset($record->rule_creation);
                }
                $resource['after']['option_value'] = self::encode($record);
            }
        }
        unset($resource);
        return $resources;
    }

    private static function replay_matches(array $batch, array $preview): bool
    {
        if ($batch['source_sha256'] !== $preview['diff']['source_sha256'] || $batch['selection'] !== $preview['selection']
            || $batch['owner_raw'] !== $preview['owner_raw']) { return false; }
        $core = static function (array $resources): array {
            foreach ($resources as &$resource) { unset($resource['before_record']); } unset($resource);
            return $resources;
        };
        $applied = Runevel_Data_Contract::canonical_json($core($batch['resources']));
        if ($applied === Runevel_Data_Contract::canonical_json($core($preview['resources']))) {
            return true; // A receipt written by an older version or by Community.
        }
        $stamp = strtotime($batch['created_at']);
        return $stamp !== false && $applied === Runevel_Data_Contract::canonical_json(
            $core(self::resources_with_rule_creation($preview['resources'], $stamp, true)));
    }

    private static function owner(array $groups)
    {
        $owner = Runevel_SEO_Owner::read();
        if (is_wp_error($owner)) { return $owner; }
        foreach ($groups as $group) {
            if (($owner['groups'][$group]['mode'] ?? '') !== 'active') { return Runevel_SEO_Import_Model::error('ownership', 409); }
        }
        return $owner;
    }

    /** Full diff remains visible; only explicitly selected understood rows enter this transaction. */
    public static function preview(array $data, array $selection)
    {
        if (!self::authorized()) { return Runevel_SEO_Import_Model::error('forbidden', 403); }
        if (!array_is_list($selection) || !$selection || count($selection) > 20000
            || count(array_unique($selection, SORT_REGULAR)) !== count($selection)) { return Runevel_SEO_Import_Model::error('selection'); }
        $diff = Runevel_SEO_Import_Model::dry_run($data, $selection);
        if (is_wp_error($diff)) { return $diff; }
        foreach ($selection as $index) {
            if (!is_int($index) || !isset($diff['rows'][$index]) || $diff['rows'][$index]['state'] !== 'understood') {
                return Runevel_SEO_Import_Model::error('unmapped_or_conflict', 409);
            }
        }
        sort($selection, SORT_NUMERIC);
        $projection = self::project($diff['targets']);
        if (is_wp_error($projection)) { return $projection; }
        $owner = self::owner($projection['groups']);
        $source = self::snapshot($data, $diff['targets'], false);
        if (is_wp_error($owner) || is_wp_error($source)) { return is_wp_error($owner) ? $owner : $source; }
        $token = bin2hex(random_bytes(24));
        $preview = array('schema' => 'navira.seo-import-preview.v1', 'blog_id' => get_current_blog_id(),
            'actor_id' => get_current_user_id(), 'token' => $token, 'data' => $data, 'selection' => $selection,
            'diff' => $diff, 'owner_raw' => $owner['_raw'], 'snapshot' => $source,
            'resources' => $projection['resources'], 'groups' => $projection['groups'], 'created_at' => time());
        $preview['impact'] = Runevel_Impact::existing('import', $preview);
        if (is_wp_error($preview['impact'])) { return $preview['impact']; }
        if (strlen(self::encode($preview)) > self::MAX_BATCH_BYTES) { return Runevel_SEO_Import_Model::error('size'); }
        if (!Runevel_Client_Options::set_transient(self::PREVIEW . $token, $preview, 10 * MINUTE_IN_SECONDS)) { return Runevel_SEO_Import_Model::error('preview', 409); }
        Runevel_Impact::remember($preview['impact'], array('operation' => 'import', 'token' => $token, 'preview' => $preview));
        return $preview;
    }

    /** Validate cached native diff types without recomputing or replacing its retained values. */
    public static function valid_diff($value): bool
    {
        if (!is_array($value) || !self::json_value_tree($value)
            || !is_array($value['source'] ?? null) || is_wp_error(Runevel_SEO_Import_Model::validate_export($value['source']))
            || !self::hex($value['source_sha256'] ?? null)
            || $value['source_sha256'] !== Runevel_SEO_Import_Model::digest($value['source'])
            || !is_bool($value['source_version_known'] ?? null) || !is_bool($value['compatibility_certified'] ?? null)
            || !is_array($value['rows'] ?? null) || !array_is_list($value['rows']) || count($value['rows']) > 20000
            || !is_array($value['targets'] ?? null) || !array_is_list($value['targets'])
            || count($value['targets']) > Runevel_SEO_Import_Model::MAX_OBJECTS) { return false; }
        foreach ($value['rows'] as $row) {
            if (!is_array($row) || !is_string($row['kind'] ?? null) || !is_string($row['id'] ?? null)
                || !is_string($row['source_field'] ?? null)
                || !array_key_exists('source_value', $row) || !array_key_exists('current_target_value', $row)
                || !array_key_exists('target_value', $row) || !array_key_exists('reason', $row)
                || ($row['reason'] !== null && !is_string($row['reason']))
                || !in_array($row['state'] ?? null, array('understood', 'unmapped', 'conflict'), true)) { return false; }
            $mapped = $row['target_value'];
            if ($mapped !== null && (!is_array($mapped)
                || !in_array($mapped['domain'] ?? null, array('inherit', 'metadata', 'navigation', 'schema', 'redirects'), true)
                || !is_array($mapped['fields'] ?? null))) { return false; }
        }
        foreach ($value['targets'] as $target) {
            if (!is_array($target) || !is_string($target['kind'] ?? null) || !is_string($target['id'] ?? null)
                || is_wp_error(Runevel_SEO_Metadata::validate_target($target['kind'], $target['id']))
                || !is_array($target['metadata'] ?? null) || is_wp_error(Runevel_SEO_Metadata::validate_fields($target['metadata']))
                || !is_array($target['before_metadata'] ?? null) || !is_array($target['redirects'] ?? null)
                || !array_key_exists('navigation', $target) || !array_key_exists('schema', $target)
                || ($target['schema'] !== null && !is_array($target['schema']))) { return false; }
            foreach (array('before_navigation_raw', 'before_redirects_raw') as $key) {
                if (!array_key_exists($key, $target) || ($target[$key] !== null && !is_string($target[$key]))) { return false; }
            }
            if ($target['navigation'] !== null && (!is_array($target['navigation'])
                || !is_int($target['navigation']['primary_term'] ?? null)
                || !is_string($target['navigation']['primary_taxonomy'] ?? null))) { return false; }
        }
        return true;
    }

    /** Native PHP preview contract; source/version/impact comparisons remain in confirm(). */
    public static function valid_preview($value): bool
    {
        if (!is_array($value) || !self::keys($value, array('schema', 'blog_id', 'actor_id', 'token', 'data',
                'selection', 'diff', 'owner_raw', 'snapshot', 'resources', 'groups', 'created_at', 'impact'))
            || !self::json_value_tree($value) || $value['schema'] !== 'navira.seo-import-preview.v1'
            || !is_int($value['blog_id']) || !is_int($value['actor_id']) || !self::hex($value['token'], 48)
            || !is_int($value['created_at']) || !self::hex($value['snapshot'])
            || ($value['owner_raw'] !== null && !is_string($value['owner_raw']))
            || !self::valid_diff($value['diff']) || $value['data'] !== $value['diff']['source']
            || !is_array($value['selection']) || !array_is_list($value['selection']) || !$value['selection']
            || count($value['selection']) > 20000 || count(array_unique($value['selection'], SORT_REGULAR)) !== count($value['selection'])
            || !is_array($value['resources']) || !array_is_list($value['resources']) || count($value['resources']) > 300
            || !is_array($value['groups']) || !array_is_list($value['groups']) || !is_array($value['impact'])) { return false; }
        foreach ($value['selection'] as $index) {
            if (!is_int($index) || $index < 0 || ($value['diff']['rows'][$index]['state'] ?? null) !== 'understood') { return false; }
        }
        foreach ($value['groups'] as $group) {
            if (!is_string($group) || !in_array($group, Runevel_SEO_Owner::GROUPS, true)) { return false; }
        }
        foreach ($value['resources'] as $resource) {
            if (!is_array($resource)) { return false; }
            $object = self::object_json(self::encode($resource));
            if ($object === null || self::resource($object) === null) { return false; }
        }
        return true;
    }

    public static function read_preview(string $token)
    {
        if (!self::authorized()) { return Runevel_SEO_Import_Model::error('forbidden', 403); }
        $value = preg_match('/^[a-f0-9]{48}$/D', $token) ? Runevel_Client_Options::get_transient(self::PREVIEW . $token) : false;
        return self::valid_preview($value)
            && ($value['blog_id'] ?? null) === get_current_blog_id() && ($value['actor_id'] ?? null) === get_current_user_id()
            && $value['token'] === $token && time() >= $value['created_at'] && time() - $value['created_at'] <= 10 * MINUTE_IN_SECONDS
            ? $value : Runevel_SEO_Import_Model::error('preview', 409);
    }

    /** Fixed resource locators are constructed here, never accepted from an HTTP field. */
    private static function project(array $targets)
    {
        $resources = array(); $groups = array();
        $navigation = Runevel_Navigation_Store::read(); $redirects = Runevel_Redirect_Store::read();
        if (is_wp_error($navigation) || is_wp_error($redirects)) { return Runevel_SEO_Import_Model::error('record', 409); }
        $next_navigation = $navigation; $next_redirects = $redirects;
        foreach ($targets as $target) {
            $kind = $target['kind']; $id = $target['id'];
            if ($navigation['_raw'] !== $target['before_navigation_raw'] || $redirects['_raw'] !== $target['before_redirects_raw']) {
                return Runevel_SEO_Import_Model::error('target_changed', 409);
            }
            if ($target['metadata']) {
                $before = Runevel_SEO_Metadata::read($kind, $id);
                if (is_wp_error($before)) { return $before; }
                if ($before !== $target['before_metadata']) { return Runevel_SEO_Import_Model::error('target_changed', 409); }
                $payload = $before['payload'];
                foreach ($target['metadata'] as $field => $value) {
                    $payload[$field] = $field === 'indexing' ? array_merge($payload[$field] ?? array(), $value) : $value;
                    $groups[] = match ($field) { 'title_template' => 'title', 'description_template' => 'description',
                        'canonical', 'canonical_external_approval' => 'canonical', 'indexing' => 'robots', default => 'social' };
                }
                $clean = Runevel_SEO_Metadata::validate_fields($payload);
                if (is_wp_error($clean)) { return $clean; }
                $rendered = Runevel_SEO_Metadata::resolve($kind, $id, $clean);
                if (is_wp_error($rendered)) { return $rendered; }
                if ($clean !== $before['payload']) {
                    $resource = array('type' => 'metadata', 'kind' => $kind, 'id' => $id);
                    $resource['before'] = self::raw($resource, false);
                    if (is_wp_error($resource['before'])) { return $resource['before']; }
                    $raw_payload = array();
                    if ($resource['before'] !== null) {
                        $object = self::object_json($resource['before']['payload']);
                        if ($object === null || !self::metadata_payload($object)) { return Runevel_SEO_Import_Model::error('target_changed', 409); }
                        $raw_payload = self::php_value($object); unset($raw_payload['schema_version']);
                        $raw_payload = Runevel_SEO_Metadata::validate_fields($raw_payload);
                        if (is_wp_error($raw_payload)) { return Runevel_SEO_Import_Model::error('target_changed', 409); }
                    }
                    if ((int) ($resource['before']['version'] ?? 0) !== $before['version'] || $raw_payload !== $before['payload']) {
                        return Runevel_SEO_Import_Model::error('target_changed', 409);
                    }
                    $resource['after'] = array('version' => (string) ($before['version'] + 1),
                        'payload' => self::encode(array_merge(array('schema_version' => 1), $clean)), 'updated_at' => gmdate('Y-m-d H:i:s'));
                    $resources[] = $resource;
                }
            }
            if ($target['navigation'] !== null) {
                $groups[] = 'breadcrumbs';
                $selection = array_merge(array('breadcrumb_title' => ''), Runevel_Navigation_Policy::selection($next_navigation['config'], (int) $id), $target['navigation']);
                $config = Runevel_Navigation_Policy::edit($next_navigation['config'], 'breadcrumb', array('post_id' => (int) $id, 'selection' => $selection));
                if (is_wp_error($config)) { return $config; } $next_navigation['config'] = $config;
            }
            if ($target['schema'] !== null) {
                $groups[] = 'schema'; $before = Runevel_Schema_Store::read((int) $id);
                $source = Runevel_Schema_Store::source_snapshot((int) $id);
                if (is_wp_error($before) || is_wp_error($source)) { return Runevel_SEO_Import_Model::error('schema', 409); }
                if ($before !== ($target['before_schema'] ?? null)) { return Runevel_SEO_Import_Model::error('target_changed', 409); }
                if ($before['graph'] !== $target['schema']) {
                    $after = array('schema' => 'navira.schema-record.v1', 'blog_id' => get_current_blog_id(), 'post_id' => (int) $id,
                        'version' => $before['version'] + 1, 'graph' => $target['schema'], 'editor_labels' => $before['editor_labels'],
                        'editor_fields' => $before['editor_fields'], 'last_batch' => null, 'source_revision' => $source['sha256']);
                    $resource = array('type' => 'postmeta', 'id' => $id, 'key' => Runevel_Schema_Store::RECORD, 'before_record' => $before);
                    // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Serialized write payload; this array is not a metadata value lookup.
                    $resource['before'] = self::raw($resource, false); $resource['after'] = array('meta_value' => self::encode($after));
                    if (is_wp_error($resource['before']) || ($resource['before']['meta_value'] ?? null) !== $before['_raw']) {
                        return Runevel_SEO_Import_Model::error('target_changed', 409);
                    }
                    $resources[] = $resource;
                }
            }
            foreach ($target['redirects'] as $rule) {
                $groups[] = 'redirects';
                if (!in_array($rule, $next_redirects['rules'], true)) { $next_redirects['rules'][] = $rule; }
            }
        }
        if ($next_navigation['config'] !== $navigation['config']) {
            $next_navigation['version']++; $next_navigation['last_batch'] = null; unset($next_navigation['_raw']);
            $resources[] = self::option_resource(Runevel_Navigation_Store::OPTION, $navigation, $next_navigation);
        }
        if ($next_redirects['rules'] !== $redirects['rules']) {
            $valid = Runevel_Redirect_Model::validate($next_redirects['rules'], $next_redirects['allowlist']);
            if (is_wp_error($valid)) { return $valid; }
            $next_redirects['rules'] = $valid['rules']; $next_redirects['version']++; $next_redirects['last_batch'] = null; unset($next_redirects['_raw']);
            $resources[] = self::option_resource(Runevel_Redirect_Store::OPTION, $redirects, $next_redirects);
        }
        foreach ($resources as $resource) { if (is_wp_error($resource['before'])) { return $resource['before']; } }
        $groups = array_values(array_unique($groups)); sort($groups);
        return array('resources' => $resources, 'groups' => $groups);
    }

    private static function option_resource(string $key, array $before, array $after): array
    {
        $resource = array('type' => 'option', 'key' => $key, 'before_record' => $before);
        $resource['before'] = self::raw($resource, false);
        if (is_wp_error($resource['before']) || ($resource['before']['option_value'] ?? null) !== $before['_raw']) {
            $resource['before'] = Runevel_SEO_Import_Model::error('target_changed', 409);
            return $resource;
        }
        $resource['after'] = array('option_value' => self::encode($after), 'autoload' => $resource['before']['autoload'] ?? 'off');
        return $resource;
    }

    private static function raw(array $resource, bool $lock)
    {
        global $wpdb;
        $suffix = $lock ? ' FOR UPDATE' : '';
        if ($resource['type'] === 'option') {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $rows = $wpdb->get_results($wpdb->prepare("SELECT option_value,autoload FROM {$wpdb->options} WHERE option_name=%s" . $suffix, Runevel_Client_Options::name($resource['key'])), ARRAY_A);
        } elseif ($resource['type'] === 'postmeta') {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $rows = $wpdb->get_results($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key=%s ORDER BY meta_id LIMIT 2" . $suffix,
                (int) $resource['id'], Runevel_Client_Meta::name($resource['key'])), ARRAY_A);
        } else {
            $table = Runevel_SEO_Metadata::tables()['records'];
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $rows = $wpdb->get_results($wpdb->prepare("SELECT version,payload,updated_at FROM %i WHERE blog_id=%d AND object_kind=%s AND object_id=%s" . $suffix,
                $table, get_current_blog_id(), $resource['kind'], $resource['id']), ARRAY_A);
        }
        if ($wpdb->last_error || !is_array($rows) || count($rows) > 1) { return Runevel_SEO_Import_Model::error('duplicate_record', 409); }
        return $rows[0] ?? null;
    }

    /** Source, taxonomy, image and site inputs are locked and read directly, bypassing stale caches. */
    private static function snapshot(array $data, array $targets, bool $lock)
    {
        global $wpdb;
        $suffix = $lock ? ' FOR UPDATE' : ''; $objects = array();
        foreach ($targets as $target) {
            if ($target['kind'] === 'post') {
                $id = (int) $target['id'];
                if (!current_user_can('edit_post', $id)) { return Runevel_SEO_Import_Model::error('forbidden', 403); }
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $objects['post:' . $id] = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d" . $suffix, $id), ARRAY_A);
                if ($wpdb->last_error !== '' || !is_array($objects['post:' . $id])) { return Runevel_SEO_Import_Model::error('source_read', 503); }
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $objects['terms:' . $id] = $wpdb->get_results($wpdb->prepare("SELECT r.term_taxonomy_id,r.term_order,t.term_id,t.name,t.slug,x.taxonomy,x.parent,x.description FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} x ON x.term_taxonomy_id=r.term_taxonomy_id JOIN {$wpdb->terms} t ON t.term_id=x.term_id WHERE r.object_id=%d ORDER BY r.term_taxonomy_id" . $suffix, $id), ARRAY_A);
                if ($wpdb->last_error !== '' || !is_array($objects['terms:' . $id])) { return Runevel_SEO_Import_Model::error('source_read', 503); }
            } elseif ($target['kind'] === 'term') {
                if (!current_user_can('edit_term', (int) $target['id'])) { return Runevel_SEO_Import_Model::error('forbidden', 403); }
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $objects['term:' . $target['id']] = $wpdb->get_results($wpdb->prepare("SELECT t.*,x.taxonomy,x.parent,x.description FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} x ON x.term_id=t.term_id WHERE t.term_id=%d ORDER BY x.term_taxonomy_id" . $suffix, (int) $target['id']), ARRAY_A);
                if ($wpdb->last_error !== '' || !is_array($objects['term:' . $target['id']]) || $objects['term:' . $target['id']] === array()) { return Runevel_SEO_Import_Model::error('source_read', 503); }
            }
            if ($target['navigation'] !== null) {
                $chain = Runevel_Navigation_Model::term_chain($target['navigation']['primary_term'], $target['navigation']['primary_taxonomy']);
                if (is_wp_error($chain)) { return $chain; }
                foreach ($chain as $term) {
                    $term_id = $term instanceof WP_Term ? $term->term_id : (int) ($term['term_id'] ?? 0);
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
                    /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $objects['primary:' . $term_id] = $wpdb->get_results($wpdb->prepare("SELECT t.*,x.taxonomy,x.parent,x.description FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} x ON x.term_id=t.term_id WHERE t.term_id=%d ORDER BY x.term_taxonomy_id" . $suffix, $term_id), ARRAY_A);
                    if ($wpdb->last_error !== '' || !is_array($objects['primary:' . $term_id]) || $objects['primary:' . $term_id] === array()) { return Runevel_SEO_Import_Model::error('source_read', 503); }
                }
            }
            if (!empty($target['metadata']['social_image_id'])) {
                $id = (int) $target['metadata']['social_image_id'];
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $objects['image:' . $id] = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d" . $suffix, $id), ARRAY_A);
                if ($wpdb->last_error !== '' || !is_array($objects['image:' . $id])) { return Runevel_SEO_Import_Model::error('source_read', 503); }
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $objects['image_meta:' . $id] = $wpdb->get_results($wpdb->prepare("SELECT meta_id,meta_key,meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key IN ('_wp_attached_file','_wp_attachment_metadata') ORDER BY meta_id" . $suffix, $id), ARRAY_A);
                if ($wpdb->last_error !== '' || !is_array($objects['image_meta:' . $id])) { return Runevel_SEO_Import_Model::error('source_read', 503); }
            }
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $environment = $wpdb->get_results("SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name IN ('home','siteurl','blogname','blog_public','permalink_structure','category_base','WPLANG','stylesheet','template','active_plugins') ORDER BY option_name" . $suffix, ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($environment)) { return Runevel_SEO_Import_Model::error('source_read', 503); }
        if (isset($data['native_source'])) {
            $fresh = Runevel_SEO_Import_Model::native_export($data['vendor'], $data['native_source']['ids'], $lock);
            if (is_wp_error($fresh) || Runevel_SEO_Import_Model::digest($fresh) !== Runevel_SEO_Import_Model::digest($data)) {
                return Runevel_SEO_Import_Model::error('source_changed', 409);
            }
        }
        return Runevel_SEO_Import_Model::digest(array('objects' => $objects, 'environment' => $environment));
    }

    private static function engines(): bool
    {
        global $wpdb;
        foreach (array($wpdb->options, $wpdb->postmeta, $wpdb->posts, $wpdb->terms, $wpdb->term_taxonomy, $wpdb->term_relationships, Runevel_SEO_Metadata::tables()['records']) as $table) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ $row = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like($table)), ARRAY_A);
            if (!is_array($row) || ($row['Name'] ?? '') !== $table || strtoupper($row['Engine'] ?? '') !== 'INNODB') { return false; }
        }
        return true;
    }

    private static function transaction(callable $action)
    {
        global $wpdb;
        if (!self::engines() || !Runevel_Database::begin_transaction()) { return Runevel_SEO_Import_Model::error('transaction', 409); }
        $committed = false;
        try {
            $result = $action();
            if (is_wp_error($result)) { return $result; }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if ($wpdb->query('COMMIT') === false) { return Runevel_SEO_Import_Model::error('commit', 409); }
            $committed = true; return $result;
        } catch (Throwable $exception) { return Runevel_SEO_Import_Model::error('transaction', 409); }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ finally { if (!$committed) { $wpdb->query('ROLLBACK'); } }
    }

    private static function write(array $resource, ?array $before, array $after): bool
    {
        global $wpdb;
        if (self::raw($resource, true) !== $before) { return false; }
        if ($resource['type'] === 'option') {
            $count = $before === null
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The existing transaction performs byte-exact option/postmeta/custom-record CAS and immediate readback; generic update APIs/caches do not preserve the BINARY/version/timestamp predicates. */ ? $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,%s)", Runevel_Client_Options::name($resource['key']), $after['option_value'], $after['autoload']))
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The existing transaction performs byte-exact option/postmeta/custom-record CAS and immediate readback; generic update APIs/caches do not preserve the BINARY/version/timestamp predicates. */ : $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=%s,autoload=%s WHERE option_name=%s AND BINARY option_value=BINARY %s AND autoload=%s", $after['option_value'], $after['autoload'], Runevel_Client_Options::name($resource['key']), $before['option_value'], $before['autoload']));
        } elseif ($resource['type'] === 'postmeta') {
            $count = $before === null
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The existing transaction performs byte-exact option/postmeta/custom-record CAS and immediate readback; generic update APIs/caches do not preserve the BINARY/version/timestamp predicates. */ ? $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->postmeta} (post_id,meta_key,meta_value) VALUES (%d,%s,%s)", (int) $resource['id'], Runevel_Client_Meta::name($resource['key']), $after['meta_value']))
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The existing transaction performs byte-exact option/postmeta/custom-record CAS and immediate readback; generic update APIs/caches do not preserve the BINARY/version/timestamp predicates. */ : $wpdb->query($wpdb->prepare("UPDATE {$wpdb->postmeta} SET meta_value=%s WHERE post_id=%d AND meta_key=%s AND BINARY meta_value=BINARY %s", $after['meta_value'], (int) $resource['id'], Runevel_Client_Meta::name($resource['key']), $before['meta_value']));
        } else {
            $table = Runevel_SEO_Metadata::tables()['records'];
            $count = $before === null
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The existing transaction performs byte-exact option/postmeta/custom-record CAS and immediate readback; generic update APIs/caches do not preserve the BINARY/version/timestamp predicates. */ ? $wpdb->query($wpdb->prepare('INSERT INTO %i (blog_id,object_kind,object_id,version,payload,updated_at) VALUES (%d,%s,%s,%d,%s,%s)', $table, get_current_blog_id(), $resource['kind'], $resource['id'], (int) $after['version'], $after['payload'], $after['updated_at']))
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The existing transaction performs byte-exact option/postmeta/custom-record CAS and immediate readback; generic update APIs/caches do not preserve the BINARY/version/timestamp predicates. */ : $wpdb->query($wpdb->prepare('UPDATE %i SET version=%d,payload=%s,updated_at=%s WHERE blog_id=%d AND object_kind=%s AND object_id=%s AND version=%d AND BINARY payload=BINARY %s AND updated_at=%s', $table, (int) $after['version'], $after['payload'], $after['updated_at'], get_current_blog_id(), $resource['kind'], $resource['id'], (int) $before['version'], $before['payload'], $before['updated_at']));
        }
        return $count === 1 && self::raw($resource, false) === $after;
    }

    private static function clear(array $resources): void
    {
        foreach ($resources as $resource) {
            if ($resource['type'] === 'option') { wp_cache_delete(Runevel_Client_Options::name($resource['key']), 'options'); }
            if ($resource['type'] === 'postmeta') { wp_cache_delete((int) $resource['id'], 'post_meta'); }
        }
        wp_cache_delete('alloptions', 'options'); wp_cache_delete('notoptions', 'options');
    }

    public static function confirm(string $token)
    {
        if (!self::authorized()) { return Runevel_SEO_Import_Model::error('forbidden', 403); }
        $preview = self::read_preview($token); if (is_wp_error($preview)) { return $preview; }
        $batch_resource = array('type' => 'option', 'key' => self::BATCH . $token);
        $result = self::transaction(static function () use ($preview, $batch_resource, $token) {
            global $wpdb;
            $batch_raw = self::raw($batch_resource, true);
            if (is_wp_error($batch_raw)) { return $batch_raw; }
            if ($batch_raw !== null) {
                $batch = self::stored_batch($batch_raw['option_value']);
                if ($batch === null || $batch['state'] !== 'applied' || !self::replay_matches($batch, $preview)) {
                    return Runevel_SEO_Import_Model::error('replay', 409);
                }
                foreach ($batch['resources'] as $resource) {
                    if (self::raw($resource, true) !== $resource['after']) { return Runevel_SEO_Import_Model::error('replay_changed', 409); }
                }
                return array('state' => 'unchanged', 'batch_id' => $token);
            }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $owner_raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE", Runevel_Client_Options::name(Runevel_SEO_Owner::OPTION)));
            $owner = self::owner($preview['groups']);
            if (is_wp_error($owner) || $owner_raw !== $preview['owner_raw']) { return Runevel_SEO_Import_Model::error('ownership_changed', 409); }
            $snapshot = self::snapshot($preview['data'], $preview['diff']['targets'], true);
            if (is_wp_error($snapshot) || $snapshot !== $preview['snapshot']) { return Runevel_SEO_Import_Model::error('source_changed', 409); }
            $impact = Runevel_Impact::validate_existing('import', $preview, true); if (is_wp_error($impact)) { return $impact; }
            foreach ($preview['resources'] as $resource) {
                if (self::raw($resource, true) !== $resource['before']) { return Runevel_SEO_Import_Model::error('target_changed', 409); }
            }
            if (!$preview['resources']) { return array('state' => 'unchanged', 'batch_id' => null); }
            $now = time();
            $resources = self::resources_with_rule_creation($preview['resources'], $now, RUNEVEL_EDITION === 'pro');
            $batch = array('schema' => 'navira.seo-import-batch.v1', 'blog_id' => get_current_blog_id(), 'actor_id' => get_current_user_id(),
                'state' => 'applied', 'created_at' => gmdate('c', $now), 'source_sha256' => $preview['diff']['source_sha256'],
                'selection' => $preview['selection'], 'owner_raw' => $preview['owner_raw'], 'resources' => $resources);
            // Durable preimages and all publications commit together or none of them commit.
            $encoded = self::encode($batch);
            if (self::stored_batch($encoded) === null) { return Runevel_SEO_Import_Model::error('batch', 409); }
            if (!self::write($batch_resource, null, array('option_value' => $encoded, 'autoload' => 'off'))) { return Runevel_SEO_Import_Model::error('batch', 409); }
            foreach ($resources as $resource) {
                if (!self::write($resource, $resource['before'], $resource['after'])) { return Runevel_SEO_Import_Model::error('write', 409); }
            }
            return array('state' => 'applied', 'batch_id' => $token);
        });
        self::clear(array_merge($preview['resources'], array($batch_resource)));
        return $result;
    }

    /** Restore output values with new revisions; a later manual edit always wins the conflict. */
    private static function inverse(array $resource)
    {
        if ($resource['type'] === 'metadata') {
            return array('version' => (string) ((int) $resource['after']['version'] + 1),
                'payload' => $resource['before']['payload'] ?? self::encode(array('schema_version' => 1)), 'updated_at' => gmdate('Y-m-d H:i:s'));
        }
        $column = $resource['type'] === 'option' ? 'option_value' : 'meta_value';
        $after = self::object_json($resource['after'][$column]);
        $original = $resource['before'] === null ? null : self::object_json($resource['before'][$column]);
        if ($after === null || !is_int($after->version ?? null) || $after->version >= PHP_INT_MAX
            || ($resource['before'] !== null && $original === null)) { return Runevel_SEO_Import_Model::error('batch', 409); }
        $before = $original === null ? self::empty_record($resource) : (array) $original;
        $before['version'] = $after->version + 1;
        if ($resource['type'] === 'postmeta') {
            $before['schema'] = 'navira.schema-record.v1'; $before['blog_id'] = get_current_blog_id(); $before['post_id'] = (int) $resource['id'];
            $before['source_revision'] ??= $after->source_revision;
        }
        $result = array($column => self::encode($before));
        if ($resource['type'] === 'option') { $result['autoload'] = $resource['before']['autoload'] ?? 'off'; }
        return $result;
    }

    public static function rollback(string $token)
    {
        if (!self::authorized()) { return Runevel_SEO_Import_Model::error('forbidden', 403); }
        if (!preg_match('/^[a-f0-9]{48}$/D', $token)) { return Runevel_SEO_Import_Model::error('batch'); }
        $batch_resource = array('type' => 'option', 'key' => self::BATCH . $token); $clears = array($batch_resource);
        $result = self::transaction(static function () use ($batch_resource, $token, &$clears) {
            global $wpdb;
            $row = self::raw($batch_resource, true);
            $batch = is_array($row) ? self::stored_batch($row['option_value']) : null;
            if ($batch === null || $batch['state'] !== 'applied') { return Runevel_SEO_Import_Model::error('batch', 409); }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $owner_raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE", Runevel_Client_Options::name(Runevel_SEO_Owner::OPTION)));
            if ($owner_raw !== $batch['owner_raw']) { return Runevel_SEO_Import_Model::error('ownership_changed', 409); }
            foreach ($batch['resources'] as $resource) {
                if ((($resource['type'] === 'postmeta' || ($resource['kind'] ?? '') === 'post') && !current_user_can('edit_post', (int) $resource['id']))
                    || (($resource['kind'] ?? '') === 'term' && !current_user_can('edit_term', (int) $resource['id']))) {
                    return Runevel_SEO_Import_Model::error('forbidden', 403);
                }
                if (self::raw($resource, true) !== $resource['after']) { return Runevel_SEO_Import_Model::error('target_changed', 409); }
            }
            foreach ($batch['resources'] as $resource) {
                $inverse = self::inverse($resource);
                if (is_wp_error($inverse) || !self::write($resource, $resource['after'], $inverse)) { return Runevel_SEO_Import_Model::error('rollback_write', 409); }
            }
            $batch['state'] = 'rolled_back'; $batch['rolled_back_at'] = gmdate('c');
            if (!self::write($batch_resource, $row, array('option_value' => self::encode($batch), 'autoload' => 'off'))) { return Runevel_SEO_Import_Model::error('batch', 409); }
            $clears = array_merge($clears, $batch['resources']);
            return array('state' => 'rolled_back', 'batch_id' => $token);
        });
        self::clear($clears); return $result;
    }

    public static function history(): array|WP_Error
    {
        global $wpdb;
        if (!self::authorized()) { return array(); }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $rows = $wpdb->get_results($wpdb->prepare("SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id DESC LIMIT 20", $wpdb->esc_like(Runevel_Client_Options::name(self::BATCH)) . '%'), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($rows)) { return new WP_Error('navira_seo_import_read', Runevel_Copy::text('error.read_unavailable'), array('status' => 503)); }
        $result = array();
        foreach (($rows ?? array()) as $row) {
            $id = substr($row['option_name'], strlen(Runevel_Client_Options::name(self::BATCH)));
            $batch = self::hex($id, 48) ? self::stored_batch($row['option_value']) : null;
            if ($batch !== null) {
                $result[] = array('id' => $id, 'state' => $batch['state'],
                    'created_at' => $batch['created_at'], 'source_sha256' => $batch['source_sha256']);
            }
        }
        return $result;
    }
}
