<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class Runevel_Admin
{
    /** The rejected Overview form exists only in this authorized request. */
    private static ?WP_Error $overview_form_error = null;
    /** @var array{error:WP_Error,view:string,notice:bool}|null */
    private static ?array $post_error = null;
    /** @return array<string,string> */
    public static function tabs(): array
    {
        return array(
            'overview' => self::text('nav.overview'),
            'sources' => self::text('nav.sources'),
            'pages' => self::text('nav.pages'),
            'queries' => self::text('nav.queries'),
            'signals' => self::text('nav.signals'),
            'plans' => self::text('nav.plans'),
            'comparisons' => self::text('nav.comparisons'),
            'links' => self::text('nav.links'),
            'results' => self::text('nav.results'),
            'history' => self::text('nav.history'),
            'settings' => self::text('nav.settings'),
            'help' => self::text('nav.help'),
        );
    }

    public static function register(): void
    {
        add_action('admin_menu', array(__CLASS__, 'menu'));
        add_filter('admin_title', array(__CLASS__, 'legacy_admin_title'), 10, 2);
        add_action('admin_enqueue_scripts', array(__CLASS__, 'assets'));
        Runevel_Site::register_screen_posts(__CLASS__, array(
            'runevel_registry_start' => array('handle_registry_start', 'pages', 'manage_options'),
            'runevel_registry_step' => array('handle_registry_step', 'pages', 'manage_options'),
            'runevel_community_note' => array('handle_note', 'signals', 'manage_options'),
            'runevel_community_backup' => array('handle_backup', 'settings', 'manage_options'),
        ));



        Runevel_Site::register_client_action('admin_post_runevel_community_purge', array(__CLASS__, 'handle_purge'));
        Runevel_Site::register_client_action('admin_post_runevel_audit_export', array(__CLASS__, 'handle_audit_export'));
    }

    public static function menu(): void
    {
        $brand = self::text('common.brand');
        add_menu_page($brand, $brand, 'manage_options', 'runevel', array(__CLASS__, 'render'), 'dashicons-chart-area', 58);
        add_submenu_page('', $brand, $brand, 'manage_options', 'navira', array(__CLASS__, 'render'));
    }

    public static function legacy_admin_title(string $admin_title, string $title): string
    {
        $screen = get_current_screen();
        if ($title !== '' || !$screen || $screen->id !== 'admin_page_navira') {
            return $admin_title;
        }
        return self::text('common.brand') . $admin_title;
    }

    public static function assets(string $hook): void
    {
        if (!in_array($hook, array('toplevel_page_runevel', 'admin_page_navira'), true)) {
            return;
        }
        wp_enqueue_style('runevel', RUNEVEL_URL . 'assets/runevel.css', array(), RUNEVEL_VERSION);
        wp_enqueue_script('runevel', RUNEVEL_URL . 'assets/runevel.js', array(), RUNEVEL_VERSION . '.' . (string) filemtime(RUNEVEL_DIR . 'assets/runevel.js'), true);
        Runevel_Locale::enqueue_javascript_catalog('runevel');
    }

    public static function render(): void
    {
        self::authorize_page();
        if (self::$post_error !== null) {
            $result = self::$post_error;
            if ($result['notice']) {
                echo '<div class="notice notice-error" role="alert"><p>'
                    . esc_html($result['error']->get_error_message()) . '</p></div>';
            }
            self::render_app($result['view']);
            return;
        }
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $setup = isset($_GET['setup']) && is_string($_GET['setup']) ? sanitize_key(wp_unslash($_GET['setup'])) : '';
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ if (Runevel_Wizard::is_step($setup) || ($setup === '' && Runevel_Wizard::needs_setup() && !isset($_GET['tab']) && !isset($_GET['view']))) {
            Runevel_Wizard::render($setup === '' ? 'language' : $setup);
            return;
        }
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $tab = isset($_GET['view'])
            /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ ? sanitize_key(wp_unslash($_GET['view']))
            /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ : (isset($_GET['tab']) && is_string($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'overview');
        $legacy_tabs = array('registry' => 'pages', 'findings' => 'signals', 'audit' => 'history', 'data' => 'settings');
        $tab = $legacy_tabs[$tab] ?? $tab;
        if (!isset(self::tabs()[$tab])) {
            $tab = 'overview';
        }
        self::render_app($tab);
    }

    private static function render_app(string $tab): void
    {
        echo '<div class="wrap notranslate" id="runevel-app" data-runevel="app" data-runevel-screen="' . esc_attr($tab) . '" lang="' . esc_attr(str_replace('_', '-', Runevel_Copy::locale())) . '" translate="no">';
        echo '<div data-runevel-slot="skip"><a class="screen-reader-text" href="#runevel-panel" data-runevel-copy="common.skip">' . esc_html(self::text('common.skip')) . '</a></div>';
        echo '<div data-runevel-slot="brand"><h1 data-runevel-copy="common.brand">' . esc_html(self::text('common.brand')) . '</h1></div>';

        echo '<div class="runevel-app-layout"><aside class="runevel-section-navigation">';
        echo '<nav class="runevel-section-menu runevel-section-menu--desktop" data-runevel-slot="navigation" aria-label="' . esc_attr(self::text('common.menu')) . '">';
        foreach (self::tabs() as $key => $label) {
            $class = $key === $tab ? 'runevel-section-link is-current' : 'runevel-section-link';
            $url = add_query_arg(array('page' => 'runevel', 'view' => $key), admin_url('admin.php'));
            $current = $key === $tab ? ' aria-current="page"' : '';
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- current is a closed literal aria-current fragment; all dynamic URL/class/text values are escaped.
            echo '<a class="' . esc_attr($class) . '" href="' . esc_url($url) . '"' . $current . ' data-runevel-copy="nav.' . esc_attr($key) . '">' . esc_html($label) . '</a>';
        }
        echo '</nav><div class="runevel-section-select-wrap"><label for="runevel-section-select"><span>' . esc_html(self::text('common.menu')) . '</span><select id="runevel-section-select" data-runevel-section-select>';
        foreach (self::tabs() as $key => $label) {
            $url = add_query_arg(array('page' => 'runevel', 'view' => $key), admin_url('admin.php'));
            echo '<option value="' . esc_url($url) . '"' . selected($key, $tab, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></label></div>';
        echo '<div class="runevel-section-menu-mobile"><div data-runevel-slot="navigation-toggle"><button type="button" class="button runevel-section-menu-toggle" aria-label="' . esc_attr(self::text('common.menu')) . '" aria-expanded="false" aria-controls="runevel-mobile-section-menu" data-runevel-copy="common.menu">' . esc_html(self::text('common.menu')) . '</button></div>';
        echo '<nav class="runevel-section-menu runevel-section-menu--mobile" id="runevel-mobile-section-menu" data-runevel-slot="navigation" aria-label="' . esc_attr(self::text('common.menu')) . '" hidden>';
        echo '<div data-runevel-slot="navigation-close"><button type="button" class="button runevel-section-menu-close" aria-label="' . esc_attr(self::text('common.close_menu')) . '" data-runevel-copy="common.close_menu">' . esc_html(self::text('common.close_menu')) . '</button></div>';
        foreach (self::tabs() as $key => $label) {
            $class = $key === $tab ? 'runevel-section-link is-current' : 'runevel-section-link';
            $url = add_query_arg(array('page' => 'runevel', 'view' => $key), admin_url('admin.php'));
            $current = $key === $tab ? ' aria-current="page"' : '';
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- current is a closed literal aria-current fragment; all dynamic URL/class/text values are escaped.
            echo '<a class="' . esc_attr($class) . '" href="' . esc_url($url) . '"' . $current . ' data-runevel-copy="nav.' . esc_attr($key) . '">' . esc_html($label) . '</a>';
        }
        echo '</nav></div><div class="runevel-context" data-runevel-slot="language"><span data-runevel-copy="common.language">' . esc_html(self::text('common.language')) . '</span>: ' . wp_kses(Runevel_Wizard::language_links(), array('span'=>array('class'=>true),'a'=>array('href'=>true,'data-runevel-copy'=>true))) . '</div>';
        echo '<div class="runevel-context" data-runevel-slot="site"><span data-runevel-copy="common.current_site">' . esc_html(self::text('common.current_site', array('site' => home_url('/')))) . '</span></div>';
        echo '</aside><main class="runevel-panel" id="runevel-panel" data-runevel-screen="' . esc_attr($tab) . '" tabindex="-1">';
        echo '<div data-runevel-slot="heading"><h2 data-runevel-copy="screen.' . esc_attr($tab) . '.title">' . esc_html(self::text('screen.' . $tab . '.title')) . '</h2></div>';
        echo '<div data-runevel-slot="intro"><p data-runevel-copy="screen.' . esc_attr($tab) . '.subtitle">' . esc_html(self::text('screen.' . $tab . '.subtitle')) . '</p></div>';
        echo '<div class="runevel-loading" data-runevel-slot="loading" role="status" hidden><span data-runevel-copy="common.loading">' . esc_html(self::text('common.loading')) . '</span></div>';
        if (!in_array($tab, array('sources', 'queries', 'comparisons', 'links', 'results'), true)) { self::render_context_help($tab); }
        if ($tab === 'overview') {
            $reset_url = add_query_arg(array('page' => 'runevel', 'view' => 'overview'), admin_url('admin.php'));
            echo '<div class="runevel-common-filters" data-runevel-slot="filters"><label for="runevel-live-search" data-runevel-copy="common.search">' . esc_html(self::text('common.search')) . '</label>';
            echo '<input id="runevel-live-search" type="search" data-runevel-live-search><button class="button" type="button" data-runevel-search-all data-runevel-copy="common.all">' . esc_html(self::text('common.all')) . '</button>';
            echo '<a class="button" href="' . esc_url($reset_url) . '" data-runevel-copy="action.reset_filters">' . esc_html(self::text('action.reset_filters')) . '</a></div>';
            echo '<section class="runevel-context-help" data-runevel-slot="filter-empty" data-runevel-filter-empty role="status" hidden>';
            echo '<p data-runevel-copy="common.no_results">' . esc_html(self::text('common.no_results')) . '</p>';
            echo '<p data-runevel-copy="common.reset_hint">' . esc_html(self::text('common.reset_hint')) . '</p>';
            echo '<button class="button" type="button" data-runevel-search-reset data-runevel-copy="action.reset_filters">' . esc_html(self::text('action.reset_filters')) . '</button></section>';
            self::render_overview();
        } elseif ($tab === 'sources') {
            $reset_url = add_query_arg(array('page' => 'runevel', 'view' => 'sources'), admin_url('admin.php'));
            echo '<div class="runevel-common-filters" data-runevel-slot="filters"><label for="runevel-live-search" data-runevel-copy="common.search">' . esc_html(self::text('common.search')) . '</label>';
            echo '<input id="runevel-live-search" type="search" data-runevel-live-search><button class="button" type="button" data-runevel-search-all data-runevel-copy="common.all">' . esc_html(self::text('common.all')) . '</button>';
            echo '<a class="button" href="' . esc_url($reset_url) . '" data-runevel-copy="action.reset_filters">' . esc_html(self::text('action.reset_filters')) . '</a></div>';
            echo '<section class="runevel-context-help" data-runevel-slot="filter-empty" data-runevel-filter-empty role="status" hidden>';
            echo '<p data-runevel-copy="common.no_results">' . esc_html(self::text('common.no_results')) . '</p>';
            echo '<p data-runevel-copy="common.reset_hint">' . esc_html(self::text('common.reset_hint')) . '</p>';
            echo '<button class="button" type="button" data-runevel-search-reset data-runevel-copy="action.reset_filters">' . esc_html(self::text('action.reset_filters')) . '</button></section>';
            Runevel_Connections_UI::source_records();
            Runevel_Connections_UI::render();
            Runevel_Notify_UI::render();
            Runevel_SEO_Import_UI::render();
            Runevel_External_UI::render();
        } elseif ($tab === 'pages') {
            $reset_url = add_query_arg(array('page' => 'runevel', 'view' => 'pages'), admin_url('admin.php'));
            echo '<div class="runevel-common-filters" data-runevel-slot="filters"><label for="runevel-live-search" data-runevel-copy="common.search">' . esc_html(self::text('common.search')) . '</label>';
            echo '<input id="runevel-live-search" type="search" data-runevel-live-search><button class="button" type="button" data-runevel-search-all data-runevel-copy="common.all">' . esc_html(self::text('common.all')) . '</button>';
            echo '<a class="button" href="' . esc_url($reset_url) . '" data-runevel-copy="action.reset_filters">' . esc_html(self::text('action.reset_filters')) . '</a></div>';
            echo '<section class="runevel-context-help" data-runevel-slot="filter-empty" data-runevel-filter-empty role="status" hidden>';
            echo '<p data-runevel-copy="common.no_results">' . esc_html(self::text('common.no_results')) . '</p>';
            echo '<p data-runevel-copy="common.reset_hint">' . esc_html(self::text('common.reset_hint')) . '</p>';
            echo '<button class="button" type="button" data-runevel-search-reset data-runevel-copy="action.reset_filters">' . esc_html(self::text('action.reset_filters')) . '</button></section>';
            self::render_registry();
        } elseif ($tab === 'signals') {
            self::render_findings();
            Runevel_AI_UI::render();
        } elseif ($tab === 'plans') {
            Runevel_Drafts_UI::render();
            Runevel_Impact_UI::render();
        } elseif ($tab === 'history') {
            self::render_audit_actions();
            $reset_url = add_query_arg(array('page' => 'runevel', 'view' => 'history'), admin_url('admin.php'));
            echo '<div class="runevel-common-filters" data-runevel-slot="filters"><label for="runevel-live-search" data-runevel-copy="common.search">' . esc_html(self::text('common.search')) . '</label>';
            echo '<input id="runevel-live-search" type="search" data-runevel-live-search><button class="button" type="button" data-runevel-search-all data-runevel-copy="common.all">' . esc_html(self::text('common.all')) . '</button>';
            echo '<a class="button" href="' . esc_url($reset_url) . '" data-runevel-copy="action.reset_filters">' . esc_html(self::text('action.reset_filters')) . '</a></div>';
            echo '<section class="runevel-context-help" data-runevel-slot="filter-empty" data-runevel-filter-empty role="status" hidden><p><span data-runevel-copy="common.no_results">' . esc_html(self::text('common.no_results'))
                . '</span> <span data-runevel-copy="common.reset_hint">' . esc_html(self::text('common.reset_hint')) . '</span></p><button class="button" type="button" data-runevel-search-reset data-runevel-copy="action.reset_filters">' . esc_html(self::text('action.reset_filters')) . '</button></section>';
            self::render_audit();
        } elseif ($tab === 'settings') {
            $reset_url = add_query_arg(array('page' => 'runevel', 'view' => 'settings'), admin_url('admin.php'));
            echo '<div class="runevel-common-filters" data-runevel-slot="filters"><label for="runevel-live-search" data-runevel-copy="common.search">' . esc_html(self::text('common.search')) . '</label>';
            echo '<input id="runevel-live-search" type="search" data-runevel-live-search><button class="button" type="button" data-runevel-search-all data-runevel-copy="common.all">' . esc_html(self::text('common.all')) . '</button>';
            echo '<a class="button" href="' . esc_url($reset_url) . '" data-runevel-copy="action.reset_filters">' . esc_html(self::text('action.reset_filters')) . '</a></div>';
            echo '<section class="runevel-context-help" data-runevel-slot="filter-empty" data-runevel-filter-empty role="status" hidden>';
            echo '<p data-runevel-copy="common.no_results">' . esc_html(self::text('common.no_results')) . '</p>';
            echo '<p data-runevel-copy="common.reset_hint">' . esc_html(self::text('common.reset_hint')) . '</p>';
            echo '<button class="button" type="button" data-runevel-search-reset data-runevel-copy="action.reset_filters">' . esc_html(self::text('action.reset_filters')) . '</button></section>';
            self::render_data();
        } elseif ($tab === 'help') {
            self::render_help();
        } else {
            echo '<p data-runevel-copy="seo.release.not_in_edition"><span data-runevel-screen="shared-status"><span data-runevel-slot="message-not_available"><span data-runevel-copy="seo.release.not_in_edition">' . esc_html(self::text('seo.release.not_in_edition')) . '</span></span></span></p>';
        }
        echo '</main></div></div>';
    }

    private static function render_context_help(string $tab): void
    {
        $message_ids = array();
        foreach (Runevel_Copy::layout_placements() as $placement) {
            if (($placement['screen'] ?? '') === $tab && ($placement['slot'] ?? '') === 'help' && ($placement['when'] ?? '') === 'always') {
                $message_id = (string) ($placement['message'] ?? '');
                if ($message_id !== 'common.notice' && !($tab === 'pages' && $message_id === 'helptext.primary') && !($tab === 'overview' && $message_id === 'helptext.no_guarantee') && !($tab === 'settings' && $message_id === 'helptext.retention') && !($tab === 'plans' && $message_id === 'helptext.plan') && !in_array($message_id, $message_ids, true)) {
                    $message_ids[] = $message_id;
                }
            }
        }
        if ($message_ids === array()) {
            return;
        }
        echo '<div data-runevel-slot="help">';
        foreach ($message_ids as $message_id) {
            echo '<p data-runevel-copy="' . esc_attr($message_id) . '">' . esc_html(self::text($message_id)) . '</p>';
        }
        echo '</div>';
    }

    private static function render_overview(): void
    {
        if (self::$overview_form_error instanceof WP_Error) {
            echo '<div class="notice notice-error runevel-error" data-runevel-slot="errors" data-runevel-state="validation_error" role="alert"><p data-runevel-copy="error.nonce">'
                . esc_html(self::$overview_form_error->get_error_message()) . '</p></div>';
        }
        global $wpdb;
        $tables = Runevel_Storage::table_names();
        $metrics = array(
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only current counters from the owned registry/work tables; core post APIs do not represent these custom workflow states and the admin metrics intentionally reflect the latest data. */ 'metric.pages' => $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $tables['registry'])),
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only current counters from the owned registry/work tables; core post APIs do not represent these custom workflow states and the admin metrics intentionally reflect the latest data. */ 'metric.signals' => $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $tables['signals'])),
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only current counters from the owned registry/work tables; core post APIs do not represent these custom workflow states and the admin metrics intentionally reflect the latest data. */ 'metric.plans' => $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $tables['recommendations'])),
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only current counters from the owned registry/work tables; core post APIs do not represent these custom workflow states and the admin metrics intentionally reflect the latest data. */ 'metric.changes' => $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE state=%s', $tables['changes'], 'applied')),
        );
        $history = Runevel_Audit::overview_page();
        echo '<ul class="runevel-overview-metrics" data-runevel-slot="summary" aria-label="' . esc_attr(self::text('screen.overview.title')) . '">';
        foreach ($metrics as $copy_id => $count) {
            $value = $count === null ? self::text('common.unknown') : Runevel_Format::number((int) $count, Runevel_Copy::locale(), 0);
            echo '<li class="runevel-overview-metric' . ($count === null ? ' is-unknown' : '') . '" data-runevel-slot="metric"><span data-runevel-copy="' . esc_attr($copy_id) . '">' . esc_html(self::text($copy_id)) . '</span><strong>' . esc_html($value) . '</strong></li>';
        }
        echo '</ul>';
        echo '<div class="runevel-actions" data-runevel-slot="actions"><form method="post" action="' . esc_url(Runevel_Site::screen_post_url('overview')) . '"><input type="hidden" name="action" value="runevel_registry_start"><input type="hidden" name="return_view" value="overview">';
        wp_nonce_field('navira_registry_start');
        echo '<button class="button button-primary" type="submit" data-runevel-copy="action.scan">' . esc_html(self::text('action.scan')) . '</button></form></div>';
        echo '<p class="runevel-state" data-runevel-screen="shared-status"><span data-runevel-slot="message-observe"><span data-runevel-copy="common.observe">' . esc_html(self::text('common.observe')) . '</span></span></p>';
        echo '<section class="runevel-section" data-runevel-slot="activity" aria-labelledby="runevel-overview-activity"><h3 id="runevel-overview-activity" data-runevel-copy="screen.history.title">' . esc_html(self::text('screen.history.title')) . '</h3>';
        if ($history === null) {
            echo '<p class="runevel-state" role="alert" data-runevel-state="error" data-runevel-copy="error.read_unavailable">' . esc_html(self::text('error.read_unavailable')) . '</p>';
        } elseif ($history === array()) {
            echo '<p class="runevel-empty" data-runevel-slot="empty"><span data-runevel-copy="screen.overview.empty">' . esc_html(self::text('screen.overview.empty')) . '</span> <span data-runevel-copy="screen.overview.empty_hint">' . esc_html(self::text('screen.overview.empty_hint')) . '</span></p>';
        } else {
            echo '<div class="runevel-table-wrap"><table class="widefat striped runevel-responsive-table"><thead><tr>';
            foreach (array('field.date', 'field.history_action', 'field.page', 'field.result') as $copy_id) {
                echo '<th data-runevel-copy="' . esc_attr($copy_id) . '">' . esc_html(self::text($copy_id)) . '</th>';
            }
            echo '</tr></thead><tbody>';
            foreach ($history as $row) {
                echo '<tr>';
                foreach (array('date' => 'field.date', 'action' => 'field.history_action', 'page' => 'field.page', 'result' => 'field.result') as $field => $copy_id) {
                    echo '<td data-label="' . esc_attr(self::text($copy_id)) . '">' . esc_html(str_replace('&', '&amp;', (string) ((string) $row[$field]))) . '</td>';
                }
                echo '</tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</section>';
    }

    private static function render_help(): void
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- help() constructs an escaped search form and escaped catalog/guide content; filtering as post HTML would strip controls.
        echo Runevel_UI_Component::help();
    }

    private static function render_registry(): void
    {
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $page = self::page_number($_GET['registry_page'] ?? null); // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only page_number() rejects non-string, non-canonical and overflowing decimals before cast; allowed decimal bytes are unaffected by WordPress slashing.
        $registry = Runevel_Registry::page($page);
        if (($registry['read_available'] ?? true) === false) { echo '<p class="runevel-state">' . esc_html(self::text('error.read_unavailable')) . '</p>'; }
        echo '<form method="post" action="' . esc_url(Runevel_Site::screen_post_url('pages')) . '"><input type="hidden" name="action" value="runevel_registry_start">';
        wp_nonce_field('navira_registry_start');
        submit_button(self::text('action.scan'), 'primary', 'submit', false);
        echo '</form><div class="runevel-table-wrap"><table class="widefat striped runevel-responsive-table runevel-registry-community-table"><thead><tr><th>' . esc_html(self::text('field.address')) . '</th><th>' . esc_html(self::text('field.page_type')) . '</th><th>' . esc_html(self::text('field.status')) . '</th></tr></thead><tbody>';
        foreach ((array) ($registry['rows'] ?? array()) as $row) {
            $payload = is_array($row['payload'] ?? null) ? $row['payload'] : array();
            echo '<tr><td data-label="' . esc_attr(self::text('field.address')) . '">' . esc_html(str_replace('&', '&amp;', (string) ((string) $row['url']))) . '</td><td data-label="' . esc_attr(self::text('field.page_type')) . '">' . esc_html(self::kind_label((string) $row['kind'], isset($row['object_id']) ? (int) $row['object_id'] : null)) . '</td><td data-label="' . esc_attr(self::text('field.status')) . '">' . esc_html(self::text(!empty($payload['eligible']) ? 'status.allow' : 'status.deny')) . '</td></tr>';
        }
        if (empty($registry['rows']) && ($registry['read_available'] ?? true) === false) {
            echo '<tr class="runevel-table-empty-row"><td colspan="3">' . esc_html(self::text('common.unknown')) . '</td></tr>';
        } elseif (empty($registry['rows'])) {
            echo '<tr class="runevel-table-empty-row"><td colspan="3" data-runevel-slot="empty"><p data-runevel-copy="screen.pages.empty">' . esc_html(self::text('screen.pages.empty')) . '</p><p data-runevel-copy="screen.pages.empty_hint">' . esc_html(self::text('screen.pages.empty_hint')) . '</p></td></tr>';
        }
        echo '</tbody></table></div>';
        Runevel_SEO_Metadata_UI::render_pages();
        Runevel_SEO_Content_UI::render_pages();
        Runevel_Schema_UI::render_pages();
        Runevel_Redirect_UI::render_pages();
        Runevel_Navigation_UI::render_pages();
        Runevel_Media_UI::render_pages();
        Runevel_Commerce_UI::render_pages();
    }

    private static function kind_label(string $kind, ?int $object_id = null): string
    {
        $labels = array(
            'page' => self::text('field.page'),
            'category' => self::text('field.taxonomies'),
            'categories' => self::text('field.taxonomies'),
            'home' => self::text('public.home'),
        );
        if (!in_array($kind, array('home', 'category', 'categories'), true)) {
            $name = $kind === 'page' && $object_id !== null && $object_id > 0
                ? get_post_type($object_id) : (Runevel_Site::post_type_for_source($kind) ?? $kind);
            $post_type = is_string($name) ? get_post_type_object($name) : null;
            if ($post_type instanceof WP_Post_Type) {
                if ($post_type->name === 'post') { return self::text('field.post'); }
                if ($post_type->name === 'page') { return self::text('field.page'); }
                $native_label = trim((string) $post_type->labels->singular_name);
                return $native_label !== '' ? $native_label : self::text('field.object_type');
            }
        }
        return $labels[$kind] ?? self::text('field.object_type');
    }

    private static function render_findings(): void
    {
        $findings = Runevel_Community::local_findings();
        echo '<ul><li data-runevel-copy="plural.pages_count">' . esc_html(self::text('plural.pages_count', array('count' => (int) $findings['pages']))) . '</li><li data-runevel-copy="plural.links_count">' . esc_html(self::text('plural.links_count', array('count' => count($findings['internal_links'])))) . '</li>';
        echo '<li data-runevel-slot="registry-signal"><span data-runevel-copy="signal.registry_unlisted_destination">' . esc_html(self::text('signal.registry_unlisted_destination')) . '</span>: <code>' . esc_html((string) count($findings['broken_links'])) . '</code></li>';
        echo '<li data-runevel-slot="registry-signal"><span data-runevel-copy="signal.registry_no_incoming_link">' . esc_html(self::text('signal.registry_no_incoming_link')) . '</span>: <code>' . esc_html((string) count($findings['orphans'])) . '</code></li></ul>';
        echo '<h3>' . esc_html(self::text('field.comment')) . '</h3><form method="post" action="' . esc_url(Runevel_Site::screen_post_url('signals')) . '"><input type="hidden" name="action" value="runevel_community_note">';
        wp_nonce_field('navira_community_note');
        echo '<p><label>' . esc_html(self::text('field.address')) . '<br><input class="regular-text" type="url" name="url" required></label></p><p><label>' . esc_html(self::text('field.comment')) . '<br><textarea class="large-text" name="note" rows="4" maxlength="2000" required></textarea></label></p>';
        submit_button(self::text('action.save'), 'secondary', 'submit', false);
        echo '</form>';
    }

    private static function render_audit_actions(): void
    {
        echo '<form class="runevel-history-actions" data-runevel-slot="actions" method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="runevel_audit_export">';
        wp_nonce_field('navira_audit_export');
        echo '<button class="button button-secondary" type="submit" data-runevel-copy="action.export_history">' . esc_html(self::text('action.export_history')) . '</button></form>';
    }

    private static function render_audit(): void
    {
        Runevel_SEO_Metadata_UI::render_history();
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $page = self::page_number($_GET['audit_page'] ?? null); // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only page_number() rejects non-string, non-canonical and overflowing decimals before cast; allowed decimal bytes are unaffected by WordPress slashing.
        $history = Runevel_Audit::buyer_page($page);
        $chain_status = (string) $history['integrity']['status'];
        if ($chain_status !== 'PASS') {
            $message_id = $chain_status === 'UNAVAILABLE' ? 'error.read_unavailable' : 'status.source_review';
            $view_state = $chain_status === 'UNAVAILABLE' ? 'error' : 'validation_error';
            echo '<p class="runevel-state" role="alert" data-runevel-state="' . esc_attr($view_state) . '" data-runevel-copy="' . esc_attr($message_id) . '">' . esc_html(self::text($message_id)) . '</p>';
        }
        echo '<details><summary data-runevel-copy="common.technical_details">' . esc_html(self::text('common.technical_details'))
            . '</summary><p><span data-runevel-copy="field.status">' . esc_html(self::text('field.status')) . '</span>: <code>' . esc_html($chain_status) . '</code></p></details>';
        $columns = array('date' => 'field.date', 'actor' => 'field.author', 'action' => 'field.history_action', 'object' => 'field.object', 'result' => 'field.result');
        if ($history['rows'] !== array() && count(array_filter($history['rows'], static fn($row) => ($row['object_message'] ?? '') !== 'field.page')) === 0) {
            $columns['object'] = 'field.page';
        }
        echo '<section data-runevel-section="records" id="records"><div class="runevel-table-wrap"><table class="widefat striped runevel-responsive-table runevel-audit-table runevel-history-community-table"><caption class="screen-reader-text" data-runevel-copy="screen.history.title">' . esc_html(self::text('screen.history.title')) . '</caption><thead><tr>';
        foreach ($columns as $field => $copy_id) {
            $slot = in_array($field, array('version', 'reason'), true) ? 'detail' : 'records';
            echo '<th scope="col" data-runevel-slot="' . esc_attr($slot) . '"><span data-runevel-copy="' . esc_attr($copy_id) . '">' . esc_html(self::text($copy_id)) . '</span></th>';
        }
        echo '</tr></thead><tbody>';
        foreach ((array) $history['rows'] as $row) {
            echo '<tr>';
            foreach ($columns as $field => $copy_id) {
                echo '<td data-label="' . esc_attr(self::text($copy_id)) . '">';
                if ($field === 'date') {
                    echo esc_html(self::history_date_label($row['date']));
                } elseif ($field === 'action' || $field === 'object') {
                    $message_id = (string) $row[$field . '_message'];
                    $slot = (string) $row[$field . '_slot'];
                    echo '<span data-runevel-slot="' . esc_attr($slot) . '"><span data-runevel-copy="' . esc_attr($message_id) . '">';
                    if ($field === 'object') {
                        $object_label = self::text($message_id);
                        $object_value = (string) $row[$field];
                        $object_identifier = str_starts_with($object_value, $object_label)
                            ? substr($object_value, strlen($object_label)) : $object_value;
                        echo esc_html(str_replace('&', '&amp;', (string) ($object_label))) . '</span>';
                        if ($object_identifier !== '') {
                            echo ' <span class="runevel-history-object-id">' . esc_html(str_replace('&', '&amp;', (string) (trim($object_identifier)))) . '</span>';
                        }
                        echo '</span>';
                    } else {
                        echo esc_html(str_replace('&', '&amp;', (string) ((string) $row[$field]))) . '</span></span>';
                    }
                    echo '<details><summary data-runevel-copy="common.technical_details">' . esc_html(self::text('common.technical_details')) . '</summary><code>'
                        . esc_html((string) $row['technical_codes'][$field === 'action' ? 'event' : 'object']) . '</code></details>';
                } elseif ($field === 'result') {
                    echo '<span data-runevel-slot="record-result"><span data-runevel-copy="' . esc_attr((string) $row['result_message']) . '">' . esc_html((string) $row['result']) . '</span></span>';
                } else {
                    echo esc_html(str_replace('&', '&amp;', (string) ((string) $row[$field])));
                }
                echo '</td>';
            }
            echo '</tr>';
        }
        if (empty($history['rows'])) {
            echo '<tr class="runevel-table-empty-row"><td colspan="' . esc_attr((string) count($columns)) . '" data-runevel-slot="empty"><div class="runevel-history-empty">';
            echo '<h3 data-runevel-copy="screen.history.empty">' . esc_html(self::text('screen.history.empty')) . '</h3>';
            echo '<p data-runevel-copy="screen.history.empty_hint">' . esc_html(self::text('screen.history.empty_hint')) . '</p>';
            if (current_user_can('manage_options')) {
                echo '<form data-runevel-slot="empty-action" method="post" action="' . esc_url(Runevel_Site::screen_post_url('pages')) . '"><input type="hidden" name="action" value="runevel_registry_start">';
                wp_nonce_field('navira_registry_start');
                echo '<button class="button button-primary" type="submit" data-runevel-copy="action.scan">' . esc_html(self::text('action.scan')) . '</button></form>';
            }
            echo '</div></td></tr>';
        }
        echo '</tbody></table></div></section>';
        
    }

    private static function history_date_label(string $value): string
    {
        $date = Runevel_Format::date_time($value, Runevel_Format::display_timezone());
        return $date['table_date'] === Runevel_Format::unknown()
            ? $date['table_date'] : $date['table_date'] . ' ' . $date['time'] . ' ' . $date['timezone'];
    }

    private static function render_data(): void
    {
        do_action('navira_pro_store_surface');
        if (class_exists('Runevel_Entity_UI', false)) {
            Runevel_Entity_UI::render('settings');
            Runevel_Entity_UI::render_migration_status();
        }
        Runevel_SEO_Owner_UI::render();
        Runevel_SEO_Indexing_UI::render();
        Runevel_SEO_Sitemap::render_settings();
        Runevel_Languages_UI::render();
        Runevel_Market_Profile::render();
        Runevel_Webmaster_Verification::render();
        Runevel_Organization_UI::render();
        Runevel_Integrations_UI::render();
        try { $inventory = Runevel_Storage::purge_inventory(); }
        catch (Throwable $error) {
            echo '<p class="runevel-state" role="alert" data-runevel-state="error" data-runevel-copy="error.read_unavailable">' . esc_html(self::text('error.read_unavailable')) . '</p>';
            return;
        }
        $table_names = array_map(static fn(string $table): string => preg_replace('/^.*?_navira_/', 'navira_', $table) ?: $table, (array) $inventory['tables']);
        echo '<h2>' . esc_html(self::text('field.retention')) . '</h2>';
        echo '<p><a class="button" href="' . esc_url(Runevel_Wizard::route('language')) . '" data-runevel-copy="action.start_wizard">' . esc_html(self::text('action.start_wizard')) . '</a></p>';
        echo '<form method="post" action="' . esc_url(Runevel_Site::screen_post_url('settings')) . '"><input type="hidden" name="action" value="runevel_community_backup">';
        wp_nonce_field('navira_community_backup');
        $download_label = self::text('action.download');
        echo '<button type="submit" name="submit" id="submit" value="' . esc_attr($download_label) . '" class="button button-secondary"><span data-runevel-screen="shared-action"><span data-runevel-slot="control-download"><span data-runevel-copy="action.download">' . esc_html($download_label) . '</span></span></span></button>';
        echo '</form>';
        echo '<details><summary data-runevel-copy="common.technical_details">' . esc_html(self::text('common.technical_details')) . '</summary><ul>';
        echo '<li><code>' . esc_html(count($table_names) . ' - ' . implode(', ', $table_names)) . '</code></li>';
        echo '<li><span data-runevel-copy="screen.settings.title">' . esc_html(self::text('screen.settings.title')) . '</span>: <code>' . esc_html(implode(', ', (array) $inventory['options'])) . '</code></li>';
        echo '<li><span data-runevel-copy="common.technical_details">' . esc_html(self::text('common.technical_details')) . '</span>: <code>' . esc_html($inventory['postmeta_owner_marker'] . '*; ' . $inventory['usermeta_owner_marker'] . '*') . '</code></li>';
        echo '<li><code>' . esc_html(implode(', ', (array) $inventory['cron_hooks'])) . '</code></li>';
        echo '<li><span data-runevel-copy="field.roles">' . esc_html(self::text('field.roles')) . '</span>: <code>' . esc_html(implode(', ', (array) $inventory['capabilities'])) . '</code></li>';
        echo '</ul><p>' . esc_html(self::text('helptext.purge')) . '</p></details>';
        self::render_purge_dialog();
    }

    private static function render_purge_dialog(): void
    {
        $dialog_id = 'runevel-purge-dialog';
        $title_id = $dialog_id . '-title';
        $description_id = $dialog_id . '-description';
        $confirmation_id = $dialog_id . '-confirmation';
        echo '<div class="runevel-danger-zone">';
        echo '<button type="button" class="button button-link-delete" aria-haspopup="dialog" aria-controls="' . esc_attr($dialog_id) . '" data-runevel-dialog-open="' . esc_attr($dialog_id) . '">' . esc_html(self::text('action.purge')) . '</button>';
        echo '<dialog id="' . esc_attr($dialog_id) . '" class="runevel-dialog" aria-labelledby="' . esc_attr($title_id) . '" aria-describedby="' . esc_attr($description_id) . '"><div class="runevel-dialog-surface">';
        echo '<div class="runevel-dialog-header"><h3 id="' . esc_attr($title_id) . '">' . esc_html(self::text('field.confirmation')) . '</h3>';
        echo '<button type="button" class="button" data-runevel-dialog-close>' . esc_html(self::text('action.close')) . '</button></div>';
        echo '<p id="' . esc_attr($description_id) . '">' . esc_html(self::text('summary.purge')) . '</p><p>' . esc_html(self::text('summary.purge_hint')) . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-runevel-confirmation-form data-runevel-confirmation-word="' . esc_attr(self::text('confirmation.purge_word')) . '"><input type="hidden" name="action" value="runevel_community_purge">';
        wp_nonce_field('navira_community_purge');
        echo '<label for="' . esc_attr($confirmation_id) . '"><span>' . esc_html(self::text('error.purge_confirm')) . '</span><input id="' . esc_attr($confirmation_id) . '" name="confirmation" type="text" autocomplete="off" required></label>';
        echo '<div class="runevel-dialog-actions"><button type="button" class="button" data-runevel-dialog-close>' . esc_html(self::text('action.cancel')) . '</button>';
        echo '<button type="submit" class="button button-primary" disabled data-runevel-confirm-submit>' . esc_html(self::text('action.purge')) . '</button></div>';
        echo '</form></div></dialog></div>';
    }

    public static function handle_registry_start(): void
    {
        self::authorize_post();
        $nonce = isset($_POST['_wpnonce']) && is_string($_POST['_wpnonce'])
            ? sanitize_text_field(wp_unslash($_POST['_wpnonce'])) : '';
        $overview_request = isset($_POST['return_view']) && is_string($_POST['return_view'])
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- String input is matched only with the closed overview literal to select the nonce-error document; capability and real nonce verification still precede the scan command.
            && wp_unslash($_POST['return_view']) === 'overview';
        if (!wp_verify_nonce($nonce, 'navira_registry_start')) {
            if ($overview_request) {
                self::$overview_form_error = new WP_Error('navira_nonce', self::text('error.nonce'));
                self::prepare_post_error(self::$overview_form_error, 'overview', 403, false);
                return;
            }
            wp_die(esc_html(self::text('error.nonce')), '', array('response' => 403));
            return;
        }
        $result = Runevel_Registry::start(get_current_user_id());
        if (!is_wp_error($result)) {
            $result = self::finish_registry((string) $result['scan_id']);
        }
        if (is_wp_error($result)) {
            self::prepare_post_error($result, $overview_request ? 'overview' : 'pages', 503);
            return;
        }
        self::redirect('registry');
    }

    public static function handle_registry_step(): void
    {
        self::authorize_post();
        if (!is_string($_POST['_wpnonce'] ?? null)) { wp_die(esc_html(self::text('error.nonce')), '', array('response' => 403)); }
        check_admin_referer('navira_registry_step');
        $scan = isset($_POST['scan_id']) && is_string($_POST['scan_id'])
            ? sanitize_text_field(wp_unslash($_POST['scan_id'])) : '';
        $result = self::finish_registry($scan);
        if (is_wp_error($result)) {
            self::prepare_post_error($result, 'pages', 503);
            return;
        }
        self::redirect('registry');
    }

    /** @return array<string,mixed>|WP_Error */
    private static function finish_registry(string $scan_id)
    {
        for ($step = 0; $step < 100; ++$step) {
            $result = Runevel_Registry::step($scan_id, get_current_user_id());
            if (is_wp_error($result) || !empty($result['complete'])) {
                return $result;
            }
        }
        return new WP_Error('navira_registry_incomplete', self::text('error.unknown'));
    }

    public static function handle_note(): void
    {
        self::authorize_post();
        if (!is_string($_POST['_wpnonce'] ?? null)) { wp_die(esc_html(self::text('error.nonce')), '', array('response' => 403)); }
        check_admin_referer('navira_community_note');
        $submitted = $_POST;
        foreach (array('url', 'note') as $field) {
            if (isset($submitted[$field]) && !is_scalar($submitted[$field])) {
                wp_die(esc_html(self::text('error.schema')), '', array('response' => 400));
            }
        }
        $result = Runevel_Community::add_note((string) wp_unslash($submitted['url'] ?? ''), (string) wp_unslash($submitted['note'] ?? ''), get_current_user_id());
        if (is_wp_error($result)) {
            self::prepare_post_error($result, 'signals', $result->get_error_code() === 'navira_note_invalid' ? 400 : 503);
            return;
        }
        self::redirect('findings');
    }

    public static function handle_backup(): void
    {
        self::authorize_post();
        if (!is_string($_POST['_wpnonce'] ?? null)) { wp_die(esc_html(self::text('error.nonce')), '', array('response' => 403)); }
        check_admin_referer('navira_community_backup');
        $backup = Runevel_Community::backup_stream();
        if (is_wp_error($backup)) {
            self::prepare_post_error($backup, 'settings', 503);
            return;
        }
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="runevel-backup-' . gmdate('Ymd-His') . '.json"');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fpassthru,WordPress.Security.EscapeOutput.OutputNotEscaped -- Send the already serialized JSON attachment directly from its bounded spill stream.
        fpassthru($backup);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the temporary backup as soon as delivery finishes.
        fclose($backup);
        exit;
    }

    public static function handle_purge(): void
    {
        self::authorize_post();
        if (!is_string($_POST['_wpnonce'] ?? null)) { wp_die(esc_html(self::text('error.nonce')), '', array('response' => 403)); }
        check_admin_referer('navira_community_purge');
        $confirmation = is_string($_POST['confirmation'] ?? null)
            ? sanitize_text_field(wp_unslash($_POST['confirmation']))
            : '';
        if (!hash_equals(self::text('confirmation.purge_word'), $confirmation)) {
            wp_die(esc_html(self::text('error.purge_confirm')), '', array('response' => 400));
        }
        $result = Runevel_Community::purge(Runevel_Storage::PURGE_OWNER_MARKER);
        if (is_wp_error($result)) {
            wp_die(esc_html($result->get_error_message()), '', array('response' => 400));
        }
        self::redirect('data');
    }

    public static function handle_audit_export(): void
    {
        self::authorize_post();
        if (!is_string($_POST['_wpnonce'] ?? null)) { wp_die(esc_html(self::text('error.nonce')), '', array('response' => 403)); }
        check_admin_referer('navira_audit_export');
        $history = Runevel_Audit::buyer_page(null);
        if ($history['integrity']['status'] === 'UNAVAILABLE') {
            wp_die(esc_html(self::text('error.read_unavailable')), '', array('response' => 503));
        }
        $metadata_history = Runevel_SEO_Metadata::history_export();
        if (($metadata_history['read_available'] ?? true) === false) {
            wp_die(esc_html(self::text('error.read_unavailable')), '', array('response' => 503));
        }
        self::download_json('runevel-history-' . gmdate('Ymd-His') . '.json', array('schema' => 'navira.audit-export.v1', 'integrity' => $history['integrity'], 'history' => $history, 'metadata_history' => $metadata_history));
    }

    /** @param array<string,mixed> $payload */
    private static function download_json(string $filename, array $payload): void
    {
        $json = wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (!is_string($json)) {
            wp_die(esc_html(self::text('error.export_failed')), '', array('response' => 500));
        }
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Emit the already encoded, authorized application/json history attachment. HTML escaping would corrupt the JSON.
        exit;
    }

    private static function authorize_post(): void
    {
        self::authorize_page();
        if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
            wp_die(esc_html(self::text('error.forbidden')), '', array('response' => 405));
        }
    }

    /** Validate a read-only page number without coercing malformed request values. */
    private static function page_number($value): int
    {
        $maximum = (string) PHP_INT_MAX;
        if (!is_string($value) || strlen($value) > strlen($maximum)
            || preg_match('/^[1-9][0-9]*$/D', $value) !== 1
            || (strlen($value) === strlen($maximum) && strcmp($value, $maximum) > 0)) {
            return 1;
        }
        return (int) $value;
    }

    private static function authorize_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html(self::text('error.forbidden')), '', array('response' => 403));
        }
    }

    private static function prepare_post_error(WP_Error $error, string $view, int $status, bool $notice = true): void
    {
        self::$post_error = array('error' => $error, 'view' => $view, 'notice' => $notice);
        status_header($status);
    }


    private static function redirect(string $tab): void
    {
        wp_safe_redirect(add_query_arg(array('page' => 'runevel', 'view' => $tab), admin_url('admin.php')));
        exit;
    }

    /** @param array<string,int|float|string> $params */
    private static function text(string $id, array $params = array()): string
    {
        return Runevel_Copy::text($id, $params);
    }
}
