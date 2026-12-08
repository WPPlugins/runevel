<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Bounded whole-segment matching; submitted regular expressions are never run. */
final class Runevel_Redirect_Model
{
    public const MAX_RULES = 500;
    public const MAX_PATH = 512;
    public const MAX_SEGMENTS = 24;
    public const MAX_WILDCARDS = 3;
    public const MAX_CHAIN = 8;
    public const MAX_CSV = 1048576;
    public const MAX_LEGAL_NOTICE = 600;
    public const MAX_CACHE_SECONDS = 31536000;
    public const RESPONSE_STATUSES = array(301, 302, 303, 307, 308, 403, 404, 410, 451);
    public const PRO_EXTRA_STATUSES = array(303, 403, 404);
    private const TERMINAL_STATUSES = array(403, 404, 410, 451);
    public const AUDIENCES = array('everyone', 'guest', 'signed_in');
    public const LITERAL_MATCH_MODES = array('prefix', 'suffix', 'contains');
    public const PATH_REMAINDER = '{path}';
    private const DATED_PERMALINKS = array(
        '%year%/%monthnum%/%postname%' => 2,
        '%year%/%monthnum%/%day%/%postname%' => 3,
        '%year%/%monthnum%/%day%/%postname%.html' => 3,
    );
    private const MODE_ORDER = array('exact' => 0, 'pattern' => 1, 'prefix' => 2, 'suffix' => 3, 'contains' => 4, 'site' => 5);

    /** Recognize fixed ASCII paths with one to three whole-segment captures and no other regex operations. */
    public static function import_segment_pattern(string $source, string $target): ?array
    {
        if (!str_starts_with($source, '^/') || !str_ends_with($source, '$')) { return null; }
        $pattern = substr($source, 1, -1);
        $count = substr_count($pattern, '([^/]+)');
        if ($count < 1 || $count > 3 || str_contains($pattern, '*')) { return null; }
        $path = str_replace('([^/]+)', '*', $pattern);
        if (preg_match('~\A/(?:[A-Za-z0-9_-]+|\*)(?:/(?:[A-Za-z0-9_-]+|\*))*/?\z~D', $path) !== 1) { return null; }
        for ($number = 1; $number <= $count; ++$number) {
            $target = preg_replace('/\$' . $number . '(?![0-9])/', '{' . $number . '}', $target);
        }
        return !str_contains($target, '$') ? array($path, $target) : null;
    }

    public static function terminal_status(int $status): bool
    {
        return in_array($status, self::TERMINAL_STATUSES, true);
    }

    public static function valid_cache_seconds(mixed $value): bool
    {
        return is_int($value) && $value >= 0 && $value <= self::MAX_CACHE_SECONDS;
    }

    public static function legal_notice(mixed $value): ?string
    {
        if (!is_string($value)) { return null; }
        $value = str_replace(array("\r\n", "\r"), "\n", $value);
        if (strlen($value) > 4 * self::MAX_LEGAL_NOTICE || preg_match('//u', $value) !== 1
            || preg_match('/[\x00-\x09\x0b-\x1f\x7f]/', $value) === 1) {
            return null;
        }
        return mb_strlen($value, 'UTF-8') > self::MAX_LEGAL_NOTICE ? null : trim($value);
    }

    public static function error(string $field, int $status = 400): WP_Error
    {
        return new WP_Error('navira_redirect_' . $field, Runevel_Copy::text('error.redirect'),
            array('status' => $status, 'field' => $field));
    }

    /** The origin is tied to this blog, never to an incoming Host header. */
    public static function origin(): string
    {
        $url = wp_parse_url(home_url('/'));
        if (!is_array($url) || !in_array($url['scheme'] ?? '', array('http', 'https'), true)
            || empty($url['host']) || isset($url['user']) || isset($url['pass'])) {
            return '';
        }
        return strtolower($url['scheme'] . '://' . $url['host'])
            . (isset($url['port']) ? ':' . $url['port'] : '');
    }

    /** Validate the local request target without changing its percent-encoded bytes. */
    public static function decoded_request_uri(): ?string
    {
        if (!isset($_SERVER['REQUEST_URI']) || !is_string($_SERVER['REQUEST_URI'])) {
            return null;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- A bounded origin-form target and each path/query percent triplet are validated below.
        $uri = wp_unslash($_SERVER['REQUEST_URI']);
        if ($uri === '' || strlen($uri) > 8192 || $uri[0] !== '/' || str_starts_with($uri, '//')
            || preg_match('//u', $uri) !== 1 || preg_match('/[\x00-\x20\x7f#\\\\]|%(?![0-9a-fA-F]{2})/', $uri)) {
            return null;
        }
        $path = explode('?', $uri, 2)[0];
        foreach (explode('/', $path) as $segment) {
            $decoded = rawurldecode($segment);
            if ($decoded === '.' || $decoded === '..' || preg_match('/[\x00-\x1f\x7f\/\\\\]/', $decoded)) { return null; }
        }
        return $uri;
    }

    /** Each allowlist member names one exact public HTTPS origin. */
    public static function allowlist(array $origins)
    {
        if (count($origins) > 20 || !array_is_list($origins)) {
            return self::error('allowlist');
        }
        $result = array();
        foreach ($origins as $origin) {
            $parts = is_string($origin) && strlen($origin) <= 256 ? wp_parse_url($origin) : false;
            if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
                || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
                || !in_array($parts['path'] ?? '', array('', '/'), true)
                || isset($parts['port']) || empty($parts['host'])
                || filter_var($parts['host'], FILTER_VALIDATE_IP) !== false
                || !str_contains($parts['host'], '.')
                || filter_var($parts['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
                || preg_match('/(?:^|\.)(?:localhost|local|internal|invalid|test)$/i', $parts['host']) === 1) {
                return self::error('allowlist');
            }
            $result[] = 'https://' . strtolower($parts['host']);
        }
        $result = array_values(array_unique($result));
        sort($result, SORT_STRING);
        return $result;
    }

    /** Canonical percent encoding prevents encoded slash/control/dot ambiguity. */
    public static function path(string $path, string $mode = 'literal')
    {
        if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//')
            || strlen($path) > self::MAX_PATH || preg_match('//u', $path) !== 1
            || preg_match('/[\x00-\x20\x7f?#\\\\]/', $path) === 1) {
            return self::error('path');
        }
        $segments = explode('/', substr($path, 1));
        if (count($segments) > self::MAX_SEGMENTS) {
            return self::error('path_limit');
        }
        $encoded = array();
        foreach ($segments as $index => $segment) {
            if ($segment === '' && $index !== count($segments) - 1) {
                return self::error('path');
            }
            if ($mode === 'pattern' && $segment === '*') {
                $encoded[] = '*';
                continue;
            }
            if ($mode === 'target' && ($segment === self::PATH_REMAINDER || preg_match('/^\{[1-3]\}$/D', $segment) === 1)) {
                $encoded[] = $segment;
                continue;
            }
            $decoded = rawurldecode($segment);
            if (in_array($decoded, array('.', '..'), true) || preg_match('//u', $decoded) !== 1
                || preg_match('/[\x00-\x20\x7f%\/\\\\?#*{}]/', $decoded) === 1) {
                return self::error('path');
            }
            $encoded[] = rawurlencode($decoded);
        }
        return '/' . implode('/', $encoded);
    }

    public static function supported_mode(mixed $mode): bool
    {
        return is_string($mode) && isset(self::MODE_ORDER[$mode]);
    }

    public static function is_site_host(string $incoming): bool
    {
        $parts = wp_parse_url(self::origin());
        if (!is_array($parts) || empty($parts['host'])) { return false; }
        $host = strtolower($parts['host']);
        $incoming = strtolower($incoming);
        $default_port = $parts['scheme'] === 'https' ? 443 : 80;
        $port = $parts['port'] ?? $default_port;
        return $incoming === $host . ':' . $port || ($port === $default_port && $incoming === $host);
    }

    public static function site_home_path(): ?string
    {
        $path = wp_parse_url(home_url('/'), PHP_URL_PATH);
        $root = self::path(rtrim(is_string($path) ? $path : '/', '/') . '/');
        return is_string($root) ? $root : null;
    }

    /** Accept a local full URL in the editor and keep URLs, paths and query conditions separate in storage. */
    public static function editor_source(string $submitted, string $mode): string|WP_Error
    {
        if ($mode === 'site' && $submitted === '') { return self::site_home_path() ?? self::error('site_move_source'); }
        if (!str_contains($submitted, '://')) { return self::source($submitted, $mode); }
        $parts = wp_parse_url($submitted);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return self::error('path');
        }
        $origin = strtolower($parts['scheme'] . '://' . $parts['host'])
            . (isset($parts['port']) ? ':' . $parts['port'] : '');
        return $origin === self::origin() ? self::source($parts['path'] ?? '/', $mode) : self::error('path');
    }

