<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Only approved path rules can emit a response; slug changes remain proposals. */
final class Runevel_Redirect_Runtime
{
    private static array $post_preimages = array();

    public static function register(): void
    {
        add_action('template_redirect', array(__CLASS__, 'route'), -1000);
        add_action('shutdown', array(__CLASS__, 'log_missing'), PHP_INT_MAX);
        add_action('pre_post_update', array(__CLASS__, 'before_post_update'), 10, 2);
        add_action('post_updated', array(__CLASS__, 'after_post_update'), 20, 3);
        if (RUNEVEL_EDITION === 'pro') {
            Runevel_Redirect_Lifecycle::register();
        }
    }

    private static function public_request(): bool
    {
        return !is_admin() && !wp_doing_ajax() && !wp_doing_cron()
            && !(defined('REST_REQUEST') && REST_REQUEST)
            && !(defined('XMLRPC_REQUEST') && XMLRPC_REQUEST);
    }

    public static function request_path()
    {
        $uri = Runevel_Redirect_Model::decoded_request_uri();
        if (!is_string($uri) || strlen($uri) > 8192 || $uri === '' || $uri[0] !== '/') {
            return Runevel_Redirect_Model::error('path');
        }
        // Keep the canonical path separate from the original query condition.
        $path = Runevel_Redirect_Model::path(explode('?', $uri, 2)[0]);
        return !is_wp_error($path) && !Runevel_Redirect_Model::protected_path($path)
            ? $path : Runevel_Redirect_Model::error('protected');
    }

