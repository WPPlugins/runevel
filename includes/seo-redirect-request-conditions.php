<?php

declare(strict_types=1);

if (!defined('ABSPATH')) { exit; }

/** Match public request details without storing the details of individual visits. */
final class Runevel_Redirect_Request_Conditions
{
    public const FIELD = 'request_conditions';
    public const TYPES = array('role', 'referrer', 'agent', 'cookie', 'ip', 'server', 'header', 'locale');
    public const MAX = 12;
    private const AGENTS = array(
        '@mobile' => array('sample' => 'android mobile', 'tokens' => array('android', 'iphone', 'ipad', 'mobile', 'opera mini')),
        '@feed' => array('sample' => 'feedreader rss', 'tokens' => array('feed', 'rss', 'bloglines')),
        '@library' => array('sample' => 'curl/fixture', 'tokens' => array('curl', 'wget', 'urllib', 'okhttp', 'libwww-perl', 'guzzle')),
    );

    public static function normalize(mixed $rows): array|WP_Error
    {
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > self::MAX) {
            return Runevel_Redirect_Model::error('request_conditions');
        }
        $conditions = array();
        foreach ($rows as $row) {
            if (!is_array($row) || count($row) !== 2 || !is_string($row['type'] ?? null)
                || !is_string($row['value'] ?? null) || strlen($row['value']) > 320) {
                return Runevel_Redirect_Model::error('request_conditions');
            }
            $type = $row['type'];
            $raw = trim($row['value']);
            if ($type === '' && $raw === '') { continue; }

            $value = match ($type) {
                'role' => self::role_list($raw),
                'referrer' => self::referrer($raw, false),
                'agent' => self::agent($raw, 100),
                'cookie', 'header' => self::key_value($raw, $type),
                'ip' => self::ip($raw),
                'server' => self::server($raw),
                'locale' => self::locale($raw),
                default => null,
            };
            if ($value === null) { return Runevel_Redirect_Model::error('request_conditions'); }
            $key = in_array($type, array('cookie', 'header'), true) ? $type . ':' . explode('=', $value, 2)[0] : $type;
            if (isset($conditions[$key])) { return Runevel_Redirect_Model::error('request_conditions_duplicate'); }
            $conditions[$key] = array('type' => $type, 'value' => $value);
        }
        ksort($conditions, SORT_STRING);
        return array_values($conditions);
    }

    private static function role_list(string $raw): ?string
    {
        $roles = array_values(array_unique(array_map('trim', explode(',', strtolower($raw)))));
        if ($roles === array() || count($roles) > 8) { return null; }
        foreach ($roles as $role) {
            if (preg_match('/\A[a-z][a-z0-9_-]{0,49}\z/D', $role) !== 1) { return null; }
        }
        sort($roles, SORT_STRING);
        return implode(',', $roles);
    }

    private static function referrer(string $raw, bool $incoming): ?string
    {
        if (strlen($raw) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $raw) === 1) { return null; }
        $parts = wp_parse_url($raw);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || (!$incoming && isset($parts['query']))) { return null; }
        $origin = Runevel_Redirect_Origins::normalize($parts['scheme'] . '://' . $parts['host']
            . (isset($parts['port']) ? ':' . $parts['port'] : ''));
        $path = Runevel_Redirect_Model::path($parts['path'] ?? '/');
        return $origin === null || is_wp_error($path) ? null : $origin . ($path === '/' ? '' : $path);
    }

    private static function agent(string $value, int $limit): ?string
    {
        $value = strtolower(trim($value));
        return $value !== '' && strlen($value) <= $limit && preg_match('/\A[\x20-\x7e]+\z/D', $value) === 1
            && (!str_starts_with($value, '@') || isset(self::AGENTS[$value])) ? $value : null;
    }

    private static function key_value(string $value, string $type): ?string
    {
        [$name, $expected] = array_pad(explode('=', $value, 2), 2, null);
        $name = trim($name);
        if ($type === 'header') {
            $name = strtolower($name);
            if (preg_match('/\A[a-z][a-z0-9-]{0,63}\z/D', $name) !== 1) { return null; }
        }
        if (preg_match('/\A[a-zA-Z][a-zA-Z0-9_.-]{0,63}\z/D', $name) !== 1
            || preg_match('/auth|token|secret|pass|csrf|nonce|session|(?:^|[_.-])key(?:$|[_.-])|wordpress|wp[-_]|forwarded|cookie|signature|credential/i', $name)
            || ($type === 'header' && !str_starts_with($name, 'x-')
                && !in_array($name, array('accept', 'accept-language', 'sec-fetch-dest', 'sec-fetch-mode', 'sec-fetch-site', 'sec-ch-ua-mobile'), true))) {
            return null;
        }
        if ($expected === null) { return $name; }
        $expected = trim($expected);
        if (preg_match('/\A[-a-zA-Z0-9 ._,;=\/"?+]{1,96}\z/D', $expected) !== 1) { return null; }
        return $name . '=' . $expected;
    }

    private static function ip(string $value): ?string
    {
        [$address, $suffix] = array_pad(explode('/', $value, 2), 2, null);
        $bytes = filter_var($address, FILTER_VALIDATE_IP) === false ? false : inet_pton($address);
        if ($bytes === false) { return null; }
        $bits = 8 * strlen($bytes);
        if ($suffix !== null && (preg_match('/\A(?:0|[1-9][0-9]{0,2})\z/D', $suffix) !== 1 || (int) $suffix > $bits)) {
            return null;
        }
        $prefix = $suffix === null ? $bits : (int) $suffix;
        $address = inet_ntop(self::mask($bytes, $prefix));
        return $address . ($prefix === $bits ? '' : '/' . $prefix);
    }

    private static function mask(string $bytes, int $prefix): string
    {
        $result = '';
        foreach (str_split($bytes) as $position => $byte) {
            $bits = min(8, max(0, $prefix - $position * 8));
            $result .= chr(ord($byte) & ((0xff << (8 - $bits)) & 0xff));
        }
        return $result;
    }

    private static function server(string $value): ?string
    {
        $normalized = Runevel_Redirect_Origins::normalize('http://' . $value);
        return $normalized === null ? null : substr($normalized, strlen('http://'));
    }

    private static function locale(string $value): ?string
    {
        if (preg_match('/\A[a-zA-Z]{2,3}(?:[-_][a-zA-Z0-9]{2,8}){0,3}\z/D', $value) !== 1) { return null; }
        return str_replace('_', '-', strtolower($value));
    }

    public static function roles_available(array $conditions): bool
    {
        foreach ($conditions as $row) {
            if ($row['type'] !== 'role') { continue; }
            $roles = wp_roles();
            foreach (explode(',', $row['value']) as $role) {
                if (!$roles->is_role($role)) { return false; }
            }
        }
        return true;
    }

    public static function facts(array $rules): array
    {
        $facts = array();
        foreach ($rules as $rule) {
            foreach ($rule[self::FIELD] ?? array() as $row) {
                $type = $row['type'];
                if ($type === 'header' || $type === 'cookie') {
                    $name = explode('=', $row['value'], 2)[0];
                    if (array_key_exists($name, $facts[$type] ?? array())) { continue; }
                    $options = array('options'=>array('regexp'=>'/\A[^\x00-\x1f\x7f]{0,2048}\z/D'));
                    $header = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
                    $value = $type === 'cookie'
                        ? (isset($_COOKIE[$name]) && is_string($_COOKIE[$name]) ? filter_var(wp_unslash($_COOKIE[$name]), FILTER_VALIDATE_REGEXP, $options) : null)
                        : (isset($_SERVER[$header]) && is_string($_SERVER[$header]) ? filter_var(wp_unslash($_SERVER[$header]), FILTER_VALIDATE_REGEXP, $options) : null);
                    $facts[$type][$name] = is_string($value) ? trim($value) : null;
                } elseif (!array_key_exists($type, $facts)) {
                    $facts[$type] = match ($type) {
                        'role' => (array) wp_get_current_user()->roles,
                        'referrer' => self::referrer(self::server_field('HTTP_REFERER'), true),
                        'agent' => self::agent(self::server_field('HTTP_USER_AGENT'), 2048),
                        'ip' => self::ip(self::server_field('REMOTE_ADDR')),
                        'server' => self::server(self::server_field('SERVER_NAME')),
                        'locale' => self::locale(determine_locale()),
                        default => null,
                    };
                }
            }
        }
        return $facts;
    }

    private static function server_field(string $key): string
    {
        if (!isset($_SERVER[$key]) || !is_string($_SERVER[$key])) { return ''; }
        $value = filter_var(wp_unslash($_SERVER[$key]), FILTER_VALIDATE_REGEXP, array('options'=>array('regexp'=>'/\A[^\x00-\x1f\x7f]{0,8192}\z/D')));
        return is_string($value) ? $value : '';
    }

    /** Construct a sample from saved settings. No real visitor details enter the signed preview. */
    public static function example(array $conditions): array
    {
        $facts = array();
        foreach ($conditions as $row) {
            $type = $row['type'];
            $value = $row['value'];
            if ($type === 'header' || $type === 'cookie') {
                [$name, $expected] = array_pad(explode('=', $value, 2), 2, null);
                $facts[$type][$name] = $expected ?? 'fixture';
            } else {
                $facts[$type] = match ($type) {
                    'role' => array(explode(',', $value)[0]),
                    'ip' => explode('/', $value)[0],
                    'agent' => self::AGENTS[$value]['sample'] ?? $value,
                    default => $value,
                };
            }
        }
        return $facts;
    }

    public static function matches(array $conditions, array $facts): bool
    {
        foreach ($conditions as $row) {
            $type = $row['type'];
            $value = $row['value'];
            $actual = $facts[$type] ?? null;
            if ($actual === null) { return false; }
            $matched = match ($type) {
                'role' => array_intersect(explode(',', $value), $actual) !== array(),
                'referrer' => $actual === $value
                    || (wp_parse_url($value, PHP_URL_PATH) === null && str_starts_with($actual, $value . '/')),
                'agent' => self::matches_agent($value, $actual),
                'cookie', 'header' => self::matches_pair($value, $actual),
                'ip' => self::matches_ip($value, $actual),
                default => $value === $actual,
            };
            if (!$matched) { return false; }
        }
        return true;
    }

    public static function conditions_disjoint(array $a, array $b): bool
    {
        foreach ($a as $first) {
            foreach ($b as $second) {
                if ($first['type'] !== $second['type'] || $first['value'] === $second['value']) { continue; }
                $left = $first['value'];
                $right = $second['value'];
                $disjoint = match ($first['type']) {
                    'locale', 'server' => true,
                    'referrer' => !str_starts_with($left, $right . '/') && !str_starts_with($right, $left . '/'),
                    'ip' => !self::matches_ip($left, explode('/', $right)[0])
                        && !self::matches_ip($right, explode('/', $left)[0]),
                    'cookie', 'header' => str_contains($left, '=') && str_contains($right, '=')
                        && explode('=', $left, 2)[0] === explode('=', $right, 2)[0],
                    default => false,
                };
                if ($disjoint) { return true; }
            }
        }
        return false;
    }

    private static function matches_agent(string $value, string $actual): bool
    {
        foreach (self::AGENTS[$value]['tokens'] ?? array($value) as $token) {
            if (str_contains($actual, $token)) { return true; }
        }
        return false;
    }

    private static function matches_pair(string $value, array $actual): bool
    {
        [$name, $expected] = array_pad(explode('=', $value, 2), 2, null);
        return is_string($actual[$name] ?? null) && ($expected === null || $expected === $actual[$name]);
    }

    private static function matches_ip(string $network, string $actual): bool
    {
        [$address, $prefix] = array_pad(explode('/', $network, 2), 2, null);
        $base = inet_pton($address);
        $actual = inet_pton($actual);
        return $base !== false && $actual !== false && strlen($base) === strlen($actual)
            && $base === self::mask($actual, $prefix === null ? strlen($base) * 8 : (int) $prefix);
    }
}
