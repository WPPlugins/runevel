<?php

declare(strict_types=1);

if (!defined('ABSPATH')) { exit; }

/** Canonicalize explicitly configured public origins without relying on forwarded headers. */
final class Runevel_Redirect_Origins
{
    public const CONFIG = 'origin_redirects';
    public const MAX_ALIASES = 24;

    public static function normalize(string $value): ?string
    {
        $value = strtolower(trim($value));
        if (strlen($value) > 280 || preg_match(
            '#\A(https?)://(\[[a-f0-9:.]+\]|[a-z0-9-]+(?:[.][a-z0-9-]+)*)(?::([0-9]{1,5}))?/?\z#D',
            $value, $match) !== 1) {
            return null;
        }

        [, $scheme, $host] = $match;
        if (str_starts_with($host, '[')) {
            if (filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) { return null; }
            $host = '[' . inet_ntop(inet_pton(substr($host, 1, -1))) . ']';
        } elseif (strlen($host) > 253 || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            return null;
        }
        $default_port = $scheme === 'https' ? 443 : 80;
        $port = isset($match[3]) && $match[3] !== '' ? (int) $match[3] : $default_port;
        return $port > 0 && $port <= 65535
            ? $scheme . '://' . $host . ($port === $default_port ? '' : ':' . $port) : null;
    }

    public static function can_swap_www(string $canonical): bool
    {
        $host = wp_parse_url($canonical, PHP_URL_HOST);
        return is_string($host) && str_contains(self::other_www($host), '.')
            && filter_var($host, FILTER_VALIDATE_IP) === false
            && self::normalize('https://' . self::other_www($host)) !== null;
    }

    private static function other_www(string $host): string
    {
        return str_starts_with($host, 'www.') ? substr($host, 4) : 'www.' . $host;
    }

    public static function validate(array $proposal, string $canonical): array|WP_Error
    {
        if ($proposal === array()) { return array(); }
        if (count($proposal) !== 4 || !is_array($proposal['aliases'] ?? null) || !array_is_list($proposal['aliases'])
            || count($proposal['aliases']) > self::MAX_ALIASES || !is_bool($proposal['https'] ?? null)
            || !is_bool($proposal['www'] ?? null) || !is_bool($proposal['keep_query'] ?? null)
            || ($canonical = self::normalize($canonical)) === null
            || ($proposal['https'] && !str_starts_with($canonical, 'https://'))
            || ($proposal['www'] && !self::can_swap_www($canonical))) {
            return Runevel_Redirect_Model::error('origin_invalid');
        }
        $aliases = array();
        foreach ($proposal['aliases'] as $value) {
            $alias = is_string($value) ? self::normalize($value) : null;
            if ($alias === null || $alias === $canonical
                || (str_starts_with($alias, 'https://') && str_starts_with($canonical, 'http://'))) {
                return Runevel_Redirect_Model::error('origin_invalid');
            }
            $aliases[$alias] = true;
        }
        if (!$aliases && !$proposal['https'] && !$proposal['www']) { return array(); }
        ksort($aliases, SORT_STRING);
        return array('aliases' => array_keys($aliases), 'https' => $proposal['https'],
            'www' => $proposal['www'], 'keep_query' => $proposal['keep_query']);
    }

    public static function sources(array $config, string $canonical): array
    {
        if ($config === array()) { return array(); }
        $parts = wp_parse_url($canonical);
        $sources = $config['aliases'];
        if ($config['https']) {
            $sources[] = 'http://' . $parts['host'];
        }
        if ($config['www']) {
            $other = self::other_www($parts['host']);
            $port = isset($parts['port']) ? ':' . $parts['port'] : '';
            $sources[] = self::normalize($parts['scheme'] . '://' . $other . $port);
            if ($config['https']) { $sources[] = 'http://' . $other; }
        }
        $sources = array_values(array_unique($sources));
        sort($sources, SORT_STRING);
        return $sources;
    }

    public static function has_move(array $rules): bool
    {
        foreach ($rules as $rule) {
            if ($rule['mode'] === 'site' && ($rule['enabled'] ?? true)) { return true; }
        }
        return false;
    }

    public static function location(array $config, string $canonical, string $scheme, string $authority,
        string $method, string $path, string $query): ?string
    {
        if ($config === array() || !in_array($method, array('GET', 'HEAD'), true)
            || preg_match('#\A[-.:\[\]A-Za-z0-9]+\z#D', $authority) !== 1
            || self::protected_request($path, $query)) {
            return null;
        }
        $incoming = self::normalize($scheme . '://' . $authority);
        if ($incoming === null || $incoming === self::normalize($canonical)
            || !in_array($incoming, self::sources($config, $canonical), true)) {
            return null;
        }
        $forward = $config['keep_query'] ? Runevel_Redirect_Model::safe_query($query) : '';
        return $canonical . $path . ($forward === '' ? '' : '?' . $forward);
    }

    private static function protected_request(string $path, string $query): bool
    {
        $root = Runevel_Redirect_Model::site_home_path();
        if ($root === null || ($path !== rtrim($root, '/') && !str_starts_with($path, $root))
            || Runevel_Redirect_Model::protected_path($path)
            || array_intersect(explode('/', strtolower(rawurldecode($path))), array('wp-content', 'wp-includes'))) {
            return true;
        }
        foreach (explode('&', $query) as $pair) {
            $name = strtolower(urldecode(explode('=', $pair, 2)[0]));
            if (in_array($name, array('rest_route', 'wc-ajax', 'wc-api', 'doing_wp_cron', 'preview'), true)) { return true; }
        }
        return false;
    }
}