    public static function route(): void
    {
        if (!self::public_request() || headers_sent()) {
            return;
        }
        $path = self::request_path();
        if (is_wp_error($path)) {
            return;
        }
        // Protected endpoints returned above retain every native core handler.
        // In the owned public region a slug move must await explicit approval.
        remove_action('template_redirect', 'wp_old_slug_redirect');
        add_filter('do_redirect_guess_404_permalink', '__return_false', PHP_INT_MAX);
        $projection = Runevel_Redirect_Probe::request_projection();
        if ($projection === null && Runevel_Redirect_Probe::is_request()) {
            return;
        }
        $record = $projection ?? Runevel_Redirect_Store::read();
        if (is_wp_error($record)) {
            return;
        }
        if ($projection !== null) {
            Runevel_Site::send_protocol_header('Redirect-Projection', (string) $projection['_digest']);
        }
        $query = explode('?', Runevel_Redirect_Model::decoded_request_uri() ?? '', 2)[1] ?? '';
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The raw authority is checked against a closed syntax and an exact stored origin; it never supplies the destination.
        $incoming = is_string($_SERVER['HTTP_HOST'] ?? null) ? wp_unslash($_SERVER['HTTP_HOST']) : '';
        if ($projection === null && isset($record[Runevel_Redirect_Origins::CONFIG]) && !is_preview()) {
            $method = Runevel_Site::request_method();
            $alias = Runevel_Redirect_Origins::location($record[Runevel_Redirect_Origins::CONFIG],
                $record['origin'], is_ssl() ? 'https' : 'http', $incoming, $method, $path, $query);
            if ($alias !== null && !self::has_location() && self::send_location($alias, 301)) {
                nocache_headers();
                self::cache_control(0, false);
                self::response_headers($record, array(), $incoming, $projection, true);
                exit;
            }
        }
        $at = $projection['_condition_context']['at'] ?? time();
        $varies_by_viewer = Runevel_Redirect_Model::has_audience_source($record['rules'], $path, $at)
            || Runevel_Redirect_Model::has_condition_source($record['rules'], $path, $at);
        $conditional_response = $varies_by_viewer || Runevel_Redirect_Model::has_query_source($record['rules'], $path, $at)
            || Runevel_Redirect_Model::has_scheduled_source($record['rules'], $path, $at);
        if ($conditional_response) {
            if (!defined('DONOTCACHEPAGE')) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Established page-cache API shared by caching plugins.
                define('DONOTCACHEPAGE', true);
            }
            nocache_headers();
        }
        if ($varies_by_viewer) {
            header('Vary: Cookie', false);
        }
        $signed_in = $projection === null ? is_user_logged_in() : ($projection['_condition_context']['signed_in'] ?? false);
        $rules = $record['rules'];
        if (!in_array(Runevel_Site::request_method(), array('GET', 'HEAD'), true)
            || !Runevel_Redirect_Model::is_site_host($incoming)) {
            $rules = array_values(array_filter($rules, static fn(array $rule): bool => $rule['mode'] !== 'site'));
        }
        $facts = $projection === null ? Runevel_Redirect_Request_Conditions::facts($rules) : ($projection['_request_facts'] ?? array());
        $matched = Runevel_Redirect_Model::match($rules, $path, $query, $at, $signed_in, $facts);
        if ($matched === null) {
            self::missing_redirect($record, $path, $query, $incoming, $rules, $at, $signed_in, $facts, $projection);
            self::response_headers($record, array(), $incoming, $projection);
            return;
        }
        if (!Runevel_Redirect_Model::can_follow($rules, $path, $query, $at, $signed_in, $facts) || self::has_location()) {
            self::response_headers($record, array(), $incoming, $projection);
            return;
        }
        if ($projection !== null) {
            Runevel_Site::send_protocol_header('Redirect-Rule', (string) $matched['rule_id']);
        } elseif (RUNEVEL_EDITION === 'pro') {
            Runevel_Redirect_Debug::show_if_active($path, $matched);
        }
        $status = $matched['status'];
        $field = Runevel_Redirect_Response_Headers::FIELD;
        $headers = array_column($rules, $field, 'id')[$matched['rule_id']] ?? array();
        if (Runevel_Redirect_Model::terminal_status($status)) {
            nocache_headers();
            $description = get_status_header_desc($status);
            $status_guard = static fn($header, $code, $text, $protocol) => $protocol . ' ' . $status . ' ' . $description;
            add_filter('status_header', $status_guard, PHP_INT_MAX, 4);
            try {
                status_header($status);
            } finally {
                remove_filter('status_header', $status_guard, PHP_INT_MAX);
            }
            header('Content-Type: text/plain; charset=UTF-8');
            if ($status === 451) { header('X-Content-Type-Options: nosniff'); }
            self::response_headers($record, $headers, $incoming, $projection);
            if ($status === 451) {
                $origin = Runevel_Redirect_Model::origin();
                if ($origin !== '' && preg_match('/[\x00-\x20\x7f<>]/', $origin) === 0) {
                    header('Link: <' . $origin . '/>; rel="blocked-by"', false);
                }
                if (Runevel_Site::request_method() !== 'HEAD') {
                    $notices = array_column($record['rules'], 'legal_notice', 'id');
                    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentional UTF-8 plain text. The stored public notice was validated and this response is never HTML.
                    echo ($notices[$matched['rule_id']] ?? Runevel_Copy::text('seo.redirect_editor.legal_unavailable')) . "\n";
                }
            }
            if (in_array($status, array(403, 404), true) && Runevel_Site::request_method() !== 'HEAD') {
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core's standard status reason is plain text.
                echo $description . "\n";
            }
            self::record_hit($record, $matched['rule_id'], $projection);
            exit;
        }
        $location = $matched['location'];
        $during_move = false;
        foreach ($rules as $candidate) {
            if ($candidate['mode'] === 'site' && Runevel_Redirect_Model::active_at($candidate, $at)
                && str_starts_with($location, $candidate['target'])) {
                $during_move = true;
                nocache_headers();
                break;
            }
        }
        if (self::send_location($location, $status)) {
            $cache = array_column($rules, 'cache_seconds', 'id')[$matched['rule_id']] ?? null;
            $can_cache = !$conditional_response && !$during_move && $projection === null && !$signed_in && $query === ''
                && in_array(Runevel_Site::request_method(), array('GET', 'HEAD'), true);
            if (is_int($cache)) { self::cache_control($cache, $can_cache); }
            self::response_headers($record, $headers, $incoming, $projection);
            self::record_hit($record, $matched['rule_id'], $projection);
            exit;
        }
        self::response_headers($record, array(), $incoming, $projection);
    }

    private static function response_headers(array $record, array $rule, string $incoming, ?array $projection, bool $alias = false): void
    {
        $global = $record[Runevel_Redirect_Response_Headers::CONFIG] ?? array();
        if (($global === array() && $rule === array()) || (!$alias && !Runevel_Redirect_Model::is_site_host($incoming))
            || !in_array(Runevel_Site::request_method(), array('GET', 'HEAD'), true) || is_preview()) {
            return;
        }
        $fields = Runevel_Redirect_Response_Headers::combine($global, $rule, is_ssl());
        $emitted = Runevel_Redirect_Response_Headers::emit($fields);
        if ($projection !== null && $fields !== array()) {
            Runevel_Site::send_protocol_header('Redirect-Headers', Runevel_Redirect_Response_Headers::digest($emitted));
        }
    }

    private static function missing_redirect(array $record, string $path, string $query, string $incoming,
        array $rules, int $at, bool $signed_in, array $facts, ?array $projection): void
    {
        $policy = $record[Runevel_Redirect_Missing::CONFIG] ?? array();
        if ($policy === array() || !is_404() || http_response_code() !== 404 || is_preview() || is_feed()
            || !in_array(Runevel_Site::request_method(), array('GET', 'HEAD'), true)
            || !Runevel_Redirect_Model::is_site_host($incoming) || self::has_location()) {
            return;
        }
        $destination = Runevel_Redirect_Missing::resolve($policy, $path, $query, $record['allowlist']);
        if ($destination === null) { return; }
        if (str_starts_with($destination, Runevel_Redirect_Model::origin() . '/')) {
            $follow = Runevel_Redirect_Model::trace($rules, $destination, $at, $signed_in, $facts);
            $last_path = !is_wp_error($follow) && isset($follow['terminal']) ? wp_parse_url($follow['terminal'], PHP_URL_PATH) : null;
            if (is_wp_error($follow) || (is_string($last_path) && rtrim($last_path, '/') === rtrim($path, '/'))) { return; }
        }

        if (!self::send_location($destination, $policy['status'])) { return; }
        nocache_headers();
        self::cache_control(0, false);
        self::response_headers($record, array(), $incoming, $projection);
        if ($projection !== null) {
            Runevel_Site::send_protocol_header('Redirect-Rule', Runevel_Redirect_Missing::PROBE_RULE);
        } else {
            Runevel_Redirect_Log::record($path);
        }
        exit;
    }

    private static function has_location(): bool
    {
        foreach (headers_list() as $header) {
            if (stripos($header, 'Location:') === 0) { return true; }
        }
        return false;
    }

    private static function send_location(string $location, int $status): bool
    {
        $location_guard = static fn($filtered, $code) => $filtered === $location ? $location : false;
        $status_guard = static fn($filtered, $target) => $status;
        $redirect_host = wp_parse_url($location, PHP_URL_HOST);
        $allowed_host_guard = static fn(array $hosts): array => is_string($redirect_host) && $redirect_host !== ''
            ? array_values(array_unique(array_merge($hosts, array($redirect_host)))) : $hosts;
        add_filter('allowed_redirect_hosts', $allowed_host_guard);
        add_filter('wp_redirect', $location_guard, PHP_INT_MAX, 2);
        add_filter('wp_redirect_status', $status_guard, PHP_INT_MAX, 2);
        try {
            return wp_safe_redirect($location, $status, 'Runevel');
        } finally {
            remove_filter('allowed_redirect_hosts', $allowed_host_guard);
            remove_filter('wp_redirect', $location_guard, PHP_INT_MAX);
            remove_filter('wp_redirect_status', $status_guard, PHP_INT_MAX);
        }
    }

    private static function cache_control(int $seconds, bool $can_cache): void
    {
        if ($seconds > 0 && $can_cache) {
            // Core may already have emitted its generic 404 headers before this request became a redirect.
            $core_404 = is_404() && !has_filter('nocache_headers') ? (wp_get_nocache_headers()['Cache-Control'] ?? null) : null;
            foreach (headers_list() as $header) {
                if (stripos($header, 'Set-Cookie:') === 0 || (stripos($header, 'Cache-Control:') === 0
                    && trim(substr($header, strlen('Cache-Control:'))) !== $core_404
                    && preg_match('/\b(?:no-cache|no-store)\b/i', $header) === 1)) {
                    $can_cache = false;
                    break;
                }
            }
        }
        if ($seconds > 0 && $can_cache) {
            header('Cache-Control: private, max-age=' . $seconds, true);
            header('Expires: ' . gmdate('D, d M Y H:i:s', time() + $seconds) . ' GMT', true);
            header('Vary: Cookie', false);
            return;
        }
        if (!defined('DONOTCACHEPAGE')) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Shared page-cache API for a request-dependent redirect response.
            define('DONOTCACHEPAGE', true);
        }
        header('Cache-Control: private, no-store, max-age=0', true);
    }

    private static function record_hit(array $record, string $rule_id, ?array $projection): void
    {
        if ($projection === null && RUNEVEL_EDITION === 'pro') {
            $creation = $record['rule_creation']['rules'][$rule_id] ?? null;
            Runevel_Redirect_Stats::record(Runevel_Redirect_Stats::key($rule_id, $creation));
        }
    }

    public static function log_missing(): void
    {
        if (!self::public_request() || !is_404() || http_response_code() !== 404 || Runevel_Redirect_Probe::is_request()) {
            return;
        }
        $path = self::request_path();
        if (!is_wp_error($path)) {
            Runevel_Redirect_Log::record($path);
        }
    }

    public static function before_post_update(int $post_id, array $data): void
    {
        $post = get_post($post_id);
        if ($post instanceof WP_Post && $post->post_status === 'publish' && $post->post_password === ''
            && is_post_type_viewable($post->post_type) && isset($data['post_name'])
            && $data['post_name'] !== $post->post_name) {
            self::$post_preimages[$post_id] = array('slug' => $post->post_name, 'url' => get_permalink($post));
        }
    }

    public static function after_post_update(int $post_id, WP_Post $after, WP_Post $before): void
    {
        $old = self::$post_preimages[$post_id] ?? null;
        unset(self::$post_preimages[$post_id]);
        if (!is_array($old) || $before->post_name !== $old['slug'] || $after->post_name === $old['slug']
            || $after->post_status !== 'publish' || $after->post_password !== ''
            || !is_post_type_viewable($after->post_type)) {
            return;
        }
        Runevel_Redirect_Store::suggest_move($post_id, (string) $old['url'], (string) get_permalink($after));
    }
}
