<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Site-scoped locale boundary for every Navira delivery surface.
 *
 * The stable message code and typed parameters remain machine data. Only the
 * human-readable message is rendered for the selected site/recipient locale.
 */
final class Runevel_Locale
{
    public const CONTENT_LANGUAGES = array(
        'ru_RU'=>'Русский','en_US'=>'English (United States)','en_GB'=>'English (United Kingdom)',
        'de_DE'=>'Deutsch','fr_FR'=>'Français','es_ES'=>'Español (España)','es_MX'=>'Español (México)',
        'pt_BR'=>'Português (Brasil)','zh_CN'=>'简体中文','ja'=>'日本語','ko_KR'=>'한국어',
        'en_IN'=>'English (India)','hi_IN'=>'हिन्दी (भारत)'
    );

    public static function content_language(mixed $code): bool
    {
        return is_string($code) && isset(self::CONTENT_LANGUAGES[$code]);
    }

    public static function article_language(array $demand, mixed $requested): string
    {
        if (self::content_language($requested)) { return $requested; }
        $market = $demand['market_country'] ?? $demand['region'] ?? '';
        if ($market === 'IN' && isset($demand['metric_type'])) {
            return ($demand['search_language'] ?? '') === 'hi' ? 'hi_IN' : 'en_IN';
        }
        $defaults = array('US'=>'en_US','GB'=>'en_GB','DE'=>'de_DE','FR'=>'fr_FR','ES'=>'es_ES','MX'=>'es_MX',
            'BR'=>'pt_BR','CN'=>'zh_CN','JP'=>'ja','KR'=>'ko_KR');
        if (isset($demand['metric_type'],$defaults[$market])) { return $defaults[$market]; }
        $ui = Runevel_Copy::locale();
        return self::content_language($ui) ? $ui : 'en_US';
    }

    private const MESSAGE_ID = 'common.notice';
    private const AJAX_ACTION = 'navira_locale_message';
    /** @var array<int,bool> */
    private static array $locale_cache_enqueue_errors = array();

    public static function register(): void
    {
        if (RUNEVEL_EDITION === 'pro') { add_action('init', array(__CLASS__, 'load_pro_textdomain'), 0); }
        add_action('init', array(__CLASS__, 'register_metadata_fallback'), 1);
        add_action('load_textdomain', array('Runevel_Copy', 'reset_wordpress_catalog'));
        add_action('unload_textdomain', array('Runevel_Copy', 'reset_wordpress_catalog'));
        add_action('rest_api_init', array(__CLASS__, 'register_rest_route'));
        Runevel_Site::register_client_action('wp_ajax_runevel_locale_message', array(__CLASS__, 'handle_ajax'));
        add_action('init', array(__CLASS__, 'register_public_block'));
        add_action('wp_loaded', array(__CLASS__, 'retry_locale_cache_invalidation'));
        add_action('admin_notices', array(__CLASS__, 'locale_cache_notice'));
        add_action('enqueue_block_editor_assets', array(__CLASS__, 'enqueue_managed_editor_blocks'));
        foreach (array('navira_settings','runevel_settings') as $name) {
            add_action('update_option_' . $name, array(__CLASS__, 'settings_locale_changed'), 10, 2);
            add_action('add_option_' . $name, array(__CLASS__, 'settings_locale_added'), 10, 2);
        }
        add_filter('navira_cron_notification_payload', array(__CLASS__, 'cron_notification_payload'));
    }

    /** The privately distributed Pro edition retains its offline translation files. */
    public static function load_pro_textdomain(): void
    {
        // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- The Pro package is distributed outside WordPress.org; register its offline domain on init. Community uses core language packs without this call.
        load_plugin_textdomain('runevel-pro', false, dirname(plugin_basename(RUNEVEL_FILE)) . '/languages');
    }

    /** Keep native WordPress plugin metadata local even when no global language pack is installed. */
    public static function register_metadata_fallback(): void
    {
        add_filter('gettext', array(__CLASS__, 'metadata_fallback'), 10, 3);
    }

