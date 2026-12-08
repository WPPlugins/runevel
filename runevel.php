<?php
/**
 * Plugin Name: Runevel
 * Description: Site checks, SEO settings and suggestions for improving pages.
 * Version: 1.4.100
 * Requires at least: 6.6
 * Requires PHP: 8.1
 * Author: Runevel
 * Author URI: https://runevel.ru/
 * License: GPLv3
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: runevel
 * Domain Path: /languages
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/includes/shared/bootstrap.php';
add_action('plugins_loaded',static function(){
    $selected=Runevel_Shared_Bootstrap::selected();
    if(!is_array($selected)||wp_normalize_path($selected['file'])!==wp_normalize_path(__FILE__))return;
    require_once __DIR__ . '/includes/store-checkout.php';
    Runevel_Store_Checkout_Entry::register();
},20);

Runevel_Shared_Bootstrap::register(array(
    'edition' => 'community',
    'version' => '1.4.100',
    'shared_version' => '1.4.100',
    'runtime_symbols' => 'runevel',
    'file' => __FILE__,
    'dir' => plugin_dir_path(__FILE__),
    'url' => plugin_dir_url(__FILE__),
    'loader' => plugin_dir_path(__FILE__) . 'includes/shared/runtime-loader.php',
));

if (!function_exists('runevel_activate')) {
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- runevel_ is the public brand prefix; existing shared compatibility callbacks retain their namespace during migration.
    function runevel_activate(bool $network_wide = false): void
    {
        Runevel_Shared_Bootstrap::activate(__FILE__);
        $legacy = 'navira/navira.php';
        $current = 'runevel/runevel.php';
        $active = $network_wide ? get_site_option('active_sitewide_plugins', array()) : get_option('active_plugins', array());
        $legacy_active = is_array($active) && ($network_wide ? isset($active[$legacy]) : in_array($legacy, $active, true));
        if ($legacy_active && is_file(WP_PLUGIN_DIR . '/' . $legacy)) {
            $header = get_file_data(WP_PLUGIN_DIR . '/' . $legacy, array('name' => 'Plugin Name', 'version' => 'Version'));
            $owned = in_array($header['name'], array('Navira', 'Navira - Навира', 'Навира', 'Runevel'), true)
                && strlen($header['version']) <= 64
                && preg_match('/^[0-9]+(?:\.[0-9]+){1,3}(?:[-+][0-9A-Za-z.-]+)?$/D', $header['version']) === 1
                && version_compare($header['version'], '1.4.100', '<=');
            if ($owned) {
                // Core writes activation after this hook; replace the legacy entry in that same option write.
                $filter = $network_wide ? 'pre_update_site_option_active_sitewide_plugins' : 'pre_update_option_active_plugins';
                add_filter($filter, static function ($plugins) use ($network_wide, $legacy, $current) {
                    if (!is_array($plugins)) { return $plugins; }
                    if ($network_wide) {
                        if (isset($plugins[$current])) { unset($plugins[$legacy]); }
                        return $plugins;
                    }
                    if (!in_array($current, $plugins, true)) { return $plugins; }
                    return array_values(array_filter($plugins, static fn($plugin): bool => $plugin !== $legacy));
                }, PHP_INT_MAX);
            }
        }
    }
}
register_activation_hook(__FILE__, 'runevel_activate');
