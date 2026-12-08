<?php

declare(strict_types=1);

if (!defined('ABSPATH')) { exit; }

/** Public response metadata. Redirect, cookie, cache and authentication headers remain owned by their handlers. */
final class Runevel_Redirect_Response_Headers
{
    public const CONFIG = 'site_response_headers';
    public const FIELD = 'response_headers';
    private const MAX_HEADERS = 12;

    private const ENUMS = array(
        'x-content-type-options' => array('nosniff'),
        'x-frame-options' => array('DENY', 'SAMEORIGIN'),
        'referrer-policy' => array('no-referrer', 'same-origin', 'strict-origin', 'strict-origin-when-cross-origin'),
        'cross-origin-resource-policy' => array('same-origin', 'same-site', 'cross-origin'),
        'access-control-allow-methods' => array('GET, HEAD, OPTIONS'),
    );

    public static function parse(string $input): array|WP_Error
    {
        if (strlen($input) > 7500) { return Runevel_Redirect_Model::error('response_headers'); }
        $headers = array();
        foreach (preg_split('/\r\n|\n/', $input) ?: array() as $line) {
            if (trim($line, ' ') === '') { continue; }
            $pair = explode(':', $line, 2);
            $name = strtolower(trim($pair[0], ' '));
            if (count($pair) !== 2 || array_key_exists($name, $headers)) {
                return Runevel_Redirect_Model::error('response_headers');
            }
            $headers[$name] = trim($pair[1], ' ');
        }
        return self::validate($headers);
    }

    public static function validate(mixed $headers): array|WP_Error
    {
        if (!is_array($headers) || count($headers) > self::MAX_HEADERS) {
            return Runevel_Redirect_Model::error('response_headers');
        }
        $valid = array();
        foreach ($headers as $key => $value) {
            $name = is_string($key) ? strtolower($key) : '';
            if (preg_match('/\A[a-z][a-z0-9-]{1,62}\z/D', $name) !== 1
                || !is_string($value) || preg_match('/\A[\x20-\x7e]{1,512}\z/D', $value) !== 1 || isset($valid[$name])) {
                return Runevel_Redirect_Model::error('response_headers');
            }
            $value = self::value($name, trim($value, ' '));
            if ($value === null || $value === '') { return Runevel_Redirect_Model::error('response_headers'); }
            $valid[$name] = $value;
        }
        if (isset($valid['access-control-allow-methods']) && !isset($valid['access-control-allow-origin'])) {
            return Runevel_Redirect_Model::error('response_headers');
        }
        ksort($valid, SORT_STRING);
        return $valid;
    }

    private static function value(string $name, string $value): ?string
    {
        if (isset(self::ENUMS[$name])) {
            if ($name === 'x-frame-options') { $value = strtoupper($value); }
            return in_array($value, self::ENUMS[$name], true) ? $value : null;
        }
        if ($name === 'access-control-allow-origin') {
            $origin = Runevel_Redirect_Origins::normalize($value);
            return $origin;
        }
        if ($name === 'strict-transport-security') {
            if (preg_match('/\Amax-age=([1-9][0-9]{0,7})(; includeSubDomains)?\z/D', $value, $matches) !== 1) { return null; }
            return (int) $matches[1] <= 31536000 ? $value : null;
        }
        if ($name === 'x-robots-tag') { return $value; }
        if (!str_starts_with($name, 'x-')) { return null; }
        // These names belong to server routing, method overrides, security controls or internal protocols.
        if (preg_match('/\Ax-(?:accel-|sendfile|send-file|lighttpd-|forwarded-|real-ip|original-|rewrite-|http-method|http-status|runevel(?:-|$)|navira(?:-|$)|frame-|content-type-|xss-|powered-by|redirect-by|pingback)/D', $name) === 1) {
            return null;
        }
        return $value;
    }

    public static function combine(array $global, array $rule, bool $https): array
    {
        $headers = array_replace($global, $rule);
        if (!$https) { unset($headers['strict-transport-security']); }
        ksort($headers, SORT_STRING);
        return $headers;
    }

    public static function lines(array $headers): string
    {
        $lines = array();
        foreach ($headers as $name => $value) {
            $lines[] = self::display_name($name) . ': ' . $value;
        }
        return implode("\n", $lines);
    }

    public static function display_name(string $name): string
    {
        return implode('-', array_map('ucfirst', explode('-', $name)));
    }

    public static function digest(array $headers): string
    {
        return hash('sha256', wp_json_encode($headers));
    }

    public static function emit(array $fields): array
    {
        if (!$fields || headers_sent()) { return array(); }
        $existing = array();
        foreach (headers_list() as $line) {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) { $existing[strtolower($parts[0])][] = trim($parts[1]); }
        }
        $emitted = array();
        foreach ($fields as $name => $value) {
            if (!isset($existing[$name])) {
                header(self::display_name($name) . ': ' . $value);
            } elseif ($existing[$name] !== array($value)) {
                continue;
            }
            $emitted[$name] = $value;
        }
        return $emitted;
    }
}
