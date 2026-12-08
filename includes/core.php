<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class Runevel_Site{
    private static ?string $profile_override = null;

    public static function request_method(): string
    {
        if (!isset($_SERVER['REQUEST_METHOD']) || !is_string($_SERVER['REQUEST_METHOD'])) { return ''; }
        $method = filter_var(wp_unslash($_SERVER['REQUEST_METHOD']), FILTER_VALIDATE_REGEXP,
            array('options'=>array('regexp'=>'/\A[A-Z]{1,32}\z/D')));
        return is_string($method) ? $method : '';
    }

    public static function reject_request(WP_Error $error): void
    {
        $data = $error->get_error_data();
        $status = is_array($data) ? (int) ($data['status'] ?? 409) : 409;
        if ($status < 400 || $status > 599) {
            $status = 409;
        }
        wp_die(esc_html($error->get_error_message()), '', array('response' => (int) $status));
    }

    public static function credential_crypto_available(): bool
    {
        return function_exists('openssl_encrypt') && function_exists('openssl_decrypt')
            && function_exists('openssl_get_cipher_methods')
            && in_array('aes-256-gcm', openssl_get_cipher_methods(), true);
    }

    public static function is_public_post_editor(string $hook): bool
    {
        if (!in_array($hook, array('post.php', 'post-new.php'), true)) {
            return false;
        }
        $type = get_current_screen()?->post_type;
        return is_string($type) && $type !== '' && get_post_type_object($type)?->public === true;
    }

    /** Both names dispatch to the same callback; authorization remains in the handler. */
    public static function register_client_action(string $hook, $callback, int $priority = 10, int $accepted_args = 1): void
    {
        add_action($hook, $callback, $priority, $accepted_args);
        if (preg_match('/^((?:admin_post|wp_ajax)_(?:nopriv_)?)runevel_([a-z0-9_]+)$/D', $hook, $parts)) {
            add_action($parts[1] . 'navira_' . $parts[2], $callback, $priority, $accepted_args);
        }
    }

    public static function screen_post_url(string $view): string
    {
        return add_query_arg(array('page' => 'runevel', 'view' => $view), admin_url('admin.php'));
    }

    /** Dispatch the same authenticated form on a registered admin page. */
    public static function register_screen_posts(string $controller, array $actions): void
    {
        foreach ($actions as $action => [$handler, $view, $capability]) {
            self::register_client_action('admin_post_' . $action, static function () use ($view, $capability): void {
                if (!current_user_can($capability)) {
                    wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
                }
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Exact method comparison; no command is run on this route.
                if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
                    wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 405));
                }
                nocache_headers();
                wp_safe_redirect(self::screen_post_url($view), 307);
                exit;
            });
        }

        $dispatch = static function () use ($controller, $actions): void {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Exact method comparison.
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
                return;
            }
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- This selects only a registered handler. The handler checks capability and its action nonce before doing work.
            $action = isset($_POST['action']) && is_string($_POST['action']) ? sanitize_key(wp_unslash($_POST['action'])) : '';
            if (str_starts_with($action, 'navira_')) {
                $action = 'runevel_' . substr($action, 7);
            }
            if (isset($actions[$action])) {
                $controller::{$actions[$action][0]}();
            }
        };
        add_action('load-toplevel_page_runevel', $dispatch);
        add_action('load-admin_page_navira', $dispatch);
    }

    /** Map a current dispatch name to the existing nonce and handler action context. */
    public static function legacy_client_action(string $action): string
    {
        return str_starts_with($action, 'runevel_') ? 'navira_' . substr($action, 8) : $action;
    }

    /** Read an explicit client field under its current or previous name. */
    public static function client_field(array $input, string $legacy): mixed
    {
        $current = 'runevel_' . substr($legacy, 7);
        if (!array_key_exists($current, $input)) {
            return $input[$legacy] ?? null;
        }
        if (array_key_exists($legacy, $input) && $input[$legacy] !== $input[$current]) {
            return null;
        }
        return $input[$current];
    }

    /** Read a selected raw query value; the owning view validates and unslashes it. */
    public static function client_query(string $legacy): mixed
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Read-only URL selectors; the caller applies the original per-field guards.
        return str_starts_with($legacy, 'navira_') ? self::client_field($_GET, $legacy) : ($_GET[$legacy] ?? null);
    }

    /** Give existing view parsers the selected values without changing request globals. */
    public static function client_query_values(array $query, array $fields): array
    {
        foreach ($fields as $field) {
            $value = self::client_field($query, $field);
            if ($value === null) {
                unset($query[$field]);
            } else {
                $query[$field] = $value;
            }
        }
        return $query;
    }

    /** Select the exact posted nonce field without changing its native action scope. */
    public static function client_nonce_field(string $legacy): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Selection and type checks only; the caller's native check_admin_referer verifies the nonce before any command.
        $request = $_REQUEST;
        $current = 'runevel_' . substr($legacy, 7);
        $field = array_key_exists($current, $request) ? $current : $legacy;
        if (($field === $current && array_key_exists($legacy, $request)
                && $request[$legacy] !== $request[$current])
            || !is_string($request[$field] ?? '')) {
            wp_die(esc_html(Runevel_Copy::text('error.nonce')), '', array('response' => 403));
        }
        return $field;
    }

    /** Emit the current header and the same value under the previous local protocol name. */
    public static function send_protocol_header(string $name, string $value): void
    {
        header('X-Runevel-' . $name . ': ' . $value);
        header('X-Navira-' . $name . ': ' . $value);
    }

    private static function consistent_protocol_value($current, $legacy): string
    {
        if ($current === null) {
            return is_string($legacy) ? $legacy : '';
        }
        if (!is_string($current) || ($legacy !== null && $legacy !== $current)) {
            return '';
        }
        return $current;
    }

    /** Read one present header without repairing any byte covered by the signature. */
    private static function read_signed_probe_alias(string $name, string $pattern): ?string
    {
        if (!isset($_SERVER[$name])) {
            return null;
        }
        if (!is_string($_SERVER[$name])) {
            return '';
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Check the original bytes against the bounded signature grammar before unslashing and sanitizing.
        $original = $_SERVER[$name];
        if (strlen($original) > 124 || preg_match($pattern, $original) !== 1) {
            return '';
        }
        $value = sanitize_text_field(wp_unslash($original));
        return $value === $original ? $value : '';
    }

    /** Both accepted aliases have a closed grammar. The probe verifies freshness and HMAC. */
    public static function signed_probe_header(string $suffix): string
    {
        $pattern = match ($suffix) {
            'NAVIGATION_PROBE' => '/^[0-9]{10}:[a-f0-9]{48}:[a-f0-9]{64}$/D',
            'REDIRECT_PROBE' => '/^[0-9]{10}:(?:[a-f0-9]{48}:)?[a-f0-9]{64}$/D',
            default => null,
        };
        if ($pattern === null) { return ''; }
        return self::consistent_protocol_value(
            self::read_signed_probe_alias('HTTP_X_RUNEVEL_' . $suffix, $pattern),
            self::read_signed_probe_alias('HTTP_X_NAVIRA_' . $suffix, $pattern)
        );
    }

    public static function probe_response_header(array $response, string $suffix): string
    {
        $current = wp_remote_retrieve_header($response, 'x-runevel-' . $suffix);
        $legacy = wp_remote_retrieve_header($response, 'x-navira-' . $suffix);
        return self::consistent_protocol_value($current === '' ? null : $current, $legacy === '' ? null : $legacy);
    }

    /** Register the current API route and the same guarded legacy entry point. */
    public static function register_api_route(string $route, array $args): void
    {
        register_rest_route('runevel/v1', $route, $args);
        register_rest_route('navira/v1', $route, $args);
    }

    public static function profile(): string
    {
        if (self::$profile_override !== null) {
            return self::$profile_override;
        }
        $host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
        $profile = sanitize_key((string) apply_filters('navira_site_profile', 'wordpress', $host));
        return $profile !== '' ? $profile : 'wordpress';
    }

    public static function site_url(): string
    {
        $default = home_url('/');
        $url = (string) apply_filters('navira_site_url', $default, self::profile());
        $parts = wp_parse_url($url);
        if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), array('http', 'https'), true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return $default;
        }
        $origin = strtolower((string) $parts['scheme']) . '://' . strtolower((string) $parts['host']);
        if (isset($parts['port'])) {
            $origin .= ':' . (int) $parts['port'];
        }
        $path = '/' . trim((string) ($parts['path'] ?? '/'), '/');
        return $origin . ($path === '/' ? '/' : $path . '/');
    }

    public static function host(): string
    {
        return strtolower((string) wp_parse_url(self::site_url(), PHP_URL_HOST));
    }

    public static function canonical_url(string $url): string
    {
        $url = trim($url);
        $parts = wp_parse_url($url);
        $base = wp_parse_url(self::site_url());
        if (!is_array($parts) || !is_array($base)
            || strtolower((string) ($parts['scheme'] ?? '')) !== strtolower((string) ($base['scheme'] ?? ''))
            || strtolower((string) ($parts['host'] ?? '')) !== strtolower((string) ($base['host'] ?? ''))
            || (int) ($parts['port'] ?? 0) !== (int) ($base['port'] ?? 0)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return '';
        }
        $path = (string) ($parts['path'] ?? '/');
        $decoded = rawurldecode($path);
        if ($path === '' || $path[0] !== '/' || str_contains($decoded, '..') || preg_match('/[\x00-\x1F]/', $decoded)) {
            return '';
        }
        $base_path = '/' . trim((string) ($base['path'] ?? '/'), '/');
        if ($base_path !== '/' && $path !== $base_path && !str_starts_with($path, $base_path . '/')) {
            return '';
        }
        $query = '';
        if (isset($parts['query'])) {
            $query_path = $path !== '/' && str_ends_with($path, '/') ? substr($path, 0, -1) : $path;
            if ($query_path !== $base_path) {
                return '';
            }
            $raw_query = (string) $parts['query'];
            if (preg_match('/^(p|page_id|cat)=([1-9][0-9]*)$/D', $raw_query, $match) === 1) {
                $query = '?' . $match[1] . '=' . $match[2];
            } else {
                $query = self::native_plain_query($url, $raw_query);
                if ($query === '') {
                    return '';
                }
            }
        }
        $origin = strtolower((string) $base['scheme']) . '://' . strtolower((string) $base['host']);
        if (isset($base['port'])) {
            $origin .= ':' . (int) $base['port'];
        }
        $canonical_path = $path === '/' ? $origin . '/' : $origin . '/' . trim($path, '/') . '/';
        return $canonical_path . $query;
    }

    private static function native_plain_query(string $url, string $query): string
    {
        if (preg_match('/^([a-z][a-z0-9_-]{0,63})=([^&=#]{1,255})$/D', $query, $match) !== 1) {
            return '';
        }
        $slug = rawurldecode($match[2]);
        if ($slug === '' || preg_match('/[\x00-\x1F\x7F]/', $slug) === 1) {
            return '';
        }
        foreach (get_post_types(array('public' => true), 'objects') as $type => $object) {
            if (!is_string($object->query_var) || $object->query_var !== $match[1]) {
                continue;
            }
            $post = get_page_by_path($slug, OBJECT, (string) $type);
            if ($post instanceof WP_Post && $post->post_type === $type
                && get_permalink($post) === $url) {
                return '?' . $query;
            }
        }
        foreach (get_taxonomies(array('public' => true), 'objects') as $type => $object) {
            if (!is_string($object->query_var) || $object->query_var !== $match[1]) {
                continue;
            }
            $term = get_term_by('slug', $slug, (string) $type);
            if ($term instanceof WP_Term && get_term_link($term, (string) $type) === $url) {
                return '?' . $query;
            }
        }
        return '';
    }

    public static function url_for_path(string $path): string
    {
        $base = wp_parse_url(self::site_url());
        if (!is_array($base)) {
            return '';
        }
        $origin = strtolower((string) $base['scheme']) . '://' . strtolower((string) $base['host']);
        if (isset($base['port'])) {
            $origin .= ':' . (int) $base['port'];
        }
        $base_path = trim((string) ($base['path'] ?? '/'), '/');
        $relative = trim($path, '/');
        $combined = implode('/', array_filter(array($base_path, $relative), static fn(string $part): bool => $part !== ''));
        return $origin . ($combined === '' ? '/' : '/' . $combined . '/');
    }

    /** @return array<int,string> */
    public static function registry_sources(): array
    {
        $defaults = array('home', 'posts', 'pages', 'categories');
        foreach (get_post_types(array('public' => true), 'names') as $post_type) {
            $post_type = sanitize_key((string) $post_type);
            if ($post_type !== '' && !in_array($post_type, array('post', 'page', 'attachment'), true)) {
                $defaults[] = $post_type;
            }
        }
        $sources = apply_filters('navira_registry_sources', $defaults, self::profile());
        $sources = is_array($sources) ? array_values(array_unique(array_filter(array_map('sanitize_key', $sources)))) : $defaults;
        return $sources ?: $defaults;
    }

    public static function registry_source_priority(string $source): int
    {
        $position = array_search($source, self::registry_sources(), true);
        return $position === false ? 1000 : ((int) $position + 1) * 10;
    }

    public static function post_type_for_source(string $source): ?string
    {
        $defaults = array('posts' => 'post', 'pages' => 'page');
        foreach (get_post_types(array('public' => true), 'names') as $post_type) {
            $post_type = sanitize_key((string) $post_type);
            if ($post_type !== '' && !in_array($post_type, array('post', 'page', 'attachment'), true)) {
                $defaults[$post_type] = $post_type;
            }
        }
        $map = apply_filters('navira_registry_post_types', $defaults, self::profile());
        $post_type = is_array($map) ? sanitize_key((string) ($map[$source] ?? '')) : '';
        return $post_type === '' ? null : $post_type;
    }

    public static function registry_kind_for_source(string $source): string
    {
        $defaults = array('home' => 'home', 'posts' => 'page', 'pages' => 'page', 'categories' => 'category');
        foreach (get_post_types(array('public' => true), 'names') as $post_type) {
            $post_type = sanitize_key((string) $post_type);
            if ($post_type !== '' && !in_array($post_type, array('post', 'page', 'attachment'), true)) {
                $defaults[$post_type] = $post_type;
            }
        }
        $map = apply_filters('navira_registry_kinds_by_source', $defaults, self::profile());
        return sanitize_key((string) (is_array($map) ? ($map[$source] ?? 'page') : 'page')) ?: 'page';
    }

    /** @return array<int,string> */
    public static function registry_kinds(): array
    {
        $defaults = array('page', 'category', 'home');
        foreach (get_post_types(array('public' => true), 'names') as $post_type) {
            $post_type = sanitize_key((string) $post_type);
            if ($post_type !== '' && $post_type !== 'attachment') {
                $defaults[] = $post_type;
            }
        }
        $defaults = array_values(array_unique($defaults));
        $kinds = apply_filters('navira_registry_kinds', $defaults, self::profile());
        return is_array($kinds) ? array_values(array_unique(array_filter(array_map('sanitize_key', $kinds)))) : $defaults;
    }

    public static function candidate_url(string $topic): string
    {
        global $wpdb;
        $slug = sanitize_title($topic);
        $legacy = self::canonical_url(self::url_for_path('navira/' . $slug));
        $registered = Runevel_Registry::has_url($legacy);
        if ($wpdb->last_error !== '') { throw new RuntimeException('registry_storage'); }
        $table = Runevel_Storage::table_names()['page_plans'];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A stored plan may already own the historical route even before its target is published.
        $existing = $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE target_url=%s AND state<>%s LIMIT 1', $table, $legacy, 'stale'));
        if ($wpdb->last_error !== '') { throw new RuntimeException('page_plan_storage'); }
        $default = $registered || $existing !== null || url_to_postid($legacy) !== 0
            ? $legacy : self::url_for_path('runevel/' . $slug);
        $candidate = (string) apply_filters('navira_candidate_url', $default, $topic, self::profile());
        return self::canonical_url($candidate);
    }

    /** @return array<int,string> */
    public static function allowed_candidate_post_types(): array
    {
        $defaults = array('page');
        $types = apply_filters('navira_candidate_post_types', $defaults, self::profile());
        return is_array($types) ? array_values(array_unique(array_filter(array_map('sanitize_key', $types)))) : $defaults;
    }

    /** @return array{host:string,keyLocation:string} */
    public static function indexnow_identity(string $key): array
    {
        return array('host' => self::host(), 'keyLocation' => rtrim(self::site_url(), '/') . '/' . $key . '.txt');
    }

    /** @return array<string,mixed> */
    public static function capabilities(): array
    {
        $post_types = array();
        foreach (self::registry_sources() as $source) {
            $post_type = self::post_type_for_source($source);
            if ($post_type !== null) {
                $post_types[$source] = $post_type;
            }
        }
        return array(
            'profile' => self::profile(),
            'site_url' => self::site_url(),
            'host' => self::host(),
            'registry_sources' => self::registry_sources(),
            'registry_post_types' => $post_types,
            'catalog_adapter' => 'filter',
            'candidate_post_types' => self::allowed_candidate_post_types(),
            'indexnow_host' => self::host(),
        );
    }

    public static function set_profile_for_testing(?string $profile): void
    {
        if ($profile !== null && ($profile === '' || sanitize_key($profile) !== $profile)) {
            throw new InvalidArgumentException('site_profile');
        }
        self::$profile_override = $profile;
    }
}

