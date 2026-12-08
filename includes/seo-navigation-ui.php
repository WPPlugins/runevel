<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Native Pages controls; each form changes one explicitly previewed scope. */
final class Runevel_Navigation_UI
{
    private const PREFIX = 'navira_navigation_ui_';
    private const ACTIONS = array('preview', 'approve', 'apply', 'rollback');
    private static int $sequence = 0;

    public static function register(): void
    {
        foreach (self::ACTIONS as $action) {
            Runevel_Site::register_client_action('admin_post_runevel_navigation_' . $action, array(__CLASS__, 'handle'));
        }
        add_action('admin_enqueue_scripts', array(__CLASS__, 'assets'));
    }

    public static function assets(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only local admin asset selection using closed literal page/view values; no state-changing request is processed here.
        if (isset($_GET['page'], $_GET['view']) && in_array($_GET['page'], array('runevel', 'navira'), true) && $_GET['view'] === 'pages') {
            wp_enqueue_script('runevel-navigation-editor', RUNEVEL_URL . 'assets/runevel-navigation-editor.js', array(), RUNEVEL_VERSION, true);
        }
    }

    private static function scalar(array $input, string $key): string
    {
        return isset($input[$key]) && is_string($input[$key]) ? $input[$key] : '';
    }

    private static function integer(array $input, string $key): ?int
    {
        $value = self::scalar($input, $key);
        return preg_match('/^(?:0|[1-9][0-9]{0,9})$/D', $value) === 1 ? (int) $value : null;
    }

    private static function caption(string $id): string
    {
        $id = Runevel_Copy::canonical_id($id);
        return '<span data-runevel-copy="' . esc_attr($id) . '">' . esc_html(Runevel_Copy::text($id)) . '</span>';
    }

    private static function copy(string $key): string
    {
        return Runevel_Copy::text('seo.navigation_editor.' . $key);
    }

    private static function target(array $extra = array()): string
    {
        return add_query_arg(array_merge(array('page' => 'runevel', 'view' => 'pages', 'runevel_navigation_open' => '1'), $extra),
            admin_url('admin.php')) . '#runevel-navigation';
    }

    private static function return_to(array $extra): void
    {
        wp_safe_redirect(self::target($extra));
        exit;
    }

    private static function remember(string $event, ?WP_Error $error = null): string
    {
        $record = Runevel_Navigation_Store::read();
        $owner = Runevel_SEO_Owner::read();
        $token = bin2hex(random_bytes(24));
        $data = $error === null ? null : $error->get_error_data();
        $value = array('actor' => get_current_user_id(), 'blog' => get_current_blog_id(),
            'origin' => Runevel_Redirect_Model::origin(), 'event' => $event,
            'record_sha256' => is_wp_error($record) ? null : hash('sha256', $record['_raw'] ?? ''),
            'owner_sha256' => is_wp_error($owner) ? null : hash('sha256', $owner['_raw'] ?? ''),
            'version' => is_wp_error($record) ? null : $record['version'],
            'error' => $error === null ? null : array('code' => $error->get_error_code(),
                'status' => is_array($data) ? (int) ($data['status'] ?? 400) : 400));
        if (!Runevel_Client_Options::set_transient(self::PREFIX . $token, $value, 10 * MINUTE_IN_SECONDS)) {
            wp_die(esc_html(Runevel_Copy::text('seo.state.error')), '', array('response' => 503));
        }
        return $token;
    }

    private static function fail(WP_Error $error, bool $remember = true): void
    {
        if (!$remember || in_array((int) ($error->get_error_data()['status'] ?? 0), array(401, 403), true)) {
            Runevel_Site::reject_request($error);
            return;
        }
        // Rejected content, URLs and arbitrary submitted fields never enter the UI cache.
        self::return_to(array('runevel_navigation_ui' => self::remember('error', $error)));
    }

