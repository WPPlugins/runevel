<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Imports candidates only. Publication remains actor-bound preview/approval/confirm. */
final class Runevel_Schema_Import
{
    private const MAX_RESPONSE_BYTES = 1048576;

    public static function candidate_bytes(int $post_id, string $json)
    {
        return Runevel_Schema_Graph::import_candidate($post_id, $json);
    }

    /** Return the exact HTTP URL after sanitizing and checking its URI components. */
    public static function approved_url(string $value): ?string
    {
        return self::approved_url_parts($value) === null ? null : $value;
    }

    private static function approved_url_parts(string $value): ?array
    {
        if ($value === '' || strlen($value) > 2048 || esc_url_raw($value, array('http', 'https')) !== $value) {
            return null;
        }

        $parts = wp_parse_url($value);
        if (!is_array($parts)) { return null; }
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        $default_port = $scheme === 'https' ? 443 : 80;
        if (!in_array($scheme, array('http', 'https'), true)
            || ($parts['port'] ?? $default_port) !== $default_port
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || strlen($host) > 253
            || preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $host) !== 1) {
            return null;
        }

        // RFC 3986 pchar, plus the separators allowed in each component. Percent escapes must be complete.
        $path = $parts['path'] ?? '';
        $query = $parts['query'] ?? '';
        if (($path !== '' && !str_starts_with($path, '/'))
            || preg_match('~^(?:[a-zA-Z0-9._\x7e!$&\x27()*+,;=:@/-]|%[a-fA-F0-9]{2})*$~D', $path) !== 1
            || preg_match('~^(?:[a-zA-Z0-9._\x7e!$&\x27()*+,;=:@/?-]|%[a-fA-F0-9]{2})*$~D', $query) !== 1) {
            return null;
        }
        return $parts;
    }

    /** Pin all DNS authorization to the actual cURL connection, never a later DNS lookup.
     * https://curl.se/libcurl/c/CURLOPT_RESOLVE.html
     * Optional dependency injection is for native transport boundary tests, not HTTP inputs.
     */
    public static function public_url(int $post_id, string $url, string $explicit_url,
        ?callable $resolver = null, ?callable $transport = null)
    {
        if (!current_user_can('runevel_manage_settings') || !current_user_can('edit_post', $post_id)) {
            return self::error('forbidden', 403);
        }
        if ($url === '' || !hash_equals($url, $explicit_url)) {
            return self::error('url_approval', 400);
        }
        $parts = self::approved_url_parts($url);
        if ($parts === null) { return self::error('url', 400); }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if ($transport === null && !self::curl_available()) { return self::error('curl', 503); }
        $resolver = $resolver ?? static function (string $name): array {
            // Native DNS outages become the caller's structured refusal, without leaking PHP warnings.
            $previous = null;
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Production DNS warning-to-refusal boundary; restores the previous handler in finally and performs no debug output or logging.
            $previous = set_error_handler(static function (int $level, string $message, string $file, int $line) use (&$previous): bool {
                if ($level === E_WARNING && str_starts_with($message, 'dns_get_record():')) {
                    throw new RuntimeException('dns_lookup_failed');
                }
                return is_callable($previous) && $previous($level, $message, $file, $line) !== false;
            }, E_WARNING);
            try {
                $records = dns_get_record($name, DNS_A | DNS_AAAA);
            } finally {
                restore_error_handler();
            }
            $addresses = array();
            foreach (is_array($records) ? $records : array() as $record) {
                if (isset($record['ip'])) {
                    $addresses[] = $record['ip'];
                }
                if (isset($record['ipv6'])) {
                    $addresses[] = $record['ipv6'];
                }
            }
            return array_values(array_unique($addresses));
        };
        try {
            $addresses = $resolver($host);
        } catch (Throwable $exception) {
            return self::error('dns', 400);
        }
        if (!is_array($addresses) || count($addresses) < 1 || count($addresses) > 64) {
            return self::error('dns', 400);
        }
        foreach ($addresses as $address) {
            if (!is_string($address) || !self::public_ip($address)) {
                return self::error('private_destination', 400);
            }
        }
        sort($addresses, SORT_STRING);
        $request = array('url' => $url, 'host' => $host, 'port' => $port, 'pinned_ip' => $addresses[0]);
        try {
            $response = $transport === null ? self::fetch($request) : $transport($request);
        } catch (Throwable $exception) {
            return self::error('transport', 400);
        }
        if (is_wp_error($response)) {
            return $response;
        }
        // Redirects require a fresh, explicit URL selection; no automatic second request.
        if (!is_array($response) || ($response['status'] ?? 0) !== 200
            || !is_string($response['body'] ?? null) || strlen($response['body']) > self::MAX_RESPONSE_BYTES) {
            return self::error('response', 400);
        }
        $body = $response['body'];
        if (preg_match('/^\s*(?:\{|\[)/', $body) === 1) {
            return self::candidate_bytes($post_id, $body);
        }
        if (!class_exists('DOMDocument', false)) {
            return self::error('html_parser', 503);
        }
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            if (trim($body) === '' || !$dom->loadHTML($body, LIBXML_NONET)) {
                return self::error('html', 400);
            }
            // Read ASCII encoding declarations before extracting any imported values.
            // HTTP charset takes precedence; undeclared HTML must be valid UTF-8.
            $encoding = 'UTF-8';
            $content_type = is_string($response['content_type'] ?? null) ? $response['content_type'] : '';
            if (preg_match('/(?:^|;)\s*charset\s*=\s*["\x27]?([a-zA-Z0-9._-]+)/i', $content_type, $match) === 1) {
                $encoding = $match[1];
            } else {
                foreach ($dom->getElementsByTagName('meta') as $meta) {
                    if ($meta->hasAttribute('charset')) {
                        $encoding = trim($meta->getAttribute('charset'));
                        break;
                    }
                    if (strcasecmp(trim($meta->getAttribute('http-equiv')), 'Content-Type') === 0
                        && preg_match('/(?:^|;)\s*charset\s*=\s*["\x27]?([a-zA-Z0-9._-]+)/i', $meta->getAttribute('content'), $match) === 1) {
                        $encoding = $match[1];
                        break;
                    }
                }
            }
            if (preg_match('/^[a-zA-Z0-9._-]{1,40}$/D', $encoding) !== 1) {
                return self::error('html_encoding', 400);
            }
            if (!in_array(strtolower($encoding), array('utf-8', 'utf8'), true)) {
                if (!function_exists('iconv')) {
                    return self::error('html_encoding', 400);
                }
                $body = @iconv($encoding, 'UTF-8', $body);
            }
            if (!is_string($body) || preg_match('//u', $body) !== 1 || strlen($body) > self::MAX_RESPONSE_BYTES) {
                return self::error('html_encoding', 400);
            }
            // libxml otherwise falls back to Latin-1 or reuses the old meta charset
            // after conversion. The first declaration pins the normalized DOM to UTF-8.
            if (!$dom->loadHTML('<meta charset="UTF-8">' . $body, LIBXML_NONET)) {
                return self::error('html', 400);
            }
            $nodes = array();
            $bytes = 0;
            foreach ($dom->getElementsByTagName('script') as $script) {
                if (strtolower(trim($script->getAttribute('type'))) !== 'application/ld+json') {
                    continue;
                }
                $raw = $script->textContent;
                $bytes += strlen($raw);
                if ($bytes > Runevel_Schema_Graph::MAX_BYTES) {
                    return self::error('size', 400);
                }
                $value = Runevel_Schema_Graph::decode_json($raw, str_starts_with(ltrim($raw), '['));
                if (!is_array($value)) {
                    return self::error('json', 400);
                }
                $context = $value['@context'] ?? 'https://schema.org';
                if (!in_array($context, array('https://schema.org', 'https://schema.org/',
                    'http://schema.org', 'http://schema.org/'), true)) {
                    return self::error('context', 400);
                }
                if (isset($value['@graph'])) {
                    $entries = $value['@graph'];
                } elseif (array_is_list($value)) {
                    $entries = $value;
                } else {
                    unset($value['@context']);
                    $entries = array($value);
                }
                if (!is_array($entries) || !array_is_list($entries)) {
                    return self::error('json', 400);
                }
                foreach ($entries as $entry) {
                    $nodes[] = $entry;
                    if (count($nodes) > Runevel_Schema_Graph::MAX_NODES) {
                        return self::error('size', 400);
                    }
                }
            }
            $json = Runevel_Schema_Graph::serialize(array('@context' => 'https://schema.org', '@graph' => $nodes));
            return $json === null ? self::error('json', 400) : self::candidate_bytes($post_id, $json);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private static function public_ip(string $ip): bool
    {
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (defined('FILTER_FLAG_GLOBAL_RANGE')) {
            $flags |= FILTER_FLAG_GLOBAL_RANGE;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, $flags) === false) {
            return false;
        }
        $packed = inet_pton($ip);
        if (!is_string($packed)) {
            return false;
        }
        $excluded = strlen($packed) === 4
            ? array('0.0.0.0/8', '100.64.0.0/10', '192.0.0.0/24', '192.0.2.0/24',
                '192.88.99.0/24', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/3')
            : array('2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20');
        // IPv6 global unicast only; mapped/translation/local forms cannot tunnel to private IPv4.
        if (strlen($packed) === 16 && (ord($packed[0]) & 0xe0) !== 0x20) {
            return false;
        }
        foreach ($excluded as $cidr) {
            [$network, $bits] = explode('/', $cidr);
            $base = inet_pton($network);
            $full = intdiv((int) $bits, 8);
            $remaining = (int) $bits % 8;
            if (substr($packed, 0, $full) === substr($base, 0, $full)
                && ($remaining === 0 || (ord($packed[$full]) & (0xff << (8 - $remaining)))
                    === (ord($base[$full]) & (0xff << (8 - $remaining))))) {
                return false;
            }
        }
        return true;
    }

    private static function curl_available(): bool
    {
        return function_exists('curl_init') && function_exists('curl_setopt_array')
            && class_exists('WpOrg\\Requests\\Transport\\Curl');
    }

    /** Use the WordPress HTTP API, retaining the IP approved before the request. */
    private static function fetch(array $request)
    {
        if (!self::curl_available()) { return self::error('curl', 503); }
        $prepared = false;
        $pinned = false;
        $prepare = static function (&$url, &$headers, &$data, &$type, &$options) use ($request, &$prepared): void {
            if ($url !== $request['url'] || $type !== 'GET') {
                throw new RuntimeException('schema_import_request_changed');
            }
            // A socket fallback would lose CURLOPT_RESOLVE and must never be selected.
            $options['transport'] = new \WpOrg\Requests\Transport\Curl();
            $options['proxy'] = null;
            $options['verify'] = ABSPATH . WPINC . '/certificates/ca-bundle.crt';
            $options['verifyname'] = true;
            $options['follow_redirects'] = false;
            $options['timeout'] = 10;
            $options['connect_timeout'] = 3;
            $options['max_bytes'] = self::MAX_RESPONSE_BYTES + 1;
            $prepared = true;
        };
        $pin = static function ($handle, $args, $url) use ($request, &$pinned): void {
            if ($url !== $request['url']) { throw new RuntimeException('schema_import_url_changed'); }
            $ip = str_contains($request['pinned_ip'], ':') ? '[' . $request['pinned_ip'] . ']' : $request['pinned_ip'];
            // WordPress documents cURL options in this request-scoped HTTP API hook.
            // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- IP pinning in http_api_curl; WordPress owns the request and response.
            if (!curl_setopt_array($handle, array(
                CURLOPT_RESOLVE => array($request['host'] . ':' . $request['port'] . ':' . $ip),
                CURLOPT_PROXY => '', CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            ))) { throw new RuntimeException('schema_import_pin_failed'); }
            $pinned = true;
        };
        add_action('requests-requests.before_request', $prepare, PHP_INT_MAX, 5);
        add_action('http_api_curl', $pin, PHP_INT_MAX, 3);
        try {
            // public_url already validates every DNS address and pins one; do not resolve it again here.
            $response = wp_remote_get($request['url'], array(
                'timeout' => 10, 'redirection' => 0, 'cookies' => array(), 'sslverify' => true,
                'user-agent' => 'Runevel/1.1 schema-import', 'limit_response_size' => self::MAX_RESPONSE_BYTES + 1,
            ));
            if (is_wp_error($response)) { return self::error('transport', 400); }
            if (!$prepared || !$pinned) { return self::error('transport', 400); }
            $body = wp_remote_retrieve_body($response);
            if (strlen($body) > self::MAX_RESPONSE_BYTES) { return self::error('size', 400); }
            return array('status' => (int) wp_remote_retrieve_response_code($response), 'body' => $body,
                'content_type' => (string) wp_remote_retrieve_header($response, 'content-type'));
        } finally {
            remove_action('requests-requests.before_request', $prepare, PHP_INT_MAX);
            remove_action('http_api_curl', $pin, PHP_INT_MAX);
        }
    }

    private static function error(string $code, int $status): WP_Error
    {
        $message = match ($code) {
            'curl' => 'error.php_curl',
            'html_parser' => 'error.php_dom',
            'dns', 'transport', 'response' => 'error.read_unavailable',
            default => $status === 403 ? 'error.forbidden' : 'seo.error.schema_type',
        };
        if ($message === 'error.read_unavailable') { $status = 503; }
        return new WP_Error('navira_schema_import_' . $code, Runevel_Copy::text($message),
            array('status' => $status, 'field' => 'import', 'reason' => $code));
    }
}