final class Runevel_Strict_Json
{
    private string $source;
    private int $length;
    private int $position = 0;
    private int $max_depth;

    private function __construct(string $source, int $max_depth = 32)
    {
        $this->source = $source;
        $this->length = strlen($source);
        $this->max_depth = $max_depth;
    }

    /** @return array<string,mixed> */
    public static function decode(string $source): array
    {
        if (str_starts_with($source, "\xEF\xBB\xBF")) {
            $source = substr($source, 3);
        }
        if ($source === '' || preg_match('//u', $source) !== 1) {
            throw new InvalidArgumentException('invalid_utf8');
        }
        $top_level = ltrim($source, " \t\r\n");
        if ($top_level === '' || $top_level[0] !== '{') {
            throw new InvalidArgumentException('json_top_not_object');
        }
        $parser = new self($source);
        $parser->parse_value(1);
        $parser->skip_space();
        if ($parser->position !== $parser->length) {
            throw new InvalidArgumentException('json_trailing_bytes');
        }
        $decoded = json_decode($source, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new InvalidArgumentException('json_top_not_object');
        }
        return $decoded;
    }

    /** Preserve JSON containers while checking duplicate keys and finite values. */
    public static function decode_object(string $source, int $depth = 32): stdClass
    {
        if ($depth < 1 || $depth > 512) {
            throw new InvalidArgumentException('json_depth_limit');
        }
        $value = json_decode($source, false, $depth, JSON_THROW_ON_ERROR);
        if (!$value instanceof stdClass) {
            throw new InvalidArgumentException('json_top_not_object');
        }
        $parser = new self($source, $depth);
        $parser->parse_value(1);
        $parser->skip_space();
        if ($parser->position !== $parser->length || !self::finite_tree($value)) {
            throw new InvalidArgumentException('json_invalid_document');
        }
        return $value;
    }


