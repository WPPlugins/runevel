<?php

declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Read-only connection surface shipped in both editions. */
final class Runevel_Connections_UI
{
    public static function register(): void { add_action('admin_enqueue_scripts', array(__CLASS__, 'assets')); }
    public static function assets(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only local admin asset selection using closed literal page/view values; no state-changing request is processed here.
        if (isset($_GET['page'], $_GET['view']) && in_array($_GET['page'], array('runevel', 'navira'), true) && $_GET['view'] === 'sources') {
            wp_enqueue_style('runevel-connections', RUNEVEL_URL . 'assets/runevel-connections.css', array(), RUNEVEL_VERSION);
        }
    }
    public static function slot(string $key): string
    {
        foreach (array('seo.connections.' => '', 'seo.field.' => 'seo-field-', 'seo.state.' => 'seo-state-') as $prefix => $replacement) {
            if (str_starts_with($key, $prefix)) { return $replacement . substr($key, strlen($prefix)); }
        }
        return str_replace('.', '-', $key);
    }
    public static function caption(string $key): string
    {
        return '<span data-runevel-copy="' . esc_attr($key) . '">' . esc_html(Runevel_Copy::text($key)) . '</span>';
    }
    public static function attrs(string $key): string
    {
        return ' data-runevel-slot="' . esc_attr(self::slot($key)) . '" data-runevel-copy-aria-label="'
            . esc_attr($key) . '" aria-label="' . esc_attr(Runevel_Copy::text($key)) . '"';
    }
    public static function status(string $key, string $role = 'status', string $slot = ''): void
    {
        echo '<p role="' . esc_attr($role) . '" data-runevel-slot="' . esc_attr($slot ?: self::slot($key) . '-status') . '">' . wp_kses_post(self::caption($key)) . '</p>';
    }
    public static function value(string $key, string $value): void
    {
        echo '<div><dt data-runevel-slot="' . esc_attr(self::slot($key) . '-field') . '">' . wp_kses_post(self::caption($key))
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attrs() escapes every attribute; the optional class is a literal and data is escaped below.
            . '</dt><dd' . (preg_match('/[\r\n\t]| {2}|^ | $/', $value) === 1 ? ' class="runevel-literal-text"' : '') . self::attrs($key) . '>';
        if ($key === 'seo.field.filter') {
            echo '<textarea class="runevel-literal-copy" readonly spellcheck="false" rows="6" aria-label="'
                . esc_attr(Runevel_Copy::text($key)) . '">' . esc_textarea($value) . '</textarea>';
        } else {
            echo esc_html(str_replace('&', '&amp;', $value));
        }
        echo '</dd></div>';
    }
    /** Read the saved datasets independently of their current connections. */
    public static function source_records(): void
    {
        if (!current_user_can('runevel_read')) { return; }
        global $wpdb;
        $table = Runevel_Storage::table_names()['sources'];
        echo '<section class="runevel-section" data-runevel-slot="records"><h3>' . wp_kses_post(self::caption('screen.sources.title')) . '</h3>';
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded current source-page rows and total are read from the owned import index with explicit errors and integer pagination; core entity APIs cannot supply this custom source/name contract. */ $total = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table));
        if ($wpdb->last_error !== '' || $total === null) {
            self::status('error.read_unavailable', 'alert', 'load-error-status'); echo '</section>'; return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only numeric pagination: scalar input is converted and clamped to the actual page count below, and only the integer offset reaches prepare().
        $raw_page = wp_unslash($_GET['source_page'] ?? '1');
        $last_page = max(1, (int)ceil((int)$total / 50));
        $page = is_scalar($raw_page) ? max(1, min($last_page, (int)$raw_page)) : 1;
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded current source-page rows and total are read from the owned import index with explicit errors and integer pagination; core entity APIs cannot supply this custom source/name contract. */ $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT source_key,provider,context_json,status FROM %i ORDER BY id DESC LIMIT 51 OFFSET %d',
            $table, ($page - 1) * 50), ARRAY_A);
        // A concurrent removal can invalidate the requested last page without emptying the list.
        if ($wpdb->last_error === '' && $rows === array() && $page > 1) {
            $page = 1;
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded current source-page rows and total are read from the owned import index with explicit errors and integer pagination; core entity APIs cannot supply this custom source/name contract. */ $rows = $wpdb->get_results($wpdb->prepare('SELECT source_key,provider,context_json,status FROM %i ORDER BY id DESC LIMIT 51', $table), ARRAY_A);
        }
        if ($wpdb->last_error !== '' || !is_array($rows)) {
            self::status('error.read_unavailable', 'alert', 'load-error-status'); echo '</section>'; return;
        }
        $has_next = count($rows) > 50;
        $rows = array_slice($rows, 0, 50);
        try { $names = Runevel_Storage::source_names(array_column($rows, 'source_key')); }
        catch (Throwable) { self::status('error.read_unavailable', 'alert', 'load-error-status'); echo '</section>'; return; }
        if ($rows === array()) {
            $empty_hint = !class_exists('Runevel_Ingest', false) ? 'seo.release.not_in_edition'
                : (current_user_can('manage_options') ? 'screen.sources.empty_hint' : 'common.read_only');
            echo '<div data-runevel-slot="empty"><p>' . wp_kses_post(self::caption('screen.sources.empty')) . '</p><p>'
                . wp_kses_post(self::caption($empty_hint)) . '</p></div>';
        } else {
            $columns = array('field.source_name','field.provider','field.status','field.period','field.received_at');
            $providers = array('gsc'=>'provider.gsc','ga4'=>'provider.ga4','webmaster'=>'provider.yandex_webmaster',
                'metrika'=>'provider.metrika','bing'=>'provider.bing');
            echo '<div class="runevel-table-wrap"><table class="widefat striped runevel-responsive-table runevel-source-records"><thead><tr>';
            foreach ($columns as $key) { echo '<th>' . wp_kses_post(self::caption($key)) . '</th>'; }
            echo '</tr></thead><tbody>';
            foreach ($rows as $row) {
                try { $context = Runevel_Strict_Json::decode_typed((string)$row['context_json'], 512); }
                catch (Throwable) { $context = array(); }
                $unknown = Runevel_Copy::text('common.unknown');
                $timezone = is_string($context['timezone'] ?? null) && $context['timezone'] !== '' ? $context['timezone'] : '';
                try { $valid_timezone = $timezone !== '' && new DateTimeZone($timezone) instanceof DateTimeZone; }
                catch (Throwable) { $valid_timezone = false; }
                $dates = array();
                foreach (array('period_start','period_end') as $key) {
                    $date = is_string($context[$key] ?? null) ? $context[$key] : '';
                    try { $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC')); }
                    catch (Throwable) { $parsed = false; }
                    $dates[] = $parsed instanceof DateTimeImmutable && $parsed->format('Y-m-d') === $date
                        ? Runevel_Format::date_time($date . 'T00:00:00Z', 'UTC')['table_date'] : $unknown;
                }
                $timestamp = is_string($context['source_timestamp'] ?? null) ? trim($context['source_timestamp']) : '';
                $received_value = $unknown;
                if ($timestamp !== '' && $valid_timezone) {
                    $received = Runevel_Format::date_time($timestamp, $timezone);
                    if ($received['table_date'] !== $unknown) { $received_value = $received['table_date'] . ' ' . $received['time']; }
                }
                $status = array('complete'=>'option.complete','partial'=>'option.incomplete')[$row['status']] ?? 'common.unknown';
                $source_name = $names[$row['source_key']] ?? ($row['provider'] === 'bing' ? Runevel_Copy::text('seo.bing.source_name') : $unknown);
                $values = array($source_name, Runevel_Copy::text($providers[$row['provider']] ?? 'common.unknown'),
                    Runevel_Copy::text($status), implode(' - ', $dates) . ' · ' . ($valid_timezone ? $timezone : $unknown), $received_value);
                echo '<tr data-runevel-source-key="' . esc_attr((string)$row['source_key']) . '">';
                foreach ($values as $index => $value) {
                    echo '<td data-label="' . esc_attr(Runevel_Copy::text($columns[$index])) . '">';
                    if ($index === 3) {
                        echo '<span class="runevel-source-period"><span class="runevel-source-date">' . esc_html($dates[0])
                            . '</span> - <span class="runevel-source-date">' . esc_html($dates[1]) . '</span> · '
                            . esc_html($valid_timezone ? $timezone : $unknown) . '</span>';
                    } else {
                        echo esc_html(str_replace('&', '&amp;', (string) ($value)));
                    }
                    echo '</td>';
                }
                echo '</tr>';
            }
            echo '</tbody></table></div>';
        }
        if ($page > 1 || $has_next) {
            echo '<nav class="runevel-actions" data-runevel-slot="pagination">';
            foreach (array('action.previous'=>$page - 1,'action.next_page'=>$page + 1) as $key => $target) {
                if (($key === 'action.previous' && $page === 1) || ($key === 'action.next_page' && !$has_next)) { continue; }
                $url = add_query_arg(array('page'=>'runevel','view'=>'sources','source_page'=>$target), admin_url('admin.php'));
                echo '<a class="button" href="' . esc_url($url) . '">' . wp_kses_post(self::caption($key)) . '</a>';
            }
            echo '</nav>';
        }
        echo '</section>';
    }
    public static function render(): void
    {
        if (!current_user_can('runevel_read')) { return; }
        echo '<section class="runevel-section runevel-connections" id="connections" data-runevel-section="connections">';
        echo '<h3>' . wp_kses_post(self::caption('seo.connections.live')) . '</h3>';
        $can = class_exists('Runevel_Connections_Editor', false) && !is_wp_error(Runevel_Connections_Model::authorize(get_current_blog_id()));
        if ($can) { echo '<p data-runevel-slot="connection_help-help">' . wp_kses_post(self::caption('seo.connections.connection_help')) . '</p>'; }
        if (!$can) { self::status(defined('RUNEVEL_EDITION') && RUNEVEL_EDITION === 'pro' ? 'seo.state.readonly' : 'seo.release.not_in_edition', 'note', 'readonly-status'); }
        try { $rows = Runevel_Connections_Read::view(); $record = Runevel_Connections_Read::record(); }
        catch (Throwable $e) { self::status('error.read_unavailable', 'alert', 'load-error-status'); echo '</section>'; return; }
        if (!array_filter($rows, static fn($row) => isset($row['config']))) { self::status('seo.state.empty', 'status', 'empty-status'); }
        echo '<div class="runevel-connection-cards">';
        $markets = class_exists('Runevel_Market_Profile', false) ? Runevel_Market_Profile::reports() : array_keys($rows);
        foreach ($rows as $provider => $row) {
            if (!in_array($provider, $markets, true) && !isset($record['connections'][$provider]) && !isset($row['config'])) { continue; }
            echo '<article class="runevel-connection-card" data-connection-provider="' . esc_attr($provider) . '"><h4>'
                . wp_kses_post(self::caption(Runevel_Connections_Read::providers()[$provider])) . '</h4>';
            self::status($row['status'] === 'not_connected' && !$can
                ? 'status.source_disconnected' : Runevel_Connections_Read::status_copy($row['status'], $provider));
            echo '<dl>';
            self::value('seo.connections.method', Runevel_Copy::text(isset($row['config']) ? 'seo.connections.live'
                : (RUNEVEL_EDITION === 'pro' && $provider !== 'bing' ? 'seo.connections.file' : 'common.not_available')));
            self::value('seo.connections.access_scope', $row['scope'] ?? Runevel_Copy::text('common.unknown'));
            if (isset($row['config'])) {
                $c = $row['config']; self::value('seo.field.property', $c['property_id']);
                self::value($provider === 'bing' ? 'seo.bing.manual_period' : 'field.period', $c['period_start'] . ' - ' . $c['period_end']);
                self::value('seo.field.timezone', $c['timezone']);
                if ($provider !== 'bing') {
                    self::value('seo.field.filter', Runevel_Data_Contract::canonical_json($c['filters'] ?: new stdClass()));
                }
                self::value('field.grain', $provider === 'bing' ? Runevel_Copy::text('seo.bing.site_date') : $c['grain']);
            }
            $job = $row['job'] ?? null;
            if ($provider === 'bing') {
                self::value('seo.field.provider', Runevel_Copy::text('seo.bing.all_surfaces'));
                if (is_array($job)) {
                    self::value('seo.bing.received_days', (string) $job['received_rows']);
                }
            } else {
                self::value('seo.connections.checkpoint', is_array($job) ? (string) $job['offset'] : Runevel_Copy::text('common.unknown'));
                self::value('seo.connections.received_pages', is_array($job) ? (string) $job['pages'] : Runevel_Copy::text('common.unknown'));
            }
            if (is_array($job)) {
                $completeness = $job['completeness'] === 'complete' ? 'option.complete' : 'option.incomplete';
                if ($provider === 'bing' && $job['state'] === 'complete' && $job['received_rows'] === 0) {
                    $completeness = 'seo.bing.no_days';
                } elseif ($provider === 'gsc' && $job['state'] === 'complete' && $job['received_rows'] === 0) {
                    $completeness = 'seo.page_performance.no_rows';
                }
                self::value($provider === 'bing' ? 'seo.bing.last_completeness' : 'field.completeness', Runevel_Copy::text($completeness));
            }
            if ($provider === 'gsc') {
                $inspection = $row['inspection'] ?? null;
                echo '<div><dt data-runevel-slot="inspection_result-field">' . wp_kses_post(self::caption('seo.connections.inspection_result'))
                    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
                    . '</dt><dd' . self::attrs('seo.connections.inspection_result') . '>';
                $key = is_array($inspection) ? match ($inspection['status']) {
                    'indexed' => 'status.index_yes', 'not_indexed' => 'status.index_no', default => 'seo.connections.index_unknown'
                } : 'seo.connections.index_unknown';
                self::status($key);
                if (is_array($inspection)) { echo '<p>' . esc_html(str_replace('&', '&amp;', (string) ($inspection['url']))) . '</p><time>' . esc_html($inspection['observed_at']) . '</time>'; }
                echo '</dd></div>';
            }
            echo '</dl>';
            if ($can) { Runevel_Connections_Editor::controls($provider, $row, $record['version']); }
            if ($provider === 'bing') {
                Runevel_Bing_Inspection::render();
                if ($can) { Runevel_Connections_Editor::bing_inspection_controls($row, $record['version']); }
            }
            echo '</article>';
        }
        echo '</div>';
        if ($can) { Runevel_Connections_Editor::render($record['version']); }
        echo '</section>';
    }
}
