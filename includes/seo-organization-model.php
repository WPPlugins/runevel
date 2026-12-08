<?php

declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Explicit facts; no account, editor, industry, address or reputation defaults. */
final class Runevel_Organization_Model
{
    public const HOURS_LIMIT = 14;
    public const SPECIAL_HOURS_LIMIT = 16;
    public const SPECIAL_HOURS_FIELDS = array('from', 'through', 'state', 'opens', 'closes', 'second_opens', 'second_closes');
    public const DAYS = array('Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday');
    public const COORDINATE_LIMITS = array('latitude' => 90, 'longitude' => 180);
    public const AUTHOR_PROFILE_FIELDS = array('job_title', 'biography', 'topics');
    public const AUTHOR_PROFILE_OPTIONAL = array('education', 'awards', 'languages');
    public const AUTHOR_EDUCATION_LIMIT = 3;
    public const FIELDS = array('id', 'kind', 'name', 'address', 'telephone', 'email', 'url', 'logo',
        'same_as', 'organization', 'timezone', 'hours', 'map_url', 'map_consent', 'posts');

    public static function error(string $code, string $field = '', int $status = 400): WP_Error
    {
        $keys = array('hours' => 'seo.organization.invalid_hours', 'address' => 'seo.organization.address_required',
            'facts' => 'seo.organization.facts_missing', 'forbidden' => 'error.forbidden',
            'version' => 'seo.state.conflict', 'preview' => 'error.preview_unavailable',
            'approval' => 'error.apply_unconfirmed', 'url' => 'seo.error.validation', 'unavailable' => 'error.read_unavailable');
        $key = $code === 'approval' && $field === 'map_consent' ? 'seo.error.validation' : ($keys[$code] ?? 'seo.error.validation');
        return new WP_Error('navira_organization_' . $code,
            Runevel_Copy::text($key), array('status' => $status, 'field' => $field, 'message_key' => $key));
    }

    public static function authorize(int $blog_id, array $posts = array())
    {
        if ($blog_id !== get_current_blog_id() || get_current_user_id() < 1
            || (is_multisite() && !is_user_member_of_blog(get_current_user_id(), $blog_id))
            || !current_user_can('runevel_manage_settings')) { return self::error('forbidden', 'blog_id', 403); }
        foreach ($posts as $post_id) {
            if (!is_int($post_id) || !current_user_can('edit_post', $post_id)) {
                return self::error('forbidden', 'posts', 403);
            }
        }
        return true;
    }

    public static function public_post(int $id): ?WP_Post
    {
        $post = get_post($id);
        return $post instanceof WP_Post && $post->post_status === 'publish' && $post->post_password === ''
            && is_post_type_viewable($post->post_type) ? $post : null;
    }

    public static function identity(string $id): string
    {
        return home_url('/') . '#runevel-entity-' . get_current_blog_id() . '-' . $id;
    }

    public static function plain_text($value, int $limit = 512): bool
    {
        return is_string($value) && strlen($value) <= $limit && wp_check_invalid_utf8($value) === $value
            && preg_match('/[\x00-\x1f\x7f<>]/', $value) !== 1 && trim($value) === $value;
    }

    /** Resolve a local closed permalink without granting the anonymous query visibility. */
    private static function local_post_id(string $url): int
    {
        $id = url_to_postid($url);
        if ($id > 0) { return $id; }
        global $wpdb;
        $path = rawurldecode((string) wp_parse_url($url, PHP_URL_PATH));
        $slug = sanitize_title(basename(untrailingslashit($path)));
        if ($slug === '') { return 0; }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This bounded slug-candidate lookup verifies each native canonical path, including draft/private sample permalinks; a cached URL lookup cannot establish this fallback identity. */ $ids = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_name=%s ORDER BY ID LIMIT 101", $slug));
        if ($wpdb->last_error !== '' || count($ids) > 100) { return -1; }
        foreach ($ids as $candidate_id) {
            $post = get_post((int) $candidate_id);
            if (!$post instanceof WP_Post) { continue; }
            // WordPress's sample view computes the canonical path even for private/draft posts.
            $sample = clone $post; $sample->filter = 'sample';
            $canonical = get_permalink($sample);
            if (is_string($canonical) && Runevel_SEO_Indexing::same_origin($canonical)
                && untrailingslashit(rawurldecode((string) wp_parse_url($canonical, PHP_URL_PATH))) === untrailingslashit($path)) {
                return (int) $candidate_id;
            }
        }
        return 0;
    }

