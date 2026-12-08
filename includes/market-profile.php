<?php

declare(strict_types=1);

if (!defined('ABSPATH')) { exit; }

/** Target market is an explicit site setting, independent of interface language and billing country. */
final class Runevel_Market_Profile
{
    public const COUNTRIES = array('ALL','RU','US','GB','DE','FR','ES','MX','BR','CN','JP','KR','IN');
    private const ACTION = 'runevel_market_save';
    private const GLOBAL_REPORTS = array('gsc','ga4','bing');
    private const ALL_ADS = array('google','yandex','ly_japan','naver','baidu');

    public static function register(): void
    {
        Runevel_Site::register_client_action('admin_post_' . self::ACTION, array(__CLASS__, 'save'));
    }

    public static function current(): string
    {
        $settings = get_option(Runevel_Client_Options::name(Runevel_Wizard::OPTION), array());
        $stored = is_array($settings) ? ($settings['target_market'] ?? 'ALL') : 'ALL';
        return is_string($stored) && in_array($stored, self::COUNTRIES, true) ? $stored : 'ALL';
    }

    public static function label(string $country): string
    {
        return Runevel_Copy::text('seo.market.' . strtolower(in_array($country, self::COUNTRIES, true) ? $country : 'ALL'));
    }

    public static function ads(): array
    {
        return match (self::current()) {
            'ALL'=>self::ALL_ADS, 'RU'=>array('yandex'), 'CN'=>array('baidu'), 'JP'=>array('ly_japan','google'),
            'KR'=>array('naver','google'), default=>array('google')
        };
    }

    public static function reports(): array
    {
        return match (self::current()) {
            'ALL'=>array('gsc','ga4','webmaster','metrika','bing','tongji','naver_analytics'),
            'RU'=>array('webmaster','metrika','gsc','ga4'), 'CN'=>array('tongji','bing'),
            'KR'=>array('naver_analytics','gsc','ga4','bing'), default=>self::GLOBAL_REPORTS
        };
    }

    public static function verification(): array
    {
        return match (self::current()) {
            'ALL'=>array('google','bing','yandex','baidu','naver','haosou','sogou'), 'RU'=>array('yandex','google'),
            'CN'=>array('baidu','bing','haosou','sogou'), 'KR'=>array('naver','google','bing'), default=>array('google','bing')
        };
    }

    public static function local_business_platforms(): array
    {
        return match (self::current()) {
            'ALL' => array(),
            'RU' => array('yandex_business', 'two_gis', 'google_business'),
            'CN' => array('baidu_maps', 'bing_places'),
            'JP' => array('google_business', 'bing_places', 'yahoo_place_notice'),
            'KR' => array('naver_smartplace', 'google_business', 'bing_places'),
            default => array('google_business', 'bing_places'),
        };
    }

    public static function feed_formats(): array
    {
        return match (self::current()) { 'ALL'=>array('google','yandex'), 'RU'=>array('yandex'), 'CN'=>array(), default=>array('google') };
    }

    public static function russian_tools(): bool { return in_array(self::current(), array('ALL','RU'), true); }

    public static function google_demand(): bool { return !in_array(self::current(), array('RU','CN'), true); }

    public static function import_presets(array $presets): array
    {
        return self::russian_tools() ? $presets : array_diff_key($presets,array_flip(array('keys','pixel',Runevel_Wordstat_File::FAMILY)));
    }

    public static function wizard_sources(array $choices): array
    {
        $keys = array('wordpress');
        foreach (self::reports() as $key) {
            $keys[] = match ($key) { 'webmaster'=>'yandex_webmaster_file', 'metrika'=>'metrika_file', default=>$key . '_file' };
        }
        return array_intersect_key($choices, array_flip($keys));
    }

    public static function select(string $name = 'market'): void
    {
        echo '<label>' . esc_html(Runevel_Copy::text('seo.market.label')) . ' <select name="' . esc_attr($name) . '">';
        $current = self::current();
        foreach (self::COUNTRIES as $code) {
            echo '<option value="' . esc_attr($code) . '"' . selected($current, $code, false) . '>' . esc_html(self::label($code)) . '</option>';
        }
        echo '</select></label>';
    }

    /** Keep the site wizard and standalone country form on the same option and lock. */
    public static function with_settings_lock(callable $write): mixed
    {
        $lock = 'runevel:market:' . substr(hash('sha256', DB_NAME . '|' . get_current_blog_id() . '|' . home_url('/')), 0, 32);
        if (Runevel_Database::get_lock($lock, 0) !== '1') {
            return new WP_Error('runevel_wizard_market', Runevel_Copy::text('common.conflict'));
        }
        try {
            wp_cache_delete(Runevel_Client_Options::name(Runevel_Wizard::OPTION), 'options');
            return $write();
        } finally { Runevel_Database::release_lock($lock); }
    }

    public static function accepts(mixed $country, mixed $previous): bool
    {
        if (!in_array($country, self::COUNTRIES, true) || !in_array($previous, self::COUNTRIES, true)) { return false; }
        $current = self::current();
        return $current === $previous || $current === $country;
    }

    public static function change(string $country, string $previous): bool
    {
        return self::with_settings_lock(static function () use ($country, $previous) {
            if (!self::accepts($country, $previous)) { return false; }
            if (self::current() === $country) { return true; }
            $name = Runevel_Client_Options::name(Runevel_Wizard::OPTION);
            $settings = get_option($name, array());
            if (!is_array($settings)) { return false; }
            $settings['target_market'] = $country;
            update_option($name, $settings, false);
            return self::current() === $country;
        }) === true;
    }

    public static function settings_screen(): string
    {
        return RUNEVEL_EDITION === 'community' ? 'settings' : 'sources';
    }

    public static function save(): void
    {
        $input = wp_unslash($_POST);
        $site = get_current_blog_id();
        if (Runevel_Site::request_method() !== 'POST' || !Runevel_Wizard::can_manage() || is_network_admin()
            || !is_user_member_of_blog(get_current_user_id(), $site) || ($input['blog_id'] ?? '') !== (string)$site
            || !is_string($input['_wpnonce'] ?? null) || !wp_verify_nonce(sanitize_text_field($input['_wpnonce']), self::ACTION . '_' . $site)) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response'=>403));
        }
        if (!is_string($input['market'] ?? null) || !is_string($input['previous'] ?? null) || !self::change($input['market'], $input['previous'])) {
            wp_die(esc_html(Runevel_Copy::text('common.conflict')), '', array('response'=>409, 'back_link'=>true));
        }
        wp_safe_redirect(Runevel_Site::screen_post_url(self::settings_screen()) . '#runevel-market', 303);
        exit;
    }

    public static function render(): void
    {
        if (!current_user_can('runevel_read')) { return; }
        echo '<section class="runevel-card" id="runevel-market"><h2>' . esc_html(Runevel_Copy::text('seo.market.label')) . '</h2>';
        if (Runevel_Wizard::can_manage()) {
            if (RUNEVEL_EDITION === 'pro') {
                echo '<p>' . esc_html(Runevel_Copy::text('seo.market.help')) . '</p>';
            }
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            $site = get_current_blog_id();
            foreach (array('action'=>self::ACTION, 'blog_id'=>$site, 'previous'=>self::current()) as $key=>$value) {
                echo '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr((string)$value) . '">';
            }
            wp_nonce_field(self::ACTION . '_' . $site);
            self::select();
            submit_button(Runevel_Copy::text('action.save'), 'secondary');
            echo '</form>';
        } else { echo '<p>' . esc_html(self::label(self::current())) . '</p>'; }
        echo '</section>';
    }
}
