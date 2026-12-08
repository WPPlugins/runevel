<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

final class Runevel_AI_UI
{
    public static function register(): void { add_action('admin_enqueue_scripts', array(__CLASS__, 'assets')); }
    public static function assets(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only local admin asset selection using closed literal page/view values; no state-changing request is processed here.
        if (isset($_GET['page'], $_GET['view']) && in_array($_GET['page'], array('runevel', 'navira'), true) && $_GET['view'] === 'signals') {
            wp_enqueue_style('runevel-connections', RUNEVEL_URL . 'assets/runevel-connections.css', array(), RUNEVEL_VERSION);
            wp_enqueue_style('runevel-ai', RUNEVEL_URL . 'assets/runevel-ai.css', array(), RUNEVEL_VERSION);
            wp_enqueue_script('runevel-ai', RUNEVEL_URL . 'assets/runevel-ai-editor.js', array(), RUNEVEL_VERSION, true);
        }
    }
    public static function caption(string $key): string { return Runevel_Connections_UI::caption($key); }
    public static function slot(string $key): string { return str_starts_with($key, 'seo.ai_readiness.') ? substr($key, 17) : Runevel_Connections_UI::slot($key); }
    public static function attrs(string $key): string
    {
        return ' data-runevel-slot="' . esc_attr(self::slot($key)) . '" data-runevel-copy-aria-label="' . esc_attr($key) . '" aria-label="' . esc_attr(Runevel_Copy::text($key)) . '"';
    }
    public static function status(string $key, string $slot, string $role = 'status'): void
    {
        echo '<p role="' . esc_attr($role) . '" data-runevel-slot="' . esc_attr($slot) . '">' . wp_kses_post(self::caption($key)) . '</p>';
    }
    public static function value(string $key, string $value): void
    {
        echo '<div><dt data-runevel-slot="' . esc_attr(self::slot($key) . '-field') . '">' . wp_kses_post(self::caption($key))
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
            . '</dt><dd' . (preg_match('/[\r\n\t]| {2}|^ | $/', (string) ($value)) === 1 ? ' class="runevel-literal-text"' : '') . self::attrs($key) . '>' . esc_html(str_replace('&', '&amp;', (string) ($value))) . '</dd></div>';
    }
    private static function observation_time(string $value): string
    {
        $date = Runevel_Format::date_time($value, Runevel_Format::display_timezone());
        return $date['table_date'] === Runevel_Format::unknown()
            ? $date['table_date'] : $date['table_date'] . ' ' . $date['time'] . ' ' . $date['timezone'];
    }
    private static function requested_observation(): ?array
    {
        if (!isset($_GET['ai_url'])) { return null; }
        if (Runevel_Site::request_method() !== 'GET') {
            self::status('error.forbidden', 'validation-error-status', 'alert');
            return null;
        }
        $nonce = isset($_GET['_wpnonce']) && is_string($_GET['_wpnonce'])
            ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
        if (!wp_verify_nonce($nonce, 'navira_ai_read')) {
            self::status('error.forbidden', 'validation-error-status', 'alert');
            return null;
        }
        $url = is_string($_GET['ai_url']) ? esc_url_raw(wp_unslash($_GET['ai_url']), array('http', 'https')) : '';
        if ($url === '' || strlen($url) > 2048) {
            self::status('seo.error.validation', 'validation-error-status', 'alert');
            return null;
        }
        $result = Runevel_AI_Read::observe(get_current_blog_id(), $url);
        if (is_wp_error($result)) {
            $message = $result->get_error_code() === 'navira_ai_php_dom' ? 'error.php_dom' : 'seo.error.validation';
            self::status($message, 'validation-error-status', 'alert');
            return null;
        }
        return $result;
    }

