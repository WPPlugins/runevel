<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Short-lived, actor-bound public HTTP projection; never a published configuration. */
final class Runevel_Navigation_Probe
{
    private const PREFIX = 'navira_navigation_probe_';
    private const MAX_BYTES = 1048576;
    private const MAX_REQUESTS = 512;
    private const MAX_SECONDS = 25;
    private static bool $resolved = false;
    private static ?array $projection = null;

    public static function context(): array
    {
        return array('started' => microtime(true), 'requests' => 0);
    }

    private static function target(string $url)
    {
        $checked = Runevel_Redirect_Model::literal_destination($url);
        if (is_wp_error($checked) || !Runevel_SEO_Indexing::same_origin($checked['url'])) {
            return Runevel_Navigation_Model::error('probe_url');
        }
        $parts = wp_parse_url($checked['url']);
        $path = Runevel_Redirect_Model::path($parts['path'] ?? '/');
        $query = Runevel_Redirect_Model::safe_query($parts['query'] ?? '', null, true);
        return !is_wp_error($path) && !is_wp_error($query) && !Runevel_Redirect_Model::protected_path($path)
            ? array('url' => Runevel_Redirect_Model::origin() . $path . ($query === '' ? '' : '?' . $query),
                'request' => $path . ($query === '' ? '' : '?' . $query))
            : Runevel_Navigation_Model::error('probe_url');
    }

    private static function signature(string $stamp, string $method, string $request, string $token): string
    {
        return hash_hmac('sha256', 'navira.navigation-probe.v1:' . get_current_blog_id() . ':'
            . Runevel_Redirect_Model::origin() . ':' . $stamp . ':' . $method . ':' . $request . ':' . $token,
            wp_salt('auth'));
    }

    public static function request_config(): ?array
    {
        if (self::$resolved) {
            return self::$projection;
        }
        self::$resolved = true;
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The signed header is checked below against a closed digits/hex/colon grammar, time window and HMAC; valid header bytes are unaffected by WordPress escaping.
        $header = Runevel_Site::signed_probe_header('NAVIGATION_PROBE');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only literal GET/HEAD is accepted below, and the selected method is bound into the HMAC and stored projection.
        $method = wp_unslash($_SERVER['REQUEST_METHOD'] ?? '');
        $uri = Runevel_Redirect_Model::decoded_request_uri();
        if (!is_string($header) || !is_string($uri) || !in_array($method, array('GET', 'HEAD'), true)
            || preg_match('/^([0-9]{10}):([a-f0-9]{48}):([a-f0-9]{64})$/D', $header, $match) !== 1
            || abs(time() - (int) $match[1]) > 30) {
            return null;
        }
        $target = self::target(Runevel_Redirect_Model::origin() . $uri);
        if (is_wp_error($target)
            || !hash_equals(self::signature($match[1], $method, $target['request'], $match[2]), $match[3])) {
            return null;
        }
        $record = Runevel_Client_Options::get_transient(self::PREFIX . $match[2]);
        $keys = array('schema', 'blog_id', 'origin', 'actor_id', 'owner_sha256', 'created_at', 'method', 'request', 'config');
        if (!is_array($record) || count($record) !== count($keys) || array_diff(array_keys($record), $keys)
            || ($record['schema'] ?? '') !== 'navira.navigation-probe.v1'
            || ($record['blog_id'] ?? null) !== get_current_blog_id()
            || ($record['origin'] ?? '') !== Runevel_Redirect_Model::origin()
            || !is_int($record['actor_id'] ?? null) || $record['actor_id'] < 1
            || !is_int($record['created_at'] ?? null) || abs(time() - $record['created_at']) > 30
            || !is_string($record['owner_sha256'] ?? null)
            || $record['method'] !== $method || $record['request'] !== $target['request']
            || !is_array($record['config'] ?? null) || is_wp_error(Runevel_Navigation_Policy::validate($record['config']))) {
            return null;
        }
        $actor = get_userdata($record['actor_id']);
        $owner = Runevel_SEO_Owner::read();
        if (!$actor || !user_can($actor, 'runevel_manage_settings') || is_wp_error($owner)
            || !hash_equals($record['owner_sha256'], hash('sha256', $owner['_raw'] ?? ''))) {
            return null;
        }
        return self::$projection = $record['config'];
    }

    public static function is_request(): bool
    {
        return self::request_config() !== null;
    }