    public static function metadata_fallback(string $translated, string $text, string $domain): string
    {
        if (!in_array($domain, array('runevel', 'runevel-pro'), true) || $translated !== $text) { return $translated; }
        $description = Runevel_Copy::plugin_description();
        if ($description === null || !is_string($description['en_US'] ?? null)
            || !is_string($description['ru_RU'] ?? null) || $description['ru_RU'] === ''
            || $text !== $description['en_US']) { return $translated; }
        $locale = function_exists('determine_locale') ? determine_locale() : get_locale();
        $value = $description[$locale] ?? (str_starts_with(strtolower($locale), 'ru') ? $description['ru_RU'] : null);
        return is_string($value) && $value !== '' ? $value : $translated;
    }

    public static function settings_locale_added(string $option, $settings): void
    {
        self::settings_locale_changed(array(), $settings);
    }

    public static function settings_locale_changed($before, $after): void
    {
        if (!function_exists('wp_cache_post_change')
            || self::settings_locale($before) === self::settings_locale($after)) {
            return;
        }
        if (!update_option('runevel_locale_cache_pending', wp_generate_uuid4(), false)) {
            self::$locale_cache_enqueue_errors[get_current_blog_id()] = true;
            return;
        }
        unset(self::$locale_cache_enqueue_errors[get_current_blog_id()]);
        self::retry_locale_cache_invalidation();
    }