    private static function input(array $post, array $record)
    {
        $scope = self::scalar($post, 'scope');
        if ($scope === 'breadcrumb') {
            $id = self::integer($post, 'post_id');
            $term = self::scalar($post, 'primary_term');
            $taxonomy = '';
            $term_id = 0;
            if ($term !== '') {
                if (preg_match('/^([a-z0-9_-]{1,32}):([1-9][0-9]{0,9})$/D', $term, $match) !== 1) {
                    return Runevel_Navigation_Model::error('primary_term');
                }
                $taxonomy = $match[1];
                $term_id = (int) $match[2];
            }
            return $id === null ? Runevel_Navigation_Model::error('attributes')
                : array('post_id' => $id, 'selection' => self::scalar($post, 'remove') === '1' ? null
                    : array('breadcrumb_title' => self::scalar($post, 'breadcrumb_title'),
                        'primary_taxonomy' => $taxonomy, 'primary_term' => $term_id));
        }
        if (in_array($scope, array('feed_before', 'feed_after'), true)) {
            return array('enabled' => self::scalar($post, 'enabled') === '1', 'template' => self::scalar($post, 'template'));
        }
        if ($scope === 'head_cleanup') {
            return array('option' => self::scalar($post, 'option'), 'enabled' => self::scalar($post, 'enabled') === '1');
        }
        if ($scope === 'attachment') {
            $id = self::integer($post, 'attachment_id');
            return $id === null ? Runevel_Navigation_Model::error('attachment')
                : array('attachment_id' => $id, 'policy' => self::scalar($post, 'policy'));
        }
        if ($scope === 'category_map') {
            $id = self::integer($post, 'term_id');
            if ($id === null || $id < 1) { return Runevel_Navigation_Model::error('map'); }
            $rows = array_values(array_filter($record['config']['category_map'], static fn($row) => $row['term_id'] !== $id));
            if (self::scalar($post, 'remove') !== '1') {
                $rows[] = array('term_id' => $id, 'old_path' => self::scalar($post, 'old_path'), 'new_path' => self::scalar($post, 'new_path'));
            }
            return array('rows' => $rows);
        }
        return Runevel_Navigation_Model::error('scope');
    }