    private static function source(string $source, string $mode): string|WP_Error
    {
        if (!self::supported_mode($mode)) {
            return self::error('rule');
        }
        if ($mode === 'pattern') {
            return self::dated_permalink($source) === 0
                ? self::path(str_replace('{segment}', '*', $source), 'pattern') : $source;
        }
        if ($mode === 'exact') {
            return self::path($source);
        }
        if ($mode === 'site') {
            return self::path(rtrim($source, '/') . '/');
        }
        $leading = str_starts_with($source, '/');
        $normalized = self::path($leading ? $source : '/' . $source);
        if (is_wp_error($normalized) || $normalized === '/') {
            return self::error('path');
        }
        if ($mode === 'suffix') {
            $normalized = rtrim($normalized, '/');
        }
        return $leading || $mode === 'prefix' ? $normalized : substr($normalized, 1);
    }

    private static function dated_permalink(string $source): int
    {
        if (!str_contains($source, '/%year%/')) { return 0; }
        $base = self::site_home_path();
        if ($base === null || !str_starts_with($source, $base)) { return 0; }
        $relative = substr($source, strlen($base));
        if (str_ends_with($relative, '/')) { $relative = substr($relative, 0, -1); }
        return self::DATED_PERMALINKS[$relative] ?? 0;
    }

    /** Treat the dated fields as segment placeholders when comparing possible routes. */
    private static function dated_projection(string $source): string
    {
        return self::dated_permalink($source) === 0 ? $source
            : str_replace(array('%year%', '%monthnum%', '%day%', '%postname%.html', '%postname%'), '*', $source);
    }

    private static function dated_capture(string $source, string $path, int $depth): ?array
    {
        if (str_ends_with($source, '/') !== str_ends_with($path, '/')) { return null; }
        $prefix = substr($source, 0, strpos($source, '%year%'));
        if (!str_starts_with($path, $prefix)) { return null; }
        $segments = explode('/', rtrim(substr($path, strlen($prefix)), '/'));
        if (count($segments) !== $depth + 1) { return null; }
        foreach (array_slice($segments, 0, $depth) as $index => $number) {
            if (strlen($number) !== ($index === 0 ? 4 : 2) || strspn($number, '0123456789') !== strlen($number)) {
                return null;
            }
        }
        $slug = $segments[$depth];
        if (str_contains($source, '%postname%.html')) {
            if (!str_ends_with($slug, '.html')) { return null; }
            $slug = substr($slug, 0, -5);
        }
        return $slug === '' ? null : array($slug);
    }

    private static function dated_target_matches(string $source, string $path, int $depth, string $slug, string $target): bool
    {
        $post = get_page_by_path($slug, OBJECT, array('post'));
        if (!$post instanceof WP_Post || $post->post_status !== 'publish' || self::path('/' . $post->post_name) !== '/' . $slug) {
            return false;
        }
        $year_offset = strpos($source, '%year%');
        $length = $depth === 2 ? 7 : 10;
        if (str_replace('-', '/', substr($post->post_date, 0, $length)) !== substr($path, $year_offset, $length)) {
            return false;
        }
        $permalink = get_permalink($post);
        if (!is_string($permalink) || !str_starts_with($permalink, self::origin() . '/') || strpbrk($permalink, '?#') !== false) {
            return false;
        }
        $target_path = wp_parse_url($target, PHP_URL_PATH);
        $permalink_path = wp_parse_url($permalink, PHP_URL_PATH);
        return is_string($target_path) && is_string($permalink_path) && !self::protected_path($target_path)
            && self::path($permalink_path) === $target_path;
    }

    /** Protected routes are immutable; integrations may add their own prefixes. */
    public static function protected_path(string $path): bool
    {
        $segments = explode('/', strtolower(rawurldecode($path)));
        foreach ($segments as $segment) {
            if (in_array($segment, array('wp-admin', 'wp-login.php', 'wp-json', 'xmlrpc.php', 'wp-cron.php',
                'webhook', 'webhooks', 'hooks', 'wc-api'), true)) {
                return true;
            }
        }
        $decoded = strtolower(rawurldecode($path));
        foreach (array('/admin', '/login', '/dashboard') as $prefix) {
            if ($decoded === $prefix || str_starts_with($decoded, $prefix . '/')) {
                return true;
            }
        }
        $login = wp_parse_url(wp_login_url(), PHP_URL_PATH);
        if (is_string($login) && ($decoded === strtolower(rtrim(rawurldecode($login), '/'))
            || str_starts_with($decoded, strtolower(rtrim(rawurldecode($login), '/')) . '/'))) {
            return true;
        }
        foreach ((array) apply_filters('navira_redirect_protected_paths', array()) as $prefix) {
            $safe = is_string($prefix) ? self::path($prefix) : self::error('path');
            if (!is_wp_error($safe) && ($path === $safe || str_starts_with($path, rtrim($safe, '/') . '/'))) {
                return true;
            }
        }
        return false;
    }

    /** A wildcard cannot capture an administrative or webhook path segment. */
    private static function pattern_protected(string $pattern, bool $ignore_case = false): bool
    {
        if (self::protected_path($pattern)) {
            return true;
        }
        foreach (array('/wp-admin', '/wp-login.php', '/wp-json', '/xmlrpc.php', '/wp-cron.php',
            '/webhook', '/webhooks', '/hooks', '/wc-api', '/admin', '/login', '/dashboard') as $base) {
            if (self::overlap($pattern, $base, $ignore_case) || self::overlap($pattern, $base . '/', $ignore_case)
                || self::overlap($pattern, $base . '/example', $ignore_case)) {
                return true;
            }
        }
        return false;
    }

    private static function overlap(string $left, string $right, bool $ignore_case): bool
    {
        $left_projection = self::dated_projection($left);
        $right_projection = self::dated_projection($right);
        if (($left_projection !== $left || $right_projection !== $right)
            && str_ends_with($left, '/') !== str_ends_with($right, '/')) {
            return false;
        }
        $a = explode('/', $left_projection);
        $b = explode('/', $right_projection);
        if (count($a) !== count($b)) {
            return false;
        }
        foreach ($a as $index => $part) {
            if ($part !== '*' && $b[$index] !== '*' && !self::same_segment($part, $b[$index], $ignore_case)) {
                return false;
            }
        }
        return true;
    }

    private static function same_segment(string $left, string $right, bool $ignore_case): bool
    {
        return $left === $right || ($ignore_case
            && self::literal_match('exact', rawurldecode($left), rawurldecode($right), true));
    }

    private static function literal_match(string $mode, string $source, string $path, bool $ignore_case = false): bool
    {
        if ($mode === 'suffix') { $path = rtrim($path, '/'); }
        if (!$ignore_case) {
            return match ($mode) {
                'exact' => $path === $source,
                'prefix' => str_starts_with($path, $source),
                'suffix' => str_ends_with($path, $source),
                'contains' => str_contains($path, $source),
            };
        }
        // The source is always a quoted path literal. Only these fixed anchors are executable.
        $start = $mode === 'exact' || $mode === 'prefix' ? '\A' : '';
        $end = $mode === 'exact' || $mode === 'suffix' ? '\z' : '';
        return preg_match('~' . $start . preg_quote($source, '~') . $end . '~iu', $path) === 1;
    }

    /** Test reachable literal matches even if a destination contains one-segment captures. */
    private static function destination_matches(string $pattern, array $next): bool
    {
        // The site move is composed into a direct external Location by the matcher.
        if ($next['mode'] === 'site') { return false; }
        if (str_ends_with($pattern, '/' . self::PATH_REMAINDER)) {
            return self::section_destination_matches(substr($pattern, 0, -strlen(self::PATH_REMAINDER)), $next);
        }
        $mode = $next['mode'];
        $ignore_case = $next['ignore_case'] ?? false;
        if (!in_array($mode, self::LITERAL_MATCH_MODES, true)) {
            return self::overlap($pattern, $next['source'], $ignore_case);
        }
        $pattern = self::dated_projection($pattern);
        if (!str_contains($pattern, '*')) {
            return self::source_captures($next, $pattern) !== null;
        }
        $actual = explode('/', rawurldecode($mode === 'suffix' ? rtrim($pattern, '/') : $pattern));
        $needle = explode('/', rawurldecode($next['source']));
        $last = count($needle) - 1;
        $max_offset = count($actual) - count($needle);
        if ($max_offset < 0) {
            return false;
        }
        $start = $mode === 'suffix' ? $max_offset : 0;
        $end = $mode === 'prefix' ? 0 : $max_offset;
        for ($offset = $start; $offset <= $end; ++$offset) {
            foreach ($needle as $index => $piece) {
                $segment = $actual[$offset + $index];
                $open_left = $index === 0 && $mode !== 'prefix';
                $open_right = $index === $last && $mode !== 'suffix';
                if ($segment === '*') {
                    $possible = $piece !== '' || $open_left || $open_right;
                } elseif ($open_left && $open_right) {
                    $possible = self::literal_match('contains', $piece, $segment, $ignore_case);
                } elseif ($open_left) {
                    $possible = self::literal_match('suffix', $piece, $segment, $ignore_case);
                } elseif ($open_right) {
                    $possible = self::literal_match('prefix', $piece, $segment, $ignore_case);
                } else {
                    $possible = self::literal_match('exact', $piece, $segment, $ignore_case);
                }
                if (!$possible) {
                    continue 2;
                }
            }
            return true;
        }
        return false;
    }

