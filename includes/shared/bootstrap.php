<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

// Older installed editions must share the same selector during a staggered upgrade.
if (class_exists('Navira_Shared_Bootstrap', false) && !class_exists('Runevel_Shared_Bootstrap', false)) {
    class_alias('Navira_Shared_Bootstrap', 'Runevel_Shared_Bootstrap');
}
if (!class_exists('Runevel_Shared_Bootstrap', false)) {
    final class Runevel_Shared_Bootstrap
    {
        /** @var array<string,array<string,string>> */
        private static array $candidates = array();

        /** @var array<string,mixed>|null */
        private static ?array $selected = null;

        /** @var array<string,mixed>|null */
        private static ?array $diagnostic = null;

        private static bool $hook_registered = false;
        private static int $load_count = 0;

        /** @param array<string,string> $candidate */
        public static function register(array $candidate): void
        {
            $required = array('edition', 'version', 'shared_version', 'file', 'dir', 'url', 'loader');
            foreach ($required as $key) {
                if (!isset($candidate[$key]) || trim($candidate[$key]) === '') {
                    return;
                }
            }
            if (!in_array($candidate['edition'], array('community', 'pro'), true)) {
                return;
            }
            self::$candidates[wp_normalize_path($candidate['file'])] = $candidate;
            if (!self::$hook_registered) {
                add_action('plugins_loaded', array(__CLASS__, 'boot'), -1000);
                self::$hook_registered = true;
            }
        }

        public static function boot(): void
        {
            if (self::$selected !== null || self::$candidates === array()) {
                return;
            }
            $candidates = array_values(self::$candidates);
            usort($candidates, static function (array $left, array $right): int {
                $version = version_compare($right['version'], $left['version']);
                if ($version !== 0) {
                    return $version;
                }
                return ($right['edition'] === 'pro' ? 1 : 0) <=> ($left['edition'] === 'pro' ? 1 : 0);
            });
            $shared_versions = array_values(array_unique(array_column($candidates, 'shared_version')));
            $majors = array_values(array_unique(array_map(array(__CLASS__, 'major'), $shared_versions)));
            if (count($majors) > 1) {
                self::$diagnostic = array(
                    'code' => 'incompatible_shared_runtime',
                    'message' => self::copy($candidates[0], 'error.newer_schema'),
                    'versions' => $shared_versions,
                );
            }
            self::$selected = $candidates[0];
            if ((self::$selected['runtime_symbols'] ?? null) !== 'runevel') {
                self::define_legacy_runtime_constants(self::$selected);
            }
            $loader = self::$selected['loader'];
            if (!is_file($loader)) {
                self::$diagnostic = array(
                    'code' => 'shared_runtime_missing',
                    'message' => self::copy(self::$selected, 'error.migration'),
                    'versions' => $shared_versions,
                );
                self::register_notice();
                return;
            }
            require_once $loader;
            self::$load_count = 1;
            self::register_notice();
            do_action('navira_shared_runtime_loaded', self::$selected, self::$diagnostic);
        }

        public static function activate(string $plugin_file): void
        {
            self::boot();
            $storage = class_exists(Runevel_Storage::class, false) ? Runevel_Storage::class : 'Navira_Storage';
            if (!class_exists($storage, false)) {
                wp_die(esc_html(self::copy(self::$selected ?? array(), 'error.unknown')));
            }
            $result = $storage::install_schema();
            if (is_wp_error($result)) {
                if (!function_exists('deactivate_plugins')) {
                    require_once ABSPATH . 'wp-admin/includes/plugin.php';
                }
                deactivate_plugins(plugin_basename($plugin_file), true);
                wp_die(esc_html($result->get_error_message()));
            }
            if (class_exists(Runevel_Redirect_Stats::class, false)) {
                Runevel_Redirect_Stats::ensure_table();
            }
        }

        /** @return array<string,mixed>|null */
        public static function selected(): ?array
        {
            return self::$selected;
        }

        /** @return array<string,mixed>|null */
        public static function diagnostic(): ?array
        {
            return self::$diagnostic;
        }

        public static function load_count(): int
        {
            return self::$load_count;
        }

        /** @param array<string,mixed> $candidate */
        private static function copy(array $candidate, string $message_id): string
        {
            $path = trailingslashit((string) ($candidate['dir'] ?? '')) . 'assets/copy.json';
            $catalog = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
            global $wpdb;
            $state = get_option('runevel_client_option_names_v1', array());
            $moved = is_array($state) && is_int($state['cache_until'] ?? null)
                && $state === array('version'=>1,'site'=>(int)get_current_blog_id(),'prefix'=>$wpdb->prefix,'cache_until'=>$state['cache_until']);
            $settings = get_option($moved ? 'runevel_settings' : 'navira_settings', array());
            if (is_array($settings) && isset($settings['locale'])) {
                $locale = in_array($settings['locale'], array('ru_RU', 'en_US'), true)
                    ? $settings['locale'] : 'ru_RU';
            } else {
                $wordpress_locale = function_exists('determine_locale') ? determine_locale() : get_locale();
                $locale = str_starts_with(strtolower((string) $wordpress_locale), 'en') ? 'en_US' : 'ru_RU';
            }
            $message = is_array($catalog) ? ($catalog['messages'][$message_id][$locale] ?? null) : null;
            return is_string($message) && $message !== '' ? $message : $message_id;
        }

        private static function major(string $version): string
        {
            $parts = explode('.', $version, 2);
            return preg_match('/^[0-9]+$/', $parts[0]) === 1 ? $parts[0] : 'invalid';
        }

        /** @param array<string,string> $selected */
        private static function define_legacy_runtime_constants(array $selected): void
        {
            $constants = array(
                'NAVIRA_VERSION' => $selected['version'],
                'NAVIRA_FILE' => $selected['file'],
                'NAVIRA_DIR' => $selected['dir'],
                'NAVIRA_URL' => $selected['url'],
                'NAVIRA_EDITION' => $selected['edition'],
                'NAVIRA_SHARED_RUNTIME_VERSION' => $selected['shared_version'],
            );
            foreach ($constants as $name => $value) {
                if (!defined($name)) {
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.VariableConstantNameFound -- $name comes only from the six literal NAVIRA_* compatibility constants in the closed array above.
                    define($name, $value);
                }
            }
        }

        private static function register_notice(): void
        {
            if (self::$diagnostic !== null) {
                add_action('admin_notices', array(__CLASS__, 'render_notice'));
            }
        }

        public static function render_notice(): void
        {
            if (self::$diagnostic === null || !current_user_can('manage_options')) {
                return;
            }
            $candidate = self::$selected ?? array();
            echo '<div class="notice notice-error"><p>' . esc_html((string) self::$diagnostic['message']) . '</p>';
            echo '<details><summary>' . esc_html(self::copy($candidate, 'common.technical_details')) . '</summary>';
            echo '<p><code>' . esc_html((string) (self::$diagnostic['code'] ?? '')) . '</code></p>';
            if (isset(self::$diagnostic['versions']) && is_array(self::$diagnostic['versions'])) {
                echo '<p>' . esc_html(self::copy($candidate, 'field.version')) . ': <code>'
                    . esc_html(implode(' / ', self::$diagnostic['versions'])) . '</code></p>';
            }
            echo '</details></div>';
        }
    }
    class_alias(Runevel_Shared_Bootstrap::class, 'Navira_Shared_Bootstrap');
}
