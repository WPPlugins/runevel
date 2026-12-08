<?php

declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** One confirmed collection per blog. Every effect compares the exact previous bytes. */
final class Runevel_Organization_Store
{
    public const OPTION = 'navira_organizations';
    private const PREVIEW = 'navira_organization_preview_';
    private const MAX_BYTES = 2097152;


    public static function valid_entities($entities): bool
    {
        if (!is_array($entities) || count($entities) > 100) { return false; }
        foreach ($entities as $id => $entity) {
            if (!is_string($id) || !is_array($entity) || Runevel_Organization_Model::extra_fields($entity)
                || array_diff(Runevel_Organization_Model::FIELDS, array_keys($entity)) || ($entity['id'] ?? null) !== $id
                || !in_array($entity['kind'] ?? null, array('Organization','Person','Location'), true)) { return false; }
            if (array_key_exists('profile', $entity) && !Runevel_Organization_Model::valid_author_profile($entity['profile'], $entity['kind'])) {
                return false;
            }
            if (array_key_exists('geo', $entity) && !Runevel_Organization_Model::valid_geo($entity['geo'], $entity['kind'])) {
                return false;
            }
            foreach (array('name','address','telephone','email','url','logo','organization','timezone','map_url') as $key) {
                if (!is_string($entity[$key] ?? null)) { return false; }
            }
            if (!is_array($entity['same_as'] ?? null) || !array_is_list($entity['same_as'])
                || !is_array($entity['posts'] ?? null) || !array_is_list($entity['posts'])
                || !is_array($entity['hours'] ?? null) || !is_bool($entity['map_consent'] ?? null)) { return false; }
            foreach ($entity['same_as'] as $url) { if (!is_string($url) || $url === '') { return false; } }
            foreach ($entity['posts'] as $post) { if (!is_int($post) || $post < 1) { return false; } }
            if (is_wp_error(Runevel_Organization_Model::hours($entity['hours'], $entity['timezone']))) { return false; }
            if (array_key_exists('special_hours', $entity)
                && is_wp_error(Runevel_Organization_Model::special_hours($entity['special_hours'], $entity['timezone'], $entity['kind']))) {
                return false;
            }
        }
        return true;
    }

    private static function entities_shape($value): bool
    {
        if ($value === array()) { return true; }
        if (!$value instanceof stdClass) { return false; }
        foreach ($value as $entity) {
            if (!$entity instanceof stdClass || !is_array($entity->same_as ?? null) || !is_array($entity->posts ?? null)
                || !is_array($entity->hours ?? null)
                || (property_exists($entity, 'geo') && !($entity->geo instanceof stdClass))) { return false; }
            if (property_exists($entity, 'profile') && (!($entity->profile instanceof stdClass)
                || !is_array($entity->profile->topics ?? null))) { return false; }
            if (isset($entity->profile)) {
                foreach (Runevel_Organization_Model::AUTHOR_PROFILE_OPTIONAL as $field) {
                    if (property_exists($entity->profile, $field) && !is_array($entity->profile->$field)) { return false; }
                }
                foreach ($entity->profile->education ?? array() as $school) {
                    if (!$school instanceof stdClass) { return false; }
                }
            }
            foreach ($entity->hours as $row) { if (!$row instanceof stdClass) { return false; } }
            if (property_exists($entity, 'special_hours')) {
                if (!is_array($entity->special_hours)) { return false; }
                foreach ($entity->special_hours as $period) { if (!$period instanceof stdClass) { return false; } }
            }
        }
        return true;
    }