    /**
     * Keep the array API for ordinary object maps, without turning JSON objects into lists.
     * Nonfinite values are retained only for row-error diagnostics, never accepted data.
     */
    public static function decode_typed(string $source, int $depth = 32, bool $diagnostic = false, bool $large_integers_as_strings = false): array
    {
        if ($depth < 1 || $depth > 512) { throw new InvalidArgumentException('json_depth_limit'); }
        if (str_starts_with($source, "\xEF\xBB\xBF")) { $source = substr($source, 3); }
        if ($source === '' || preg_match('//u', $source) !== 1) { throw new InvalidArgumentException('invalid_utf8'); }
        $parser = new self($source, $depth);
        $parser->parse_value(1);$parser->skip_space();
        if ($parser->position !== $parser->length) { throw new InvalidArgumentException('json_trailing_bytes'); }
        $flags = JSON_THROW_ON_ERROR | ($large_integers_as_strings ? JSON_BIGINT_AS_STRING : 0);
        $value = json_decode($source, false, max(64, $depth), $flags);
        if (!$value instanceof stdClass) { throw new InvalidArgumentException('json_top_not_object'); }
        $convert = static function (&$item, bool $root = false) use (&$convert, $diagnostic): void {
            if (is_float($item) && !$diagnostic && !is_finite($item)) { throw new InvalidArgumentException('json_invalid_document'); }
            if ($item instanceof stdClass) {
                $properties = get_object_vars($item);$keys = array_keys($properties);
                $numeric = $keys !== array() && count(array_filter($keys, 'is_int')) === count($keys);
                if ($numeric) { sort($keys, SORT_NUMERIC);$numeric = $keys === range(0, count($keys) - 1); }
                if (!$root && ($properties === array() || $numeric)) {
                    ksort($properties, SORT_STRING);$item = new stdClass();
                    foreach ($properties as $key => &$part) { $convert($part);$item->{$key} = $part; }unset($part);
                    return;
                }
                $item = $properties;unset($properties);
            }
            if (is_array($item)) { foreach ($item as &$part) { $convert($part); }unset($part); }
        };
        $convert($value, true);
        return $value;
    }

    private static function finite_tree(mixed $value): bool
    {
        if (is_float($value)) { return is_finite($value); }
        if ($value instanceof stdClass || is_array($value)) {
            foreach ($value instanceof stdClass ? get_object_vars($value) : $value as $part) {
                if (!self::finite_tree($part)) { return false; }
            }
        }
        return true;
    }

    private function skip_space(): void
    {
        while ($this->position < $this->length && str_contains(" \t\r\n", $this->source[$this->position])) {
            ++$this->position;
        }
    }

    private function parse_value(int $depth): void
    {
        if ($depth > $this->max_depth) {
            throw new InvalidArgumentException('json_depth');
        }
        $this->skip_space();
        if ($this->position >= $this->length) {
            throw new InvalidArgumentException('json_unexpected_end');
        }
        $character = $this->source[$this->position];
        if ($character === '{') {
            $this->parse_object($depth);
            return;
        }
        if ($character === '[') {
            $this->parse_array($depth);
            return;
        }
        if ($character === '"') {
            $this->parse_string();
            return;
        }
        foreach (array('true', 'false', 'null') as $literal) {
            if (substr($this->source, $this->position, strlen($literal)) === $literal) {
                $this->position += strlen($literal);
                return;
            }
        }
        if (preg_match('/\G-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?/', $this->source, $match, 0, $this->position) === 1) {
            $this->position += strlen($match[0]);
            return;
        }
        throw new InvalidArgumentException('json_invalid_value');
    }

    private function parse_object(int $depth): void
    {
        ++$this->position;
        $this->skip_space();
        $seen = array();
        if ($this->peek('}')) {
            ++$this->position;
            return;
        }
        while (true) {
            $this->skip_space();
            $token = $this->parse_string();
            $key = json_decode($token, true, 2, JSON_THROW_ON_ERROR);
            if (isset($seen[$key])) {
                throw new InvalidArgumentException('json_duplicate_key');
            }
            $seen[$key] = true;
            $this->skip_space();
            if (!$this->peek(':')) {
                throw new InvalidArgumentException('json_object_colon');
            }
            ++$this->position;
            $this->parse_value($depth + 1);
            $this->skip_space();
            if ($this->peek('}')) {
                ++$this->position;
                return;
            }
            if (!$this->peek(',')) {
                throw new InvalidArgumentException('json_object_separator');
            }
            ++$this->position;
        }
    }

    private function parse_array(int $depth): void
    {
        ++$this->position;
        $this->skip_space();
        if ($this->peek(']')) {
            ++$this->position;
            return;
        }
        while (true) {
            $this->parse_value($depth + 1);
            $this->skip_space();
            if ($this->peek(']')) {
                ++$this->position;
                return;
            }
            if (!$this->peek(',')) {
                throw new InvalidArgumentException('json_array_separator');
            }
            ++$this->position;
        }
    }

    private function parse_string(): string
    {
        if (!$this->peek('"')) {
            throw new InvalidArgumentException('json_string_expected');
        }
        $start = $this->position++;
        while ($this->position < $this->length) {
            $byte = ord($this->source[$this->position]);
            if ($byte < 0x20) {
                throw new InvalidArgumentException('json_string_control');
            }
            if ($this->source[$this->position] === '"') {
                ++$this->position;
                return substr($this->source, $start, $this->position - $start);
            }
            if ($this->source[$this->position] === '\\') {
                ++$this->position;
                if ($this->position >= $this->length || !str_contains('"\\/bfnrtu', $this->source[$this->position])) {
                    throw new InvalidArgumentException('json_string_escape');
                }
                if ($this->source[$this->position] === 'u') {
                    $hex = substr($this->source, $this->position + 1, 4);
                    if (strlen($hex) !== 4 || ctype_xdigit($hex) === false) {
                        throw new InvalidArgumentException('json_unicode_escape');
                    }
                    $this->position += 4;
                }
            }
            ++$this->position;
        }
        throw new InvalidArgumentException('json_unterminated_string');
    }

    private function peek(string $character): bool
    {
        return $this->position < $this->length && $this->source[$this->position] === $character;
    }
}

final class Runevel_Data_Contract
{
    public const MAX_BYTES = 104857600;
    public const MAX_DECODED_BYTES = 209715200;
    public const MAX_ROWS = 100000;
    public const METRICS = array('clicks', 'impressions', 'position', 'sessions', 'users', 'new_users', 'pageviews', 'key_events', 'visits', 'orders');
    private const METRIC_IDENTITY_FIELDS = array('provider', 'start', 'end', 'timezone', 'scope', 'url', 'query', 'segment', 'filter_fingerprint', 'observation_kind');
    private const FUNNEL_IDENTITY_FIELDS = array('provider', 'start', 'end', 'timezone', 'filter_fingerprint', 'segment', 'scope', 'landing_url', 'object_id', 'group_key');

    public static function site(): string
    {
        return Runevel_Site::site_url();
    }