    private static function section_destination_matches(string $base, array $next): bool
    {
        $source = $next['source'];
        $ignore_case = $next['ignore_case'] ?? false;
        if ($next['mode'] === 'exact' || $next['mode'] === 'prefix') {
            $directory = $ignore_case ? rawurldecode($base) : $base;
            $path = $ignore_case ? rawurldecode($source) : $source;
            return self::literal_match('prefix', $directory, $path, $ignore_case)
                || ($next['mode'] === 'prefix' && self::literal_match('prefix', $path, $directory, $ignore_case));
        }
        if ($next['mode'] !== 'pattern') {
            // An arbitrary nested tail can contain a literal fragment or end with a literal suffix.
            return true;
        }
        $prefix = explode('/', rtrim($base, '/'));
        $target = explode('/', self::dated_projection($source));
        if (count($target) <= count($prefix)) {
            // The destination includes the directory slash even when the captured tail is empty.
            return false;
        }
        foreach ($prefix as $index => $segment) {
            if ($target[$index] !== '*' && !self::same_segment($target[$index], $segment, $ignore_case)) {
                return false;
            }
        }
        return true;
    }

    private static function competing_sources(array $rule, array $next): bool
    {
        $mode = $rule['mode'];
        if ($mode === 'contains') {
            // Different fragments may occur on the same URL.
            return true;
        }
        $ignore_case = $rule['ignore_case'] ?? false;
        if ($mode === 'prefix' || $mode === 'suffix') {
            $source = rawurldecode($rule['source']);
            $other_source = rawurldecode($next['source']);
            return self::literal_match($mode, $source, $other_source, $ignore_case)
                || self::literal_match($mode, $other_source, $source, $ignore_case);
        }
        return self::overlap($rule['source'], $next['source'], $ignore_case);
    }