    public static function read()
    {
        global $wpdb;
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $row = $wpdb->get_row($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", Runevel_Client_Options::name(self::OPTION)), ARRAY_A);
        $raw = is_array($row) ? $row['option_value'] : null;
        if ($wpdb->last_error !== '') { return Runevel_Organization_Model::error('record', 'collection', 409); }
        if ($row === null) {
            return array('schema' => 'navira.organizations.v1', 'blog_id' => get_current_blog_id(),
                'home' => (string) get_option('home'), 'version' => 0, 'entities' => array(),
                'history' => array(), 'last_batch' => '', '_raw' => null);
        }
        try {
            $object = is_string($raw) && strlen($raw) <= self::MAX_BYTES ? json_decode($raw, false, 32, JSON_THROW_ON_ERROR) : null;
            if (!$object instanceof stdClass || !self::entities_shape($object->entities ?? null) || !is_array($object->history ?? null)) { return Runevel_Organization_Model::error('record', 'collection', 409); }
            foreach ($object->history as $item) {
                if (!$item instanceof stdClass || !self::entities_shape($item->before_entities ?? null)) { return Runevel_Organization_Model::error('record', 'history', 409); }
            }
            wp_json_encode($object, JSON_THROW_ON_ERROR);
            $v = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) { return Runevel_Organization_Model::error('record', 'collection', 409); }
        if (!is_array($v) || count($v) !== 7
            || array_diff(array_keys($v), array('schema', 'blog_id', 'home', 'version', 'entities', 'history', 'last_batch'))
            || $v['schema'] !== 'navira.organizations.v1' || $v['blog_id'] !== get_current_blog_id()
            || $v['home'] !== (string) get_option('home') || !is_int($v['version']) || $v['version'] < 1
            || !is_array($v['entities']) || count($v['entities']) > 100 || !is_array($v['history'])
            || count($v['history']) < 1 || count($v['history']) > 5 || !is_string($v['last_batch'])
            || !preg_match('/^[a-f0-9]{48}$/D', $v['last_batch'])) {
            return Runevel_Organization_Model::error('record', 'collection', 409);
        }
        if (!self::valid_entities($v['entities']) || !array_is_list($v['history'])) { return Runevel_Organization_Model::error('record', 'entities', 409); }
        foreach ($v['history'] as $batch) {
            if (!is_array($batch) || !self::valid_entities($batch['before_entities'] ?? null)
                || !in_array($batch['state'] ?? null, array('applied', 'rolled_back'), true)
                || !is_string($batch['id'] ?? null) || preg_match('/^[a-f0-9]{48}$/D', $batch['id']) !== 1
                || !is_int($batch['actor_id'] ?? null) || $batch['actor_id'] < 1
                || !is_int($batch['confirmed_at'] ?? null) || $batch['confirmed_at'] < 0
                || !is_string($batch['after_sha256'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $batch['after_sha256']) !== 1
                || !is_string($batch['source_sha256'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $batch['source_sha256']) !== 1
                || !array_key_exists('owner_raw', $batch) || ($batch['owner_raw'] !== null && !is_string($batch['owner_raw']))) {
                return Runevel_Organization_Model::error('record', 'history', 409);
            }
        }
        return array_merge($v, array('_raw' => $raw));
    }

    public static function preview(int $blog_id, int $version, array $candidate)
    {
        $allowed = Runevel_Organization_Model::authorize($blog_id, is_array($candidate['posts'] ?? null) ? $candidate['posts'] : array());
        if (is_wp_error($allowed)) { return $allowed; }
        $before = self::read(); $owner = Runevel_SEO_Owner::read();
        if (is_wp_error($before) || is_wp_error($owner)) { return is_wp_error($before) ? $before : $owner; }
        if ($before['version'] !== $version || $version > PHP_INT_MAX - 2) { return Runevel_Organization_Model::error('version', 'version', 409); }
        // A form loaded before the date editor existed cannot clear the published exceptions.
        if (!array_key_exists('special_hours', $candidate) && is_string($candidate['id'] ?? null)
            && isset($before['entities'][$candidate['id']]['special_hours'])) {
            $candidate['special_hours'] = $before['entities'][$candidate['id']]['special_hours'];
        }
        $entity = Runevel_Organization_Model::validate($candidate, $before['entities']);
        if (is_wp_error($entity)) { return $entity; }
        $current = $before['entities'][$entity['id']] ?? array();
        $allowed = Runevel_Organization_Model::authorize($blog_id, $current['posts'] ?? array());
        if (is_wp_error($allowed)) { return $allowed; }
        if (RUNEVEL_EDITION !== 'pro') {
            if (array_key_exists('geo', $entity)) { return Runevel_Organization_Model::error('field', 'geo'); }
            if (isset($current['geo'])) { $entity['geo'] = $current['geo']; }
        }
        $entities = $before['entities']; $entities[$entity['id']] = $entity; ksort($entities);
        if (count($entities) > 100 || array_sum(array_map(static fn($e) => count($e['posts']), $entities)) > 200) {
            return Runevel_Organization_Model::error('limit', 'entities');
        }
        $token = bin2hex(random_bytes(24));
        $preview = array('blog_id' => $blog_id, 'actor_id' => get_current_user_id(), 'home' => (string) get_option('home'),
            'before_raw' => $before['_raw'], 'before_version' => $version, 'after_entities' => $entities,
            'candidate' => $entity, 'source_sha256' => Runevel_Organization_Model::source($entities),
            'owner_raw' => $owner['_raw'], 'approved' => false, 'created_at' => time());
        $preview['impact'] = Runevel_Impact::existing('organization', $preview);
        if (is_wp_error($preview['impact'])) { return $preview['impact']; }
        if (!Runevel_Client_Options::set_transient(self::PREVIEW . $token, $preview, 600)) { return Runevel_Organization_Model::error('preview'); }
        Runevel_Impact::remember($preview['impact'], array('operation' => 'organization', 'token' => $token, 'preview' => $preview));
        return array_merge($preview, array('token' => $token));
    }

    public static function preview_view(string $token)
    {
        if (!preg_match('/^[a-f0-9]{48}$/D', $token)) { return Runevel_Organization_Model::error('preview'); }
        $v = Runevel_Client_Options::get_transient(self::PREVIEW . $token);
        if (!is_array($v) || count($v) !== 12 || ($v['blog_id'] ?? null) !== get_current_blog_id()
            || ($v['actor_id'] ?? null) !== get_current_user_id() || ($v['home'] ?? null) !== (string) get_option('home')
            || !is_int($v['created_at'] ?? null) || time() < $v['created_at'] || time() - $v['created_at'] > 600
            || !self::valid_entities($v['after_entities'] ?? null) || !is_array($v['candidate'] ?? null)
            || !is_string($v['candidate']['id'] ?? null)
            || !self::valid_entities(array($v['candidate']['id'] => $v['candidate']))
            || ($v['after_entities'][$v['candidate']['id']] ?? null) !== $v['candidate']
            || !is_bool($v['approved'] ?? null) || !is_int($v['before_version'] ?? null) || $v['before_version'] < 0
            || $v['before_version'] > PHP_INT_MAX - 2
            || !array_key_exists('before_raw', $v) || ($v['before_raw'] !== null && !is_string($v['before_raw']))
            || !array_key_exists('owner_raw', $v) || ($v['owner_raw'] !== null && !is_string($v['owner_raw']))
            || !is_string($v['source_sha256'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $v['source_sha256']) !== 1
            || !is_array($v['impact'] ?? null)) { return Runevel_Organization_Model::error('preview'); }
        $allowed = Runevel_Organization_Model::authorize($v['blog_id'], $v['candidate']['posts']);
        return is_wp_error($allowed) ? $allowed : $v;
    }

    private static function current(array $v, bool $observe = true)
    {
        $impact = Runevel_Impact::validate_existing('organization', $v, !$observe);
        if (is_wp_error($impact)) { return $impact; }
        $before = self::read(); $owner = Runevel_SEO_Owner::read();
        if (is_wp_error($before) || is_wp_error($owner) || $before['_raw'] !== $v['before_raw']
            || $owner['_raw'] !== $v['owner_raw'] || Runevel_Organization_Model::source($v['after_entities']) !== $v['source_sha256']) {
            return Runevel_Organization_Model::error('version', 'source', 409);
        }
        $candidate = Runevel_Organization_Model::validate($v['candidate'], $before['entities'], $observe);
        return is_wp_error($candidate) ? $candidate : ($candidate === $v['candidate'] ? $before
            : Runevel_Organization_Model::error('version', 'entity', 409));
    }

    public static function approve(string $token, bool $confirmed)
    {
        $v = self::preview_view($token); if (is_wp_error($v)) { return $v; }
        if (!$confirmed) { return Runevel_Organization_Model::error('facts', 'confirmed'); }
        $before = self::current($v); if (is_wp_error($before)) { return $before; }
        $v['approved'] = true;
        return Runevel_Client_Options::set_transient(self::PREVIEW . $token, $v, max(1, 600 - (time() - $v['created_at'])))
            ? true : Runevel_Organization_Model::error('preview');
    }

    public static function cancel(string $token)
    {
        $v = self::preview_view($token); if (is_wp_error($v)) { return $v; }
        Runevel_Client_Options::delete_transient(self::PREVIEW . $token);
        return true;
    }

    private static function begin()
    {
        global $wpdb;
        if (!Runevel_Database::autocommit_enabled()) {
            return Runevel_Organization_Model::error('transaction', '', 409);
        }
        foreach (array($wpdb->options, $wpdb->posts, $wpdb->postmeta) as $table) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like($table)), ARRAY_A);
            if (!is_array($status) || ($status['Name'] ?? '') !== $table || strtoupper($status['Engine'] ?? '') !== 'INNODB') {
                return Runevel_Organization_Model::error('engine', '', 409);
            }
        }
        // The shared backend guard rejects an existing transaction without changing its data.
        return Runevel_Database::begin_transaction() ? true : Runevel_Organization_Model::error('transaction', '', 409);
    }

    private static function lock(array $entities)
    {
        global $wpdb;
        $shown = $wpdb->hide_errors();
        try {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $locked = $wpdb->get_results($wpdb->prepare("SELECT option_id FROM {$wpdb->options} WHERE option_name IN (%s,%s,'home','siteurl','permalink_structure') ORDER BY option_name FOR UPDATE", Runevel_Client_Options::name(self::OPTION), Runevel_Client_Options::name(Runevel_SEO_Owner::OPTION)));
            if (!is_array($locked) || $wpdb->last_error !== '') { return Runevel_Organization_Model::error('transaction', '', 409); }
            $ids = array();
            foreach ($entities as $entity) {
                foreach ($entity['posts'] as $id) { $ids[$id] = $id; }
                foreach (array_merge(array($entity['url'], $entity['logo']), $entity['same_as']) as $url) {
                    if ($url !== '' && Runevel_SEO_Indexing::same_origin($url)) {
                        $id = url_to_postid($url); if ($id > 0) { $ids[$id] = $id; }
                    }
                }
            }
            sort($ids, SORT_NUMERIC);
            foreach ($ids as $id) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $locked = $wpdb->get_results($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID=%d FOR UPDATE", $id));
                if (!is_array($locked) || $wpdb->last_error !== '') { return Runevel_Organization_Model::error('transaction', '', 409); }
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $locked = $wpdb->get_results($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id=%d ORDER BY meta_id FOR UPDATE", $id));
                if (!is_array($locked) || $wpdb->last_error !== '') { return Runevel_Organization_Model::error('transaction', '', 409); }
                clean_post_cache($id);
            }
            return $wpdb->last_error === '' ? true : Runevel_Organization_Model::error('transaction', '', 409);
        } finally {
            $wpdb->show_errors($shown);
        }
    }

    private static function write(array $before, array $record)
    {
        global $wpdb; unset($record['_raw']);
        $raw = wp_json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($raw) || strlen($raw) > self::MAX_BYTES) { return Runevel_Organization_Model::error('limit', 'collection'); }
        $n = $before['_raw'] === null
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ ? $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no')", Runevel_Client_Options::name(self::OPTION), $raw))
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ : $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND BINARY option_value=BINARY %s", $raw, Runevel_Client_Options::name(self::OPTION), $before['_raw']));
        return $n === 1 ? true : Runevel_Organization_Model::error('version', 'version', 409);
    }

    private static function invalidate(): void
    {
        wp_cache_delete(Runevel_Client_Options::name(self::OPTION), 'options'); wp_cache_delete('notoptions', 'options');
    }

    public static function apply(string $token, bool $confirmed)
    {
        global $wpdb;
        $v = self::preview_view($token); if (is_wp_error($v)) { return $v; }
        if (!$v['approved'] || !$confirmed) { return Runevel_Organization_Model::error('approval', 'confirmed'); }
        $before = self::current($v); if (is_wp_error($before)) { return $before; }
        $start = self::begin(); if (is_wp_error($start)) { return $start; } $committed = false;
        try {
            $lock = self::lock($v['after_entities']); if (is_wp_error($lock)) { return $lock; }
            $before = self::current($v, false); if (is_wp_error($before)) { return $before; }
            $allowed = Runevel_Organization_Model::authorize($v['blog_id'], $v['candidate']['posts']);
            if (is_wp_error($allowed)) { return $allowed; }
            $record = $before; $record['entities'] = $v['after_entities']; ++$record['version'];
            $record['last_batch'] = bin2hex(random_bytes(24));
            $record['history'][] = array('id' => $record['last_batch'], 'actor_id' => get_current_user_id(), 'confirmed_at' => time(),
                'before_entities' => $before['entities'], 'after_sha256' => hash('sha256', (string) wp_json_encode($record['entities'])),
                'owner_raw' => $v['owner_raw'], 'source_sha256' => $v['source_sha256'], 'state' => 'applied');
            $record['history'] = array_slice($record['history'], -5);
            $write = self::write($before, $record); if (is_wp_error($write)) { return $write; }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if ($wpdb->query('COMMIT') === false) { return Runevel_Organization_Model::error('commit', '', 409); } $committed = true;
            self::invalidate(); Runevel_SEO_Metadata::page_cache_site_changed(); Runevel_Client_Options::delete_transient(self::PREVIEW . $token);
            Runevel_Impact::record_applied('organization',$token,$v['impact'],array('version'=>$record['version'],'batch_id'=>$record['last_batch']));
            return array('version' => $record['version'], 'batch_id' => $record['last_batch']);
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ } finally { if (!$committed) { $wpdb->query('ROLLBACK'); } }
    }

    public static function rollback(int $blog_id, int $version, string $batch_id, bool $confirmed)
    {
        global $wpdb; $allowed = Runevel_Organization_Model::authorize($blog_id); if (is_wp_error($allowed)) { return $allowed; }
        if (!$confirmed) { return Runevel_Organization_Model::error('approval', 'confirmed'); }
        $before = self::read(); if (is_wp_error($before)) { return $before; }
        $batch = end($before['history']);
        if ($before['version'] !== $version || $version === PHP_INT_MAX || $before['last_batch'] !== $batch_id || !is_array($batch)
            || $batch['id'] !== $batch_id || $batch['state'] !== 'applied'
            || ($batch['after_sha256'] ?? '') !== hash('sha256', (string) wp_json_encode($before['entities']))) {
            return Runevel_Organization_Model::error('version', 'version', 409);
        }
        $posts = array();
        foreach (array_merge(array_values($before['entities']), array_values($batch['before_entities'])) as $entity) {
            $posts = array_merge($posts, $entity['posts']);
        }
        $allowed = Runevel_Organization_Model::authorize($blog_id, array_values(array_unique($posts)));
        if (is_wp_error($allowed)) { return $allowed; }
        $start = self::begin(); if (is_wp_error($start)) { return $start; } $committed = false;
        try {
            $lock = self::lock($before['entities']); if (is_wp_error($lock)) { return $lock; }
            $current = self::read(); $owner = Runevel_SEO_Owner::read();
            if (is_wp_error($current) || is_wp_error($owner) || $current['_raw'] !== $before['_raw']
                || $owner['_raw'] !== $batch['owner_raw'] || Runevel_Organization_Model::source($before['entities']) !== $batch['source_sha256']) {
                return Runevel_Organization_Model::error('version', 'source', 409);
            }
            $record = $before; $record['entities'] = $batch['before_entities']; ++$record['version'];
            $record['history'][count($record['history']) - 1]['state'] = 'rolled_back';
            $write = self::write($before, $record); if (is_wp_error($write)) { return $write; }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if ($wpdb->query('COMMIT') === false) { return Runevel_Organization_Model::error('commit', '', 409); } $committed = true;
            self::invalidate(); Runevel_SEO_Metadata::page_cache_site_changed(); return array('version' => $record['version'], 'batch_id' => $batch_id);
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ } finally { if (!$committed) { $wpdb->query('ROLLBACK'); } }
    }
}