    /** @return array<string,mixed> */
    public static function parse(string $bytes, string $filename, ?string $provider = null, array $context = array(), string $encoding = 'UTF-8'): array
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new InvalidArgumentException('limit');
        }
        self::validate_filename($filename);
        if ($provider !== null && $provider !== '') {
            if (!class_exists('Runevel_Source_Adapters')) {
                throw new RuntimeException('adapter');
            }
            $data = Runevel_Source_Adapters::parse($provider, $bytes, $filename, $context, $encoding);
            self::validate_string_lengths($data);
            return self::validate_metrics_document($data);
        }
        $bytes = self::decode_import_bytes($bytes, $encoding);
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if ($extension === 'json') {
            $data = self::document_filter_maps(Runevel_Strict_Json::decode_typed($bytes));
        } elseif ($extension === 'csv') {
            $data = self::parse_csv($bytes);
        } else {
            throw new InvalidArgumentException('unsupported');
        }
        $data = apply_filters('navira_import_document', $data, self::site());
        if (!is_array($data) || array_is_list($data)) {
            throw new InvalidArgumentException('schema');
        }
        self::validate_string_lengths($data);
        if (($data['schema'] ?? null) === 'navira.v1') {
            return self::validate_metrics_document($data);
        }
        if (($data['schema'] ?? null) === 'navira.funnel.v2') {
            return self::validate_funnel_document($data);
        }
        throw new InvalidArgumentException('unsupported');
    }


    /** Empty object maps historically use an empty PHP array at this named boundary. */
    public static function filter_map($value): array
    {
        if ($value instanceof stdClass && get_object_vars($value) === array()) { return array(); }
        if (!is_array($value) || ($value !== array() && array_is_list($value))) { throw new InvalidArgumentException('filters'); }
        return $value;
    }
    private static function document_filter_maps(array $document): array
    {
        if (($document['schema'] ?? null) !== 'navira.v1') { return $document; }
        if (is_array($document['sources'] ?? null)) {
            foreach ($document['sources'] as &$source) {
                if (is_array($source) && is_array($source['context'] ?? null) && array_key_exists('filters', $source['context'])) {
                    $source['context']['filters'] = self::filter_map($source['context']['filters']);
                }
            }unset($source);
        }
        if (is_array($document['datasets'] ?? null)) {
            foreach ($document['datasets'] as &$row) {
                if (is_array($row) && is_array($row['provenance'] ?? null) && is_array($row['provenance']['context'] ?? null)
                    && array_key_exists('filters', $row['provenance']['context'])) {
                    $row['provenance']['context']['filters'] = self::filter_map($row['provenance']['context']['filters']);
                }
            }unset($row);
        }
        return $document;
    }
    private static function rejected_row_identity($row, string $document_sha, int $position): string
    {
        try { return hash('sha256', self::canonical_json($row)); }
        catch (Throwable) { return hash('sha256', 'invalid-json-row|' . $document_sha . '|' . $position); }
    }

    /** Validate stored source bytes without running import filters or replacing legacy optional values. */
    public static function stored_document($raw): ?array
    {
        if (!is_string($raw) || !str_starts_with(ltrim($raw), '{')) { return null; }
        try {
            $document = self::document_filter_maps(Runevel_Strict_Json::decode_typed($raw, 512));
            if (!is_array($document)) { return null; }
            self::canonical_json($document);
            self::validate_string_lengths($document);
            if (($document['schema'] ?? null) === 'navira.v1') { self::validate_metrics_document($document); }
            elseif (($document['schema'] ?? null) === 'navira.funnel.v2') { self::validate_funnel_document($document); }
            else { return null; }
            return $document;
        } catch (JsonException | InvalidArgumentException | TypeError $exception) { return null; }
    }

    /** @return array<string,mixed> */
    public static function dry_run(string $bytes, string $filename, ?string $provider = null, array $context = array(), string $encoding = 'UTF-8'): array
    {
        try {
            $normalized = self::parse($bytes, $filename, $provider, $context, $encoding);
            return self::dry_run_result($normalized, array());
        } catch (Throwable $whole_error) {
            if ($whole_error instanceof Runevel_Source_Csv_Row_Error) {
                return array('normalized' => null, 'accepted' => $whole_error->accepted,
                    'rejected' => $whole_error->rejected,
                    'can_import' => false);
            }
            try { $isolated = self::isolate_rows($bytes, $filename, $provider, $context, $encoding); }
            catch (Throwable) { $isolated = null; }
            if ($isolated !== null) {
                return $isolated;
            }
            return array(
                'normalized' => null,
                'accepted' => array(),
                'rejected' => array(array(
                    'row_no' => 0,
                    'row_identity' => hash('sha256', $bytes),
                    'reason' => self::reason($whole_error),
                )),
                'can_import' => false,
            );
        }
    }

    /** @param array<string,mixed> $normalized @param array<int,array<string,mixed>> $rejected @return array<string,mixed> */
    private static function dry_run_result(array $normalized, array $rejected): array
    {
        $rows = $normalized['schema'] === 'navira.v1' ? $normalized['datasets'] : $normalized['rows'];
        $accepted = array();
        foreach ($rows as $index => $row) {
            $accepted[] = array(
                'row_no' => $index + 1,
                'row_identity' => self::row_identity($row),
                'reason' => 'accepted',
            );
        }
        return array(
            'normalized' => $normalized,
            'accepted' => $accepted,
            'rejected' => $rejected,
            'can_import' => !$rejected,
        );
    }

    /** @return array<string,mixed>|null */
    private static function isolate_rows(string $bytes, string $filename, ?string $provider, array $context, string $encoding = 'UTF-8'): ?array
    {
        if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'json' || strlen($bytes) > self::MAX_BYTES) {
            return null;
        }
        try {
            $document = self::document_filter_maps(Runevel_Strict_Json::decode_typed(self::decode_import_bytes($bytes, $encoding), 32, true));
        } catch (Throwable $exception) {
            return null;
        }
        $document_sha = hash('sha256', $bytes);
        if ($provider !== null && $provider !== '') {
            $row_key = array('gsc' => 'rows', 'webmaster' => 'queries', 'ga4' => 'rows', 'metrika' => 'data')[$provider] ?? null;
            if ($row_key === null || !isset($document[$row_key]) || !is_array($document[$row_key]) || !array_is_list($document[$row_key]) || count($document[$row_key]) > self::MAX_ROWS) {
                return null;
            }
            $native_rows = $document[$row_key];
            $source_fingerprint = hash('sha256', $provider . "\0" . hash('sha256', $bytes) . "\0" . self::canonical_json($context)
                . ($encoding === 'UTF-8' ? '' : "\0encoding:" . $encoding));
            $accepted_rows = array();
            $accepted = array();
            $rejected = array();
            $provenance = null;
            foreach ($native_rows as $index => $native_row) {
                $candidate = $document;
                $candidate[$row_key] = array($native_row);
                if ($provider === 'ga4') {
                    $candidate['rowCount'] = 1;
                } elseif ($provider === 'metrika') {
                    $candidate['total_rows'] = 1;
                }
                try {
                    $parsed = self::parse(self::canonical_json($candidate), $filename, $provider, $context);
                    $source = $parsed['sources'][0];
                    $source['source_fingerprint'] = $source_fingerprint;
                    foreach ($parsed['datasets'] as $mapped_row) {
                        $mapped_row['source_fingerprint'] = $source_fingerprint;
                        $mapped_row['provenance'] = $source;
                        $accepted_rows[] = $mapped_row;
                        $accepted[] = array(
                            'row_no' => $index + 1,
                            'row_identity' => self::row_identity($mapped_row),
                            'reason' => 'accepted',
                        );
                    }
                    $provenance = $source;
                } catch (Throwable $row_error) {
                    $rejected[] = array(
                        'row_no' => $index + 1,
                        'row_identity' => self::rejected_row_identity($native_row, $document_sha, $index + 1),
                        'reason' => self::reason($row_error),
                    );
                }
            }
            $normalized = $accepted_rows ? array(
                'schema' => 'navira.v1',
                'site' => self::site(),
                'datasets' => $accepted_rows,
                'deployments' => array(),
                'sources' => array($provenance),
            ) : null;
            if (is_array($normalized)) {
                $normalized = self::validate_metrics_document($normalized);
            }
            return array('normalized' => $normalized, 'accepted' => $accepted, 'rejected' => $rejected, 'can_import' => !$rejected && $normalized !== null);
        }
        $schema = $document['schema'] ?? null;
        $row_key = $schema === 'navira.v1' ? 'datasets' : ($schema === 'navira.funnel.v2' ? 'rows' : null);
        if ($row_key === null || !isset($document[$row_key]) || !is_array($document[$row_key]) || !array_is_list($document[$row_key]) || count($document[$row_key]) > self::MAX_ROWS) {
            return null;
        }
        $accepted_rows = array();
        $accepted = array();
        $rejected = array();
        $seen = array();
        foreach ($document[$row_key] as $index => $row) {
            $candidate = $document;
            $candidate[$row_key] = array($row);
            try {
                $parsed = self::parse(self::canonical_json($candidate), $filename);
                $mapped_row = $parsed[$row_key][0];
                $combined = $document;
                $combined[$row_key] = array($mapped_row);
                $combined = $schema === 'navira.v1' ? self::validate_metrics_document($combined) : self::validate_funnel_document($combined);
                $normalized_row = $combined[$row_key][0];
                $identity_fields = $schema === 'navira.v1' ? self::METRIC_IDENTITY_FIELDS : self::FUNNEL_IDENTITY_FIELDS;
                if ($schema === 'navira.v1' && isset($normalized_row['source_fingerprint'])) {
                    $identity_fields[] = 'source_fingerprint';
                }
                $identity = self::identity_digest($normalized_row, $identity_fields);
                $value_digest = hash('sha256', self::canonical_json($normalized_row));
                if (isset($seen[$identity]) && $seen[$identity] !== $value_digest) {
                    throw new InvalidArgumentException('identity_conflict');
                }
                if (!isset($seen[$identity])) {
                    $seen[$identity] = $value_digest;
                    $accepted_rows[] = $normalized_row;
                }
                $accepted[] = array('row_no' => $index + 1, 'row_identity' => self::row_identity($mapped_row), 'reason' => 'accepted');
            } catch (Throwable $row_error) {
                $rejected[] = array(
                    'row_no' => $index + 1,
                    'row_identity' => self::rejected_row_identity($row, $document_sha, $index + 1),
                    'reason' => self::reason($row_error),
                );
            }
        }
        $normalized = null;
        if ($accepted_rows) {
            $normalized = $document;
            $normalized[$row_key] = $accepted_rows;
            $normalized = $schema === 'navira.v1' ? self::validate_metrics_document($normalized) : self::validate_funnel_document($normalized);
        }
        return array('normalized' => $normalized, 'accepted' => $accepted, 'rejected' => $rejected, 'can_import' => !$rejected && $normalized !== null);
    }

    /** @param array<string,mixed> $row */
    public static function row_identity(array $row): string
    {
        return hash('sha256', (string) ($row['source_fingerprint'] ?? '') . "\0" . self::canonical_json($row));
    }

    private static function reason(Throwable $exception): string
    {
        $reason = preg_replace('/[^a-z0-9_:-]/i', '', $exception->getMessage());
        return is_string($reason) && $reason !== '' ? substr($reason, 0, 64) : 'validation';
    }

    private static function validate_filename(string $filename): void
    {
        if ($filename === '' || basename($filename) !== $filename || str_contains($filename, '..') || str_contains($filename, '/') || str_contains($filename, '\\') || preg_match('/[\x00-\x1F]/', $filename)) {
            throw new InvalidArgumentException('filename');
        }
    }

    /** @param mixed $value */
    public static function validate_string_lengths($value): void
    {
        if (is_string($value) && mb_strlen($value, 'UTF-8') > 2048) {
            throw new InvalidArgumentException('string_limit');
        }
        if (is_string($value) && preg_match('/^[\x00-\x20]*[=+\-@]/u', $value) === 1) {
            throw new InvalidArgumentException('csv_formula');
        }
        if (is_array($value) || $value instanceof stdClass) {
            foreach ($value as $child) {
                self::validate_string_lengths($child);
            }
        }
    }

    private static function transcode_import(string $bytes, string $encoding): string
    {
        if (function_exists('mb_convert_encoding') && function_exists('mb_check_encoding')) {
            if (!mb_check_encoding($bytes, $encoding)) {
                throw new InvalidArgumentException('invalid_utf8');
            }
            $decoded = mb_convert_encoding($bytes, 'UTF-8', $encoding);
            $roundtrip = mb_convert_encoding($decoded, $encoding, 'UTF-8');
        } elseif (function_exists('iconv')) {
            $decoded = @iconv($encoding, 'UTF-8', $bytes);
            $roundtrip = is_string($decoded) ? @iconv('UTF-8', $encoding, $decoded) : false;
        } else {
            throw new InvalidArgumentException('invalid_utf8');
        }
        if (!is_string($decoded) || $roundtrip !== $bytes) {
            throw new InvalidArgumentException('invalid_utf8');
        }
        return $decoded;
    }

    public static function decode_import_bytes(string $bytes, string $encoding = 'UTF-8'): string
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new InvalidArgumentException('limit');
        }
        if (!in_array($encoding, array('UTF-8', 'Windows-1251'), true)) {
            throw new InvalidArgumentException('invalid_utf8');
        }
        if ($encoding === 'Windows-1251') {
            if (str_starts_with($bytes, "\xEF\xBB\xBF") || str_starts_with($bytes, "\xFF\xFE")) {
                throw new InvalidArgumentException('invalid_utf8');
            }
            $decoded = self::transcode_import($bytes, 'Windows-1251');
        } elseif (str_starts_with($bytes, "\xFF\xFE")) {
            $body = substr($bytes, 2);
            if (strlen($body) % 2 !== 0) {
                throw new InvalidArgumentException('invalid_utf8');
            }
            $decoded = self::transcode_import($body, 'UTF-16LE');
        } else {
            $decoded = str_starts_with($bytes, "\xEF\xBB\xBF") ? substr($bytes, 3) : $bytes;
        }
        if (strlen($decoded) > self::MAX_DECODED_BYTES) {
            throw new InvalidArgumentException('limit');
        }
        if (preg_match('//u', $decoded) !== 1) {
            throw new InvalidArgumentException('invalid_utf8');
        }
        return $decoded;
    }

    /** @return array<string,mixed> */
    private static function parse_csv(string $bytes): array
    {
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            $bytes = substr($bytes, 3);
        }
        if (preg_match('//u', $bytes) !== 1) {
            throw new InvalidArgumentException('invalid_utf8');
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local php://temp CSV stream for native parsing/serialization; this is not a plugin-directory or remote filesystem write.
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('temp_stream');
        }
        $metric_header = array_merge(
            array('provider', 'start', 'end', 'timezone', 'scope', 'url', 'query', 'segment', 'filter_fingerprint', 'status', 'captured_at'),
            self::METRICS
        );
        $funnel_header = array('provider', 'start', 'end', 'timezone', 'filter_fingerprint', 'segment', 'scope', 'landing_url', 'object_id', 'group_key', 'sessions', 'outbound_clicks', 'orders', 'attributed_orders', 'order_scope', 'attribution', 'status', 'captured_at', 'notes');
        $first_line = strtok($bytes, "\r\n");
        $delimiter = null;
        foreach (array(',', ';', "\t") as $candidate_delimiter) {
            $candidate_header = str_getcsv((string) $first_line, $candidate_delimiter, '"', '');
            if ($candidate_header === $metric_header || $candidate_header === $funnel_header) {
                $delimiter = $candidate_delimiter;
                break;
            }
        }
        if ($delimiter === null) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local php://temp CSV stream for native parsing/serialization; this is not a plugin-directory or remote filesystem write.
            fclose($stream);
            throw new InvalidArgumentException('csv_header');
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Local php://temp CSV stream for native parsing/serialization; this is not a plugin-directory or remote filesystem write.
        fwrite($stream, $bytes);
        rewind($stream);
        $header = fgetcsv($stream, 0, $delimiter, '"', '');
        if ($header !== $metric_header && $header !== $funnel_header) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local php://temp CSV stream for native parsing/serialization; this is not a plugin-directory or remote filesystem write.
            fclose($stream);
            throw new InvalidArgumentException('csv_header');
        }
        $rows = array();
        while (($values = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            if ($values === array(null) || (count($values) === 1 && $values[0] === '')) {
                continue;
            }
            if (count($values) !== count($header) || count($rows) >= self::MAX_ROWS) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local php://temp CSV stream for native parsing/serialization; this is not a plugin-directory or remote filesystem write.
                fclose($stream);
                throw new InvalidArgumentException('limit');
            }
            $row = array_combine($header, $values);
            if ($header === $metric_header) {
                $metrics = array();
                foreach (self::METRICS as $metric) {
                    $metrics[$metric] = self::csv_number($row[$metric], $metric === 'position');
                    unset($row[$metric]);
                }
                foreach (array('timezone', 'url', 'query') as $nullable) {
                    $row[$nullable] = $row[$nullable] === '' ? null : $row[$nullable];
                }
                $row['metrics'] = $metrics;
                $row['daily'] = array();
                $row['notes'] = array();
                $row['observation_kind'] = 'metrics';
                $row['index_status'] = 'unknown';
                $row['cutoff'] = $row['status'] === 'complete' ? $row['end'] : null;
            } else {
                foreach (array('timezone', 'landing_url', 'object_id', 'group_key', 'sessions', 'outbound_clicks', 'orders', 'attributed_orders') as $nullable) {
                    $row[$nullable] = $row[$nullable] === '' ? null : $row[$nullable];
                }
                foreach (array('sessions', 'outbound_clicks', 'orders', 'attributed_orders') as $number) {
                    if ($row[$number] !== null) {
                        $row[$number] = self::csv_number((string) $row[$number], false);
                    }
                }
            }
            $rows[] = $row;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local php://temp CSV stream for native parsing/serialization; this is not a plugin-directory or remote filesystem write.
        fclose($stream);
        if (!$rows) {
            throw new InvalidArgumentException('rows');
        }
        if ($header === $metric_header) {
            return array('schema' => 'navira.v1', 'site' => self::site(), 'datasets' => $rows, 'deployments' => array());
        }
        return array('schema' => 'navira.funnel.v2', 'site' => self::site(), 'rows' => $rows);
    }

    /** @return int|float|null */
    private static function csv_number(string $value, bool $position)
    {
        if ($value === '') {
            return null;
        }
        if (str_starts_with(trim($value), '=')) {
            throw new InvalidArgumentException('csv_formula');
        }
        if ($position) {
            if (!preg_match('/^(?:[1-9][0-9]*)(?:\.[0-9]+)?$/', $value)) {
                throw new InvalidArgumentException('number');
            }
            return (float) $value;
        }
        if (strlen($value) > strlen((string) PHP_INT_MAX)
            || preg_match('/^(?:0|[1-9][0-9]*)$/D', $value) !== 1) {
            throw new InvalidArgumentException('number');
        }
        $integer = filter_var($value, FILTER_VALIDATE_INT);
        if ($integer === false) {
            throw new InvalidArgumentException('number');
        }
        return $integer;
    }

    /** @param array<string,mixed> $data @return array<string,mixed> */
    private static function valid_filter_fingerprint($value): bool
    {
        return is_string($value) && strlen($value) === 64
            && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }

    private static function validate_metrics_document(array $data): array
    {
        self::exact_keys($data, array('schema', 'site', 'datasets'), array('deployments', 'sources'));
        if ($data['site'] !== self::site() || !is_array($data['datasets']) || !array_is_list($data['datasets']) || count($data['datasets']) < 1 || count($data['datasets']) > self::MAX_ROWS) {
            throw new InvalidArgumentException('identity');
        }
        $normalized = array();
        $identities = array();
        foreach ($data['datasets'] as $row) {
            if (!is_array($row) || array_is_list($row)) {
                throw new InvalidArgumentException('dataset');
            }
            $row = self::validate_dataset($row);
            $identity_fields = self::METRIC_IDENTITY_FIELDS;
            if (isset($row['source_fingerprint'])) {
                $identity_fields[] = 'source_fingerprint';
            }
            $identity = self::identity_digest($row, $identity_fields);
            $value_digest = hash('sha256', self::canonical_json($row));
            if (isset($identities[$identity]) && $identities[$identity] !== $value_digest) {
                throw new InvalidArgumentException('identity_conflict');
            }
            if (!isset($identities[$identity])) {
                $identities[$identity] = $value_digest;
                $normalized[] = $row;
            }
        }
        $deployments = $data['deployments'] ?? array();
        if (!is_array($deployments) || !array_is_list($deployments) || count($deployments) > self::MAX_ROWS) {
            throw new InvalidArgumentException('deployments');
        }
        $normalized_deployments = array();
        foreach ($deployments as $deployment) {
            if (!is_array($deployment) || array_is_list($deployment)) {
                throw new InvalidArgumentException('deployment');
            }
            $decision_fields = array('decision_id', 'decision_version', 'decision_request_key', 'consent', 'attribution');
            self::exact_keys($deployment, array('url', 'at', 'basis', 'label'), $decision_fields);
            self::validate_url($deployment['url']);
            if ($deployment['at'] !== null) {
                self::validate_instant($deployment['at'], false, false);
            }
            if (!in_array($deployment['basis'], array('verified_deployment', 'publication_only', 'unknown'), true) || !is_string($deployment['label']) || preg_match('/^[\p{L}\p{N}_-]+$/u', $deployment['label']) !== 1) {
                throw new InvalidArgumentException('deployment');
            }
            $present_decision_fields = array_values(array_filter(
                $decision_fields,
                static fn(string $field): bool => array_key_exists($field, $deployment)
            ));
            if ($present_decision_fields && count($present_decision_fields) !== count($decision_fields)) {
                throw new InvalidArgumentException('deployment_decision_binding');
            }
            if ($present_decision_fields) {
                if (
                    !is_int($deployment['decision_id']) || $deployment['decision_id'] < 1 ||
                    !is_int($deployment['decision_version']) || $deployment['decision_version'] < 1 ||
                    !is_string($deployment['decision_request_key']) ||
                    preg_match('/^[a-f0-9]{64}$/D', $deployment['decision_request_key']) !== 1 ||
                    !in_array($deployment['consent'], array('granted', 'denied', 'unknown'), true) ||
                    !in_array($deployment['attribution'], array('observational', 'aggregate_only', 'unknown'), true)
                ) {
                    throw new InvalidArgumentException('deployment_decision_binding');
                }
            }
            $normalized_deployments[] = $deployment;
        }
        $sources = $data['sources'] ?? array();
        if (!is_array($sources) || !array_is_list($sources) || count($sources) > self::MAX_ROWS) {
            throw new InvalidArgumentException('sources');
        }
        $normalized_sources = array();
        foreach ($sources as $source) {
            $source = self::validate_source($source);
            $fingerprint = $source['source_fingerprint'];
            if (isset($normalized_sources[$fingerprint]) && self::canonical_json($normalized_sources[$fingerprint]) !== self::canonical_json($source)) {
                throw new InvalidArgumentException('source_conflict');
            }
            $normalized_sources[$fingerprint] = $source;
        }
        foreach ($normalized as $row) {
            if (isset($row['source_fingerprint'])) {
                $fingerprint = $row['source_fingerprint'];
                if (!isset($normalized_sources[$fingerprint]) || self::canonical_json($row['provenance']) !== self::canonical_json($normalized_sources[$fingerprint])) {
                    throw new InvalidArgumentException('source_reference');
                }
            } elseif ($normalized_sources) {
                throw new InvalidArgumentException('source_reference');
            }
        }
        $result = array('schema' => 'navira.v1', 'site' => self::site(), 'datasets' => $normalized, 'deployments' => $normalized_deployments);
        if ($normalized_sources) {
            $result['sources'] = array_values($normalized_sources);
        }
        return $result;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function validate_dataset(array $row): array
    {
        self::exact_keys(
            $row,
            array('provider', 'start', 'end', 'timezone', 'scope', 'url', 'query', 'segment', 'filter_fingerprint', 'status', 'captured_at', 'metrics'),
            array('daily', 'notes', 'observation_kind', 'index_status', 'cutoff', 'source_fingerprint', 'grain', 'provenance', 'native_metrics')
        );
        if (!in_array($row['provider'], array('gsc', 'webmaster', 'ga4', 'metrika', 'catalog', 'bing'), true)) {
            throw new InvalidArgumentException('provider');
        }
        self::validate_period($row['start'], $row['end']);
        self::validate_timezone($row['timezone']);
        if (!in_array($row['scope'], array('site', 'url', 'query', 'query_url'), true)) {
            throw new InvalidArgumentException('scope');
        }
        if (in_array($row['scope'], array('url', 'query_url'), true)) {
            self::validate_url($row['url']);
        } elseif ($row['url'] !== null) {
            throw new InvalidArgumentException('url_scope');
        }
        if (in_array($row['scope'], array('query', 'query_url'), true)) {
            if (!is_string($row['query']) || trim($row['query']) === '') {
                throw new InvalidArgumentException('query');
            }
        } elseif ($row['query'] !== null) {
            throw new InvalidArgumentException('query_scope');
        }
        if (!in_array($row['segment'], array('web', 'filtered', 'raw', 'catalog'), true) || !self::valid_filter_fingerprint($row['filter_fingerprint'])) {
            throw new InvalidArgumentException('filter');
        }
        if (!in_array($row['status'], array('complete', 'partial', 'unavailable', 'provisional'), true)) {
            throw new InvalidArgumentException('status');
        }
        self::validate_instant($row['captured_at'], true);
        if (!is_array($row['metrics']) || array_is_list($row['metrics']) || !self::same_key_set($row['metrics'], self::METRICS)) {
            throw new InvalidArgumentException('metrics_keys');
        }
        foreach ($row['metrics'] as $key => $value) {
            self::validate_metric($key, $value);
        }
        if ($row['metrics']['position'] !== null && !is_float($row['metrics']['position'])) {
            $row['metrics']['position'] = (float) $row['metrics']['position'];
        }
        $row['daily'] ??= array();
        if (!is_array($row['daily']) || !array_is_list($row['daily'])) {
            throw new InvalidArgumentException('daily');
        }
        $seen_days = array();
        foreach ($row['daily'] as $daily) {
            if (!is_array($daily) || array_is_list($daily)) {
                throw new InvalidArgumentException('daily');
            }
            self::exact_keys($daily, array('date', 'metrics'));
            self::validate_date($daily['date']);
            if ($daily['date'] < $row['start'] || $daily['date'] > $row['end'] || isset($seen_days[$daily['date']])) {
                throw new InvalidArgumentException('daily_date');
            }
            $seen_days[$daily['date']] = true;
            if (!is_array($daily['metrics']) || !self::same_key_set($daily['metrics'], self::METRICS)) {
                throw new InvalidArgumentException('daily_metrics');
            }
            foreach ($daily['metrics'] as $key => $value) {
                self::validate_metric($key, $value);
            }
        }
        $row['notes'] ??= array();
        if (!is_array($row['notes']) || !array_is_list($row['notes']) || count($row['notes']) > 4) {
            throw new InvalidArgumentException('notes');
        }
        foreach ($row['notes'] as $note) {
            if (!is_string($note) || mb_strlen($note, 'UTF-8') > 240 || $note !== wp_strip_all_tags($note) || preg_match('/<|>|&(?:#\d+|#x[a-f0-9]+|[a-z]+);/i', $note)) {
                throw new InvalidArgumentException('notes');
            }
        }
        $row['observation_kind'] ??= 'metrics';
        $row['index_status'] ??= 'unknown';
        if (!in_array($row['observation_kind'], array('metrics', 'index'), true) || !in_array($row['index_status'], array('indexed', 'not_indexed', 'unknown'), true)) {
            throw new InvalidArgumentException('observation');
        }
        if ($row['observation_kind'] === 'index') {
            if ($row['scope'] !== 'url' || $row['index_status'] === 'unknown' || array_filter($row['metrics'], static fn($value): bool => $value !== null)) {
                throw new InvalidArgumentException('index_observation');
            }
        }
        if (!array_key_exists('cutoff', $row)) { $row['cutoff'] = $row['status'] === 'complete' ? $row['end'] : null; }
        if ($row['cutoff'] !== null) {
            self::validate_date($row['cutoff']);
        }
        $source_fields = array('source_fingerprint', 'grain', 'provenance', 'native_metrics');
        $present = array_values(array_filter($source_fields, static fn(string $field): bool => array_key_exists($field, $row)));
        if ($present && count($present) !== count($source_fields)) {
            throw new InvalidArgumentException('source_reference');
        }
        if ($present) {
            if (!is_string($row['source_fingerprint']) || preg_match('/^[a-f0-9]{64}$/D', $row['source_fingerprint']) !== 1
                || !is_string($row['grain']) || !in_array($row['grain'], array('page', 'query', 'page_query', 'page_date', 'landing', 'site_date'), true)
                || !is_array($row['provenance']) || array_is_list($row['provenance']) || !is_array($row['native_metrics']) || !array_is_list($row['native_metrics'])) {
                throw new InvalidArgumentException('source_reference');
            }
            $source = self::validate_source($row['provenance']);
            $period_matches = $source['context']['period_start'] === $row['start'] && $source['context']['period_end'] === $row['end'];
            // GA4 page/date rows describe one day inside the source report's requested period.
            if (!$period_matches && $row['provider'] === 'ga4' && $row['grain'] === 'page_date'
                && $row['scope'] === 'url' && in_array($source['schema_id'], array('ga4.run_report.native.v1', 'ga4.run_report.csv.v1'), true)
                && $row['start'] === $row['end'] && strlen($row['start']) === 10
                && $source['context']['dimensions'] === array('pagePath','date')) {
                self::validate_period($source['context']['period_start'], $source['context']['period_end']);
                $period_matches = strlen($source['context']['period_start']) === 10 && strlen($source['context']['period_end']) === 10
                    && $row['start'] >= $source['context']['period_start'] && $row['end'] <= $source['context']['period_end'];
            }
            if ($row['provider'] === 'bing') {
                $period_matches = $row['grain'] === 'site_date' && $row['scope'] === 'site'
                    && $source['schema_id'] === 'bing.rank_traffic.native.v1' && $row['start'] === $row['end']
                    && $source['context']['dimensions'] === array('date') && $source['context']['search_type'] === 'all_verticals'
                    && $row['start'] >= $source['context']['period_start'] && $row['end'] <= $source['context']['period_end'];
            }
            if ($source['source_fingerprint'] !== $row['source_fingerprint'] || $source['provider'] !== $row['provider']
                || $source['context']['grain'] !== $row['grain'] || !$period_matches || $source['context']['timezone'] !== $row['timezone']) {
                throw new InvalidArgumentException('source_reference');
            }
            if (count($row['native_metrics']) < 1 || count($row['native_metrics']) > 16) {
                throw new InvalidArgumentException('native_metrics');
            }
            foreach ($row['native_metrics'] as $metric) {
                if (!is_array($metric) || array_is_list($metric)) {
                    throw new InvalidArgumentException('native_metrics');
                }
                self::exact_keys($metric, array('name', 'unit', 'value'));
                if (!is_string($metric['name']) || trim($metric['name']) === '' || !is_string($metric['unit']) || trim($metric['unit']) === ''
                    || ($metric['value'] !== null && ((!is_int($metric['value']) && !is_float($metric['value'])) || is_bool($metric['value']) || !is_finite((float) $metric['value']))) ) {
                    throw new InvalidArgumentException('native_metrics');
                }
            }
            if ($row['provenance'] !== $source) { $row['provenance'] = $source; }
        }
        return $row;
    }

    /** @param mixed $source @return array<string,mixed> */
    private static function validate_source($source): array
    {
        if (!is_array($source) || array_is_list($source)) {
            throw new InvalidArgumentException('source');
        }
        self::exact_keys($source, array('provider', 'schema_id', 'schema_version', 'source_fingerprint', 'context'));
        if (!in_array($source['provider'], array('gsc', 'webmaster', 'ga4', 'metrika', 'bing'), true)
            || !is_string($source['schema_id']) || preg_match('/^[a-z0-9_.-]+$/D', $source['schema_id']) !== 1
            || $source['schema_version'] !== 1 || !is_string($source['source_fingerprint'])
            || preg_match('/^[a-f0-9]{64}$/D', $source['source_fingerprint']) !== 1
            || !is_array($source['context']) || array_is_list($source['context'])) {
            throw new InvalidArgumentException('source');
        }
        $context = $source['context'];
        $required = array('provider', 'schema_version', 'site_identity', 'property_id', 'period_start', 'period_end', 'timezone', 'grain', 'dimensions', 'filters', 'country', 'device', 'search_type', 'segment', 'event_definition', 'completeness', 'sampled', 'source_timestamp');
        self::exact_keys($context, $required);
        $context['filters'] = self::filter_map($context['filters']);$source['context'] = $context;
        if ($context['provider'] !== $source['provider'] || $context['schema_version'] !== $source['schema_version'] || $context['site_identity'] !== self::site()) {
            throw new InvalidArgumentException('source');
        }
        if (!is_string($context['property_id']) || trim($context['property_id']) === ''
            || mb_strlen($context['property_id'], 'UTF-8') > 191
            || !in_array($context['grain'], array('page', 'query', 'page_query', 'page_date', 'landing', 'site_date'), true)
            || !is_array($context['dimensions']) || !array_is_list($context['dimensions'])
            || !in_array($context['completeness'], array('complete', 'partial'), true)
            || !is_bool($context['sampled'])) {
            throw new InvalidArgumentException('source_context');
        }
        self::validate_period($context['period_start'], $context['period_end']);
        self::validate_timezone($context['timezone']);
        foreach ($context['dimensions'] as $dimension) {
            if (!is_string($dimension) || trim($dimension) === '') {
                throw new InvalidArgumentException('source_context');
            }
        }
        foreach (array('country', 'device', 'search_type', 'segment', 'event_definition', 'source_timestamp') as $field) {
            if ($context[$field] !== null && (!is_string($context[$field]) || mb_strlen($context[$field], 'UTF-8') > 191)) {
                throw new InvalidArgumentException('source_context');
            }
        }
        if ($context['source_timestamp'] !== null) {
            self::validate_instant($context['source_timestamp'], false);
        }
        return $source;
    }

    /** @param array<string,mixed> $data @return array<string,mixed> */
    private static function validate_funnel_document(array $data): array
    {
        self::exact_keys($data, array('schema', 'site', 'rows'));
        if ($data['site'] !== self::site() || !is_array($data['rows']) || !array_is_list($data['rows']) || count($data['rows']) < 1 || count($data['rows']) > self::MAX_ROWS) {
            throw new InvalidArgumentException('identity');
        }
        $allowed = array('provider', 'start', 'end', 'timezone', 'filter_fingerprint', 'segment', 'scope', 'landing_url', 'object_id', 'group_key', 'sessions', 'outbound_clicks', 'orders', 'attributed_orders', 'order_scope', 'attribution', 'status', 'captured_at', 'notes');
        $seen = array();
        $rows = array();
        foreach ($data['rows'] as $row) {
            if (!is_array($row) || array_is_list($row)) {
                throw new InvalidArgumentException('funnel_row');
            }
            self::exact_keys($row, $allowed);
            if (!in_array($row['provider'], array('ga4', 'metrika', 'catalog'), true)) {
                throw new InvalidArgumentException('provider');
            }
            self::validate_period($row['start'], $row['end']);
            self::validate_timezone($row['timezone']);
            if (!self::valid_filter_fingerprint($row['filter_fingerprint']) || !in_array($row['segment'], array('organic', 'other', 'unknown'), true) || !in_array($row['scope'], array('landing', 'object', 'group', 'route'), true)) {
                throw new InvalidArgumentException('funnel_scope');
            }
            if ($row['landing_url'] !== null) {
                self::validate_url($row['landing_url']);
            }
            if (is_int($row['object_id']) && $row['object_id'] > 0) {
                $row['object_id'] = (string) $row['object_id'];
            }
            if ($row['object_id'] !== null && (!is_string($row['object_id']) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $row['object_id']) !== 1)) {
                throw new InvalidArgumentException('object_id');
            }
            if ($row['group_key'] !== null && (!is_string($row['group_key']) || trim($row['group_key']) === '' || mb_strlen($row['group_key'], 'UTF-8') > 191 || $row['group_key'] !== wp_strip_all_tags($row['group_key']))) {
                throw new InvalidArgumentException('group_key');
            }
            foreach (array('sessions', 'outbound_clicks', 'orders', 'attributed_orders') as $field) {
                self::validate_count($row[$field]);
            }
            if ($row['attributed_orders'] !== null && ($row['orders'] === null || $row['attributed_orders'] > $row['orders'])) {
                throw new InvalidArgumentException('attributed_orders');
            }
            if (!in_array($row['order_scope'], array('same_route', 'group_total', 'unlinked', 'unavailable'), true) || !in_array($row['attribution'], array('source_confirmed', 'aggregate_only', 'unknown'), true) || !in_array($row['status'], array('complete', 'partial', 'unavailable', 'provisional'), true)) {
                throw new InvalidArgumentException('funnel_semantics');
            }
            self::validate_instant($row['captured_at'], true);
            if (!is_string($row['notes']) || mb_strlen($row['notes'], 'UTF-8') > 240 || $row['notes'] !== wp_strip_all_tags($row['notes'])) {
                throw new InvalidArgumentException('notes');
            }
            $identity = self::identity_digest($row, self::FUNNEL_IDENTITY_FIELDS);
            $digest = hash('sha256', self::canonical_json($row));
            if (isset($seen[$identity]) && $seen[$identity] !== $digest) {
                throw new InvalidArgumentException('identity_conflict');
            }
            if (!isset($seen[$identity])) {
                $seen[$identity] = $digest;
                $rows[] = $row;
            }
        }
        return array('schema' => 'navira.funnel.v2', 'site' => self::site(), 'rows' => $rows);
    }

    /** @param mixed $value */
    private static function validate_metric(string $key, $value): void
    {
        if ($key === 'position') {
            if ($value !== null && ((!is_int($value) && !is_float($value)) || is_bool($value) || !is_finite((float) $value) || $value < 1)) {
                throw new InvalidArgumentException('position');
            }
            return;
        }
        self::validate_count($value);
    }

    /** @param mixed $value */
    private static function validate_count($value): void
    {
        if ($value !== null && (!is_int($value) || is_bool($value) || $value < 0)) {
            throw new InvalidArgumentException('count');
        }
    }

    /** @param mixed $timezone */
    private static function validate_timezone($timezone): void
    {
        if ($timezone !== null && (!is_string($timezone) || !in_array($timezone, timezone_identifiers_list(), true))) {
            throw new InvalidArgumentException('timezone');
        }
    }

    /** @param mixed $start @param mixed $end */
    private static function validate_period($start, $end): void
    {
        self::validate_date($start);
        self::validate_date($end);
        if ($end < $start) {
            throw new InvalidArgumentException('period');
        }
    }

    /** @param mixed $value */
    private static function validate_date($value): void
    {
        if (!is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts) !== 1 || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new InvalidArgumentException('date');
        }
    }

    /** @param mixed $value */
    private static function validate_instant($value, bool $limit_future, bool $require_utc = true): void
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:Z|[+-]\d{2}:\d{2})$/D', $value) !== 1) {
            throw new InvalidArgumentException('instant');
        }
        try {
            $instant = new DateTimeImmutable($value);
            $errors = DateTimeImmutable::getLastErrors();
            if (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                throw new InvalidArgumentException('instant');
            }
        } catch (Exception $exception) {
            throw new InvalidArgumentException('instant');
        }
        if (($require_utc && $instant->getOffset() !== 0) || ($limit_future && $instant->getTimestamp() > time() + 300)) {
            throw new InvalidArgumentException('instant');
        }
    }

    /** @param mixed $url */
    public static function validate_url($url): void
    {
        if (!is_string($url) || preg_match('/[\x00-\x20]/', $url)) {
            throw new InvalidArgumentException('url');
        }
        $parts = wp_parse_url($url);
        $base = wp_parse_url(self::site());
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        $base_scheme = is_array($base) ? strtolower((string) ($base['scheme'] ?? '')) : '';
        if (!is_array($parts) || !is_array($base) || !in_array($scheme, array('http', 'https'), true)
            || $scheme !== $base_scheme
            || strtolower((string) ($parts['host'] ?? '')) !== strtolower((string) ($base['host'] ?? ''))
            || (int) ($parts['port'] ?? 0) !== (int) ($base['port'] ?? 0)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) || !isset($parts['path']) || !str_starts_with($parts['path'], '/')) {
            throw new InvalidArgumentException('url');
        }
        $decoded = rawurldecode($parts['path']);
        if (str_contains($decoded, '..') || preg_match('/[\x00-\x1F]/', $decoded)) {
            throw new InvalidArgumentException('url');
        }
        if (Runevel_Site::canonical_url($url) === '') {
            throw new InvalidArgumentException('url');
        }
    }

    /** @param array<string,mixed> $value @param array<int,string> $required @param array<int,string> $optional */
    private static function exact_keys(array $value, array $required, array $optional = array()): void
    {
        $keys = array_keys($value);
        if (array_diff($required, $keys) || array_diff($keys, array_merge($required, $optional))) {
            throw new InvalidArgumentException('unknown_key');
        }
    }

    /** @param array<string,mixed> $value @param array<int,string> $expected */
    private static function same_key_set(array $value, array $expected): bool
    {
        $keys = array_keys($value);
        sort($keys, SORT_STRING);
        sort($expected, SORT_STRING);
        return $keys === $expected;
    }

    /** @param array<string,mixed> $value @param array<int,string> $fields */
    private static function identity_digest(array $value, array $fields): string
    {
        $identity = array();
        foreach ($fields as $field) {
            $identity[$field] = $value[$field];
        }
        return hash('sha256', self::canonical_json($identity));
    }

    /** @param mixed $value */
    public static function canonical_json($value): string
    {
        $sort = static function ($item) use (&$sort) {
            if (!is_array($item)) {
                return $item;
            }
            if (array_is_list($item)) {
                return array_map($sort, $item);
            }
            ksort($item, SORT_STRING);
            foreach ($item as $key => $child) {
                $item[$key] = $sort($child);
            }
            return $item;
        };
        return wp_json_encode($sort($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    /** @param array<string,mixed> $dataset @return array<string,float|null> */
    public static function derived_metrics(array $dataset): array
    {
        $clicks = $dataset['metrics']['clicks'] ?? null;
        $impressions = $dataset['metrics']['impressions'] ?? null;
        return array(
            'ctr' => is_int($clicks) && is_int($impressions) && $impressions > 0 ? (100.0 * $clicks / $impressions) : null,
            'position' => isset($dataset['metrics']['position']) ? (float) $dataset['metrics']['position'] : null,
        );
    }

    /** @param array<int,int|float> $positions @param array<int,int> $impressions */
    public static function weighted_position(array $positions, array $impressions): ?float
    {
        if (!$positions || count($positions) !== count($impressions) || in_array(null, $positions, true) || in_array(null, $impressions, true)) {
            return null;
        }
        $weight = array_sum($impressions);
        if ($weight <= 0) {
            return null;
        }
        $sum = 0.0;
        foreach ($positions as $index => $position) {
            $sum += (float) $position * $impressions[$index];
        }
        $result = $sum / $weight;
        if (is_finite($result)) {
            return $result;
        }
        // Scale overflow cases while retaining ordinary calculation results.
        $scale = 0.0;
        foreach ($positions as $position) {
            if (!is_finite((float) $position)) {
                return null;
            }
            $scale = max($scale, abs((float) $position));
        }
        if ($scale === 0.0 || !is_finite((float) $weight)) {
            return null;
        }
        $normalized = 0.0;
        foreach ($positions as $index => $position) {
            if (!is_int($impressions[$index]) || $impressions[$index] < 0) {
                return null;
            }
            $normalized += ((float) $position / $scale) * ($impressions[$index] / $weight);
        }
        return max(-1.0, min(1.0, $normalized)) * $scale;
    }
}
