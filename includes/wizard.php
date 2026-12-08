<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class Runevel_Wizard
{
    public const OPTION = 'navira_settings';
    public const STEPS = array('language', 'site', 'structure', 'sources', 'review', 'done');
    private const SOURCE_COPY_IDS = array(
        'wordpress' => 'provider.native',
        'gsc_file' => 'provider.gsc',
        'yandex_webmaster_file' => 'provider.yandex_webmaster',
        'ga4_file' => 'provider.ga4',
        'metrika_file' => 'provider.metrika',
    );
    private const TAXONOMY_COPY_IDS = array(
        'category' => 'field.category',
        'post_format' => 'field.post_format',
        'post_tag' => 'field.tag',
    );

    public static function register(): void
    {
        Runevel_Site::register_client_action('admin_post_runevel_wizard_save', array(__CLASS__, 'handle_save'));
    }

    public static function is_step(string $step): bool
    {
        return in_array($step, self::STEPS, true);
    }

    public static function can_manage(): bool
    {
        return current_user_can('manage_options') || current_user_can('runevel_manage_settings');
    }

    public static function needs_setup(): bool
    {
        return empty(self::settings()['setup_complete']);
    }

    /** @return array<string,mixed> */
    public static function settings(): array
    {
        $stored = get_option(Runevel_Client_Options::name(self::OPTION), array());
        $stored = is_array($stored) ? $stored : array();
        $defaults = array(
            'schema_version' => Runevel_Storage::SCHEMA_VERSION,
            'locale' => self::default_locale(),
            'site_identity' => self::site_identity(),
            'timezone' => wp_timezone_string(),
            'selected_post_types' => self::default_post_types(),
            'selected_taxonomies' => array(),
            'selected_sources' => array('wordpress'),
            'default_mode' => 'observe_only',
            'setup_complete' => false,
            'updated_at' => null,
        );
        $settings = array_replace($defaults, $stored);
        $settings['site_identity'] = self::site_identity();
        return $settings;
    }

    /** @return array<string,string> */
    public static function source_choices(): array
    {
        return RUNEVEL_EDITION === 'pro' && class_exists('Runevel_Market_Profile', false)
            ? Runevel_Market_Profile::wizard_sources(self::SOURCE_COPY_IDS) : self::SOURCE_COPY_IDS;
    }

    /** @return array<string,string> */
    public static function available_post_types(): array
    {
        $objects = get_post_types(array('public' => true), 'objects');
        $result = array();
        foreach ($objects as $name => $object) {
            if ($name === 'attachment' || !$object instanceof WP_Post_Type) {
                continue;
            }
            $native_label = trim((string) $object->labels->singular_name);
            $result[$name] = $name === 'page'
                ? self::text('field.page')
                : ($name === 'post' ? self::text('field.post') : ($native_label === '' ? self::text('field.object') : $native_label));
        }
        ksort($result, SORT_NATURAL | SORT_FLAG_CASE);
        return $result;
    }

    /** @return array<string,string> */
    public static function available_taxonomies(): array
    {
        $objects = get_taxonomies(array('public' => true), 'objects');
        $result = array();
        foreach ($objects as $name => $object) {
            if (!$object instanceof WP_Taxonomy) {
                continue;
            }
            $native_label = trim((string) $object->labels->singular_name);
            $result[$name] = isset(self::TAXONOMY_COPY_IDS[$name])
                ? self::text(self::TAXONOMY_COPY_IDS[$name])
                : ($native_label === '' ? self::text('field.taxonomies') : $native_label);
        }
        ksort($result, SORT_NATURAL | SORT_FLAG_CASE);
        return $result;
    }

    /** @param array<string,mixed> $input @return array<string,mixed>|WP_Error */
    public static function save_step(string $step, array $input, int $actor_id)
    {
        if (class_exists('Runevel_Market_Profile', false)) {
            return Runevel_Market_Profile::with_settings_lock(static fn() => self::persist_step($step, $input, $actor_id));
        }
        return self::persist_step($step, $input, $actor_id);
    }

    private static function persist_step(string $step, array $input, int $actor_id)
    {
        if (!self::is_step($step) || $step === 'done') {
            return new WP_Error('navira_wizard_step', self::text('error.invalid_transition'));
        }
        $settings = self::settings();
        if ($step === 'language') {
            $locale = $input['locale'] ?? '';
            $locale = is_string($locale) ? sanitize_text_field($locale) : '';
            if (!Runevel_Copy::supports_locale($locale)) {
                return new WP_Error('navira_wizard_locale', Runevel_Copy::text('error.required', array('field' => Runevel_Copy::text('common.language'))));
            }
            $settings['locale'] = $locale;
        } elseif ($step === 'site') {
            $timezone = $input['timezone'] ?? wp_timezone_string();
            $timezone = is_string($timezone) ? sanitize_text_field($timezone) : '';
            if (!self::valid_timezone($timezone)) {
                return new WP_Error('navira_wizard_timezone', self::text('error.invalid_timezone'));
            }
            $settings['site_identity'] = self::site_identity();
            if (class_exists('Runevel_Market_Profile', false) && array_key_exists('market', $input)) {
                if (!Runevel_Market_Profile::accepts($input['market'], $input['market_previous'] ?? null)) {
                    return new WP_Error('runevel_wizard_market', self::text('common.conflict'));
                }
                $settings['target_market'] = $input['market'];
            }
            $settings['timezone'] = $timezone;
        } elseif ($step === 'structure') {
            $available_types = self::available_post_types();
            $available_taxonomies = self::available_taxonomies();
            $post_types = self::sanitize_choice_list($input['post_types'] ?? array(), array_keys($available_types));
            $taxonomies = self::sanitize_choice_list($input['taxonomies'] ?? array(), array_keys($available_taxonomies));
            if ($post_types === array()) {
                return new WP_Error('navira_wizard_structure', Runevel_Copy::text('error.required', array('field' => Runevel_Copy::text('field.page_type'))));
            }
            $settings['selected_post_types'] = $post_types;
            $settings['selected_taxonomies'] = $taxonomies;
        } elseif ($step === 'sources') {
            $allowed = array_keys(self::source_choices());
            $skip = $input['skip_sources'] ?? null;
            $sources = is_scalar($skip) && !empty($skip)
                ? array('wordpress')
                : self::sanitize_choice_list($input['sources'] ?? array(), $allowed);
            if (!in_array('wordpress', $sources, true)) {
                array_unshift($sources, 'wordpress');
            }
            if (empty($skip)) {
                $sources = array_merge($sources, array_diff((array) $settings['selected_sources'], $allowed));
            }
            $settings['selected_sources'] = array_values(array_unique($sources));
        } elseif ($step === 'review') {
            $settings['site_identity'] = self::site_identity();
            $settings['setup_complete'] = true;
        }
        $settings['default_mode'] = 'observe_only';
        $settings['updated_at'] = gmdate('c');
        update_option(Runevel_Client_Options::name(self::OPTION), $settings, false);
        $readback = get_option(Runevel_Client_Options::name(self::OPTION), array());
        if (!is_array($readback) || self::stable_settings($readback) !== self::stable_settings($settings)) {
            return new WP_Error('navira_wizard_storage', self::text('seo.reason.save_unconfirmed'));
        }
        if (class_exists('Runevel_Audit', false)) {
            Runevel_Audit::append('wizard_update', 'wizard:' . $step, array('step' => $step, 'settings' => self::stable_settings($settings)), $actor_id);
        }
        return $settings;
    }

    public static function handle_save(): void
    {
        if (!self::can_manage()) {
            wp_die(esc_html(self::text('error.forbidden')), '', array('response' => 403));
        }
        if (!is_string($_REQUEST['_wpnonce'] ?? '')) { wp_die(esc_html(Runevel_Copy::text('error.nonce')), '', array('response' => 403)); }
        check_admin_referer('navira_wizard_save');
        $input = (array) wp_unslash($_POST);
        $step = is_string($input['step'] ?? null) ? sanitize_key($input['step']) : '';
        $result = self::save_step($step, $input, get_current_user_id());
        if (is_wp_error($result)) {
            wp_safe_redirect(add_query_arg(array('page' => 'runevel', 'setup' => $step, 'runevel_wizard_error' => $result->get_error_code()), admin_url('admin.php')));
            exit;
        }
        wp_safe_redirect(self::route(self::next_step($step)));
        exit;
    }

    public static function render(string $step): void
    {
        if (!self::can_manage()) {
            wp_die(esc_html(self::text('error.forbidden')), '', array('response' => 403));
        }
        $step = self::is_step($step) ? $step : 'language';
        $settings = self::settings();
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $error_code = (Runevel_Site::client_query('navira_wizard_error') !== null) && is_string(Runevel_Site::client_query('navira_wizard_error')) ? sanitize_key(wp_unslash(Runevel_Site::client_query('navira_wizard_error'))) : null;
        $has_error = $error_code !== null;
        $done_recovery = $step === 'done' && ($has_error || empty($settings['setup_complete']));
        $title_id = $done_recovery ? 'wizard.review.title' : 'wizard.' . $step . '.title';
        $body_id = $done_recovery ? 'wizard.review.body' : 'wizard.' . $step . '.body';
        $index = array_search($step, self::STEPS, true);
        $current = $index === false ? 1 : $index + 1;
        echo '<div class="wrap runevel-wizard-wrap"><div class="runevel-wizard" data-runevel="app" data-runevel-screen="wizard-' . esc_attr($step) . '" lang="' . esc_attr(str_replace('_', '-', Runevel_Copy::locale())) . '">';
        echo '<div data-runevel-slot="skip"><a class="screen-reader-text" href="#runevel-wizard-main" data-runevel-copy="common.skip">' . esc_html(self::text('common.skip')) . '</a></div>';
        echo '<header class="runevel-wizard-header"><div data-runevel-slot="brand"><strong data-runevel-copy="common.brand">' . esc_html(self::text('common.brand')) . '</strong></div><div data-runevel-slot="step-count"><span data-runevel-copy="wizard.step">' . esc_html(self::text('wizard.step', array('current' => $current))) . '</span></div></header>';
        echo '<div class="runevel-wizard-chrome"><nav data-runevel-slot="navigation" aria-label="' . esc_attr(self::text('common.menu')) . '"><select data-runevel-section-select aria-label="' . esc_attr(self::text('common.menu')) . '">';
        foreach (Runevel_Admin::tabs() as $key => $label) {
            $url = add_query_arg(array('page' => 'runevel', 'view' => $key), admin_url('admin.php'));
            echo '<option value="' . esc_url($url) . '" data-runevel-copy="nav.' . esc_attr($key) . '">' . esc_html($label) . '</option>';
        }
        echo '</select></nav><div data-runevel-slot="navigation-toggle"><button class="runevel-section-menu-toggle button" type="button" aria-label="' . esc_attr(self::text('common.menu')) . '" aria-controls="runevel-wizard-section-menu" aria-expanded="false" data-runevel-copy="common.menu">' . esc_html(self::text('common.menu')) . '</button></div>';
        echo '<nav id="runevel-wizard-section-menu" class="runevel-section-menu--mobile" aria-label="' . esc_attr(self::text('common.menu')) . '" hidden><div data-runevel-slot="navigation-close"><button class="runevel-section-menu-close button" type="button" aria-label="' . esc_attr(self::text('common.close_menu')) . '" data-runevel-copy="common.close_menu">' . esc_html(self::text('common.close_menu')) . '</button></div>';
        foreach (Runevel_Admin::tabs() as $key => $label) {
            $url = add_query_arg(array('page' => 'runevel', 'view' => $key), admin_url('admin.php'));
            echo '<a href="' . esc_url($url) . '" data-runevel-copy="nav.' . esc_attr($key) . '">' . esc_html($label) . '</a>';
        }
        echo '</nav>';
        echo '<div data-runevel-slot="language"><span data-runevel-copy="common.language">' . esc_html(self::text('common.language')) . '</span>: ';
        echo self::language_links(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The helper escapes each URL and label.
        echo '</div><div data-runevel-slot="site"><span data-runevel-copy="common.current_site">' . esc_html(self::text('common.current_site', array('site' => home_url('/')))) . '</span></div></div>';
        echo '<div class="runevel-wizard-layout"><aside aria-label="' . esc_attr(self::text('wizard.step', array('current' => $current))) . '" data-runevel-slot="steps"><ol>';
        foreach (self::STEPS as $position => $item) {
            $class = $item === $step ? ' is-current' : ($position < $current - 1 ? ' is-complete' : '');
            echo '<li class="' . esc_attr(trim($class)) . '"' . ($item === $step ? ' aria-current="step"' : '') . ' data-runevel-copy="wizard.' . esc_attr($item) . '.title">' . esc_html(self::text('wizard.' . $item . '.title')) . '</li>';
        }
        echo '</ol></aside><main id="runevel-wizard-main" class="runevel-wizard-main">';
        echo '<div data-runevel-slot="heading"><h1 data-runevel-copy="' . esc_attr($title_id) . '">' . esc_html(self::text($title_id)) . '</h1></div>';
        echo '<div data-runevel-slot="intro"><p class="runevel-wizard-intro" data-runevel-copy="' . esc_attr($body_id) . '">' . esc_html(self::text($body_id)) . '</p></div>';

        $timezone_error = false;
        $locale_error = false;
        $structure_error = false;
        $sources_storage_error = false;
        $review_storage_error = false;
        if ($has_error) {
            $error_map = array(
                'navira_wizard_step' => array('error.invalid_transition', array()),
                'navira_wizard_locale' => array('error.required', array('field' => self::text('common.language'))),
                'runevel_wizard_market' => array('common.conflict', array()),
                'navira_wizard_timezone' => array('error.invalid_timezone', array()),
                'navira_wizard_structure' => array('error.required', array('field' => self::text('field.page_type'))),
                'navira_wizard_storage' => array('seo.reason.save_unconfirmed', array()),
            );
            [$message_id, $params] = $error_map[$error_code] ?? array('error.unknown', array());
            echo wp_kses_post(Runevel_UI_Component::render('wizard-' . $step, 'errors', $message_id, $params));
            if ($step === 'done') {
                echo '<div class="runevel-error-summary" data-runevel-slot="summary-error"><a class="button" href="#runevel-wizard-review-return" data-runevel-copy="wizard.review.title">' . esc_html(self::text('wizard.review.title')) . '</a></div>';
            }
            if ($step === 'language' && $error_code === 'navira_wizard_locale') {
                $locale_error = true;
                echo '<div class="runevel-error-summary" data-runevel-slot="summary-error">'
                    . '<a class="button" href="#runevel-wizard-locale-ru_RU" data-runevel-copy="common.language">'
                    . esc_html(self::text('common.language')) . '</a></div>';
            }
            if ($step === 'structure' && $error_code === 'navira_wizard_structure') {
                $structure_error = true;
                echo '<div class="runevel-error-summary" data-runevel-slot="summary-error"><a class="button" href="#runevel-wizard-post-types" data-runevel-copy="field.post_types">' . esc_html(self::text('field.post_types')) . '</a></div>';
            }
            if ($step === 'sources' && $error_code === 'navira_wizard_storage') {
                $sources_storage_error = true;
                echo '<div class="runevel-error-summary" data-runevel-slot="summary-error"><a class="button" href="#runevel-wizard-sources" data-runevel-copy="wizard.sources.title">' . esc_html(self::text('wizard.sources.title')) . '</a></div>';
            }
            if ($step === 'review' && $error_code === 'navira_wizard_storage') {
                $review_storage_error = true;
                echo '<div class="runevel-error-summary" data-runevel-slot="summary-error"><a class="button" href="#runevel-wizard-review-summary" data-runevel-copy="wizard.review.title">' . esc_html(self::text('wizard.review.title')) . '</a></div>';
            }
            if ($step === 'site' && $error_code === 'navira_wizard_timezone') {
                $timezone_error = true;
                echo '<div class="runevel-error-summary" data-runevel-slot="summary-error"><a class="button" href="#runevel-timezone" data-runevel-copy="field.timezone">' . esc_html(self::text('field.timezone')) . '</a></div>';
            }
        }
        if ($step === 'done') {
            if ($done_recovery) {
                self::render_done_recovery($has_error, (string) ($message_id ?? 'error.unknown'), (array) ($params ?? array()));
            } else {
                self::render_done();
            }
        } else {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="runevel_wizard_save"><input type="hidden" name="step" value="' . esc_attr($step) . '">';
            wp_nonce_field('navira_wizard_save');
            self::render_fields($step, $settings, $timezone_error, $locale_error, $structure_error, $sources_storage_error, $review_storage_error);
            self::render_actions($step);
            echo '</form>';
        }
        echo '</main></div></div></div>';
    }

    /** @param array<string,mixed> $settings */
    private static function render_fields(string $step, array $settings, bool $timezone_error = false, bool $locale_error = false, bool $structure_error = false, bool $sources_storage_error = false, bool $review_storage_error = false): void
    {
        echo '<div class="runevel-wizard-fields" data-runevel-slot="main">';
        if ($step === 'language') {
            /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $requested_locale = isset($_GET['locale_choice']) ? sanitize_text_field(wp_unslash($_GET['locale_choice'])) : '';
            $selected_locale = $locale_error ? '' : (Runevel_Copy::supports_locale($requested_locale) ? $requested_locale : (string) $settings['locale']);
            echo '<fieldset' . ($locale_error ? ' data-runevel-locale-error aria-describedby="runevel-wizard-locale-error"' : '') . '><legend data-runevel-copy="common.language">' . esc_html(self::text('common.language')) . '</legend>';
            foreach (Runevel_Copy::locale_profiles() as $locale => $profile) {
                $message_id = $profile['label'];
                echo '<label class="runevel-wizard-choice" data-runevel-copy="' . esc_attr($message_id) . '"><input type="radio" name="locale" value="' . esc_attr($locale) . '"'
                    . ($locale_error ? ' id="runevel-wizard-locale-' . esc_attr($locale) . '" aria-invalid="true" aria-describedby="runevel-wizard-locale-error" required' : '')
                    . checked($selected_locale, $locale, false) . '> ' . esc_html(self::text($message_id)) . '</label>';
            }
            echo '</fieldset>';
            if ($locale_error) {
                echo '<p id="runevel-wizard-locale-error" class="runevel-wizard-field-error" data-runevel-copy="error.required">'
                    . esc_html(self::text('error.required', array('field' => self::text('common.language')))) . '</p>';
            }
        } elseif ($step === 'site') {
            $site = self::site_identity();
            if (class_exists('Runevel_Market_Profile', false)) {
                echo '<p>';
                Runevel_Market_Profile::select();
                echo '<input type="hidden" name="market_previous" value="' . esc_attr(Runevel_Market_Profile::current()) . '"></p>';
            }
            echo '<p><label data-runevel-copy="field.site">' . esc_html(self::text('field.site')) . '<br><input class="large-text" type="url" value="' . esc_attr(str_replace('&', '&amp;', (string) ((string) $site['url']))) . '" readonly></label></p>';
            echo '<p data-runevel-slot="field-timezone"' . ($timezone_error ? ' data-runevel-timezone-error' : '') . '><label for="runevel-timezone" data-runevel-copy="field.timezone">' . esc_html(self::text('field.timezone')) . '</label><br><input type="text" id="runevel-timezone" class="regular-text" name="timezone" value="' . esc_attr($timezone_error ? '' : (string) $settings['timezone']) . '" required' . ($timezone_error ? ' list="runevel-timezone-options" aria-invalid="true" aria-describedby="runevel-timezone-error"' : '') . '>';
            if ($timezone_error) {
                $timezones = array_merge(array('UTC'), timezone_identifiers_list());
                if (self::valid_timezone((string) $settings['timezone'])) {
                    $timezones[] = (string) $settings['timezone'];
                }
                echo '<datalist id="runevel-timezone-options">';
                foreach (array_unique($timezones) as $timezone) {
                    echo '<option value="' . esc_attr($timezone) . '"></option>';
                }
                echo '</datalist><span id="runevel-timezone-error" class="runevel-field-error" data-runevel-copy="error.invalid_timezone">' . esc_html(self::text('error.invalid_timezone')) . '</span>';
            }
            echo '</p>';
        } elseif ($step === 'structure') {
            self::render_checks('post_types', 'field.post_types', self::available_post_types(), (array) $settings['selected_post_types'], array(), array('page' => 'field.page', 'post' => 'field.post'), $structure_error);
            self::render_checks('taxonomies', 'field.taxonomies', self::available_taxonomies(), (array) $settings['selected_taxonomies'], array(), self::TAXONOMY_COPY_IDS);
        } elseif ($step === 'sources') {
            $source_copy = self::source_choices();
            $sources = array_map(static fn(string $id): string => self::text($id), $source_copy);
            echo '<div data-runevel-slot="providers"' . ($sources_storage_error ? ' id="runevel-wizard-sources" data-runevel-sources-storage-error tabindex="-1" role="group" aria-label="' . esc_attr(self::text('wizard.sources.title')) . '" aria-describedby="runevel-wizard-sources-error"' : '') . '>';
            self::render_checks('sources', 'wizard.sources.title', $sources, (array) $settings['selected_sources'], array('wordpress'), $source_copy);
            if ($sources_storage_error) {
                echo '<p id="runevel-wizard-sources-error" class="runevel-wizard-field-error" data-runevel-copy="seo.reason.save_unconfirmed">' . esc_html(self::text('seo.reason.save_unconfirmed')) . '</p>';
            }
            echo '</div>';
        } elseif ($step === 'review') {
            if ($review_storage_error) {
                echo '<div id="runevel-wizard-review-summary" data-runevel-review-storage-error tabindex="-1" role="group" aria-label="' . esc_attr(self::text('wizard.review.title')) . '" aria-describedby="runevel-wizard-review-error">';
            }
            echo '<dl class="runevel-wizard-summary">';
            $locale_copy_id = Runevel_Copy::locale_profiles()[Runevel_Copy::locale((string) $settings['locale'])]['label'];
            self::summary_row(self::text('common.language'), self::text($locale_copy_id), $locale_copy_id);
            self::summary_row(self::text('field.site'), (string) self::site_identity()['url'], '', 'site-url');
            if (class_exists('Runevel_Market_Profile', false)) {
                self::summary_row(self::text('seo.market.label'), Runevel_Market_Profile::label(Runevel_Market_Profile::current()), 'seo.market.' . strtolower(Runevel_Market_Profile::current()));
            }
            self::summary_row(self::text('field.timezone'), (string) $settings['timezone'], '', 'timezone');
            self::summary_choice_row(self::text('field.post_types'), (array) $settings['selected_post_types'], self::available_post_types(), array('page' => 'field.page', 'post' => 'field.post'));
            self::summary_choice_row(self::text('field.taxonomies'), (array) $settings['selected_taxonomies'], self::available_taxonomies(), self::TAXONOMY_COPY_IDS);
            self::summary_choice_row(self::text('wizard.sources.title'), (array) $settings['selected_sources'], array_map(static fn(string $id): string => self::text($id), self::SOURCE_COPY_IDS), self::SOURCE_COPY_IDS);
            echo '</dl>';
            if ($review_storage_error) {
                echo '<p id="runevel-wizard-review-error" class="runevel-wizard-field-error" data-runevel-copy="seo.reason.save_unconfirmed">' . esc_html(self::text('seo.reason.save_unconfirmed')) . '</p></div>';
            }
        }
        echo '</div>';
    }

    /** @param array<string,string> $choices @param array<int,string> $selected @param array<int,string> $locked @param array<string,string> $copy_ids */
    private static function render_checks(string $name, string $message_id, array $choices, array $selected, array $locked = array(), array $copy_ids = array(), bool $invalid = false): void
    {
        $error_attributes = $invalid ? ' id="runevel-wizard-post-types" data-runevel-post-types-error tabindex="-1" aria-invalid="true" aria-describedby="runevel-wizard-post-types-error"' : '';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- error_attributes is a closed literal accessibility fragment; message ID/text are escaped separately.
        echo '<fieldset' . $error_attributes . '><legend data-runevel-copy="' . esc_attr($message_id) . '">' . esc_html(self::text($message_id)) . '</legend>';
        foreach ($choices as $value => $label) {
            $disabled = in_array($value, $locked, true) ? ' disabled' : '';
            $origin_attribute = isset($copy_ids[$value])
                ? ' data-runevel-copy="' . esc_attr($copy_ids[$value]) . '"'
                : ' data-runevel-runtime-data="wizard-choice-label"';
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Origin attributes use esc_attr or closed literals; checkbox disabled/error attributes are closed literals.
            echo '<label class="runevel-wizard-choice"><input type="checkbox" name="' . esc_attr($name) . '[]" value="' . esc_attr($value) . '"' . checked(in_array($value, $locked, true) || in_array($value, $selected, true), true, false) . $disabled . ($invalid ? ' aria-invalid="true" aria-describedby="runevel-wizard-post-types-error"' : '') . '> <span' . $origin_attribute . '>' . esc_html($label) . '</span></label>';
            if ($disabled) {
                echo '<input type="hidden" name="' . esc_attr($name) . '[]" value="' . esc_attr($value) . '">';
            }
        }
        if ($invalid) {
            echo '<p id="runevel-wizard-post-types-error" class="runevel-wizard-field-error" data-runevel-copy="error.required">'
                . esc_html(self::text('error.required', array('field' => self::text('field.page_type')))) . '</p>';
        }
        echo '</fieldset>';
    }

    private static function render_actions(string $step): void
    {
        $index = (int) array_search($step, self::STEPS, true);
        echo '<div class="runevel-wizard-actions" data-runevel-slot="actions">';
        if ($index > 0) {
            echo '<a class="button" href="' . esc_url(self::route(self::STEPS[$index - 1])) . '" data-runevel-copy="action.back">' . esc_html(self::text('action.back')) . '</a>';
        }
        $message = $step === 'review' ? 'action.finish' : 'action.next';
        echo '<button class="button button-primary" type="submit" data-runevel-copy="' . esc_attr($message) . '">' . esc_html(self::text($message)) . '</button>';
        if ($step === 'sources') {
            echo '<button class="button" type="submit" name="skip_sources" value="1" data-runevel-copy="wizard.skip_sources">' . esc_html(self::text('wizard.skip_sources')) . '</button>';
        }
        echo '</div>';
    }

    private static function render_done_recovery(bool $has_error, string $error_id = 'error.unknown', array $error_params = array()): void
    {
        echo '<div id="runevel-wizard-review-return" tabindex="-1" role="group" aria-label="' . esc_attr(self::text('wizard.review.title')) . '"'
            . ($has_error ? ' data-runevel-done-error aria-describedby="runevel-wizard-done-error"' : '') . '>';
        if ($has_error) {
            echo '<p id="runevel-wizard-done-error" class="runevel-wizard-field-error" data-runevel-copy="' . esc_attr($error_id) . '">' . esc_html(self::text($error_id, $error_params)) . '</p>';
        }
        echo '<div class="runevel-wizard-actions" data-runevel-slot="actions"><a class="button button-primary" href="' . esc_url(self::route('review')) . '" data-runevel-copy="action.back">' . esc_html(self::text('action.back')) . '</a></div></div>';
    }

    private static function render_done(): void
    {
        echo '<div class="runevel-wizard-actions" data-runevel-slot="actions"><a class="button button-primary" href="' . esc_url(add_query_arg(array('page' => 'runevel', 'tab' => 'registry'), admin_url('admin.php'))) . '" data-runevel-copy="action.scan">' . esc_html(self::text('action.scan')) . '</a> <a class="button" href="' . esc_url(add_query_arg(array('page' => 'runevel'), admin_url('admin.php'))) . '" data-runevel-copy="nav.overview">' . esc_html(self::text('nav.overview')) . '</a></div>';
    }

    /** @param array<int,string> $selected @param array<string,string> $available @param array<string,string> $copy_ids */
    private static function summary_choice_row(string $label, array $selected, array $available, array $copy_ids = array()): void
    {
        echo '<div><dt>' . esc_html($label) . '</dt><dd>';
        if ($selected === array()) {
            echo '-';
        }
        $first = true;
        foreach ($selected as $value) {
            $key = (string) $value;
            $known = array_key_exists($key, $available);
            $copy_id = $known ? ($copy_ids[$key] ?? '') : 'common.unknown';
            $origin_attribute = $copy_id !== ''
                ? ' data-runevel-copy="' . esc_attr($copy_id) . '"'
                : ' data-runevel-runtime-data="wizard-choice-label"';
            if (!$first) {
                echo ', ';
            }
            $first = false;
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Origin attributes use esc_attr or closed literals; checkbox disabled/error attributes are closed literals.
            echo '<span' . $origin_attribute . '>' . esc_html($known ? $available[$key] : self::text('common.unknown')) . '</span>';
        }
        echo '</dd></div>';
    }

    private static function summary_row(string $label, string $value, string $copy_id = '', string $runtime_origin = ''): void
    {
        $origin_attribute = $copy_id !== ''
            ? ' data-runevel-copy="' . esc_attr($copy_id) . '"'
            : ($runtime_origin !== '' ? ' data-runevel-runtime-data="' . esc_attr($runtime_origin) . '"' : '');
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Origin attributes use esc_attr or closed literals; checkbox disabled/error attributes are closed literals.
        echo '<div><dt>' . esc_html($label) . '</dt><dd><span' . $origin_attribute . '>' . esc_html(str_replace('&', '&amp;', (string) ($value === '' ? '-' : $value))) . '</span></dd></div>';
    }

    public static function route(string $step): string
    {
        return add_query_arg(array('page' => 'runevel', 'setup' => $step), admin_url('admin.php'));
    }

    private static function next_step(string $step): string
    {
        $index = array_search($step, self::STEPS, true);
        return $index === false || !isset(self::STEPS[$index + 1]) ? 'done' : self::STEPS[$index + 1];
    }

    /** @return array<string,string> */
    private static function site_identity(): array
    {
        $url = trailingslashit(home_url('/'));
        $parts = wp_parse_url($url);
        return array(
            'url' => $url,
            'scheme' => strtolower((string) ($parts['scheme'] ?? '')),
            'host' => strtolower((string) ($parts['host'] ?? '')),
            'port' => isset($parts['port']) ? (string) $parts['port'] : '',
            'path' => '/' . trim((string) ($parts['path'] ?? '/'), '/') . (trim((string) ($parts['path'] ?? '/'), '/') === '' ? '' : '/'),
        );
    }

    public static function language_links(): string
    {
        $links = array();
        foreach (Runevel_Copy::locale_profiles() as $code => $profile) {
            $url = add_query_arg('locale_choice', $code, self::route('language'));
            $label = $profile['label'];
            $links[] = '<a href="' . esc_url($url) . '" data-runevel-copy="' . esc_attr($label) . '">'
                . esc_html(Runevel_Copy::text($label)) . '</a>';
        }
        return '<span class="runevel-language-options">' . implode(' / ', $links) . '</span>';
    }

    private static function default_locale(): string
    {
        return Runevel_Copy::locale();
    }

    /** @return array<int,string> */
    private static function default_post_types(): array
    {
        return array_values(array_intersect(array('post', 'page'), array_keys(self::available_post_types())));
    }

    private static function valid_timezone(string $timezone): bool
    {
        if ($timezone === 'UTC' || preg_match('/^[+-](?:0[0-9]|1[0-4]):[0-5][0-9]$/', $timezone) === 1) {
            return true;
        }
        return in_array($timezone, timezone_identifiers_list(), true);
    }

    /** @param mixed $values @param array<int,string> $allowed @return array<int,string> */
    private static function sanitize_choice_list($values, array $allowed): array
    {
        $values = is_array($values) ? $values : array($values);
        $clean = array_values(array_unique(array_map('sanitize_key', array_filter($values, 'is_string'))));
        return array_values(array_intersect($clean, $allowed));
    }

    /** @param array<string,mixed> $settings @return array<string,mixed> */
    private static function stable_settings(array $settings): array
    {
        unset($settings['updated_at']);
        return $settings;
    }

    /** @param array<string,int|float|string> $params */
    private static function text(string $id, array $params = array()): string
    {
        return Runevel_Copy::text($id, $params);
    }
}
