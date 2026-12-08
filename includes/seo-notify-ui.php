<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Shared diagnostics; write controls are loaded exclusively by Pro. */
final class Runevel_Notify_UI
{
    public static function caption(string $key): string { return Runevel_Connections_UI::caption($key); }
    public static function slot(string $key): string
    {
        return str_starts_with($key, 'seo.index_notify.') ? substr($key, 17) : Runevel_Connections_UI::slot($key);
    }
    public static function attrs(string $key): string
    {
        return ' data-runevel-slot="' . esc_attr(self::slot($key)) . '" data-runevel-copy-aria-label="'
            . esc_attr($key) . '" aria-label="' . esc_attr(Runevel_Copy::text($key)) . '"';
    }
    public static function status(string $key, string $role = 'status', string $slot = ''): void
    {
        echo '<p role="' . esc_attr($role) . '" data-runevel-slot="' . esc_attr($slot ?: self::slot($key) . '-status') . '">'
            . wp_kses_post(self::caption($key)) . '</p>';
    }
    public static function value(string $key, string $value): void
    {
        echo '<div><dt data-runevel-slot="' . esc_attr(self::slot($key) . '-field') . '">' . wp_kses_post(self::caption($key))
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
            . '</dt><dd' . (preg_match('/[\r\n\t]| {2}|^ | $/', (string) ($value)) === 1 ? ' class="runevel-literal-text"' : '') . self::attrs($key) . '>' . esc_html(str_replace('&', '&amp;', (string) ($value))) . '</dd></div>';
    }
    public static function render(): void
    {
        if (!current_user_can('runevel_read')) { return; }
        echo '<section id="index-notify" class="runevel-section runevel-connections runevel-notify" data-runevel-section="index-notify">';
        echo '<h3>' . wp_kses_post(self::caption('seo.index_notify.queue')) . '</h3>';
        echo '<p data-runevel-slot="limits_help-help">' . wp_kses_post(self::caption('seo.index_notify.limits_help')) . '</p>';
        $can = class_exists('Runevel_Notify_Editor', false) && !is_wp_error(Runevel_Notify_Model::authorize(get_current_blog_id()));
        if (!$can) { self::status(defined('RUNEVEL_EDITION') && RUNEVEL_EDITION === 'pro' ? 'seo.state.readonly' : 'seo.release.not_in_edition', 'note', 'readonly-status'); }
        try { $record = Runevel_Notify_Read::record(); $jobs = Runevel_Notify_Read::jobs(100); }
        catch (Throwable $e) { self::status('error.read_unavailable', 'alert', 'load-error-status'); echo '</section>'; return; }
        if ($can) { Runevel_Notify_Editor::flash(); }
        $china = class_exists('Runevel_Market_Profile',false) && Runevel_Market_Profile::current() === 'CN';
        if ($china) {
            echo '<p>' . esc_html(Runevel_Copy::text('seo.market.baidu_discovery')) . ' <a href="https://ziyuan.baidu.com/linksubmit/index">'
                . esc_html(Runevel_Copy::text('seo.market.baidu_submit')) . '</a></p>';
        }
        echo '<div class="runevel-connection-cards">';
        foreach (array('indexnow' => 'IndexNow', 'google' => 'Google Indexing API') as $provider => $label) {
            if ($china && empty($record['providers'][$provider]['enabled'])) { continue; }
            echo '<article class="runevel-connection-card" data-notify-provider="' . esc_attr($provider) . '"><h4>' . esc_html($label) . '</h4><dl>';
            self::value('seo.field.notification_method', $label);
            self::value('seo.field.target_url', home_url('/'));
            // This installation's local budget cannot prove the remote project's available quota.
            self::value('seo.index_notify.quota', Runevel_Copy::text('common.unknown'));
            echo '</dl>';
            if (!($record['providers'][$provider]['enabled'] ?? false)) { self::status('status.source_disconnected'); }
            if ($can) { Runevel_Notify_Editor::configure_form($provider, $record['version']); }
            echo '</article>';
        }
        echo '</div>';
        if ($can) { Runevel_Notify_Editor::send_form($record); }
        if ($jobs === array()) { self::status('seo.state.empty', 'status', 'empty-status'); }
        echo '<div class="runevel-notify-jobs" data-runevel-slot="queue">';
        foreach ($jobs as $job) {
            echo '<article class="runevel-connection-card" data-notify-job="' . esc_attr($job['fingerprint']) . '"><dl>';
            self::value('seo.field.notification_method', $job['provider'] === 'google' ? 'Google Indexing API' : 'IndexNow');
            self::value('seo.field.target_url', $job['url']);
            echo '<div><dt data-runevel-slot="response-field">' . wp_kses_post(self::caption('seo.index_notify.response')) . '</dt><dd'
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
                . self::attrs('seo.index_notify.response') . '>';
            self::status(Runevel_Notify_Read::status_copy($job['status'])); echo '</dd></div></dl>';
            if ($job['status'] === 'accepted') { self::status('seo.state.notification_sent'); }
            if (in_array($job['status'], array('in_flight', 'delivery_unknown'), true)) { self::status('error.apply_unconfirmed', 'alert'); }
            if ($job['next_due_at'] > 0) { echo '<time datetime="' . esc_attr(gmdate('c', $job['next_due_at'])) . '">'
                . esc_html(wp_date('Y-m-d H:i:s T', $job['next_due_at'])) . '</time>'; }
            if ($can && in_array($job['status'], array('queued', 'retry_wait', 'rate_limited', 'quota_wait'), true)) {
                Runevel_Notify_Editor::resume_form($job, $record['version']);
            }
            echo '</article>';
        }
        echo '</div></section>';
    }
}