    /** Anonymous, no credentials or redirects; published local posts are also checked in SQL. */
    public static function url(string $url, string $field, bool $observe = true)
    {
        if ($url === '') { return true; }
        $p = wp_parse_url($url);
        if (!self::plain_text($url, 2048) || preg_match('/[\s\\\\]/', $url) || !is_array($p)
            || !in_array($p['scheme'] ?? '', array('http', 'https'), true) || empty($p['host'])
            || isset($p['user']) || isset($p['pass']) || isset($p['fragment'])
            || isset($p['port']) && !in_array($p['port'], array(80, 443), true)) {
            return self::error('url', $field);
        }
        parse_str($p['query'] ?? '', $query);
        foreach (array_keys($query) as $key) {
            if (preg_match('/(?:token|password|secret|signature|authorization|api.?key)/i', (string) $key)) {
                return self::error('url', $field);
            }
        }
        $own = Runevel_SEO_Indexing::same_origin($url);
        if ($own) {
            $post_id = self::local_post_id($url);
            if ($post_id !== 0 && self::public_post($post_id) === null) { return self::error('url', $field); }
            if (preg_match('~/(?:wp-admin|wp-login\.php|wp-json)(?:/|$|\?)~i', $p['path'] ?? '')) {
                return self::error('url', $field);
            }
            $attachment = attachment_url_to_postid($url);
            if ($attachment > 0) {
                $media = get_post($attachment);
                if (!$media instanceof WP_Post || $media->post_status === 'private'
                    || $media->post_password !== '' || $media->post_parent > 0 && self::public_post($media->post_parent) === null) {
                    return self::error('url', $field);
                }
            }
        } elseif ($observe && wp_http_validate_url($url) === false) { return self::error('url', $field); }
        if (!$observe) { return true; }
        $response = wp_safe_remote_get($url, array('timeout' => 5, 'redirection' => 0, 'cookies' => array(),
            'headers' => array('Cache-Control' => 'no-cache'), 'sslverify' => true, 'limit_response_size' => 65536));
        return !is_wp_error($response) && (int) wp_remote_retrieve_response_code($response) === 200
            ? true : self::error('unavailable', $field, 503);
    }

    public static function hours($hours, string $timezone)
    {
        if (!is_array($hours) || !array_is_list($hours) || count($hours) > self::HOURS_LIMIT
            || !in_array($timezone, timezone_identifiers_list(DateTimeZone::ALL_WITH_BC), true) && $timezone !== '') {
            return self::error('hours', 'hours');
        }
        if ($hours !== array() && $timezone === '') { return self::error('hours', 'timezone'); }
        $by_day = array();
        foreach ($hours as $i => $row) {
            if (!is_array($row) || count($row) !== 4 || array_diff(array_keys($row), array('day', 'state', 'opens', 'closes'))
                || !in_array($row['day'] ?? null, self::DAYS, true)
                || !in_array($row['state'] ?? null, array('open', 'closed', 'all_day'), true)
                || !is_string($row['opens'] ?? null) || !is_string($row['closes'] ?? null)) {
                return self::error('hours', 'hours.' . $i);
            }
            if (!self::valid_clock($row['state'], $row['opens'], $row['closes'])) {
                return self::error('hours', 'hours.' . $i);
            }
            $day = $row['day'];
            $prior = $by_day[$day] ?? array();
            if ($prior !== array()) {
                $pair = count($prior) === 1 ? self::ordered_intervals($prior[0], $row) : null;
                if ($pair === null) { return self::error('hours', 'hours.' . $i); }
                $by_day[$day] = $pair;
            } else {
                $by_day[$day] = array($row);
            }
        }
        $ordered = array();
        foreach (self::DAYS as $day) {
            array_push($ordered, ...($by_day[$day] ?? array()));
        }
        return $ordered;
    }

    private static function valid_clock(string $state, string $opens, string $closes): bool
    {
        if ($state === 'closed' || $state === 'all_day') {
            return $opens === '' && $closes === '';
        }
        // An explicitly entered close before opening belongs to the next day.
        $pattern = '/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D';
        return $state === 'open' && $opens !== $closes && preg_match($pattern, $opens) === 1 && preg_match($pattern, $closes) === 1;
    }