    public static function render(): void
    {
        if (!Runevel_AI_Read::scope(get_current_blog_id())) { return; }
        echo '<section id="ai-readiness" class="runevel-section runevel-connections runevel-ai-readiness" data-runevel-section="ai-readiness">';
        echo '<h3>' . wp_kses_post(self::caption('seo.section.ai_readiness')) . '</h3><p>' . wp_kses_post(self::caption('seo.help.ai_readiness')) . '</p>';
        $can = class_exists('Runevel_AI_Editor', false) && Runevel_AI_Store::authorize(get_current_blog_id());
        if ($can) { self::status('seo.ai_readiness.limits_help', 'limits_help-help'); }
        if (!$can) { self::status(defined('RUNEVEL_EDITION') && RUNEVEL_EDITION === 'pro' ? 'seo.state.readonly' : 'seo.release.not_in_edition', 'readonly-status', 'note'); }
        try { $rows = Runevel_AI_Read::rows(Runevel_AI_Read::KIND); $answers = Runevel_AI_Read::rows(Runevel_AI_Read::CITATION_KIND); $export = Runevel_AI_Read::export_state(); }
        catch (Throwable $e) { self::status('error.read_unavailable', 'load-error-status', 'alert'); echo '</section>'; return; }
        if ($can) { Runevel_AI_Editor::flash(); Runevel_AI_Editor::forms($export); }
        else {
            echo '<form class="runevel-ai-form" method="get" action="' . esc_url(admin_url('admin.php')) . '"><input type="hidden" name="page" value="runevel"><input type="hidden" name="view" value="signals">';
            wp_nonce_field('navira_ai_read');
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
            echo '<label>' . wp_kses_post(self::caption('seo.field.target_url')) . '<input type="url" name="ai_url" maxlength="2048" required' . self::attrs('seo.field.target_url') . '></label><button type="submit" class="button" data-runevel-copy="action.view">' . esc_html(Runevel_Copy::text('action.view')) . '</button><p data-runevel-slot="loading-status" hidden>' . wp_kses_post(self::caption('common.loading')) . '</p></form>';
            $observation = self::requested_observation();
            if ($observation !== null) {
                array_unshift($rows, $observation);
            }
        }
        if (!$rows && !$answers) { self::status('seo.state.empty', 'empty-status'); }
        if (!$answers) { self::status('seo.state.no_observations', 'seo-state-no_observations-status'); }
        echo '<div class="runevel-ai-observations">';
        foreach ($rows as $v) {
            echo '<article class="runevel-connection-card"><h4>' . wp_kses_post(self::caption('seo.ai_readiness.access')) . '</h4><dl>';
            self::value('seo.field.target_url', $v['url']); self::value('seo.field.observed_at', self::observation_time($v['observed_at']));
            self::value('seo.ai_readiness.source', Runevel_Copy::text($v['source'] === 'anonymous_current_http' ? 'seo.navigation_editor.http_response' : 'common.unknown'));
            self::value('seo.field.content', $v['main_text']);
            self::value('seo.field.canonical', $v['canonical'] ? implode("\n", $v['canonical']) : Runevel_Copy::text('common.unknown'));
            self::value('seo.field.author', $v['authorship'] ? implode("\n", array_column($v['authorship'], 'value')) : Runevel_Copy::text('common.unknown'));
            foreach ($v['robots_snippet'] as $directive) { self::value('seo.field.robots', $directive['agent'] . ': ' . $directive['value']); }
            foreach ($v['source_links'] as $link) { self::value('seo.ai_readiness.source', $link['text'] . "\n" . $link['url']); }
            echo '</dl>';
            foreach ($v['schema_text_comparisons'] as $comparison) {
                if ($comparison['present_in_observed_text'] !== false) { continue; }
                echo '<div class="runevel-ai-mismatch" data-runevel-slot="schema-text-difference">';
                self::status('status.source_review', 'schema-text-review-status', 'note');
                echo '<dl>'; self::value('seo.field.source_path', $comparison['locator']);
                self::value('seo.field.schema_value', $comparison['value']); echo '</dl></div>';
            }
            echo '<details><summary>' . wp_kses_post(self::caption('common.technical_details')) . '</summary><textarea class="runevel-ai-raw runevel-literal-copy" readonly spellcheck="false" rows="10" aria-label="' . esc_attr(Runevel_Copy::text('common.technical_details')) . '">'
                . esc_textarea(wp_json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_AMP)) . '</textarea></details></article>';
        }
        foreach ($answers as $v) {
            echo '<article class="runevel-connection-card"><dl>';
            foreach (array('source_service' => 'source', 'model' => 'model', 'prompt' => 'question', 'answer' => 'answer') as $field => $slot) { self::value('seo.ai_readiness.' . $slot, $v[$field]); }
            self::value('seo.ai_readiness.method', $v['method'] === 'manual_review' && $v['schema'] === 'navira.ai-citation.v2'
                ? Runevel_Copy::text('seo.ai_answer.manual') : $v['method']);
            self::value('seo.field.observed_at', self::observation_time($v['observed_at']));
            if ($v['schema'] === 'navira.ai-citation.v2') {
                foreach (array('mode' => 'seo.ai_answer.mode', 'locale' => 'seo.ai_answer.language',
                    'region' => 'seo.field.region', 'mention_term' => 'seo.ai_answer.term') as $field => $key) {
                    self::value($key, $v[$field]);
                }
                self::value('seo.ai_answer.outcome', Runevel_Copy::text(Runevel_AI_Read::CITATION_OUTCOMES[$v['outcome']]));
            }
            if ($v['citation_url'] !== null) { self::value('seo.ai_readiness.citation', $v['citation_url']); }
            echo '</dl>';
            if ($v['schema'] === 'navira.ai-citation.v1' && $v['citation_url'] === null) {
                self::status('seo.ai_readiness.no_citation', 'no_citation-status');
            }
            echo '</article>';
        }
        echo '</div>';
        if ($can) { echo '<p data-runevel-slot="llms_help-help">' . wp_kses_post(self::caption('seo.ai_readiness.llms_help')) . '</p>'; }
        echo '<dl>'; self::value('seo.ai_readiness.llms_enabled', Runevel_Copy::text($export['enabled'] ? 'common.yes' : 'common.no')); echo '</dl></section>';
    }
}