    /** Observe one exact same-origin URL without cookies, following redirects or posting data. */
    public static function observe(array $config, string $url, string $method, array &$context, bool $wordpress = true)
    {
        if (get_current_user_id() < 1 || !current_user_can('runevel_manage_settings')) {
            return Runevel_Navigation_Model::error('forbidden', 403);
        }
        $valid = Runevel_Navigation_Policy::validate($config);
        $target = self::target($url);
        $owner = Runevel_SEO_Owner::read();
        if (is_wp_error($valid) || is_wp_error($target) || is_wp_error($owner)
            || !in_array($method, array('GET', 'HEAD'), true)) {
            return Runevel_Navigation_Model::error('probe_input');
        }
        $remaining = self::MAX_SECONDS - (microtime(true) - $context['started']);
        if ($remaining <= 0 || $context['requests'] >= self::MAX_REQUESTS) {
            return Runevel_Navigation_Model::error('probe_limit', 409);
        }
        $context['requests']++;
        $token = bin2hex(random_bytes(24));
        $stamp = (string) time();
        $record = array('schema' => 'navira.navigation-probe.v1', 'blog_id' => get_current_blog_id(),
            'origin' => Runevel_Redirect_Model::origin(), 'actor_id' => get_current_user_id(),
            'owner_sha256' => hash('sha256', $owner['_raw'] ?? ''), 'created_at' => (int) $stamp,
            'method' => $method, 'request' => $target['request'], 'config' => $config);
        if (!Runevel_Client_Options::set_transient(self::PREFIX . $token, $record, 30)) {
            return Runevel_Navigation_Model::error('probe_store', 409);
        }
        try {
            // A signed preview must reach PHP rather than an old public cache entry.
            Runevel_SEO_Metadata::page_cache_urls(array($target['url']));
            $remaining = self::MAX_SECONDS - (microtime(true) - $context['started']);
            if ($remaining <= 0) { return Runevel_Navigation_Model::error('probe_limit', 409); }
            $response = wp_remote_request($target['url'], array('method' => $method,
                'timeout' => min(3.0, $remaining), 'redirection' => 0, 'cookies' => array(),
                'limit_response_size' => self::MAX_BYTES + 1,
                'headers' => array('Cache-Control' => 'no-cache', 'X-Runevel-Navigation-Probe' => $stamp . ':' . $token . ':'
                    . self::signature($stamp, $method, $target['request'], $token)),
                'user-agent' => 'Runevel navigation preview'));
            if (is_wp_error($response)) {
                return Runevel_Navigation_Model::error('probe_http', 409);
            }
            $status = (int) wp_remote_retrieve_response_code($response);
            $location = wp_remote_retrieve_header($response, 'location');
            $body = wp_remote_retrieve_body($response);
            $content_type = wp_remote_retrieve_header($response, 'content-type');
            $projection = Runevel_Site::probe_response_header($response, 'navigation-projection');
            if ($status < 100 || $status > 599 || !is_string($location) || !is_string($body)
                || !is_string($content_type) || strlen($body) > self::MAX_BYTES || strlen($location) > 2048) {
                return Runevel_Navigation_Model::error('probe_response', 409);
            }
            $digest = hash('sha256', wp_json_encode($config));
            if ($wordpress && (!is_string($projection) || !hash_equals($digest, $projection))) {
                return Runevel_Navigation_Model::error('native_projection', 409);
            }
            if ($location !== '' && (is_wp_error(Runevel_Redirect_Model::literal_destination($location))
                || !Runevel_SEO_Indexing::same_origin($location))) {
                return Runevel_Navigation_Model::error('probe_location', 409);
            }
            $headers = array();
            foreach (array('link', 'x-robots-tag') as $key) {
                $value = wp_remote_retrieve_header($response, $key);
                $values = is_string($value) ? ($value === '' ? array() : array($value)) : $value;
                if (!is_array($values) || !array_is_list($values) || count($values) > 32) {
                    return Runevel_Navigation_Model::error('probe_headers', 409);
                }
                foreach ($values as $entry) {
                    if (!is_string($entry) || strlen($entry) > 8192 || preg_match('/[\r\n\x00]/', $entry)) {
                        return Runevel_Navigation_Model::error('probe_headers', 409);
                    }
                }
                $headers[$key] = $values;
            }
            $object = Runevel_Site::probe_response_header($response, 'navigation-object');
            if (!is_string($object) || ($object !== '' && preg_match('/^(?:post:[1-9][0-9]*|term:[a-z0-9_-]+:[1-9][0-9]*)$/D', $object) !== 1)) {
                return Runevel_Navigation_Model::error('probe_object', 409);
            }
            return array('url' => $target['url'], 'method' => $method, 'status' => $status,
                'location' => $location, 'content_type' => $content_type, 'headers' => $headers,
                'queried_object' => $object, 'projection_sha256' => $wordpress ? $projection : null,
                'body_bytes' => strlen($body), 'body_sha256' => hash('sha256', $body), 'body' => $body);
        } finally {
            Runevel_Client_Options::delete_transient(self::PREFIX . $token);
        }
    }
}