    private static function ordered_intervals(array $first, array $second): ?array
    {
        if ($first['state'] !== 'open' || $second['state'] !== 'open') { return null; }
        if ($first['opens'] > $second['opens']) {
            [$first, $second] = [$second, $first];
        }
        // An overnight first interval occupies the rest of its opening day.
        return $first['closes'] >= $first['opens'] && $first['closes'] <= $second['opens']
            ? array($first, $second) : null;
    }

    private static function valid_calendar_date(string $value): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1
            && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4));
    }

    public static function special_hours($periods, string $timezone, string $kind)
    {
        if ($periods === array()) { return $periods; }
        if ($kind !== 'Location' || !is_array($periods) || !array_is_list($periods) || count($periods) > self::SPECIAL_HOURS_LIMIT) {
            return self::error('hours', 'special_hours');
        }
        if (!in_array($timezone, timezone_identifiers_list(DateTimeZone::ALL_WITH_BC), true)) {
            return self::error('hours', 'timezone');
        }

        $validated = array();
        foreach ($periods as $i => $period) {
            $field = 'special_hours.' . $i;
            if (!is_array($period) || count($period) !== count(self::SPECIAL_HOURS_FIELDS)
                || array_diff(self::SPECIAL_HOURS_FIELDS, array_keys($period))
                || count(array_filter($period, 'is_string')) !== count($period)) {
                return self::error('hours', $field);
            }
            $through = $period['through'] === '' ? $period['from'] : $period['through'];
            if (!self::valid_calendar_date($period['from']) || !self::valid_calendar_date($through)
                || $period['from'] > $through || !self::valid_clock($period['state'], $period['opens'], $period['closes'])) {
                return self::error('hours', $field);
            }
            $period['through'] = $through;
            if ($period['second_opens'] !== '' || $period['second_closes'] !== '') {
                $second = array('state' => $period['state'], 'opens' => $period['second_opens'], 'closes' => $period['second_closes']);
                if (!self::valid_clock('open', $second['opens'], $second['closes'])) { return self::error('hours', $field); }
                $pair = self::ordered_intervals($period, $second);
                if ($pair === null) { return self::error('hours', $field); }
                $period['opens'] = $pair[0]['opens']; $period['closes'] = $pair[0]['closes'];
                $period['second_opens'] = $pair[1]['opens']; $period['second_closes'] = $pair[1]['closes'];
            }
            $validated[] = $period;
        }
        usort($validated, static fn($a, $b) => $a['from'] <=> $b['from']);
        $last_end = '';
        foreach ($validated as $period) {
            if ($period['from'] <= $last_end) { return self::error('hours', 'special_hours'); }
            $last_end = $period['through'];
        }
        return $validated;
    }

    public static function extra_fields(array $entity): array
    {
        return array_diff(array_keys($entity), array_merge(self::FIELDS, array('geo', 'profile', 'special_hours')));
    }

    private static function author_text_list($values): bool
    {
        if (!is_array($values) || !array_is_list($values) || count($values) > 12) { return false; }
        foreach ($values as $text) {
            if ($text === '' || !self::plain_text($text, 256)) { return false; }
        }
        return count(array_unique($values)) === count($values);
    }

    private static function author_education($education): bool
    {
        if (!is_array($education) || !array_is_list($education) || count($education) > self::AUTHOR_EDUCATION_LIMIT) {
            return false;
        }
        foreach ($education as $school) {
            if (!is_array($school) || count($school) !== 2 || array_diff(array_keys($school), array('name', 'url'))
                || $school['name'] === '' || !self::plain_text($school['name'], 512)
                || !self::plain_text($school['url'], 2048)) {
                return false;
            }
        }
        return count(array_unique($education, SORT_REGULAR)) === count($education);
    }

    public static function valid_author_profile($profile, string $kind): bool
    {
        if ($kind !== 'Person' || !is_array($profile)
            || array_diff(self::AUTHOR_PROFILE_FIELDS, array_keys($profile))
            || array_diff(array_keys($profile), array_merge(self::AUTHOR_PROFILE_FIELDS, self::AUTHOR_PROFILE_OPTIONAL))
            || !self::plain_text($profile['job_title'], 480) || !is_string($profile['biography'])
            || !self::plain_text(str_replace("\n", ' ', $profile['biography']), 4096)
            || !self::author_text_list($profile['topics'])) {
            return false;
        }
        if (array_key_exists('education', $profile) && !self::author_education($profile['education'])) { return false; }
        foreach (array('awards', 'languages') as $field) {
            if (array_key_exists($field, $profile) && !self::author_text_list($profile[$field])) { return false; }
        }
        return true;
    }

    public static function coordinate_text(int|float $value): string
    {
        $text = json_encode($value, JSON_THROW_ON_ERROR);
        return stripos($text, 'e') === false ? $text : rtrim(rtrim(sprintf('%.15F', $value), '0'), '.');
    }

    public static function valid_geo($value, string $kind): bool
    {
        if ($kind !== 'Location' || !is_array($value) || count($value) !== 2) {
            return false;
        }
        foreach (self::COORDINATE_LIMITS as $field => $limit) {
            $coordinate = $value[$field] ?? null;
            if ((!is_int($coordinate) && !is_float($coordinate))
                || !is_finite((float) $coordinate) || abs($coordinate) > $limit) {
                return false;
            }
        }
        return true;
    }

    public static function validate(array $candidate, array $entities, bool $observe = true)
    {
        $extra = self::extra_fields($candidate);
        if ($extra || array_diff(self::FIELDS, array_keys($candidate))) {
            return self::error($extra ? 'facts' : 'field', (string) ($extra ? reset($extra) : 'entity'));
        }
        foreach (array('id', 'kind', 'name', 'address', 'telephone', 'email', 'url', 'logo', 'organization', 'timezone', 'map_url') as $field) {
            if (!self::plain_text($candidate[$field], in_array($field, array('url', 'logo', 'map_url'), true) ? 2048 : 512)) {
                return self::error('field', $field);
            }
        }
        if (!preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $candidate['id'])
            || !in_array($candidate['kind'], array('Organization', 'Person', 'Location'), true) || $candidate['name'] === '') {
            return self::error('field', $candidate['name'] === '' ? 'name' : 'id');
        }
        if (isset($entities[$candidate['id']]) && $entities[$candidate['id']]['kind'] !== $candidate['kind']) {
            return self::error('version', 'kind', 409);
        }
        if (array_key_exists('profile', $candidate) && !self::valid_author_profile($candidate['profile'], $candidate['kind'])) {
            return self::error('field', 'profile');
        }
        foreach ($candidate['profile']['education'] ?? array() as $school) {
            $url = self::url($school['url'], 'profile', false);
            if (is_wp_error($url)) { return $url; }
        }
        if (array_key_exists('geo', $candidate) && !self::valid_geo($candidate['geo'], $candidate['kind'])) {
            return self::error('field', 'geo');
        }
        if ($candidate['kind'] === 'Location' && $candidate['address'] === '') { return self::error('address', 'address'); }
        if ($candidate['kind'] === 'Organization' && $candidate['organization'] !== '') { return self::error('field', 'organization'); }
        if ($candidate['organization'] !== '') {
            if (!isset($entities[$candidate['organization']]) || $entities[$candidate['organization']]['kind'] !== 'Organization'
                || $candidate['organization'] === $candidate['id']) { return self::error('field', 'organization'); }
        } elseif ($candidate['kind'] === 'Location') { return self::error('field', 'organization'); }
        if ($candidate['email'] !== '' && !is_email($candidate['email'])) { return self::error('field', 'email'); }
        if ($candidate['telephone'] !== '' && !preg_match('/^\+?[0-9][0-9 ().-]{2,39}$/D', $candidate['telephone'])) {
            return self::error('field', 'telephone');
        }
        $hours = self::hours($candidate['hours'], $candidate['timezone']);
        if (is_wp_error($hours)) { return $hours; }
        if (array_key_exists('special_hours', $candidate)) {
            $periods = self::special_hours($candidate['special_hours'], $candidate['timezone'], $candidate['kind']);
            if (is_wp_error($periods)) { return $periods; }
            if ($periods === array()) { unset($candidate['special_hours']); }
            else { $candidate['special_hours'] = $periods; }
        }
        if ($candidate['kind'] !== 'Location' && ($hours !== array() || $candidate['timezone'] !== '' || $candidate['map_url'] !== '')) {
            return self::error('field', 'kind');
        }
        if (!is_bool($candidate['map_consent'])) {
            return self::error('approval', 'map_consent');
        }
        if ($candidate['map_url'] !== '' && !self::map_embed($candidate['map_url'])) { return self::error('url', 'map_url'); }
        if (!is_array($candidate['same_as']) || !array_is_list($candidate['same_as']) || count($candidate['same_as']) > 10
            || count(array_unique($candidate['same_as'], SORT_REGULAR)) !== count($candidate['same_as'])) {
            return self::error('field', 'same_as');
        }
        $urls = array();
        foreach (array('url', 'logo', 'map_url') as $field) { if ($candidate[$field] !== '') { $urls[$candidate[$field]] = $field; } }
        foreach ($candidate['same_as'] as $i => $url) {
            if (!is_string($url) || $url === '') { return self::error('field', 'same_as.' . $i); }
            $urls[$url] = 'same_as.' . $i;
        }
        foreach ($urls as $url => $field) {
            // A retained map address must not be loaded after consent is refused.
            $observe_url = $observe && ($field !== 'map_url' || $candidate['map_consent']);
            $v = self::url($url, $field, $observe_url);
            if (is_wp_error($v)) { return $v; }
        }
        if (!is_array($candidate['posts']) || !array_is_list($candidate['posts']) || count($candidate['posts']) > 100
            || count(array_unique($candidate['posts'], SORT_REGULAR)) !== count($candidate['posts'])
            || $candidate['kind'] !== 'Person' && $candidate['posts'] !== array()) { return self::error('field', 'posts'); }
        foreach ($candidate['posts'] as $id) {
            if (!is_int($id) || self::public_post($id) === null) { return self::error('field', 'posts'); }
            foreach ($entities as $key => $other) {
                if ($key !== $candidate['id'] && in_array($id, $other['posts'], true)) { return self::error('version', 'posts', 409); }
            }
            if (!self::author_compatible($id, $candidate['id'])) { return self::error('version', 'posts', 409); }
        }
        $candidate['hours'] = $hours;
        sort($candidate['posts'], SORT_NUMERIC);
        return $candidate;
    }

    /** A known embed URL only, separately consented. Never accept arbitrary iframe HTML. */
    public static function map_embed(string $url): bool
    {
        $p = wp_parse_url($url);
        return is_array($p) && ($p['scheme'] ?? '') === 'https' && !isset($p['port'])
            && ((($p['host'] ?? '') === 'www.openstreetmap.org' && ($p['path'] ?? '') === '/export/embed.html')
                || (($p['host'] ?? '') === 'www.google.com' && str_starts_with($p['path'] ?? '', '/maps/embed')));
    }

    public static function author_compatible(int $post_id, string $person_id): bool
    {
        $record = Runevel_Schema_Store::read($post_id);
        if (is_wp_error($record)) { return false; }
        foreach ($record['graph']['@graph'] ?? array() as $node) {
            if (($node['@id'] === Runevel_Schema_Graph::stable_id($post_id, 'page')
                || in_array($node['@type'], array('Article', 'BlogPosting', 'NewsArticle'), true))
                && isset($node['author']) && $node['author'] !== array('@id' => self::identity($person_id))) { return false; }
        }
        return true;
    }

    public static function source(array $entities): string
    {
        $posts = array();
        foreach ($entities as $entity) {
            foreach ($entity['posts'] as $id) {
                clean_post_cache($id);
                $post = get_post($id);
                $schema = Runevel_Schema_Store::read($id);
                $posts[$id] = array($post instanceof WP_Post ? $post->to_array() : null, $schema,
                    $post instanceof WP_Post ? get_permalink($id) : null);
            }
            foreach (array_merge(array($entity['url'], $entity['logo']), $entity['same_as']) as $url) {
                if ($url !== '' && Runevel_SEO_Indexing::same_origin($url)) {
                    $id = self::local_post_id($url);
                    if ($id > 0) { clean_post_cache($id); $p = get_post($id); $posts['url:' . $id] = $p instanceof WP_Post ? $p->to_array() : null; }
                }
            }
        }
        ksort($posts);
        return hash('sha256', (string) wp_json_encode(array('blog' => get_current_blog_id(), 'home' => get_option('home'),
            'siteurl' => get_option('siteurl'), 'permalink' => get_option('permalink_structure'), 'posts' => $posts)));
    }
}
