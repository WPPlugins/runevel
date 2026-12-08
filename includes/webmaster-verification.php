<?php

declare(strict_types=1);

if (!defined('ABSPATH')) { exit; }

/** Publish only the verification token chosen for this exact site and search engine. */
final class Runevel_Webmaster_Verification
{
    public const OPTION = 'runevel_webmaster_verification_v1';
    private const ACTION = 'runevel_webmaster_verification';
    private const ENGINES = array(
        'google'=>array('google-site-verification','Google Search Console','https://search.google.com/search-console/'),
        'bing'=>array('msvalidate.01','Bing Webmaster Tools','https://www.bing.com/webmasters/'),
        'yandex'=>array('yandex-verification','Яндекс Вебмастер','https://webmaster.yandex.ru/'),
        'baidu'=>array('baidu-site-verification','百度搜索资源平台 · Baidu','https://ziyuan.baidu.com/'),
        'naver'=>array('naver-site-verification','Naver Search Advisor','https://searchadvisor.naver.com/'),
        'haosou'=>array('360-site-verification','360站长平台 · 360 Search','https://zhanzhang.so.com/'),
        'sogou'=>array('sogou-site-verification','搜狗搜索资源平台 · Sogou','https://zhanzhang.sogou.com/'),
    );

    public static function register(): void
    {
        add_action('wp_head', array(__CLASS__, 'head'), 2);
        Runevel_Site::register_client_action('admin_post_' . self::ACTION, array(__CLASS__, 'save'));
    }

    private static function tokens(): array
    {
        $stored = get_option(self::OPTION, array());
        if (!is_array($stored) || ($stored['site'] ?? '') !== home_url('/') || !is_array($stored['tokens'] ?? null)) { return array(); }
        $out = array();
        foreach (self::ENGINES as $key=>$engine) {
            $value = $stored['tokens'][$key] ?? '';
            if (is_string($value) && preg_match('/^[A-Za-z0-9._=+\/-]{4,256}$/D', $value)) { $out[$key] = $value; }
        }
        return $out;
    }

    private static function revision(array $tokens): string
    {
        return hash('sha256', wp_json_encode(array(get_current_blog_id(),home_url('/'),$tokens),JSON_THROW_ON_ERROR));
    }

    private static function parse(string $field, string $name): ?string
    {
        $field = trim($field);
        if ($field === '') { return ''; }
        if (str_starts_with($field,'<')) {
            if (strlen($field) > 1024 || !preg_match('/^<meta\b[^<>]*\/?>$/iD', $field)) { return null; }
            $tag = new WP_HTML_Tag_Processor($field);
            if (!$tag->next_tag('META') || $tag->get_attribute('name') !== $name || !is_string($tag->get_attribute('content'))) { return null; }
            $field = $tag->get_attribute('content');
        }
        return preg_match('/^[A-Za-z0-9._=+\/-]{4,256}$/D', $field) ? $field : null;
    }

    private static function permitted(): bool
    {
        return !is_network_admin() && current_user_can('manage_options') && is_user_member_of_blog(get_current_user_id(), get_current_blog_id());
    }

    private static function offered(array $tokens): array
    {
        return array_values(array_unique(array_merge(Runevel_Market_Profile::verification(), array_keys($tokens))));
    }

    public static function save(): void
    {
        $input = wp_unslash($_POST);
        $site = get_current_blog_id();
        if (Runevel_Site::request_method() !== 'POST' || !self::permitted() || ($input['blog_id'] ?? '') !== (string)$site
            || !is_string($input['_wpnonce'] ?? null) || !wp_verify_nonce(sanitize_text_field($input['_wpnonce']), self::ACTION . '_' . $site)) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response'=>403));
        }
        $lock = 'runevel:verification:' . substr(hash('sha256', DB_NAME . '|' . $site . '|' . home_url('/')), 0, 32);
        $code = 409;
        if (Runevel_Database::get_lock($lock,0) === '1') {
            try {
                $old = self::tokens();
                $form = $input['tokens'] ?? null;
                if (!is_array($form) || ($input['revision'] ?? '') !== self::revision($old) || ($input['market'] ?? '') !== Runevel_Market_Profile::current()
                    || array_diff(array_keys($form), self::offered($old)) || array_diff(self::offered($old), array_keys($form))) {
                    throw new RuntimeException('conflict');
                }
                $next = $old;
                foreach ($form as $key=>$value) {
                    $v = is_string($value) ? self::parse($value,self::ENGINES[$key][0]) : null;
                    if ($v === null) { $code = 422; throw new RuntimeException('token'); }
                    if ($v === '') { unset($next[$key]); } else { $next[$key] = $v; }
                }
                if ($old != $next) { update_option(self::OPTION, array('site'=>home_url('/'),'tokens'=>$next), false); }
                if (self::tokens() != $next) { throw new RuntimeException('storage'); }
                $code = 200;
            } catch (RuntimeException $error) {
                // Nothing is written until all engine identifiers and token values have been verified.
            } finally { Runevel_Database::release_lock($lock); }
        }
        if ($code !== 200) {
            wp_die(esc_html(Runevel_Copy::text($code === 422 ? 'seo.verify.invalid' : 'common.conflict')), '', array('response'=>(int) $code, 'back_link'=>true));
        }
        $front = (int) get_option('page_on_front');
        if ($front > 0) { clean_post_cache($front); }
        wp_safe_redirect(Runevel_Site::screen_post_url(Runevel_Market_Profile::settings_screen()) . '#runevel-webmaster-verification', 303);
        exit;
    }

    public static function head(): void
    {
        if (!is_front_page() || is_paged() || is_feed() || is_embed() || is_preview() || is_404() || is_search()) { return; }
        foreach (self::tokens() as $key=>$value) {
            echo '<meta name="' . esc_attr(self::ENGINES[$key][0]) . '" content="' . esc_attr($value) . '">' . "\n";
        }
    }

    public static function render(): void
    {
        if (!self::permitted()) { return; }
        $tokens = self::tokens();
        echo '<section class="runevel-card" id="runevel-webmaster-verification"><h2>' . esc_html(Runevel_Copy::text('seo.verify.title'))
            . '</h2><p>' . esc_html(Runevel_Copy::text('seo.verify.help')) . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        $site = get_current_blog_id();
        foreach (array('action'=>self::ACTION, 'blog_id'=>$site, 'market'=>Runevel_Market_Profile::current(), 'revision'=>self::revision($tokens)) as $key=>$value) {
            echo '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr((string)$value) . '">';
        }
        wp_nonce_field(self::ACTION . '_' . $site);
        foreach (self::offered($tokens) as $key) {
            [, $name, $url] = self::ENGINES[$key];
            echo '<p><label>' . esc_html($name) . '<br><input type="text" class="regular-text" name="tokens[' . esc_attr($key) . ']" maxlength="1024" value="'
                . esc_attr($tokens[$key] ?? '') . '"></label> <a href="' . esc_url($url) . '">' . esc_html(Runevel_Copy::text('seo.verify.cabinet')) . '</a></p>';
        }
        submit_button(Runevel_Copy::text('action.save'), 'secondary');
        echo '</form></section>';
    }
}