    public static function handle(): void
    {
        $post = wp_unslash($_POST);
        $action = self::scalar($post, 'action');
        $action = Runevel_Site::legacy_client_action($action);
        $name = str_starts_with($action, 'navira_navigation_') ? substr($action, strlen('navira_navigation_')) : '';
        if (!in_array($name, self::ACTIONS, true) || !current_user_can('runevel_manage_settings')) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
        }
        $remember_error = $name === 'preview';
        check_admin_referer($action, Runevel_Site::client_nonce_field('navira_navigation_nonce'));
        foreach ($post as $value) {
            if (!is_string($value)) { self::fail(Runevel_Navigation_Model::error('input'), $remember_error); }
        }
        $record = Runevel_Navigation_Store::read();
        if (is_wp_error($record)) { self::fail($record, $remember_error); }
        $version = self::integer($post, 'expected_version');
        if ($version === null || $version !== $record['version']) { self::fail(Runevel_Navigation_Model::error('version', 409), $remember_error); }
        if ($name === 'rollback') {
            if (self::scalar($post, 'approved') !== '1') { self::fail(Runevel_Navigation_Model::error('approval_required'), $remember_error); }
            $result = Runevel_Navigation_Store::rollback($version, self::scalar($post, 'batch_id'));
            if (is_wp_error($result)) { self::fail($result, $remember_error); }
            self::return_to(array('runevel_navigation_ui' => self::remember('rolled_back')));
        }
        if (in_array($name, array('approve', 'apply'), true)) {
            $token = self::scalar($post, 'token');
            $pending = Runevel_Navigation_Store::pending_preview($token);
            $owner = Runevel_SEO_Owner::read();
            if (is_wp_error($pending)) { self::fail($pending, $remember_error); }
            if (is_wp_error($owner) || $pending['expected_version'] !== $version || $pending['before_raw'] !== $record['_raw']
                || $pending['dependencies']['owner_sha256'] !== hash('sha256', $owner['_raw'] ?? '')) {
                self::fail(Runevel_Navigation_Model::error('version', 409), $remember_error);
            }
            $result = $name === 'approve' ? Runevel_Navigation_Store::approve($token, self::scalar($post, 'approved') === '1')
                : Runevel_Navigation_Store::confirm($token);
            if (is_wp_error($result)) { self::fail($result, $remember_error); }
            self::return_to($name === 'approve' ? array('runevel_navigation_token' => $token)
                : array('runevel_navigation_ui' => self::remember('applied')));
        }
        $input = self::input($post, $record);
        if (is_wp_error($input)) { self::fail($input, $remember_error); }
        $preview = Runevel_Navigation_Store::preview($version, self::scalar($post, 'scope'), $input);
        if (is_wp_error($preview)) { self::fail($preview, $remember_error); }
        self::return_to(array('runevel_navigation_token' => $preview['token']));
    }

    private static function form(string $action, int $version, string $scope = ''): void
    {
        ++self::$sequence;
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="runevel-navigation-form">';
        echo '<input type="hidden" name="action" value="runevel_navigation_' . esc_attr($action) . '">';
        echo '<input type="hidden" name="expected_version" value="' . esc_attr((string) $version) . '">';
        if ($scope !== '') { echo '<input type="hidden" name="scope" value="' . esc_attr($scope) . '">'; }
        wp_nonce_field('navira_navigation_' . $action, 'runevel_navigation_nonce');
    }

    private static function button(string $id = 'seo.action.preview'): void
    {
        echo '<button type="submit" class="button button-primary" data-runevel-copy="' . esc_attr($id) . '">'
            . esc_html(Runevel_Copy::text($id)) . '</button>';
    }

    private static function field(string $name, string $id, string $value, string $type = 'text', string $help = '', string $extra = ''): void
    {
        $control = 'runevel-navigation-' . self::$sequence . '-' . $name;
        echo '<label class="runevel-navigation-field" for="' . esc_attr($control) . '">' . wp_kses_post(self::caption($id));
        if ($type === 'textarea') {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Private field callers pass only literal required/min/step/maxlength/readonly attributes.
            echo '<textarea id="' . esc_attr($control) . '" name="' . esc_attr($name) . '" rows="3" ' . $extra
                . ($help !== '' ? ' aria-describedby="' . esc_attr($control . '-help') . '"' : '') . '>' . esc_textarea($value) . '</textarea>';
        } else {
            echo '<input id="' . esc_attr($control) . '" name="' . esc_attr($name) . '" type="' . esc_attr($type)
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Private field callers pass only literal required/min/step/maxlength/readonly attributes.
                . '" value="' . esc_attr(str_replace('&', '&amp;', (string) ($value))) . '" ' . $extra
                . ($help !== '' ? ' aria-describedby="' . esc_attr($control . '-help') . '"' : '') . '>';
        }
        echo '</label>';
        if ($help !== '') { echo '<p id="' . esc_attr($control . '-help') . '" class="runevel-navigation-help">' . wp_kses_post(self::caption($help)) . '</p>'; }
    }

    private static function select(string $name, string $id, array $options, string $value): void
    {
        $control = 'runevel-navigation-' . self::$sequence . '-' . $name;
        echo '<label class="runevel-navigation-field" for="' . esc_attr($control) . '">' . wp_kses_post(self::caption($id))
            . '<select id="' . esc_attr($control) . '" name="' . esc_attr($name) . '">';
        foreach ($options as $key => $label) {
            echo '<option value="' . esc_attr((string) $key) . '"' . selected($value, (string) $key, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></label>';
    }

    private static function choice(string $name, string $id, bool $value = false, bool $required = false): void
    {
        echo '<label class="runevel-navigation-choice"><input type="checkbox" name="' . esc_attr($name) . '" value="1"'
            . checked($value, true, false) . ($required ? ' required' : '') . '>' . wp_kses_post(self::caption($id)) . '</label>';
    }

    private static function error_id(string $code): string
    {
        if ($code === 'navira_navigation_php_dom') { return 'error.php_dom'; }
        $key = str_starts_with($code, 'navira_navigation_') ? substr($code, strlen('navira_navigation_')) : '';
        return 'seo.navigation_editor.' . (in_array($key, array('primary_term', 'private_ancestor', 'parent_cycle',
            'permalink_conflict', 'ownership', 'approval_required'), true) ? 'error_' . $key : 'error_validation');
    }

    private static function ui_payload(array $value): bool
    {
        if (array_diff(array('event', 'record_sha256', 'owner_sha256', 'version', 'error'), array_keys($value))
            || !is_string($value['event']) || ($value['version'] !== null && (!is_int($value['version']) || $value['version'] < 0))) { return false; }
        foreach (array('record_sha256', 'owner_sha256') as $field) {
            if ($value[$field] !== null && (!is_string($value[$field]) || preg_match('/^[a-f0-9]{64}$/D', $value[$field]) !== 1)) { return false; }
        }
        return $value['error'] === null || (is_array($value['error']) && is_string($value['error']['code'] ?? null)
            && is_int($value['error']['status'] ?? null));
    }

    public static function render_pages(): void
    {
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $get = Runevel_Site::client_query_values(wp_unslash($_GET), array('navira_navigation_open', 'navira_navigation_post', 'navira_navigation_term', 'navira_navigation_token'));
        $can = current_user_can('runevel_manage_settings');
        $record = Runevel_Navigation_Store::read();
        $owner = Runevel_SEO_Owner::read();
        $token = self::scalar($get, 'navira_navigation_token');
        $preview = $can && $token !== '' ? Runevel_Navigation_Store::pending_preview($token) : null;
        $raw_ui_token = Runevel_Site::client_field($get, 'navira_navigation_ui');
        $ui_token = is_string($raw_ui_token) ? $raw_ui_token : '';
        $ui = $can && preg_match('/^[a-f0-9]{48}$/D', $ui_token) === 1 ? Runevel_Client_Options::get_transient(self::PREFIX . $ui_token) : null;
        if (!is_array($ui) || ($ui['actor'] ?? null) !== get_current_user_id() || ($ui['blog'] ?? null) !== get_current_blog_id()
            || ($ui['origin'] ?? '') !== Runevel_Redirect_Model::origin() || !self::ui_payload($ui)) { $ui = null; }
        $state = !$can ? 'readonly' : (is_array($record) && $record['version'] > 0 ? 'success' : 'empty');
        if (is_wp_error($record) || is_wp_error($owner) || is_wp_error($preview)) { $state = 'conflict'; }
        if (is_array($ui)) {
            if (is_array($ui['error'] ?? null)) { $state = $ui['error']['status'] === 409 ? 'conflict' : 'error'; }
            elseif (!is_array($record) || !is_array($owner) || $ui['record_sha256'] !== hash('sha256', $record['_raw'] ?? '')
                || $ui['owner_sha256'] !== hash('sha256', $owner['_raw'] ?? '') || $ui['version'] !== $record['version']) { $state = 'conflict'; }
            else { $state = 'success'; }
        }
        if (is_array($preview) && (!is_array($record) || !is_array($owner)
            || $preview['before_raw'] !== $record['_raw'] || $preview['expected_version'] !== $record['version']
            || $preview['dependencies']['owner_sha256'] !== hash('sha256', $owner['_raw'] ?? ''))) {
            $state = 'conflict';
            $preview = null;
        }
        $status_id = is_array($preview) ? 'seo.navigation_editor.preview_note' : 'seo.state.' . $state;
        if ($state === 'success' && ($ui['event'] ?? '') === 'rolled_back') { $status_id = 'seo.state.rolled_back'; }
        $open = self::scalar($get, 'navira_navigation_open') === '1' || $token !== '' || $ui_token !== '';
        echo '<details id="runevel-navigation" class="runevel-seo-panel runevel-navigation-manager" data-runevel-section="navigation" data-runevel-order="82"'
            . ' data-runevel-navigation-state="' . esc_attr($state) . '" data-runevel-locale="' . esc_attr(Runevel_Copy::locale())
            . '" data-runevel-loading="' . esc_attr(Runevel_Copy::text('common.loading')) . '"' . ($open ? ' open' : '') . '>';
        echo '<summary><h2>' . wp_kses_post(self::caption('seo.section.navigation')) . '</h2></summary>';
        echo '<p>' . wp_kses_post(self::caption('seo.help.navigation')) . '</p>';
        echo '<p class="runevel-state runevel-navigation-status" role="' . (in_array($state, array('error', 'conflict'), true) ? 'alert' : 'status')
            . '" aria-live="polite" data-runevel-copy="' . esc_attr($status_id) . '">' . esc_html(Runevel_Copy::text($status_id)) . '</p>';
        if (!is_array($record)) { echo '</details>'; return; }
        echo '<p class="runevel-navigation-version">' . wp_kses_post(self::caption('seo.field.version')) . ': ' . esc_html((string) $record['version']) . '</p>';
        self::published($record['config']);
        if (!$can) { echo '</details>'; return; }
        if (is_array($ui['error'] ?? null)) {
            echo '<p class="runevel-navigation-error" role="alert">' . wp_kses_post(self::caption(self::error_id($ui['error']['code']))) . '</p>';
        }
        if (is_array($preview)) { self::render_preview($preview, $record['version']); }
        $breadcrumbs_active = is_array($owner) && ($owner['groups']['breadcrumbs']['mode'] ?? '') === 'active';
        $redirects_active = is_array($owner) && ($owner['groups']['redirects']['mode'] ?? '') === 'active';
        if (!$breadcrumbs_active || !$redirects_active) {
            echo '<p>' . wp_kses_post(self::caption('seo.navigation_editor.owner_note')) . ' <a href="'
                . esc_url(add_query_arg(array('page' => 'runevel', 'view' => 'settings'), admin_url('admin.php')) . '#runevel-seo-owner') . '">'
                . wp_kses_post(self::caption('seo.navigation_editor.open_ownership')) . '</a></p>';
        }
        self::breadcrumb_form($get, $record, $breadcrumbs_active);
        self::feed_forms($record);
        self::head_forms($record);
        self::attachment_form($record);
        self::map_form($get, $record, $redirects_active);
        if ($record['last_batch'] !== null) {
            foreach ($record['history'] as $batch) {
                if ($batch['id'] === $record['last_batch'] && $batch['state'] === 'applied') {
                    self::form('rollback', $record['version']);
                    echo '<input type="hidden" name="batch_id" value="' . esc_attr($record['last_batch']) . '">';
                    self::choice('approved', 'seo.navigation_editor.rollback_confirm', false, true);
                    self::button('seo.action.rollback');
                    echo '</form>';
                    break;
                }
            }
        }
        echo '</details>';
    }

    private static function published(array $config): void
    {
        $has_rows = $config['breadcrumbs'] !== array() || $config['attachments'] !== array() || $config['category_map'] !== array();
        if ($has_rows) {
            echo '<details class="runevel-navigation-extra"><summary>' . wp_kses_post(self::caption('seo.navigation_editor.published')) . '</summary><ul>';
            foreach ($config['breadcrumbs'] as $row) {
                echo '<li>' . wp_kses_post(self::caption('seo.navigation_editor.breadcrumbs')) . ': '
                    . esc_html((string) $row['post_id']) . ' · ' . esc_html(str_replace('&', '&amp;', (string) ($row['selection']['breadcrumb_title']))) . ' · '
                    . esc_html($row['selection']['primary_taxonomy'] . ':' . $row['selection']['primary_term']) . '</li>';
            }
            foreach ($config['attachments'] as $row) {
                echo '<li>' . wp_kses_post(self::caption('seo.navigation_editor.attachments')) . ': ' . esc_html((string) $row['attachment_id'])
                    . ' · ' . wp_kses_post(self::caption('seo.navigation_editor.policy_' . $row['policy'])) . ' · ' . esc_html(str_replace('&', '&amp;', (string) ($row['target']))) . '</li>';
            }
            foreach ($config['category_map'] as $row) {
                echo '<li>' . esc_html(str_replace('&', '&amp;', (string) ((string) $row['term_id'] . ' · ' . $row['old_path'] . ' → ' . $row['new_path']))) . '</li>';
            }
            echo '</ul></details>';
        }
        echo '<details class="runevel-navigation-extra"><summary>' . wp_kses_post(self::caption('seo.navigation_editor.current_output')) . '</summary><dl>';
        foreach (array('feed_before', 'feed_after') as $key) {
            echo '<dt>' . wp_kses_post(self::caption('seo.field.' . $key)) . '</dt><dd>' . wp_kses_post(self::caption($config[$key]['enabled'] ? 'common.yes' : 'common.no'))
                . ($config[$key]['template'] !== '' ? ' · ' . esc_html(str_replace('&', '&amp;', (string) ($config[$key]['template']))) : '') . '</dd>';
        }
        foreach ($config['head_cleanup'] as $key => $enabled) {
            echo '<dt>' . wp_kses_post(self::caption('seo.navigation_editor.cleanup_' . $key)) . '</dt><dd>' . wp_kses_post(self::caption($enabled ? 'common.yes' : 'common.no')) . '</dd>';
        }
        echo '</dl></details>';
    }

    private static function target_form(string $name, string $id, array $options, string $selected): void
    {
        ++self::$sequence;
        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" class="runevel-navigation-form">';
        echo '<input type="hidden" name="page" value="runevel"><input type="hidden" name="view" value="pages">'
            . '<input type="hidden" name="runevel_navigation_open" value="1">';
        self::select($name, $id, $options, $selected);
        self::button('seo.navigation_editor.open_object');
        echo '</form>';
    }

    private static function breadcrumb_form(array $get, array $record, bool $active): void
    {
        echo '<h3>' . wp_kses_post(self::caption('seo.navigation_editor.breadcrumbs')) . '</h3><p>' . wp_kses_post(self::caption('seo.navigation_editor.integration')) . '</p>';
        $id = self::integer($get, 'navira_navigation_post') ?? 0;
        $post = get_post($id);
        if (!Runevel_Navigation_Model::public_post($post) || $post->post_type === 'attachment') { $id = 0; }
        $options = array('0' => self::copy('choose_post'));
        foreach (get_posts(array('post_type' => array_values(get_post_types(array('public' => true))), 'post_status' => 'publish',
            'has_password' => false, 'posts_per_page' => 100, 'orderby' => 'ID', 'order' => 'ASC')) as $item) {
            if (Runevel_Navigation_Model::public_post($item) && $item->post_type !== 'attachment') { $options[$item->ID] = $item->post_title . ' · ' . $item->ID; }
        }
        if ($id > 0 && !isset($options[$id])) { $options[$id] = $post->post_title . ' · ' . $id; }
        self::target_form('runevel_navigation_post', 'seo.navigation_editor.post', $options, (string) $id);
        if ($id === 0) { return; }
        $selection = Runevel_Navigation_Model::selection(Runevel_Navigation_Policy::selection($record['config'], $id));
        if (is_wp_error($selection)) {
            echo '<p role="alert">' . wp_kses_post(self::caption('seo.state.conflict')) . '</p>';
            return;
        }
        $terms = array('' => self::copy('choose_primary'));
        foreach (get_object_taxonomies($post->post_type, 'objects') as $taxonomy => $tax) {
            if (!$tax->public || !$tax->publicly_queryable) { continue; }
            $assigned = get_the_terms($id, $taxonomy);
            if (!is_array($assigned)) { continue; }
            foreach ($assigned as $term) { $terms[$taxonomy . ':' . $term->term_id] = $tax->label . ' · ' . $term->name; }
        }
        self::form('preview', $record['version'], 'breadcrumb');
        echo '<fieldset' . (!$active ? ' disabled' : '') . '><input type="hidden" name="post_id" value="' . esc_attr((string) $id) . '">';
        self::field('breadcrumb_title', 'seo.field.breadcrumb_title', $selection['breadcrumb_title'], 'text',
            'seo.navigation_editor.label_help', 'maxlength="300"');
        self::select('primary_term', 'seo.field.primary_term', $terms,
            $selection['primary_taxonomy'] === '' ? '' : $selection['primary_taxonomy'] . ':' . $selection['primary_term']);
        echo '<p class="runevel-navigation-help">' . wp_kses_post(self::caption('seo.navigation_editor.primary_help')) . '</p>';
        self::choice('remove', 'seo.navigation_editor.remove_selection');
        self::button();
        echo '</fieldset></form>';
    }

    private static function feed_forms(array $record): void
    {
        echo '<h3>' . wp_kses_post(self::caption('seo.navigation_editor.feeds')) . '</h3>';
        foreach (array('feed_before', 'feed_after') as $scope) {
            self::form('preview', $record['version'], $scope);
            self::field('template', 'seo.field.' . $scope, $record['config'][$scope]['template'], 'textarea',
                'seo.navigation_editor.feed_help', 'maxlength="1000"');
            self::choice('enabled', 'seo.navigation_editor.enabled', $record['config'][$scope]['enabled']);
            self::button();
            echo '</form>';
        }
    }

    private static function head_forms(array $record): void
    {
        echo '<details class="runevel-navigation-extra"><summary>' . wp_kses_post(self::caption('seo.navigation_editor.head')) . '</summary><p>'
            . wp_kses_post(self::caption('seo.navigation_editor.head_help')) . '</p><div class="runevel-navigation-cleanup">';
        foreach ($record['config']['head_cleanup'] as $option => $enabled) {
            self::form('preview', $record['version'], 'head_cleanup');
            echo '<input type="hidden" name="option" value="' . esc_attr($option) . '">';
            self::choice('enabled', 'seo.navigation_editor.cleanup_' . $option, $enabled);
            self::button();
            echo '</form>';
        }
        echo '</div></details>';
    }

    private static function attachment_form(array $record): void
    {
        echo '<details class="runevel-navigation-extra"><summary>' . wp_kses_post(self::caption('seo.navigation_editor.attachments')) . '</summary><p>'
            . wp_kses_post(self::caption('seo.navigation_editor.attachment_help')) . '</p>';
        self::form('preview', $record['version'], 'attachment');
        self::field('attachment_id', 'seo.navigation_editor.attachment_id', '', 'number', '', 'required min="1" step="1"');
        $choices = array();
        foreach (array('keep', 'parent', 'file', 'gone') as $key) { $choices[$key] = self::copy('policy_' . $key); }
        self::select('policy', 'seo.navigation_editor.attachment_policy', $choices, 'keep');
        self::button();
        echo '</form></details>';
    }

    private static function map_form(array $get, array $record, bool $active): void
    {
        echo '<details class="runevel-navigation-extra"><summary>' . wp_kses_post(self::caption('seo.navigation_editor.category_map')) . '</summary><p>'
            . wp_kses_post(self::caption('seo.navigation_editor.map_help')) . '</p>';
        $id = self::integer($get, 'navira_navigation_term') ?? 0;
        $selected_term = get_term($id, 'category');
        if (!Runevel_Navigation_Model::public_term($selected_term)) { $id = 0; }
        $choices = array('0' => self::copy('choose_category'));
        $terms = get_terms(array('taxonomy' => 'category', 'hide_empty' => false, 'number' => 100));
        foreach (is_array($terms) ? $terms : array() as $term) { $choices[$term->term_id] = $term->name . ' · ' . $term->term_id; }
        if ($id > 0 && !isset($choices[$id])) { $choices[$id] = $selected_term->name . ' · ' . $id; }
        self::target_form('runevel_navigation_term', 'seo.field.primary_term', $choices, (string) $id);
        if ($id > 0) {
            $url = Runevel_Navigation_Output::core_term_link($id, 'category');
            if (!is_string($url)) { echo '</details>'; return; }
            $old_path = (string) wp_parse_url($url, PHP_URL_PATH);
            $new_path = '';
            foreach ($record['config']['category_map'] as $row) { if ($row['term_id'] === $id) { $new_path = $row['new_path']; } }
            self::form('preview', $record['version'], 'category_map');
            echo '<fieldset' . (!$active ? ' disabled' : '') . '><input type="hidden" name="term_id" value="' . esc_attr((string) $id) . '">';
            self::field('old_path', 'seo.navigation_editor.old_path', $old_path, 'text', '', 'readonly');
            self::field('new_path', 'seo.navigation_editor.new_path', $new_path, 'text', 'seo.navigation_editor.path_help', 'maxlength="512"');
            self::choice('remove', 'seo.navigation_editor.remove_map');
            self::button();
            echo '</fieldset></form>';
        }
        echo '</details>';
    }

    private static function render_preview(array $preview, int $version): void
    {
        echo '<div class="runevel-navigation-preview"><h3>' . wp_kses_post(self::caption('seo.action.preview')) . '</h3>';
        $actual = $preview['actual'];
        if (isset($actual['components']['after'])) {
            echo '<div class="runevel-navigation-diff">';
            foreach (array('before', 'after') as $side) {
                $component = $actual['components'][$side];
                echo '<div><h4>' . wp_kses_post(self::caption('seo.navigation_editor.' . $side)) . '</h4>';
                if ($component['error'] !== null) { echo '<p>' . wp_kses_post(self::caption(self::error_id($component['error']))) . '</p>'; }
                else {
                    echo '<ol>';
                    foreach ($component['items'] as $item) { echo '<li>' . esc_html(str_replace('&', '&amp;', (string) ($item['name']))) . '<br><span>' . esc_html(str_replace('&', '&amp;', (string) ($item['url']))) . '</span></li>'; }
                    echo '</ol>';
                }
                echo '<details><summary>' . wp_kses_post(self::caption('seo.navigation_editor.markup')) . '</summary><textarea class="runevel-literal-copy" readonly spellcheck="false" rows="10" aria-label="' . esc_attr(Runevel_Copy::text('seo.navigation_editor.markup')) . '">' . esc_textarea($component['html']) . '</textarea></details></div>';
            }
            echo '</div>';
        }
        foreach ($actual['requests'] as $pair) {
            echo '<details class="runevel-navigation-request"><summary>' . esc_html(str_replace('&', '&amp;', (string) ($pair['url']))) . '</summary><div class="runevel-navigation-diff">';
            foreach (array('before', 'after') as $side) {
                $response = $pair[$side];
                echo '<div><h4>' . wp_kses_post(self::caption('seo.navigation_editor.' . $side)) . '</h4><p>' . wp_kses_post(self::caption('seo.navigation_editor.http_response'))
                    . ': ' . esc_html((string) $response['status']) . '</p>';
                if ($response['location'] !== '') { echo '<p>' . wp_kses_post(self::caption('seo.navigation_editor.destination')) . ': ' . esc_html(str_replace('&', '&amp;', (string) ($response['location']))) . '</p>'; }
                echo '<details><summary>' . wp_kses_post(self::caption('seo.navigation_editor.headers')) . '</summary><textarea class="runevel-literal-copy" readonly spellcheck="false" rows="10" aria-label="' . esc_attr(Runevel_Copy::text('seo.navigation_editor.headers')) . '">'
                    . esc_textarea(wp_json_encode($response['headers'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_AMP)) . '</textarea></details></div>';
            }
            echo '</div>';
            if ($pair['before']['body'] !== $pair['after']['body']) {
                $before = $pair['before']['body'];
                $after = $pair['after']['body'];
                $prefix = 0;
                $limit = min(strlen($before), strlen($after));
                while ($prefix < $limit && $before[$prefix] === $after[$prefix]) { ++$prefix; }
                // Keep UTF-8 codepoints whole when a textual difference begins within a character.
                while ($prefix > 0 && $prefix < $limit && (ord($before[$prefix]) & 0xc0) === 0x80) { --$prefix; }
                $suffix = 0;
                while ($suffix < $limit - $prefix && $before[strlen($before) - 1 - $suffix] === $after[strlen($after) - 1 - $suffix]) { ++$suffix; }
                while ($suffix > 0 && ((ord($before[strlen($before) - $suffix]) & 0xc0) === 0x80)) { --$suffix; }
                echo '<details><summary>' . wp_kses_post(self::caption('seo.navigation_editor.changed_output')) . '</summary><div class="runevel-navigation-diff">';
                foreach (array('before' => $before, 'after' => $after) as $side => $bytes) {
                    echo '<div><h4>' . wp_kses_post(self::caption('seo.navigation_editor.' . $side)) . '</h4><textarea class="runevel-literal-copy" readonly spellcheck="false" rows="10" aria-label="' . esc_attr(Runevel_Copy::text('seo.navigation_editor.' . $side)) . '">'
                        . esc_textarea(substr($bytes, $prefix, strlen($bytes) - $prefix - $suffix)) . '</textarea></div>';
                }
                echo '</div></details>';
            }
            echo '</details>';
        }
        if ($preview['before_config'] === $preview['after_config']) {
            echo '<p>' . wp_kses_post(self::caption('seo.navigation_editor.unchanged')) . '</p></div>';
            return;
        }
        self::form($preview['approved'] ? 'apply' : 'approve', $version);
        echo '<input type="hidden" name="token" value="' . esc_attr($preview['token']) . '">';
        if (!$preview['approved']) { self::choice('approved', 'seo.navigation_editor.approval', false, true); }
        else { echo '<p>' . wp_kses_post(self::caption('seo.navigation_editor.approved_note')) . '</p>'; }
        self::button($preview['approved'] ? 'seo.action.apply' : 'seo.action.approve');
        echo '</form></div>';
    }
}