    private static function destination(string $target, int $captures, array $allowlist, bool $section_source = false,
        bool $dated_permalink = false)
    {
        $origin = self::origin();
        if ($origin === '') {
            return self::error('site');
        }
        [$target, $query] = array_pad(explode('?', $target, 2), 2, '');
        $query = self::safe_query($query, null, true);
        if (is_wp_error($query)) { return $query; }
        $external = false;
        if (!str_starts_with($target, '/')) {
            $parts = wp_parse_url($target);
            if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])
                || isset($parts['query']) || isset($parts['fragment']) || empty($parts['host'])) {
                return self::error('target');
            }
            $candidate = strtolower(($parts['scheme'] ?? '') . '://' . $parts['host'])
                . (isset($parts['port']) ? ':' . $parts['port'] : '');
            $external = $candidate !== $origin;
            if ($external && !in_array($candidate, $allowlist, true)) {
                return self::error('foreign_target');
            }
            $origin = $candidate;
            $target = $parts['path'] ?? '/';
        }
        $path = self::path($target, 'target');
        if (is_wp_error($path)) {
            return $path;
        }
        $has_remainder = str_contains($path, self::PATH_REMAINDER);
        if ($has_remainder && (!$section_source || !str_ends_with($path, '/' . self::PATH_REMAINDER)
            || substr_count($path, self::PATH_REMAINDER) !== 1)) {
            return self::error('section_path');
        }
        if (preg_match_all('/\{([1-3])\}/', $path, $matches)) {
            foreach ($matches[1] as $index) {
                if ((int) $index > $captures) {
                    return self::error('target_capture');
                }
            }
        }
        $probe = $has_remainder ? substr($path, 0, -strlen(self::PATH_REMAINDER))
            : preg_replace('/\{[1-3]\}/', '*', $path);
        if ($dated_permalink) {
            // The matching post's current permalink and the expanded path are checked at runtime.
            $base = self::site_home_path();
            if ($base === null || $external || $query !== '' || !in_array($path, array($base . '{1}', $base . '{1}/'), true)) {
                return self::error('target');
            }
        } elseif (!$external && self::pattern_protected($probe)) {
            return self::error('protected_target');
        }
        return array('url' => $origin . $path . ($query === '' ? '' : '?' . $query), 'path' => $path, 'external' => $external);
    }

    /** Reuse the production destination validator for observed native Locations. */
    public static function literal_destination(string $target, array $origins = array())
    {
        $allowlist = self::allowlist($origins);
        if (is_wp_error($allowlist)) {
            return $allowlist;
        }
        return self::destination($target, 0, $allowlist);
    }

    private static function private_query_key(string $key): bool
    {
        return preg_match('/(?:^|[_-])(?:token|password|passwd|pwd|secret|auth|authorization|session|sid|cookie|nonce|csrf|xsrf|jwt|key|code|payment|checkout|orderkey|signature|credential)(?:$|[_-])/i', $key) === 1
            || preg_match('/(?:token|password|passwd|secret|authorization|session|cookie|nonce|csrf|xsrf|jwt|apikey|payment|checkout|credential|signature)/i', str_replace(array('_', '-'), '', $key)) === 1
            || in_array(strtolower($key), array('access_token', 'refresh_token', 'client_secret', '_wpnonce',
                'api_key', 'apikey', 'payment_intent', 'sessionid', 'phpsessid'), true);
    }

    private static function private_query_value(string $value): bool
    {
        // Values can contain nested URLs or encoded form fragments. Never turn
        // a harmless outer key into a transport for an inner private token.
        for ($depth = 0; $depth < 3; $depth++) {
            if (preg_match('/[\x00-\x1f\x7f]/', $value) === 1 || preg_match('//u', $value) !== 1
                || preg_match('/[a-z0-9+_\/-]{32,}/i', $value) === 1
                || preg_match('~[a-z][a-z0-9+.-]*://[^/\s]*@~i', $value) === 1
                || preg_match('/^(?:Bearer|Basic)\s+/i', $value) === 1) {
                return true;
            }
            if (preg_match('/^([a-zA-Z0-9_-]{8,})\.([a-zA-Z0-9_-]*)\.([a-zA-Z0-9_-]*)$/D', $value, $jwt) === 1) {
                $header_bytes = base64_decode(strtr($jwt[1], '-_', '+/'), true);
                $header = is_string($header_bytes) ? json_decode($header_bytes, true, 4) : null;
                if (is_array($header) && is_string($header['alg'] ?? null)) { return true; }
            }
            if (preg_match_all('/(?:^|[?&;\s])([^=\s?&;]{1,192})=/', $value, $matches)) {
                foreach ($matches[1] as $name) {
                    if (self::private_query_key(urldecode($name))) { return true; }
                }
            }
            $decoded = rawurldecode($value);
            if ($decoded === $value) { return false; }
            $value = $decoded;
        }
        return true; // Deeper ambiguous encodings are never forwarded.
    }

    /** Preserve public parameters, never an opaque credential or a private key. */
    public static function safe_query(string $raw, ?array $keys = null, bool $reject_private = false)
    {
        if ($raw === '') {
            return '';
        }
        if (strlen($raw) > 2048 || preg_match('/[\x00-\x20\x7f#]/', $raw) === 1
            || preg_match('/%(?![a-f0-9]{2})/i', $raw) === 1) {
            return $reject_private ? self::error('query') : '';
        }
        $pairs = explode('&', $raw);
        if (count($pairs) > 32) {
            return $reject_private ? self::error('query') : '';
        }
        $output = array();
        $seen = array();
        foreach ($pairs as $pair) {
            $parts = explode('=', $pair, 2);
            $name = urldecode($parts[0]);
            $value = urldecode($parts[1] ?? '');
            $private = self::private_query_key($name)
                || self::private_query_value($value);
            $invalid = preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,63}$/D', $name) !== 1
                || strlen($value) > 256 || preg_match('//u', $value) !== 1
                || preg_match('/[\x00-\x1f\x7f]/', $value) === 1 || isset($seen[$name]);
            if ($private || $invalid) {
                if ($reject_private) {
                    return self::error('query_private');
                }
                continue;
            }
            $seen[$name] = true;
            if ($keys === null || in_array($name, $keys, true)) {
                $output[] = rawurlencode($name) . '=' . rawurlencode($value);
            }
        }
        return implode('&', $output);
    }

    /** Exact query matching ignores pair order, without dropping or accepting duplicate keys. */
    public static function query_condition(string $raw): string|WP_Error
    {
        $validated = self::safe_query($raw, null, true);
        if (is_wp_error($validated) || $validated === '') { return $validated; }
        $pairs = explode('&', $validated);
        sort($pairs, SORT_STRING);
        return implode('&', $pairs);
    }

    public static function rule_id(string $mode, string $source, ?string $query_condition = null,
        bool $ignore_case = false, ?string $condition = null, array $request_conditions = array()): string
    {
        return hash('sha256', $mode . ':' . $source . ($query_condition === null ? '' : '?' . $query_condition)
            . ($ignore_case ? "\x00ignore-case" : '') . ($condition === null ? '' : "\x00condition:" . $condition)
            . ($request_conditions === array() ? '' : "\x00request-conditions:" . wp_json_encode($request_conditions)));
    }

    public static function valid_condition_id(mixed $condition): bool
    {
        return is_string($condition) && preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/D', $condition) === 1;
    }

    /**
     * Filter runevel_redirect_conditions: keyed entries contain a plain-text label and an is_allowed callable.
     * The callable receives the normalized path, Unix time, and signed-in state in one array, then the saved rule.
     * Use the supplied context for read-only decisions so live visits and signed previews evaluate the same inputs.
     */
    public static function registered_conditions(): array
    {
        $provided = apply_filters('runevel_redirect_conditions', array());
        if (!is_array($provided)) { return array(); }
        $conditions = array();
        foreach ($provided as $id => $entry) {
            if (!self::valid_condition_id($id) || !is_array($entry) || !is_string($entry['label'] ?? null)
                || !is_callable($entry['is_allowed'] ?? null)) { continue; }
            $label = sanitize_text_field($entry['label']);
            if ($label !== '' && strlen($label) <= 240) {
                $conditions[$id] = array('label' => $label, 'is_allowed' => $entry['is_allowed']);
            }
        }
        return $conditions;
    }

    private static function condition_allows(array $rule, string $path, int $at, bool $signed_in): bool
    {
        if (!isset($rule['condition'])) { return true; }
        $callback = self::registered_conditions()[$rule['condition']]['is_allowed'] ?? null;
        if ($callback === null) { return false; }
        try {
            return $callback(array('path' => $path, 'at' => $at, 'signed_in' => $signed_in), $rule) === true;
        } catch (Throwable) {
            // A missing or failed integration must not make a restricted rule unconditional.
            return false;
        }
    }

    public static function valid_query_condition(array $rule): bool
    {
        return !array_key_exists('match_query', $rule)
            || (is_string($rule['match_query']) && self::query_condition($rule['match_query']) === $rule['match_query']);
    }

    public static function source_matches(array $rule, string $path, string $query): bool
    {
        return self::source_captures($rule, $path) !== null
            && (!isset($rule['match_query']) || self::query_condition($query) === $rule['match_query']);
    }

    /** Use the full source for generated previews and retain the old bare path for ordinary rules. */
    public static function source_example(array $rule): string
    {
        return $rule['source'] . (empty($rule['match_query']) ? '' : '?' . $rule['match_query']);
    }

    private static function prefix_length(array $rule): int
    {
        if (in_array($rule['mode'], self::LITERAL_MATCH_MODES, true)) {
            return strlen(rawurldecode($rule['source']));
        }
        $wildcard = strpos(self::dated_projection($rule['source']), '*');
        return $wildcard === false ? strlen($rule['source']) : $wildcard;
    }

    private static function order(array $a, array $b): int
    {
        $case_order = isset($a['ignore_case']) <=> isset($b['ignore_case']);
        return (self::MODE_ORDER[$a['mode']] <=> self::MODE_ORDER[$b['mode']])
            ?: ($a['mode'] === 'exact' ? $case_order : 0)
            ?: (self::prefix_length($b) <=> self::prefix_length($a))
            ?: (($a['priority'] ?? 0) <=> ($b['priority'] ?? 0))
            ?: $case_order
            ?: (isset($b['match_query']) <=> isset($a['match_query']))
            ?: (count($b['request_conditions'] ?? array()) <=> count($a['request_conditions'] ?? array()))
            ?: (isset($b['condition']) <=> isset($a['condition'])) ?: strcmp($a['id'], $b['id']);
    }

    /** An imported mod_alias pair can keep its file order or match disjoint paths. */
    public static function keeps_apache_precedence(array $earlier, array $later): bool
    {
        if ($earlier['id'] === $later['id']) { return false; }
        if (self::order($earlier, $later) < 0) { return true; }
        if ($earlier['mode'] === 'exact') {
            return self::source_captures($later, $earlier['source']) === null;
        }
        if ($later['mode'] === 'exact') {
            return self::source_captures($earlier, $later['source']) === null;
        }
        if ($earlier['mode'] === 'pattern') {
            return !self::destination_matches($earlier['source'], $later);
        }
        if ($later['mode'] === 'pattern') {
            return !self::destination_matches($later['source'], $earlier);
        }
        if ($earlier['mode'] === 'prefix' && $later['mode'] === 'prefix') {
            return self::source_captures($earlier, $later['source']) === null
                && self::source_captures($later, $earlier['source']) === null;
        }
        // A prefix or a fragment may overlap another fragment somewhere in its unbounded tail.
        return false;
    }

    public const SCHEDULE_FIELDS = array('starts_at', 'ends_at');

    public static function schedule_time(string $value): ?int
    {
        if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}$/D', $value) !== 1) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d\TH:i') !== $value) {
            return null;
        }
        $timestamp = filter_var($date->format('U'), FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
        return $timestamp === false ? null : $timestamp;
    }

    public static function valid_schedule(array $rule): bool
    {
        foreach (self::SCHEDULE_FIELDS as $key) {
            if (array_key_exists($key, $rule) && (!is_int($rule[$key]) || $rule[$key] < 1
                || $rule[$key] > 253402300740 || $rule[$key] % 60 !== 0)) {
                return false;
            }
        }
        return !isset($rule['starts_at'], $rule['ends_at']) || $rule['starts_at'] < $rule['ends_at'];
    }

    /** A slash separates category levels; an empty value leaves the rule uncategorized. */
    public static function category_path(string $value): ?string
    {
        if (strlen($value) > 820 || preg_match('/\p{C}/u', $value) !== 0) {
            return null;
        }
        $value = trim($value);
        if ($value === '') { return ''; }
        $parts = explode('/', $value);
        if (count($parts) > 4) { return null; }
        foreach ($parts as &$part) {
            $part = trim($part);
            if (preg_match('/^[\p{L}\p{N}][\p{L}\p{M}\p{N}\p{Pd} _.,&()+]{0,47}$/uD', $part) !== 1) {
                return null;
            }
        }
        unset($part);
        return implode('/', $parts);
    }

    public static function valid_category(array $rule): bool
    {
        return !array_key_exists('category', $rule) || (is_string($rule['category']) && $rule['category'] !== ''
            && self::category_path($rule['category']) === $rule['category']);
    }

    public static function active_at(array $rule, int $at): bool
    {
        return ($rule['enabled'] ?? true) && (!isset($rule['starts_at']) || $rule['starts_at'] <= $at)
            && (!isset($rule['ends_at']) || $at < $rule['ends_at']);
    }

    /** Validate the whole candidate set, including potential pattern-chain cycles. */
    public static function validate(array $input, array $external_origins = array())
    {
        if (!array_is_list($input) || count($input) > self::MAX_RULES) {
            return self::error('rules_limit');
        }
        $allowlist = self::allowlist($external_origins);
        if (is_wp_error($allowlist)) {
            return $allowlist;
        }
        $rules = array();
        $ids = array();
        $has_site = false;
        foreach ($input as $row) {
            if (!is_array($row) || array_diff(array_keys($row), array('id', 'mode', 'source', 'target', 'status', 'exclude',
                    'query_mode', 'query_allowlist', 'match_query', 'ignore_case', 'condition', 'enabled', 'priority', 'category',
                    'audience', 'signed_in_target', 'legal_notice', 'cache_seconds', 'request_conditions', Runevel_Redirect_Response_Headers::FIELD,
                    ...self::SCHEDULE_FIELDS))
                || !self::supported_mode($row['mode'] ?? null)
                || !is_string($row['source'] ?? null) || !is_int($row['status'] ?? null)
                || !in_array($row['status'], self::RESPONSE_STATUSES, true)) {
                return self::error('rule');
            }
            if (!self::valid_schedule($row)) {
                return self::error('schedule');
            }
            if (!self::valid_category($row)) {
                return self::error('category');
            }
            $audience = array_key_exists('audience', $row) ? $row['audience'] : 'everyone';
            if (!in_array($audience, self::AUDIENCES, true)) {
                return self::error('audience');
            }
            $ignore_case = $row['ignore_case'] ?? false;
            if (array_key_exists('ignore_case', $row) && !is_bool($row['ignore_case'])) {
                return self::error('case_mode');
            }
            $condition = $row['condition'] ?? null;
            if (array_key_exists('condition', $row) && !self::valid_condition_id($condition)) {
                return self::error('condition');
            }
            $request_conditions = array_key_exists('request_conditions', $row)
                ? Runevel_Redirect_Request_Conditions::normalize($row['request_conditions']) : array();
            if (is_wp_error($request_conditions)) { return $request_conditions; }
            if ($audience === 'guest' && in_array('role', array_column($request_conditions, 'type'), true)) {
                return self::error('request_conditions_role');
            }
            $source = self::source($row['source'], $row['mode']);
            if (is_wp_error($source)) {
                return $source;
            }
            $dated_permalink = $row['mode'] === 'pattern' && self::dated_permalink($source) !== 0;
            $captures = $dated_permalink ? 1 : count(array_filter(explode('/', $source), static fn($part) => $part === '*'));
            if (($row['mode'] === 'pattern' && $captures === 0) || $captures > self::MAX_WILDCARDS
                || ($dated_permalink && ($ignore_case || self::terminal_status($row['status']) || isset($row['signed_in_target'])))
                || self::pattern_protected('/' . ltrim($source, '/'), $ignore_case)) {
                return self::error('pattern');
            }
            $query_condition = null;
            if (array_key_exists('match_query', $row)) {
                if (!is_string($row['match_query'])) { return self::error('query'); }
                $query_condition = self::query_condition($row['match_query']);
                if (is_wp_error($query_condition)) { return $query_condition; }
            }
            $excluded = $row['exclude'] ?? array();
            if (!is_array($excluded) || !array_is_list($excluded) || count($excluded) > 50) {
                return self::error('exclude');
            }
            foreach ($excluded as &$path) {
                $path = is_string($path) ? self::path($path) : self::error('exclude');
                if (is_wp_error($path)) {
                    return $path;
                }
            }
            unset($path);
            $excluded = array_values(array_unique($excluded));
            sort($excluded, SORT_STRING);
            $query_mode = $row['query_mode'] ?? 'drop';
            $query_keys = $row['query_allowlist'] ?? array();
            $enabled = $row['enabled'] ?? true;
            $priority = $row['priority'] ?? 0;
            if (!in_array($query_mode, array('drop', 'preserve', 'preserve_lowercase', 'allowlist'), true) || !is_bool($enabled)
                || !is_int($priority) || $priority < 0 || $priority > 10000 || !is_array($query_keys)
                || !array_is_list($query_keys) || count($query_keys) > 20
                || ($query_mode === 'allowlist' ? $query_keys === array() : $query_keys !== array())) {
                return self::error('query_mode');
            }
            foreach ($query_keys as $key) {
                if (!is_string($key) || preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,63}$/D', $key) !== 1
                    || self::private_query_key($key)) {
                    return self::error('query_allowlist');
                }
            }
            $query_keys = array_values(array_unique($query_keys));
            sort($query_keys, SORT_STRING);
            $header_key = Runevel_Redirect_Response_Headers::FIELD;
            $headers = array_key_exists($header_key, $row)
                ? Runevel_Redirect_Response_Headers::validate($row[$header_key]) : array();
            if (is_wp_error($headers)) { return $headers; }
            if (isset($headers['strict-transport-security'])) { return self::error('response_headers'); }

            $cache = $row['cache_seconds'] ?? null;
            if (array_key_exists('cache_seconds', $row)
                && (!self::valid_cache_seconds($cache) || self::terminal_status($row['status']) || $row['mode'] === 'site')) {
                return self::error('cache_seconds');
            }
            $notice = array_key_exists('legal_notice', $row) ? self::legal_notice($row['legal_notice']) : '';
            if ($notice === null || ($notice !== '' && $row['status'] !== 451)) {
                return self::error('legal_notice');
            }
            $target = $row['target'] ?? '';
            $target = is_string($target) && $captures === 1 ? str_replace('{segment}', '{1}', $target) : $target;
            if ($row['status'] === 451 && $target !== '') { return self::error('legal_target'); }
            if (!is_string($target) || strlen($target) > 1024
                || preg_match('/[\x00-\x20\x7f]/', $target) === 1
                || (self::terminal_status($row['status']) && $target !== '')) {
                return self::error('target');
            }
            $destination = self::terminal_status($row['status']) ? array('url' => '', 'path' => '', 'external' => false)
                : self::destination($target, $captures, $allowlist, $row['mode'] === 'prefix' && str_ends_with($source, '/'), $dated_permalink);
            if (is_wp_error($destination)) {
                return $destination;
            }
            if (strlen($destination['url']) > 1024) { return self::error('target'); }
            $signed_in_destination = null;
            if (array_key_exists('signed_in_target', $row)) {
                $second = $row['signed_in_target'];
                if ($audience !== 'everyone' || $row['mode'] === 'site' || self::terminal_status($row['status'])
                    || !is_string($second) || $second === '' || strlen($second) > 1024
                    || preg_match('/[\x00-\x20\x7f]/', $second) === 1) {
                    return self::error('target');
                }
                if ($captures === 1) { $second = str_replace('{segment}', '{1}', $second); }
                $signed_in_destination = self::destination($second, $captures, $allowlist, $row['mode'] === 'prefix' && str_ends_with($source, '/'));
                if (is_wp_error($signed_in_destination)) { return $signed_in_destination; }
                if (strlen($signed_in_destination['url']) > 1024) { return self::error('target'); }
            }
            if ($row['mode'] === 'site') {
                if ($has_site || !$destination['external'] || $destination['path'] !== '/' || $ignore_case
                    || str_contains($destination['url'], '?')
                    || wp_parse_url($destination['url'], PHP_URL_HOST) === wp_parse_url(self::origin(), PHP_URL_HOST)) {
                    return self::error('site_move_target');
                }
                $has_site = true;
            }
            $id = self::rule_id($row['mode'], $source, $query_condition, $ignore_case, $condition, $request_conditions);
            if (isset($ids[$id]) || (isset($row['id']) && $row['id'] !== $id)) {
                return self::error('duplicate');
            }
            $ids[$id] = true;
            $rule = array('id' => $id, 'mode' => $row['mode'], 'source' => $source,
                // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Redirect URL-path exceptions for rule/CSV/editor data; this array is never passed to a WordPress query.
                'target' => $destination['url'], 'status' => $row['status'], 'exclude' => $excluded);
            // Omit defaults so existing approved records remain byte-canonical.
            if ($query_condition !== null) { $rule['match_query'] = $query_condition; }
            if ($ignore_case) { $rule['ignore_case'] = true; }
            if ($condition !== null) { $rule['condition'] = $condition; }
            if ($request_conditions !== array()) { $rule['request_conditions'] = $request_conditions; }
            if ($notice !== '') { $rule['legal_notice'] = $notice; }
            if ($cache !== null) { $rule['cache_seconds'] = $cache; }
            if ($headers !== array()) { $rule[$header_key] = $headers; }
            if ($query_mode !== 'drop') {
                $rule['query_mode'] = $query_mode;
            }
            if ($query_keys !== array()) {
                $rule['query_allowlist'] = $query_keys;
            }
            if (!$enabled) {
                $rule['enabled'] = false;
            }
            if ($priority !== 0) {
                $rule['priority'] = $priority;
            }
            foreach (self::SCHEDULE_FIELDS as $key) {
                if (isset($row[$key])) {
                    $rule[$key] = $row[$key];
                }
            }
            if (isset($row['category'])) {
                $rule['category'] = $row['category'];
            }
            if ($audience !== 'everyone') {
                $rule['audience'] = $audience;
            }
            if ($signed_in_destination !== null && $signed_in_destination['url'] !== $destination['url']) {
                $rule['signed_in_target'] = $signed_in_destination['url'];
            }
            $rules[] = $rule;
        }
        $varies_by_viewer = array_column($rules, 'audience') !== array() || array_column($rules, 'signed_in_target') !== array();
        $graphs = $varies_by_viewer ? array(self::rules_for_viewer($rules, false), self::rules_for_viewer($rules, true)) : array($rules);
        foreach ($graphs as $graph) {
            $checked = self::validate_graph($graph);
            if (is_wp_error($checked)) {
                return $checked;
            }
        }
        usort($rules, static fn($a, $b) => strcmp($a['id'], $b['id']));
        return array('rules' => $rules, 'allowlist' => $allowlist);
    }

    /** Explicit destination parameters take priority over forwarded public values of the same name. */
    private static function destination_query(string $fixed, string $incoming, array $rule): string
    {
        $mode = $rule['query_mode'] ?? 'drop';
        if ($mode === 'drop') { return $fixed; }
        $source = $mode === 'preserve_lowercase' ? strtolower($incoming) : $incoming;
        $public = self::safe_query($source, $mode === 'allowlist' ? $rule['query_allowlist'] : null);
        if ($fixed === '' || $public === '') { return $fixed . $public; }

        $pairs = explode('&', $fixed);
        $keys = array_fill_keys(array_map(static fn($pair) => explode('=', $pair, 2)[0], $pairs), true);
        $size = strlen($fixed);
        foreach (explode('&', $public) as $pair) {
            if (isset($keys[explode('=', $pair, 2)[0]])) { continue; }
            $size += strlen($pair) + 1;
            if (count($pairs) === 32 || $size > 2048) { break; }
            $pairs[] = $pair;
        }
        return implode('&', $pairs);
    }

    /** Determine whether a destination can reach another rule's exact query condition. */
    private static function query_destination_matches(array $rule, array $next, string $fixed): bool
    {
        if (!isset($next['match_query'])) { return true; }
        $incoming = $rule['match_query'] ?? implode('&', array_diff(explode('&', $next['match_query']), explode('&', $fixed)));
        return self::query_condition(self::destination_query($fixed, $incoming, $rule)) === $next['match_query'];
    }

    private static function validate_graph(array $rules): bool|WP_Error
    {
        $edges = array_fill(0, count($rules), array());
        $origin = self::origin();
        foreach ($rules as $index => $rule) {
            if (($rule['enabled'] ?? true) === false) {
                continue;
            }
            $parts = $rule['target'] !== '' ? wp_parse_url($rule['target']) : null;
            $target_origin = is_array($parts) ? strtolower(($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? ''))
                . (isset($parts['port']) ? ':' . $parts['port'] : '') : '';
            $pattern = is_array($parts) ? preg_replace('/\{[1-3]\}/', '*', $parts['path'] ?? '/') : '';
            foreach ($rules as $other => $next) {
                if (($next['enabled'] ?? true) === false) {
                    continue;
                }
                if ($index < $other && $rule['mode'] === $next['mode']
                    && isset($rule['ignore_case']) === isset($next['ignore_case'])
                    && isset($rule['condition']) === isset($next['condition'])
                    && count($rule['request_conditions'] ?? array()) === count($next['request_conditions'] ?? array())
                    && !Runevel_Redirect_Request_Conditions::conditions_disjoint($rule['request_conditions'] ?? array(),
                        $next['request_conditions'] ?? array())
                    && ($rule['priority'] ?? 0) === ($next['priority'] ?? 0)
                    && ($rule['match_query'] ?? null) === ($next['match_query'] ?? null)
                    && (self::prefix_length($rule) === self::prefix_length($next)
                        || (isset($rule['ignore_case']) && $rule['mode'] !== 'pattern'
                            && self::same_segment($rule['source'], $next['source'], true)))
                    && self::competing_sources($rule, $next)
                    && (isset($rule['ignore_case']) || $rule['mode'] !== 'exact'
                        || (!in_array($rule['source'], $next['exclude'], true)
                            && !in_array($next['source'], $rule['exclude'], true)))) {
                    return self::error('ambiguous');
                }
                if ($target_origin !== '' && $target_origin === $origin && self::destination_matches($pattern, $next)
                    && !in_array($pattern, $next['exclude'], true)
                    && self::query_destination_matches($rule, $next, $parts['query'] ?? '')) {
                    $edges[$index][] = $other;
                }
            }
        }
        $marks = array();
        $lengths = array();
        $visit = static function (int $node) use (&$visit, &$marks, &$lengths, $edges): int {
            if (($marks[$node] ?? '') === 'visiting') {
                return self::MAX_CHAIN + 1;
            }
            if (($marks[$node] ?? '') === 'done') {
                return $lengths[$node];
            }
            $marks[$node] = 'visiting';
            $length = 1;
            foreach ($edges[$node] as $next) {
                $length = max($length, 1 + $visit($next));
                if ($length > self::MAX_CHAIN) {
                    return $length;
                }
            }
            $marks[$node] = 'done';
            return $lengths[$node] = $length;
        };
        foreach (array_keys($rules) as $node) {
            if ($visit($node) > self::MAX_CHAIN) {
                return self::error('cycle_or_chain');
            }
        }
        return true;
    }

    public static function source_captures(array $rule, string $path): ?array
    {
        if (in_array($path, $rule['exclude'], true)) {
            return null;
        }
        $mode = $rule['mode'] ?? 'exact';
        if ($mode === 'site') {
            $root = self::site_home_path();
            return $root === $rule['source'] && ($path === rtrim($root, '/') || str_starts_with($path, $root))
                ? array() : null;
        }
        $ignore_case = $rule['ignore_case'] ?? false;
        if (in_array($mode, self::LITERAL_MATCH_MODES, true)) {
            return self::literal_match($mode, rawurldecode($rule['source']), rawurldecode($path), $ignore_case) ? array() : null;
        }
        if ($mode === 'pattern' && ($depth = self::dated_permalink($rule['source'])) !== 0) {
            return self::dated_capture($rule['source'], $path, $depth);
        }
        $source = explode('/', $rule['source']);
        $actual = explode('/', $path);
        if (count($source) !== count($actual)) {
            return null;
        }
        $captures = array();
        foreach ($source as $index => $segment) {
            if ($segment === '*' && $actual[$index] !== '') {
                $captures[] = $actual[$index];
            } elseif (!self::same_segment($segment, $actual[$index], $ignore_case)) {
                return null;
            }
        }
        return $captures;
    }

    /** True while an enabled scheduled rule still has an effect on this path. */
    public static function has_scheduled_source(array $rules, string $path, int $at, ?string $query = null): bool
    {
        foreach ($rules as $rule) {
            if (($rule['enabled'] ?? true) && (isset($rule['starts_at']) || isset($rule['ends_at']))
                && (!isset($rule['ends_at']) || $at < $rule['ends_at'])
                && ($query === null ? self::source_captures($rule, $path) !== null : self::source_matches($rule, $path, $query))) {
                return true;
            }
        }
        return false;
    }

    private static function visible_to(array $rule, bool $signed_in): bool
    {
        $audience = $rule['audience'] ?? 'everyone';
        return $audience === 'everyone' || $audience === ($signed_in ? 'signed_in' : 'guest');
    }

    public static function rules_for_viewer(array $rules, bool $signed_in): array
    {
        $visible = array();
        foreach ($rules as $rule) {
            if (!self::visible_to($rule, $signed_in)) { continue; }
            if ($signed_in && isset($rule['signed_in_target'])) { $rule['target'] = $rule['signed_in_target']; }
            $visible[] = $rule;
        }
        return $visible;
    }

    public static function has_audience_source(array $rules, string $path, int $at): bool
    {
        foreach ($rules as $rule) {
            if ((isset($rule['audience']) || isset($rule['signed_in_target']))
                && self::active_at($rule, $at) && self::source_captures($rule, $path) !== null) {
                return true;
            }
        }
        return false;
    }

    public static function has_condition_source(array $rules, string $path, int $at, ?string $query = null): bool
    {
        foreach ($rules as $rule) {
            if ((isset($rule['condition']) || isset($rule['request_conditions'])) && self::active_at($rule, $at)
                && ($query === null ? self::source_captures($rule, $path) !== null : self::source_matches($rule, $path, $query))) {
                return true;
            }
        }
        return false;
    }

    public static function has_query_source(array $rules, string $path, int $at): bool
    {
        foreach ($rules as $rule) {
            if (isset($rule['match_query']) && self::active_at($rule, $at) && self::source_captures($rule, $path) !== null) {
                return true;
            }
        }
        return false;
    }

    public static function match(array $rules, string $path, string $query = '', ?int $at = null, bool $signed_in = false,
        array $request_facts = array()): ?array
    {
        $at ??= time();
        $match = self::match_once($rules, $path, $query, $at, $signed_in, $request_facts);
        $origin = self::origin();
        if ($match === null || !str_starts_with($match['location'], $origin . '/')) { return $match; }

        $site = array_values(array_filter($rules, static fn(array $rule): bool => $rule['mode'] === 'site' && self::active_at($rule, $at)));
        if ($site === array()) { return $match; }
        $ordinary = array_values(array_filter($rules, static fn(array $rule): bool => $rule['mode'] !== 'site'));
        // Keep existing local mappings during a move, without introducing a second hop to the new domain.
        $chain = self::walk($ordinary, $path, $query, $at, $signed_in, $request_facts);
        if (is_wp_error($chain) || !isset($chain['terminal']) || !str_starts_with($chain['terminal'], $origin . '/')) { return $match; }
        $end = wp_parse_url($chain['terminal']);
        if (!is_array($end)) { return $match; }
        $moved = self::match_once($site, $end['path'] ?? '/', $end['query'] ?? '', $at, $signed_in, $request_facts);
        if ($moved !== null) { $match['location'] = $moved['location']; }
        return $match;
    }

    private static function match_once(array $rules, string $path, string $query, int $at, bool $signed_in,
        array $request_facts): ?array
    {
        if (self::protected_path($path)) {
            return null;
        }
        usort($rules, array(__CLASS__, 'order'));
        if (!$signed_in) { unset($request_facts['role']); }
        $canonical_query = null;
        foreach ($rules as $rule) {
            if (!self::active_at($rule, $at) || !self::visible_to($rule, $signed_in)) {
                continue;
            }
            $captures = self::source_captures($rule, $path);
            if ($captures === null) {
                continue;
            }
            if (isset($rule['match_query'])) {
                $canonical_query ??= self::query_condition($query);
                if ($canonical_query !== $rule['match_query']) { continue; }
            }
            if (!Runevel_Redirect_Request_Conditions::matches($rule['request_conditions'] ?? array(), $request_facts)
                || !self::condition_allows($rule, $path, $at, $signed_in)) { continue; }
            $target = $signed_in && isset($rule['signed_in_target']) ? $rule['signed_in_target'] : $rule['target'];
            if ($rule['mode'] === 'site') {
                $target = rtrim($target, '/') . $path;
            }
            if (str_contains($target, self::PATH_REMAINDER)) {
                $tail = array_slice(explode('/', $path), substr_count($rule['source'], '/'));
                $target = str_replace(self::PATH_REMAINDER, implode('/', $tail), $target);
                $expanded = wp_parse_url($target, PHP_URL_PATH);
                if (!is_string($expanded) || self::path($expanded) !== $expanded
                    || (str_starts_with($target, self::origin() . '/') && self::protected_path($expanded))) {
                    continue;
                }
            }
            foreach ($captures as $index => $value) {
                $target = str_replace('{' . ($index + 1) . '}', $value, $target);
            }
            if ($rule['mode'] === 'pattern' && ($depth = self::dated_permalink($rule['source'])) !== 0
                && !self::dated_target_matches($rule['source'], $path, $depth, $captures[0], $target)) {
                continue;
            }
            if (!self::terminal_status($rule['status']) && ($rule['query_mode'] ?? 'drop') !== 'drop') {
                [$destination, $fixed] = array_pad(explode('?', $target, 2), 2, '');
                $outgoing = self::destination_query($fixed, $query, $rule);
                $target = $destination . ($outgoing === '' ? '' : '?' . $outgoing);
            }
            return array('rule_id' => $rule['id'], 'status' => $rule['status'], 'location' => $target);
        }
        return null;
    }

    public static function trace(array $rules, string $url, ?int $at = null, bool $signed_in = false,
        array $request_facts = array())
    {
        $at ??= time();
        if (strlen($url) > 1024 || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            return self::error('sample');
        }
        $parts = wp_parse_url($url);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['fragment'])) {
            return self::error('sample');
        }
        $origin = isset($parts['host']) ? strtolower(($parts['scheme'] ?? '') . '://' . $parts['host'])
            . (isset($parts['port']) ? ':' . $parts['port'] : '') : self::origin();
        if ($origin !== self::origin()) {
            return self::error('sample_site');
        }
        $path = self::path($parts['path'] ?? '/');
        if (is_wp_error($path)) {
            return $path;
        }
        $query = self::safe_query($parts['query'] ?? '', null, true);
        if (is_wp_error($query)) {
            return $query;
        }
        $outcome = self::walk($rules, $path, $query, $at, $signed_in, $request_facts);
        return is_wp_error($outcome) ? $outcome : array('input' => $url) + $outcome;
    }

    /** Use the actual HTTP query for matching without returning it to a caller. */
    public static function can_follow(array $rules, string $path, string $query, int $at, bool $signed_in,
        array $request_facts = array()): bool
    {
        return !is_wp_error(self::walk($rules, $path, $query, $at, $signed_in, $request_facts));
    }

    private static function walk(array $rules, string $path, string $query, int $at, bool $signed_in,
        array $request_facts): array|WP_Error
    {
        $steps = array();
        $seen = array();
        for ($depth = 0; $depth <= self::MAX_CHAIN; $depth++) {
            $request = $path . ($query === '' ? '' : '?' . $query);
            if (isset($seen[$request])) {
                return self::error('cycle');
            }
            $seen[$request] = true;
            $matched = self::match($rules, $path, $query, $at, $signed_in, $request_facts);
            if ($matched === null) {
                return array('steps' => $steps, 'terminal' => self::origin() . $request,
                    'protected' => self::protected_path($path));
            }
            $steps[] = $matched;
            if (self::terminal_status($matched['status'])) {
                return array('steps' => $steps, 'terminal' => null, 'status' => $matched['status']);
            }
            $target = wp_parse_url($matched['location']);
            $target_origin = strtolower(($target['scheme'] ?? '') . '://' . ($target['host'] ?? ''))
                . (isset($target['port']) ? ':' . $target['port'] : '');
            if ($target_origin !== self::origin()) {
                return array('steps' => $steps, 'terminal' => $matched['location'], 'external' => true);
            }
            $path = $target['path'] ?? '/';
            $query = $target['query'] ?? '';
        }
        return self::error('chain_limit');
    }

    /** Strict CSV merges by stable source identity, so replay cannot duplicate a rule. */
    public static function import_csv(string $csv, array $existing, array $allowlist)
    {
        if ($csv === '' || strlen($csv) > self::MAX_CSV || preg_match('//u', $csv) !== 1 || str_contains($csv, "\0")) {
            return self::error('csv');
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local php://temp CSV stream for native parsing/serialization; this is not a plugin-directory or remote filesystem write.
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            return self::error('csv');
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Local php://temp CSV stream for native parsing/serialization; this is not a plugin-directory or remote filesystem write.
        fwrite($stream, str_starts_with($csv, "\xEF\xBB\xBF") ? substr($csv, 3) : $csv);
        rewind($stream);
        try {
            $header = fgetcsv($stream, 8192, ',', '"', '');
            $legacy = $header === array('mode', 'source', 'target', 'status', 'exclude');
            $required = array('source', 'target', 'status', 'query_mode', 'enabled');
            if (!$legacy && (!is_array($header) || array_slice($header, 0, 5) !== $required
                || count(array_unique($header)) !== count($header)
                || array_diff(array_slice($header, 5), array('priority', 'exclude', 'query_allowlist', ...self::SCHEDULE_FIELDS,
                    'category', 'audience', 'signed_in_target', 'mode', 'match_query', 'ignore_case', 'condition', 'request_conditions',
                    'legal_notice', 'cache_seconds', Runevel_Redirect_Response_Headers::FIELD)))) {
                return self::error('csv_header');
            }
            $statuses = array_map('strval', self::RESPONSE_STATUSES);
            $merged = array();
            foreach ($existing as $rule) {
                $key = self::rule_id($rule['mode'], $rule['source'], $rule['match_query'] ?? null,
                    $rule['ignore_case'] ?? false, $rule['condition'] ?? null, $rule['request_conditions'] ?? array());
                $merged[$key] = $rule;
            }
            $count = 0;
            while (($values = fgetcsv($stream, 8192, ',', '"', '')) !== false) {
                if ($values === array(null)) {
                    continue;
                }
                if (++$count > self::MAX_RULES || count($values) !== count($header)) {
                    return self::error('csv_row');
                }
                $columns = array_combine($header, $values);
                if (!in_array($columns['status'], $statuses, true)
                    || (!$legacy && !in_array($columns['enabled'], array('0', '1'), true))
                    || (isset($columns['priority']) && preg_match('/^(?:0|[1-9][0-9]{0,4})$/D', $columns['priority']) !== 1)) {
                    return self::error('csv_row');
                }
                $mode = $columns['mode'] ?? '';
                if ($mode === '' && !$legacy) {
                    $mode = str_contains($columns['source'], '*') || str_contains($columns['source'], '{segment}')
                        || self::dated_permalink($columns['source']) !== 0 ? 'pattern' : 'exact';
                }
                $source = self::source($columns['source'], $mode);
                if (is_wp_error($source)) {
                    return $source;
                }
                $query_condition = null;
                if (isset($columns['match_query']) && $columns['match_query'] !== '') {
                    if ($columns['match_query'][0] !== '?') { return self::error('query'); }
                    $query_condition = self::query_condition(substr($columns['match_query'], 1));
                    if (is_wp_error($query_condition)) { return $query_condition; }
                }
                $case_mode = $columns['ignore_case'] ?? '0';
                if (!in_array($case_mode, array('0', '1'), true)) { return self::error('case_mode'); }
                $ignore_case = $case_mode === '1';
                $condition = $columns['condition'] ?? '';
                if ($condition !== '' && !self::valid_condition_id($condition)) { return self::error('condition'); }
                $request_conditions = self::csv_request_conditions($columns['request_conditions'] ?? '');
                if (is_wp_error($request_conditions)) { return $request_conditions; }
                $key = self::rule_id($mode, $source, $query_condition, $ignore_case, $condition === '' ? null : $condition,
                    $request_conditions);
                $previous = $merged[$key] ?? array();
                $row = array('mode' => $mode, 'source' => $source, 'target' => $columns['target'],
                    // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Redirect URL-path exceptions for rule/CSV/editor data; this array is never passed to a WordPress query.
                    'status' => (int) $columns['status'], 'exclude' => array_key_exists('exclude', $columns)
                        ? ($columns['exclude'] === '' ? array() : explode('|', $columns['exclude'])) : ($previous['exclude'] ?? array()));
                if ($query_condition !== null) { $row['match_query'] = $query_condition; }
                if ($ignore_case) { $row['ignore_case'] = true; }
                if ($condition !== '') { $row['condition'] = $condition; }
                if ($request_conditions !== array()) { $row['request_conditions'] = $request_conditions; }
                if (array_key_exists('legal_notice', $columns)) {
                    $notice = $columns['legal_notice'];
                    $row['legal_notice'] = str_starts_with($notice, "'") ? substr($notice, 1) : $notice;
                } elseif ($row['status'] === 451 && isset($previous['legal_notice'])) {
                    $row['legal_notice'] = $previous['legal_notice'];
                }
                if (array_key_exists('cache_seconds', $columns)) {
                    $cache = $columns['cache_seconds'];
                    if ($cache !== '') {
                        if (preg_match('/^(?:0|[1-9][0-9]{0,7})$/D', $cache) !== 1) { return self::error('cache_seconds'); }
                        $row['cache_seconds'] = (int) $cache;
                    }
                } elseif (!self::terminal_status($row['status']) && $mode !== 'site' && isset($previous['cache_seconds'])) {
                    $row['cache_seconds'] = $previous['cache_seconds'];
                }
                $header_key = Runevel_Redirect_Response_Headers::FIELD;
                if (array_key_exists($header_key, $columns)) {
                    if ($columns[$header_key] !== '') {
                        try {
                            $row[$header_key] = (array) Runevel_Strict_Json::decode_object($columns[$header_key], 4);
                        } catch (JsonException | InvalidArgumentException) {
                            return self::error('response_headers');
                        }
                    }
                } elseif (isset($previous[$header_key])) {
                    $row[$header_key] = $previous[$header_key];
                }
                if (!$legacy) {
                    $row['query_mode'] = $columns['query_mode'];
                    $row['enabled'] = $columns['enabled'] === '1';
                    $row['priority'] = isset($columns['priority']) ? (int) $columns['priority'] : ($previous['priority'] ?? 0);
                    $row['query_allowlist'] = $columns['query_mode'] === 'allowlist'
                        ? (isset($columns['query_allowlist']) ? explode('|', $columns['query_allowlist'])
                            : ($previous['query_allowlist'] ?? array())) : array();
                }
                foreach (self::SCHEDULE_FIELDS as $field) {
                    if (!array_key_exists($field, $columns)) {
                        if (isset($previous[$field])) { $row[$field] = $previous[$field]; }
                    } elseif ($columns[$field] !== '') {
                        $stamp = self::schedule_time($columns[$field]);
                        if ($stamp === null) { return self::error('schedule'); }
                        $row[$field] = $stamp;
                    }
                }
                $category = self::category_path($columns['category'] ?? $previous['category'] ?? '');
                if ($category === null) { return self::error('category'); }
                if ($category !== '') { $row['category'] = $category; }
                $audience = $columns['audience'] ?? $previous['audience'] ?? 'everyone';
                if ($audience !== '' && $audience !== 'everyone') { $row['audience'] = $audience; }
                $signed_in_target = $columns['signed_in_target'] ?? $previous['signed_in_target'] ?? '';
                if ($signed_in_target !== '' && in_array($audience, array('', 'everyone'), true) && !self::terminal_status($row['status'])
                    && $row['mode'] !== 'site') { $row['signed_in_target'] = $signed_in_target; }
                elseif (($columns['signed_in_target'] ?? '') !== '') { return self::error('target'); }
                if (isset($merged[$key]['id'])) {
                    $row['id'] = $merged[$key]['id'];
                }
                $merged[$key] = $row;
            }
            return self::validate(array_values($merged), $allowlist);
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local php://temp CSV stream for native parsing/serialization; this is not a plugin-directory or remote filesystem write.
            fclose($stream);
        }
    }

    private static function csv_request_conditions(string $field): array|WP_Error
    {
        if ($field === '') { return array(); }
        $json = '{"rules":' . $field . '}';
        try {
            $value = Runevel_Strict_Json::decode_object($json, 5);
            if (!is_array($value->rules ?? null)) { return self::error('request_conditions'); }
            $rows = json_decode($json, true, 5, JSON_THROW_ON_ERROR)['rules'];
        } catch (JsonException | InvalidArgumentException) {
            return self::error('request_conditions');
        }
        return Runevel_Redirect_Request_Conditions::normalize($rows);
    }

    public static function export_csv(array $rules): string
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local php://temp CSV stream for native parsing/serialization; this is not a plugin-directory or remote filesystem write.
        $stream = fopen('php://temp', 'w+b');
        $header = array('source', 'target', 'status', 'query_mode', 'enabled');
        foreach (array('priority', 'exclude', 'query_allowlist', ...self::SCHEDULE_FIELDS, 'category', 'audience') as $extra) {
            foreach ($rules as $rule) {
                if (!empty($rule[$extra])) {
                    $header[] = $extra;
                    break;
                }
            }
        }
        if (array_column($rules, 'signed_in_target') !== array()) { $header[] = 'signed_in_target'; }
        if (array_column($rules, 'match_query') !== array()) { $header[] = 'match_query'; }
        if (array_column($rules, 'ignore_case') !== array()) { $header[] = 'ignore_case'; }
        if (array_column($rules, 'condition') !== array()) { $header[] = 'condition'; }
        if (array_column($rules, 'request_conditions') !== array()) { $header[] = 'request_conditions'; }
        if (array_column($rules, 'legal_notice') !== array()) { $header[] = 'legal_notice'; }
        if (array_column($rules, 'cache_seconds') !== array()) { $header[] = 'cache_seconds'; }
        $header_key = Runevel_Redirect_Response_Headers::FIELD;
        if (array_column($rules, $header_key) !== array()) { $header[] = $header_key; }
        if (array_intersect(array_column($rules, 'mode'), array_merge(self::LITERAL_MATCH_MODES, array('site'))) !== array()) {
            $header[] = 'mode';
        }
        fputcsv($stream, $header, ',', '"', '', "\n");
        foreach ($rules as $rule) {
            $columns = array('source' => $rule['source'], 'target' => $rule['target'], 'status' => $rule['status'],
                'query_mode' => $rule['query_mode'] ?? 'drop', 'enabled' => ($rule['enabled'] ?? true) ? '1' : '0',
                // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Redirect URL-path exceptions for rule/CSV/editor data; this array is never passed to a WordPress query.
                'priority' => $rule['priority'] ?? 0, 'exclude' => implode('|', $rule['exclude']),
                'query_allowlist' => implode('|', $rule['query_allowlist'] ?? array()));
            foreach (self::SCHEDULE_FIELDS as $field) {
                $columns[$field] = isset($rule[$field]) ? gmdate('Y-m-d\TH:i', $rule[$field]) : '';
            }
            $columns['category'] = $rule['category'] ?? '';
            $columns['audience'] = $rule['audience'] ?? 'everyone';
            $columns['signed_in_target'] = $rule['signed_in_target'] ?? '';
            $columns['mode'] = $rule['mode'];
            $columns['match_query'] = isset($rule['match_query']) ? '?' . $rule['match_query'] : '';
            $columns['ignore_case'] = isset($rule['ignore_case']) ? '1' : '0';
            $columns['condition'] = $rule['condition'] ?? '';
            $columns['request_conditions'] = isset($rule['request_conditions']) ? wp_json_encode($rule['request_conditions']) : '';
            // Prefix public text as a spreadsheet literal and remove this marker on CSV import.
            $columns['legal_notice'] = isset($rule['legal_notice']) ? "'" . $rule['legal_notice'] : '';
            $columns['cache_seconds'] = isset($rule['cache_seconds']) ? (string) $rule['cache_seconds'] : '';
            $columns[$header_key] = isset($rule[$header_key]) ? wp_json_encode($rule[$header_key]) : '';
            fputcsv($stream, array_map(static fn($key) => $columns[$key], $header), ',', '"', '', "\n");
        }
        rewind($stream);
        $bytes = stream_get_contents($stream);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local php://temp CSV stream for native parsing/serialization; this is not a plugin-directory or remote filesystem write.
        fclose($stream);
        return $bytes;
    }
}
