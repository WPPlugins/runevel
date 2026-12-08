<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Observe candidate rules at the real HTTP handler priority using signed HEAD. */
final class Runevel_Redirect_Probe
{
    private const MAX_REQUESTS = 256;
    private const MAX_SECONDS = 20;
    private const PROJECTION = 'navira_redirect_probe_';

    public static function context(): array
    {
        return array('started' => microtime(true), 'requests' => 0, 'responses' => array());
    }

    private static function signature(string $stamp, string $path, string $token = ''): string
    {
        $version = $token === '' ? 'v1' : 'v2';
        return hash_hmac('sha256', 'navira.redirect-probe.' . $version . ':' . get_current_blog_id() . ':'
            . Runevel_Redirect_Model::origin() . ':' . $stamp . ':' . $path
            . ($token === '' ? '' : ':' . $token), wp_salt('auth'));
    }

    private static function request_header(): ?array
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The signed header is checked below against a closed digits/hex/colon grammar, time window and HMAC; valid header bytes are unaffected by WordPress escaping.
        $header = Runevel_Site::signed_probe_header('REDIRECT_PROBE');
        $uri = Runevel_Redirect_Model::decoded_request_uri();
        if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'HEAD' || !is_string($header) || !is_string($uri)
            || preg_match('/^([0-9]{10}):(?:([a-f0-9]{48}):)?([a-f0-9]{64})$/D', $header, $match) !== 1
            || abs(time() - (int) $match[1]) > 30 || ($match[2] === '' && str_contains($uri, '?'))) {
            return null;
        }
        $request = explode('?', $uri, 2);
        $path = Runevel_Redirect_Model::path($request[0]);
        $query = Runevel_Redirect_Model::safe_query($request[1] ?? '', null, true);
        $token = $match[2];
        return !is_wp_error($path) && !is_wp_error($query)
            && hash_equals(self::signature($match[1], $path . ($query === '' ? '' : '?' . $query), $token), $match[3])
            ? array('stamp' => $match[1], 'token' => $token) : null;
    }

    /** Legacy signed HEAD skips published rules; v2 additionally pins a candidate. */
    public static function is_request(): bool
    {
        $header = self::request_header();
        return $header !== null && ($header['token'] === '' || self::request_projection() !== null);
    }

    public static function request_projection(): ?array
    {
        $header = self::request_header();
        if ($header === null || $header['token'] === '') {
            return null;
        }
        $record = Runevel_Client_Options::get_transient(self::PROJECTION . $header['token']);
        $keys = array('schema', 'blog_id', 'origin', 'actor_id', 'owner_sha256', 'created_at', 'rules', 'allowlist');
        if (!is_array($record) || array_diff($keys, array_keys($record))
            || array_diff(array_keys($record), array_merge($keys, array('condition_context', 'request_profile', Runevel_Redirect_Missing::CONFIG, Runevel_Redirect_Response_Headers::CONFIG)))
            || ($record['schema'] ?? '') !== 'navira.redirect-head.v1'
            || ($record['blog_id'] ?? null) !== get_current_blog_id()
            || ($record['origin'] ?? '') !== Runevel_Redirect_Model::origin()
            || !is_int($record['actor_id'] ?? null) || $record['actor_id'] < 1
            || !is_int($record['created_at'] ?? null) || abs(time() - $record['created_at']) > 30
            || !is_string($record['owner_sha256'] ?? null)
            || !is_array($record['rules'] ?? null) || !is_array($record['allowlist'] ?? null)) {
            return null;
        }
        $missing_key = Runevel_Redirect_Missing::CONFIG;
        $missing = $record[$missing_key] ?? array();
        if (array_key_exists($missing_key, $record)
            && (!is_array($missing) || $missing === array()
                || Runevel_Redirect_Missing::validate($missing, $record['allowlist']) !== $missing)) {
            return null;
        }
        $header_key = Runevel_Redirect_Response_Headers::CONFIG;
        $headers = $record[$header_key] ?? array();
        if (array_key_exists($header_key, $record) && ($headers === array()
            || Runevel_Redirect_Response_Headers::validate($headers) !== $headers)) { return null; }
        $profile = $record['request_profile'] ?? null;
        $request_conditions = array_column($record['rules'], Runevel_Redirect_Request_Conditions::FIELD) !== array();
        if ($request_conditions
            ? (!is_array($profile) || Runevel_Redirect_Request_Conditions::normalize($profile) !== $profile)
            : array_key_exists('request_profile', $record)) {
            return null;
        }
        $condition_context = $record['condition_context'] ?? null;
        if ($request_conditions || array_column($record['rules'], 'condition') !== array()
            ? (!is_array($condition_context) || array_keys($condition_context) !== array('at', 'signed_in')
                || !is_int($condition_context['at']) || $condition_context['at'] < 1 || !is_bool($condition_context['signed_in']))
            : array_key_exists('condition_context', $record)) {
            return null;
        }
        $actor = get_userdata($record['actor_id']);
        $owner = Runevel_SEO_Owner::read();
        if (!$actor || !user_can($actor, 'runevel_manage_settings') || is_wp_error($owner)
            || ($owner['groups']['redirects']['mode'] ?? '') !== 'active'
            || !hash_equals($record['owner_sha256'], hash('sha256', $owner['_raw']))) {
            return null;
        }
        $valid = Runevel_Redirect_Model::validate($record['rules'], $record['allowlist']);
        return !is_wp_error($valid) && $valid['rules'] === $record['rules'] && $valid['allowlist'] === $record['allowlist']
            ? self::bound_config($valid, $condition_context, $profile, $missing, $headers) : null;
    }

    private static function bound_config(array $valid, ?array $condition_context, ?array $profile, array $missing, array $headers): array
    {
        if ($condition_context !== null) { $valid['_condition_context'] = $condition_context; }
        if ($profile !== null) { $valid['_request_facts'] = Runevel_Redirect_Request_Conditions::example($profile); }
        if ($missing !== array()) { $valid[Runevel_Redirect_Missing::CONFIG] = $missing; }
        if ($headers !== array()) { $valid[Runevel_Redirect_Response_Headers::CONFIG] = $headers; }
        return $valid + array('_digest' => hash('sha256', wp_json_encode($valid)));
    }

    private static function projection(array $rules, array $allowlist, int $at, bool $signed_in, array $profile, array $missing, array $headers)
    {
        $owner = Runevel_SEO_Owner::read();
        if (get_current_user_id() < 1 || !current_user_can('runevel_manage_settings')) {
            return Runevel_Redirect_Model::error('forbidden', 403);
        }
        if (is_wp_error($owner) || ($owner['groups']['redirects']['mode'] ?? '') !== 'active') {
            return Runevel_Redirect_Model::error('ownership', 409);
        }
        $valid = Runevel_Redirect_Model::validate($rules, $allowlist);
        if (is_wp_error($valid)) {
            return $valid;
        }
        $token = bin2hex(random_bytes(24));
        $record = array('schema' => 'navira.redirect-head.v1', 'blog_id' => get_current_blog_id(),
            'origin' => Runevel_Redirect_Model::origin(), 'actor_id' => get_current_user_id(),
            'owner_sha256' => hash('sha256', $owner['_raw']), 'created_at' => time(),
            'rules' => $valid['rules'], 'allowlist' => $valid['allowlist']);
        if ($missing !== array()) { $record[Runevel_Redirect_Missing::CONFIG] = $missing; }
        if ($headers !== array()) { $record[Runevel_Redirect_Response_Headers::CONFIG] = $headers; }
        $request_conditions = array_column($valid['rules'], Runevel_Redirect_Request_Conditions::FIELD) !== array();
        if ($request_conditions) { $record['request_profile'] = $profile; }
        $condition_context = null;
        if ($request_conditions || array_column($valid['rules'], 'condition') !== array()) {
            $condition_context = array('at' => $at, 'signed_in' => $signed_in);
            $record['condition_context'] = $condition_context;
        }
        if (!Runevel_Client_Options::set_transient(self::PROJECTION . $token, $record, 30)) {
            return Runevel_Redirect_Model::error('probe_store', 409);
        }
        $config = self::bound_config($valid, $condition_context, $request_conditions ? $profile : null, $missing, $headers);
        return array('token' => $token, 'config' => $config,
            'digest' => $config['_digest'], 'owner_sha256' => $record['owner_sha256']);
    }

    private static function observe(string $url, string $path, array $projection, array &$context, array $header_names)
    {
        $key = $projection['owner_sha256'] . ':' . $projection['digest'] . ':' . $url;
        if (isset($context['responses'][$key])) {
            return $context['responses'][$key];
        }
        $remaining = self::MAX_SECONDS - (microtime(true) - $context['started']);
        if ($context['requests'] >= self::MAX_REQUESTS || $remaining <= 0) {
            return Runevel_Redirect_Model::error('probe_limit', 409);
        }
        // A signed projection must reach PHP, never a cached pre-projection page.
        // Keep the anonymous request URL/query/header semantics unchanged.
        Runevel_SEO_Metadata::page_cache_urls(array($url));
        $remaining = self::MAX_SECONDS - (microtime(true) - $context['started']);
        if ($remaining <= 0) { return Runevel_Redirect_Model::error('probe_limit', 409); }
        $context['requests']++;
        $stamp = (string) time();
        $response = wp_remote_request($url, array('method' => 'HEAD', 'timeout' => min(3.0, $remaining),
            'redirection' => 0, 'cookies' => array(), 'limit_response_size' => 2048,
            'headers' => array('Cache-Control' => 'no-cache',
                'X-Runevel-Redirect-Probe' => $stamp . ':' . $projection['token'] . ':'
                    . self::signature($stamp, $path, $projection['token'])),
            'user-agent' => 'Runevel redirect preview'));
        if (is_wp_error($response)) {
            return Runevel_Redirect_Model::error('probe_http', 409);
        }
        $location = wp_remote_retrieve_header($response, 'location');
        $code = (int) wp_remote_retrieve_response_code($response);
        if (!is_string($location) || strlen($location) > 2048 || $code < 100 || $code > 599) {
            return Runevel_Redirect_Model::error('probe_response', 409);
        }
        $headers = array();
        foreach ($header_names as $name) { $headers[$name] = wp_remote_retrieve_header($response, $name); }
        return $context['responses'][$key] = array('status' => $code, 'location' => $location,
            'response_headers' => $headers, 'headers_digest' => Runevel_Site::probe_response_header($response, 'redirect-headers'),
            'projection' => Runevel_Site::probe_response_header($response, 'redirect-projection'),
            'rule_id' => Runevel_Site::probe_response_header($response, 'redirect-rule'));
    }

    public static function trace(array $rules, array $allowlist, string $url, array &$context, ?int $at = null, bool $signed_in = false,
        array $request_profile = array(), array $missing = array(), array $headers = array(), bool $check_header_projection = false)
    {
        $audience_rules = array_filter($rules, static fn(array $rule): bool => isset($rule['audience']) || isset($rule['signed_in_target']));
        // Project the rules for this viewer without borrowing a WordPress browser session.
        $rules = Runevel_Redirect_Model::rules_for_viewer($rules, $signed_in);
        foreach ($rules as &$rule) {
            unset($rule['audience'], $rule['signed_in_target']);
        }
        unset($rule);
        if ($at !== null) {
            // A scheduled forecast uses the actual HTTP handler with the rules active at that time.
            $rules = array_values(array_filter($rules, static fn(array $rule): bool => Runevel_Redirect_Model::active_at($rule, $at)));
            foreach ($rules as &$rule) {
                unset($rule['starts_at'], $rule['ends_at']);
            }
            unset($rule);
        }
        $start = Runevel_Redirect_Model::trace(array(), $url);
        if (is_wp_error($start) || ($start['protected'] ?? false)) {
            return $start;
        }
        $sample_time = $at ?? time();
        $projection = self::projection($rules, $allowlist, $sample_time, $signed_in, $request_profile, $missing, $headers);
        if (is_wp_error($projection)) {
            return $projection;
        }
        try {
            return self::observe_chain($projection, $url, $start['terminal'], $context, $audience_rules, $sample_time, $check_header_projection);
        } finally {
            Runevel_Client_Options::delete_transient(self::PROJECTION . $projection['token']);
        }
    }

    private static function observe_chain(array $projection, string $url, string $current, array &$context,
        array $audience_rules, int $at, bool $check_header_projection)
    {
        $steps = array();
        $response_headers = array();
        $seen = array();
        $rules = $projection['config']['rules'];
        $allowlist = $projection['config']['allowlist'];
        $condition_context = $projection['config']['_condition_context'] ?? null;
        $facts = $projection['config']['_request_facts'] ?? array();
        $missing = $projection['config'][Runevel_Redirect_Missing::CONFIG] ?? array();
        $global_headers = $projection['config'][Runevel_Redirect_Response_Headers::CONFIG] ?? array();
        $rule_headers = array_column($rules, Runevel_Redirect_Response_Headers::FIELD, 'id');
        for ($depth = 0; $depth <= Runevel_Redirect_Model::MAX_CHAIN; $depth++) {
            if (isset($seen[$current])) {
                return Runevel_Redirect_Model::error('probe_loop');
            }
            $seen[$current] = true;
            $parts = wp_parse_url($current);
            $origin = strtolower(($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? ''))
                . (isset($parts['port']) ? ':' . $parts['port'] : '');
            if ($origin !== Runevel_Redirect_Model::origin()) {
                // An explicitly approved external endpoint is never fetched.
                return in_array($origin, $allowlist, true)
                    ? array('input' => $url, 'steps' => $steps, 'terminal' => $current, 'external' => true) + $response_headers
                    : Runevel_Redirect_Model::error('external');
            }
            $path = Runevel_Redirect_Model::path($parts['path'] ?? '/');
            if (is_wp_error($path) || Runevel_Redirect_Model::protected_path($path)) {
                return Runevel_Redirect_Model::error('protected');
            }
            $query = Runevel_Redirect_Model::safe_query($parts['query'] ?? '', null, true);
            if (is_wp_error($query)) {
                return $query;
            }
            $matched = Runevel_Redirect_Model::match($rules, $path, $query,
                $condition_context['at'] ?? null, $condition_context['signed_in'] ?? false, $facts);
            $headers = Runevel_Redirect_Response_Headers::combine($global_headers, $rule_headers[$matched['rule_id'] ?? ''] ?? array(),
                ($parts['scheme'] ?? '') === 'https');
            $observed = self::observe($current, $path . ($query === '' ? '' : '?' . $query), $projection, $context, array_keys($headers));
            if (is_wp_error($observed)) {
                return $observed;
            }
            if ($headers !== array() || ($check_header_projection && $depth === 0)) {
                if ($observed['projection'] !== $projection['digest']) {
                    return Runevel_Redirect_Model::error('native_conflict', 409);
                }
                $expected_digest = $headers === array() ? '' : Runevel_Redirect_Response_Headers::digest($headers);
                if ($observed['headers_digest'] !== $expected_digest || $observed['response_headers'] !== $headers) {
                    return Runevel_Redirect_Model::error('response_headers_observation', 409);
                }
                $response_headers['response_headers'][] = array('url' => $current, 'fields' => $observed['response_headers']);
            }
            $redirect = in_array($observed['status'], array(301, 302, 303, 307, 308), true);
            $valid = $redirect ? Runevel_Redirect_Model::literal_destination($observed['location'], $allowlist) : null;
            if (is_wp_error($valid)) {
                return $valid;
            }
            if ($observed['rule_id'] === Runevel_Redirect_Missing::PROBE_RULE) {
                $fallback = Runevel_Redirect_Missing::resolve($missing, $path, $query, $allowlist);
                if ($matched !== null || $fallback === null || ($valid['url'] ?? null) !== $fallback
                    || $observed['status'] !== $missing['status'] || $observed['projection'] !== $projection['digest']) {
                    return Runevel_Redirect_Model::error('native_conflict', 409);
                }
                $matched = array('rule_id' => Runevel_Redirect_Missing::PROBE_RULE, 'status' => $missing['status'],
                    'location' => $fallback);
            }
            $conditional = $condition_context !== null && Runevel_Redirect_Model::has_condition_source($rules, $path, $at);
            if (($matched !== null || $conditional || Runevel_Redirect_Model::has_audience_source($audience_rules, $path, $at))
                && $observed['projection'] !== $projection['digest']) {
                return Runevel_Redirect_Model::error('native_conflict', 409);
            }
            if ($conditional && $matched === null && $observed['rule_id'] !== '') {
                return Runevel_Redirect_Model::error('native_conflict', 409);
            }
            $terminal = $matched !== null && Runevel_Redirect_Model::terminal_status($matched['status']);
            if ($matched !== null && ($observed['rule_id'] !== $matched['rule_id'] || $observed['status'] !== $matched['status']
                || (!$terminal && (!$redirect || $valid['url'] !== $matched['location']))
                || ($terminal && $observed['location'] !== ''))) {
                return Runevel_Redirect_Model::error('native_conflict', 409);
            }
            if ($terminal) {
                $steps[] = array_merge($matched, array('origin' => 'projected_rule'));
                return array('input' => $url, 'steps' => $steps, 'terminal' => null, 'status' => $matched['status']) + $response_headers;
            }
            if ($observed['status'] < 300 || $observed['status'] >= 400) {
                return array('input' => $url, 'steps' => $steps, 'terminal' => $current,
                    'status' => $observed['status'], 'protected' => false) + $response_headers;
            }
            if (!$redirect || $observed['location'] === '') {
                return Runevel_Redirect_Model::error('probe_response', 409);
            }
            $current = $valid['url'];
            $steps[] = $matched !== null ? array_merge($matched, array('origin' => 'projected_rule'))
                : array('status' => $observed['status'], 'location' => $current, 'origin' => 'native_http');
        }
        return Runevel_Redirect_Model::error('chain_limit');
    }
}