    public static function locale_cache_notice(): void
    {
        if (!current_user_can('runevel_manage_settings') || !function_exists('wp_cache_post_change')) { return; }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A pending generation can appear after a cached missing-option result; read the current owned checkpoint before displaying its state.
        $pending = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, 'runevel_locale_cache_pending'));
        if ($wpdb->last_error !== '' || $pending !== null || !empty(self::$locale_cache_enqueue_errors[get_current_blog_id()])) {
            echo '<div class="notice notice-error"><p data-runevel-copy="error.read_unavailable">' . esc_html(Runevel_Copy::text('error.read_unavailable')) . '</p></div>';
        }
    }

    public static function retry_locale_cache_invalidation(): void
    {
        if (!function_exists('wp_cache_post_change')) { return; }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Snapshot the exact owned generation for conditional clearing; option caches and a later independent read cannot preserve this concurrent-work precondition.
        $pending = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, 'runevel_locale_cache_pending'));
        if ($wpdb->last_error !== '' || !is_string($pending)) { return; }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Locale-change invalidation must find current native posts containing the owned blocks; this direct bounded-scope selection drives the existing explicit page-cache invalidations. */ $posts = $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_status IN ('publish','private')"
            . ' AND (post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s)',
            '%' . $wpdb->esc_like('<!-- wp:runevel/comparison ') . '%',
            '%' . $wpdb->esc_like('<!-- wp:runevel/locale-message ') . '%',
            '%' . $wpdb->esc_like('<!-- wp:navira/comparison ') . '%',
            '%' . $wpdb->esc_like('<!-- wp:navira/locale-message ') . '%'
        ));
        if ($wpdb->last_error !== '' || !is_array($posts)) { return; }
        // A locale change affects owned block labels, never related archives.
        $single_post_only = static function ($related): bool { return false; };
        add_filter('wpsc_delete_related_pages_on_edit', $single_post_only, PHP_INT_MAX);
        try {
            foreach ($posts as $post_id) {
                wp_cache_post_change((int) $post_id);
            }
        } catch (Throwable $error) {
            return;
        } finally {
            remove_filter('wpsc_delete_related_pages_on_edit', $single_post_only, PHP_INT_MAX);
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Clear only the generation whose owned posts were invalidated; Core delete_option() cannot condition its deletion on these raw bytes and could discard a newer task.
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name=%s AND BINARY option_value=BINARY %s', $wpdb->options, 'runevel_locale_cache_pending', $pending));
        // Evict instead of caching absence: a newer generation may already exist after a zero-row conditional deletion.
        foreach (array('runevel_locale_cache_pending', 'alloptions', 'notoptions') as $key) { wp_cache_delete($key, 'options'); }
    }

    private static function settings_locale($settings): string
    {
        if (is_array($settings) && array_key_exists('locale', $settings)) {
            $saved = $settings['locale'];
            return is_string($saved) && Runevel_Copy::supports_locale($saved) ? $saved : 'ru_RU';
        }
        return Runevel_Copy::wordpress_default_locale();
    }

    /** @return array<string,mixed> */
    public static function message_payload(string $code, array $params = array(), ?string $locale = null): array
    {
        $typed = array();
        foreach ($params as $name => $value) {
            if (is_int($value) || is_float($value) || is_string($value)) {
                $typed[(string) $name] = $value;
            }
        }
        $selected = Runevel_Copy::locale($locale);
        $messages = Runevel_Copy::locale_messages($selected);
        $message = is_array($messages[$code] ?? null) ? $messages[$code] : array();
        $available = array_key_exists($selected, $message) && self::valid_value($message[$selected]);

        return array(
            'code' => $code,
            'params' => (object) $typed,
            'locale' => $selected,
            'message' => Runevel_Copy::text($code, $typed, $selected),
            'translation_available' => $available,
        );
    }

    /** @return array<string,mixed> */
    public static function javascript_payload(?string $locale = null): array
    {
        $selected = Runevel_Copy::locale($locale);
        $source = Runevel_Copy::locale_messages($selected);
        $messages = array();
        $params = array();
        $missing = array();
        foreach ($source as $id => $message) {
            if (!is_array($message) || !array_key_exists($selected, $message) || !self::valid_value($message[$selected])) {
                $missing[] = (string) $id;
                continue;
            }
            $messages[(string) $id] = $message[$selected];
            $params[(string) $id] = array_values(array_filter($message['params'] ?? array(), 'is_string'));
        }
        sort($missing, SORT_STRING);

        return array(
            'locale' => $selected,
            'plural_categories' => Runevel_Copy::locale_profiles()[$selected]['plural_categories'],
            'messages' => $messages,
            'params' => $params,
            'message_count' => count($messages),
            'missing' => $missing,
            'valid' => $source !== array() && $missing === array(),
            'emergency' => Runevel_Copy::text('error.translation', array(), $selected),
        );
    }

    public static function enqueue_javascript_catalog(string $handle): bool
    {
        return wp_localize_script($handle, 'RunevelI18n', self::javascript_payload());
    }

    public static function register_rest_route(): void
    {
        Runevel_Site::register_api_route('/locale-message', array(
            'methods' => 'GET',
            'callback' => array(__CLASS__, 'rest_message'),
            'permission_callback' => static fn(): bool => current_user_can('runevel_read') || current_user_can('manage_options'),
        ));
    }

    public static function rest_message(WP_REST_Request $request): WP_REST_Response
    {
        return new WP_REST_Response(self::message_payload(self::MESSAGE_ID), 200);
    }

    /** @return array<string,mixed> */
    public static function ajax_message(): array
    {
        return self::message_payload(self::MESSAGE_ID);
    }

    public static function handle_ajax(): void
    {
        if (!isset($_SERVER['REQUEST_METHOD']) || !in_array($_SERVER['REQUEST_METHOD'], array('GET', 'HEAD', 'POST'), true)) {
            wp_send_json_error(self::message_payload('error.forbidden'), 405);
        }
        if (!current_user_can('runevel_read') && !current_user_can('manage_options')) {
            wp_send_json_error(self::message_payload('error.forbidden'), 403);
        }
        if (!is_string($_REQUEST['nonce'] ?? $_REQUEST['_ajax_nonce'] ?? $_REQUEST['_wpnonce'] ?? '')) { wp_die(-1, '', array('response' => 403)); }
        check_ajax_referer(self::AJAX_ACTION, 'nonce');
        wp_send_json_success(self::ajax_message());
    }

    /** @param array<string,mixed> $request @return array<string,mixed> */
    public static function cron_notification_payload(array $request): array
    {
        $code = is_string($request['code'] ?? null) ? $request['code'] : 'common.processing';
        $params = is_array($request['params'] ?? null) ? $request['params'] : array();
        $recipient_locale = is_string($request['recipient_locale'] ?? null) ? $request['recipient_locale'] : null;
        return self::message_payload($code, $params, $recipient_locale);
    }

    /** Register the current block and its non-insertable compatibility name. */
    public static function register_block_pair(string $slug, array $args): array
    {
        $legacy = $args;
        $legacy['supports'] = array_merge($legacy['supports'] ?? array(), array('inserter' => false));
        return array(
            register_block_type('runevel/' . $slug, $args),
            register_block_type('navira/' . $slug, $legacy),
        );
    }

    /** Unrelated REST routes do not need editor labels or their translated catalog. */
    public static function rest_block_labels(array $blocks, array $messages): void
    {
        add_filter('rest_prepare_block_type', static function ($response, WP_Block_Type $block) use ($blocks, $messages) {
            if (!$response instanceof WP_REST_Response || !in_array($block, $blocks, true)) { return $response; }
            $data = $response->get_data();
            if (!is_array($data)) { return $response; }
            foreach ($messages as $field => $message) {
                if (array_key_exists($field, $data) && ($data[$field] === '' || $data[$field] === null)) {
                    $data[$field] = Runevel_Copy::text($message);
                }
            }
            $response->set_data($data);
            return $response;
        }, 10, 2);
    }

    public static function register_public_block(): void
    {
        self::register_block_pair('locale-message', array(
            'api_version' => 3,
            'supports' => array('inserter' => false, 'html' => false),
            'render_callback' => array(__CLASS__, 'render_public_block'),
        ));
        if (class_exists('Runevel_Comparisons', false)) {
            Runevel_Comparisons::register_public_block();
        }
        if (class_exists('Runevel_Internal_Links', false)) {
            Runevel_Internal_Links::register_public_block();
        }
    }

    /** Keep existing managed blocks editable as part of a post without exposing their data controls. */
    public static function enqueue_managed_editor_blocks(): void
    {
        $brand = Runevel_Copy::text('common.brand');
        $labels = array(
            'locale-message' => array($brand, Runevel_Copy::text(self::MESSAGE_ID)),
            'comparison' => array(Runevel_Copy::text('field.comparison'), $brand),
            'links' => array(Runevel_Copy::text('nav.links'), $brand),
        );
        $registry = WP_Block_Type_Registry::get_instance();
        $definitions = array();
        foreach ($labels as $slug => [$title, $message]) {
            foreach (array('runevel/', 'navira/') as $namespace) {
                $name = $namespace . $slug;
                $type = $registry->get_registered($name);
                if ($type !== null) {
                    $definitions[$name] = array(
                        'apiVersion' => $type->api_version,
                        'title' => $title,
                        'message' => $message,
                        'attributes' => (object) $type->attributes,
                        'supports' => $type->supports,
                    );
                }
            }
        }
        $asset = 'assets/runevel-managed-blocks.js';
        wp_enqueue_script('runevel-managed-blocks', RUNEVEL_URL . $asset,
            array('wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components'),
            RUNEVEL_VERSION . '.' . (string) filemtime(RUNEVEL_DIR . $asset), true);
        wp_localize_script('runevel-managed-blocks', 'RunevelManagedBlocks', $definitions);
    }

    /** @param array<string,mixed> $attributes */
    public static function render_public_block(array $attributes = array(), string $content = '', ?WP_Block $block = null): string
    {
        $page_locale = apply_filters('navira_public_page_locale', null, $block);
        $locale = is_string($page_locale) && Runevel_Copy::supports_locale($page_locale)
            ? $page_locale
            : Runevel_Copy::locale();
        $payload = self::message_payload(self::MESSAGE_ID, array(), $locale);
        return '<p class="runevel-locale-message" lang="' . esc_attr(str_replace('_', '-', $locale)) . '" data-runevel-copy="' . esc_attr(self::MESSAGE_ID) . '">' . esc_html((string) $payload['message']) . '</p>';
    }

    private static function valid_value(mixed $value): bool
    {
        if (is_string($value)) {
            return $value !== '';
        }
        return is_array($value)
            && $value !== array()
            && count(array_filter($value, static fn($form): bool => is_string($form) && $form !== '')) === count($value);
    }
}
