<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Native settings control for explicit index and virtual robots policies. */
final class Runevel_SEO_Indexing_UI
{
    public static function register(): void
    {
        Runevel_Site::register_client_action('admin_post_runevel_index_policy_preview', array(__CLASS__, 'preview_policy'));
        Runevel_Site::register_client_action('admin_post_runevel_index_policy_confirm', array(__CLASS__, 'confirm_policy'));
        Runevel_Site::register_client_action('admin_post_runevel_index_policy_rollback', array(__CLASS__, 'rollback_policy'));
        Runevel_Site::register_client_action('admin_post_runevel_virtual_robots_preview', array(__CLASS__, 'preview_robots'));
        Runevel_Site::register_client_action('admin_post_runevel_virtual_robots_confirm', array(__CLASS__, 'confirm_robots'));
    }

    private static function target_url(string $kind = '', string $id = '', array $extra = array()): string
    {
        return add_query_arg(array_merge(array('page' => 'runevel', 'view' => 'settings',
            'runevel_index_kind' => $kind, 'runevel_index_id' => $id), $extra), admin_url('admin.php'))
            . '#runevel-index-policy';
    }

    public static function render(): void
    {
        if (!current_user_can('runevel_read') && !current_user_can('manage_options')) {
            return;
        }
        $can_manage = current_user_can('runevel_manage_settings');
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $kind = (Runevel_Site::client_query('navira_index_kind') !== null) ? sanitize_key(wp_unslash(Runevel_Site::client_query('navira_index_kind'))) : '';
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $id = (Runevel_Site::client_query('navira_index_id') !== null) ? sanitize_text_field(wp_unslash(Runevel_Site::client_query('navira_index_id'))) : '';
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $status = (Runevel_Site::client_query('navira_index_status') !== null) ? sanitize_key(wp_unslash(Runevel_Site::client_query('navira_index_status'))) : '';
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $reason = (Runevel_Site::client_query('navira_index_reason') !== null) ? sanitize_key(wp_unslash(Runevel_Site::client_query('navira_index_reason'))) : '';
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $phase = (Runevel_Site::client_query('navira_index_phase') !== null) ? sanitize_key(wp_unslash(Runevel_Site::client_query('navira_index_phase'))) : 'read';
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $token = (Runevel_Site::client_query('navira_index_token') !== null) ? sanitize_text_field(wp_unslash(Runevel_Site::client_query('navira_index_token'))) : '';
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $batch_id = (Runevel_Site::client_query('navira_index_batch') !== null) ? sanitize_text_field(wp_unslash(Runevel_Site::client_query('navira_index_batch'))) : '';
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $robot_token = (Runevel_Site::client_query('navira_robots_token') !== null) ? sanitize_text_field(wp_unslash(Runevel_Site::client_query('navira_robots_token'))) : '';
        $record = $kind !== '' && $id !== '' ? Runevel_SEO_Metadata::read($kind, $id) : null;
        $preview = $token !== '' && $can_manage ? Runevel_SEO_Metadata::pending_preview($token) : null;
        $robot_preview = $robot_token !== '' && $can_manage
            ? Runevel_SEO_Indexing::pending_virtual($robot_token) : null;
        if (is_wp_error($record)) {
            $reason = $record->get_error_code();
            $phase = 'read';
        }
        $physical = Runevel_SEO_Indexing::physical_path();
        $physical_exists = is_file($physical) || is_link($physical);
        $conflict = is_wp_error($record) || is_wp_error($preview) || is_wp_error($robot_preview)
            || $physical_exists || $status === 'conflict';
        $has_saved_policy = is_array($record) && (int) ($record['version'] ?? 0) > 0;
        $state = $conflict ? 'conflict' : (!$can_manage ? 'readonly'
            : ($status === 'error' ? 'error' : (($status === 'saved' || $status === 'rolled_back'
                || $has_saved_policy) ? 'success' : 'empty')));
        echo '<section class="runevel-section runevel-index-policy" id="runevel-index-policy" data-runevel-section="indexing" data-runevel-locale="'
            . esc_attr(Runevel_Copy::locale()) . '" data-runevel-state="' . esc_attr($state) . '">';
        echo '<h2 data-runevel-copy="seo.section.crawl_policy">' . esc_html(Runevel_Copy::text('seo.section.crawl_policy')) . '</h2>';
        echo '<p data-runevel-copy="seo.help.crawl_policy">' . esc_html(Runevel_Copy::text('seo.help.crawl_policy')) . '</p>';
        echo '<p class="runevel-state" role="status" data-runevel-slot="loading" data-runevel-copy="seo.state.loading" hidden>'
            . esc_html(Runevel_Copy::text('seo.state.loading')) . '</p>';
        if ($state === 'readonly') {
            self::notice('seo.state.readonly');
        } elseif ($state === 'empty') {
            self::notice('seo.state.empty');
        } elseif ($state === 'error') {
            self::error_notice($reason, $phase);
        } elseif ($state === 'conflict') {
            if (!$physical_exists) {
                self::error_notice($reason, $phase);
            }
        } elseif ($status === 'rolled_back') {
            self::notice('seo.state.rolled_back');
        } elseif ($status === 'saved') {
            self::notice('seo.state.success');
        }
        if ($physical_exists) {
            echo '<p class="runevel-state" role="alert">'
                . esc_html(Runevel_Copy::text('seo.indexing.physical_robots'))
                . ' <code>' . esc_html($physical) . '</code></p>';
        }
        if ($can_manage && !$conflict && (string) get_option('permalink_structure') === '') {
            echo '<p class="runevel-state" role="status">'
                . esc_html(Runevel_Copy::text('seo.indexing.plain_permalinks')) . ' <a href="' . esc_url(home_url('/robots.txt')) . '" target="_blank" rel="noopener">'
                . esc_html(home_url('/robots.txt')) . '</a></p>';
        }
        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" class="runevel-index-target">';
        echo '<input type="hidden" name="page" value="runevel"><input type="hidden" name="view" value="settings">';
        echo '<label for="runevel-index-scope-kind"><span data-runevel-copy="seo.scope.label">'
            . esc_html(Runevel_Copy::text('seo.scope.label'))
            . '</span> <select id="runevel-index-scope-kind" name="runevel_index_kind" data-runevel-scope-kind>';
        foreach (Runevel_Copy::map('seo_scope') as $choice => $copy_id) {
            echo '<option value="' . esc_attr($choice) . '" data-runevel-copy="' . esc_attr($copy_id)
                . '"' . selected($kind, $choice, false) . '>' . esc_html(Runevel_Copy::text($copy_id)) . '</option>';
        }
        echo '</select></label> ';
        Runevel_SEO_Metadata_UI::scope_identifier('runevel-index-scope', 'runevel_index_id', $kind, $id);
        echo '<button class="button" type="submit" data-runevel-copy="seo.scope.open">'
            . esc_html(Runevel_Copy::text('seo.scope.open')) . '</button></form>';
        if (is_array($record)) {
            self::policy_form($kind, $id, $record, $can_manage);
        }
        if (is_array($preview)) {
            self::policy_preview($preview);
        }
        if ($batch_id !== '' && $can_manage && $status === 'saved') {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php'))
                . '" data-runevel-indexing-form="rollback-policy">';
            echo '<input type="hidden" name="action" value="runevel_index_policy_rollback">';
            echo '<input type="hidden" name="batch_id" value="' . esc_attr($batch_id) . '">';
            echo '<input type="hidden" name="kind" value="' . esc_attr($kind) . '">';
            echo '<input type="hidden" name="id" value="' . esc_attr($id) . '">';
            wp_nonce_field('navira_index_policy_rollback', 'runevel_index_nonce');
            echo '<button class="button" type="submit" data-runevel-copy="seo.action.rollback">'
                . esc_html(Runevel_Copy::text('seo.action.rollback')) . '</button></form>';
        }
        self::robots_form(Runevel_SEO_Indexing::virtual_state(), $can_manage && !$conflict);
        if (is_array($robot_preview)) {
            self::robots_preview($robot_preview);
        }
        echo '<p data-runevel-copy="seo.field.crawl_scope">' . esc_html(Runevel_Copy::text('seo.field.crawl_scope')) . '</p>';
        echo '<p>' . esc_html(Runevel_Copy::text('seo.indexing.crawl_warning')) . '</p>';
        echo '</section>';
    }

    private static function policy_form(string $kind, string $id, array $record, bool $can_manage): void
    {
        $policy = is_array($record['payload']['indexing'] ?? null)
            ? $record['payload']['indexing'] : Runevel_SEO_Indexing::default_policy();
        echo '<div class="runevel-card"><h3 data-runevel-copy="seo.field.indexable">'
            . esc_html(Runevel_Copy::text('seo.field.indexable')) . '</h3>';
        echo '<p><span data-runevel-copy="seo.field.version">' . esc_html(Runevel_Copy::text('seo.field.version'))
            . '</span>: <code>' . esc_html((string) $record['version']) . '</code></p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-runevel-indexing-form="policy">';
        echo '<input type="hidden" name="action" value="runevel_index_policy_preview">';
        echo '<input type="hidden" name="kind" value="' . esc_attr($kind) . '">';
        echo '<input type="hidden" name="id" value="' . esc_attr($id) . '">';
        echo '<input type="hidden" name="expected_version" value="' . esc_attr((string) $record['version']) . '">';
        wp_nonce_field('navira_index_policy_preview', 'runevel_index_nonce');
        self::select('index', 'seo.field.indexable', (string) $policy['index'], array(
            'inherit' => 'seo.option.inherit', 'index' => 'seo.indexing.index',
            'noindex' => 'seo.indexing.noindex'),$can_manage);
        self::select('follow', 'seo.indexing.follow_label', (string) $policy['follow'], array(
            'inherit' => 'seo.option.inherit', 'follow' => 'seo.indexing.follow',
            'nofollow' => 'seo.indexing.nofollow'),$can_manage);
        self::number('max_snippet', 'seo.indexing.max_snippet',
            $policy['max_snippet'], $can_manage);
        self::select('max_image_preview', 'seo.indexing.max_image', (string) $policy['max_image_preview'], array(
            'inherit' => 'seo.option.inherit',
            'none' => 'seo.indexing.image_none',
            'standard' => 'seo.indexing.image_standard',
            'large' => 'seo.indexing.image_large'),$can_manage);
        self::number('max_video_preview', 'seo.indexing.max_video',
            $policy['max_video_preview'], $can_manage);
        self::select('canonical_mode', 'seo.field.canonical', (string) $policy['canonical_mode'], array(
            'inherit' => 'seo.option.inherit', 'self' => 'seo.indexing.canonical_self',
            'metadata' => 'seo.indexing.canonical_metadata',
            'none' => 'seo.indexing.canonical_none'),$can_manage);
        if ($can_manage) {
            echo '<button class="button button-primary" type="submit" data-runevel-copy="seo.action.preview">'
                . esc_html(Runevel_Copy::text('seo.action.preview')) . '</button>';
        }
        echo '</form></div>';
    }

    private static function select(string $name, string $copy_id, string $value, array $choices, bool $can_manage): void
    {
        $catalog_id = str_starts_with($copy_id, 'seo.') ? $copy_id : '';
        $label = $catalog_id !== '' ? Runevel_Copy::text($catalog_id) : $copy_id;
        echo '<label class="runevel-metadata-field"><span'
            . ($catalog_id !== '' ? ' data-runevel-copy="' . esc_attr($catalog_id) . '"' : '') . '>'
            . esc_html($label) . '</span><select name="policy[' . esc_attr($name) . ']"'
            . disabled(!$can_manage, true, false) . '>';
        foreach ($choices as $key => $labels) {
            echo '<option value="' . esc_attr($key) . '" data-runevel-copy="' . esc_attr($labels)
                . '"' . selected($value, $key, false) . '>'
                . esc_html(Runevel_Copy::text($labels)) . '</option>';
        }
        echo '</select></label>';
    }

    private static function number(string $name, string $copy_id, $value, bool $can_manage): void
    {
        $inherit = $value === 'inherit';
        $input_id = 'runevel-index-number-' . $name;
        echo '<div class="runevel-metadata-field" data-runevel-policy-number><label for="'
            . esc_attr($input_id) . '"><span data-runevel-copy="' . esc_attr($copy_id) . '">'
            . esc_html(Runevel_Copy::text($copy_id)) . '</span></label><label><input type="checkbox"'
            . ' name="policy_inherit[' . esc_attr($name) . ']" value="1" data-runevel-number-inherit'
            . checked($inherit, true, false) . disabled(!$can_manage, true, false) . '> '
            . '<span data-runevel-copy="seo.option.inherit">' . esc_html(Runevel_Copy::text('seo.option.inherit'))
            . '</span></label><input id="' . esc_attr($input_id) . '" type="number" min="-1" max="3600" step="1"'
            . ' name="policy[' . esc_attr($name) . ']" value="' . esc_attr($inherit ? '' : (string) $value) . '"'
            . disabled(!$can_manage, true, false) . '></div>';
    }

    private static function policy_preview(array $preview): void
    {
        $change = $preview['changes'][0] ?? null;
        if (!is_array($change)) {
            return;
        }
        echo '<div class="runevel-card" data-runevel-index-preview="policy"><h3 data-runevel-copy="seo.action.preview">'
            . esc_html(Runevel_Copy::text('seo.action.preview')) . '</h3>';
        echo '<p><code>' . esc_html($change['kind'] . ':' . $change['id']) . '</code></p>';
        foreach (array('before', 'after') as $side) {
            $copy = $side === 'before' ? 'seo.field.before' : 'seo.field.after';
            echo '<h4 data-runevel-copy="' . esc_attr($copy) . '">' . esc_html(Runevel_Copy::text($copy)) . '</h4><textarea class="runevel-literal-copy" readonly spellcheck="false" rows="10" aria-label="' . esc_attr(Runevel_Copy::text($copy)) . '">'
                . esc_textarea((string) wp_json_encode($change[$side]['indexing'] ?? Runevel_SEO_Indexing::default_policy(),
                    JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) . '</textarea>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-runevel-indexing-form="confirm-policy">';
        echo '<input type="hidden" name="action" value="runevel_index_policy_confirm">';
        echo '<input type="hidden" name="token" value="' . esc_attr($preview['token']) . '">';
        echo '<input type="hidden" name="kind" value="' . esc_attr($change['kind']) . '">';
        echo '<input type="hidden" name="id" value="' . esc_attr($change['id']) . '">';
        wp_nonce_field('navira_index_policy_confirm', 'runevel_index_nonce');
        echo '<button class="button button-primary" type="submit" data-runevel-copy="seo.action.approve">'
            . esc_html(Runevel_Copy::text('seo.action.approve')) . '</button></form></div>';
    }

    private static function robots_form(array $state, bool $can_manage): void
    {
        echo '<div class="runevel-card"><h3 data-runevel-copy="seo.field.robots">'
            . esc_html(Runevel_Copy::text('seo.field.robots')) . '</h3>';
        if ($can_manage) {
            echo '<p><span data-runevel-copy="seo.field.bot_token">'
                . esc_html(Runevel_Copy::text('seo.field.bot_token')) . '</span>: '
                . esc_html(Runevel_Copy::text('seo.indexing.user_agent_help')) . '</p>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-runevel-indexing-form="robots">';
        echo '<input type="hidden" name="action" value="runevel_virtual_robots_preview">';
        echo '<input type="hidden" name="expected_version" value="' . esc_attr((string) $state['version']) . '">';
        wp_nonce_field('navira_virtual_robots_preview', 'runevel_index_nonce');
        echo '<label class="runevel-metadata-field"><span>'
            . esc_html(Runevel_Copy::text('seo.indexing.virtual_mode')) . '</span><select name="mode"'
            . disabled(!$can_manage, true, false) . '>';
        foreach (array('observe' => 'seo.mode.observe',
            'append' => 'seo.indexing.append',
            'replace' => 'seo.indexing.replace') as $key => $labels) {
            echo '<option value="' . esc_attr($key) . '"' . selected($state['mode'], $key, false) . '>'
                . esc_html(Runevel_Copy::text($labels)) . '</option>';
        }
        echo '</select></label>';
        echo '<label class="runevel-metadata-field"><span>'
            . esc_html(Runevel_Copy::text('seo.indexing.robots_contents'))
            . '</span><textarea name="robots_text" rows="7" maxlength="16384"'
            . disabled(!$can_manage, true, false) . '>' . esc_textarea((string) $state['text']) . '</textarea></label>';
        echo '<label class="runevel-metadata-field"><span data-runevel-copy="seo.field.query_policy">'
            . esc_html(Runevel_Copy::text('seo.field.query_policy'))
            . '</span><textarea name="query_map" rows="3" maxlength="16384" placeholder="https://example.org/?sort=recent => https://example.org/"'
            . disabled(!$can_manage, true, false) . '>';
        foreach ($state['query_map'] as $source => $target) {
            echo esc_textarea($source . ' => ' . $target . "\n");
        }
        echo '</textarea></label>';
        if ($can_manage) { echo '<p>' . esc_html(Runevel_Copy::text('seo.indexing.query_help')) . '</p>'; }
        if ($can_manage) {
            echo '<button class="button button-primary" type="submit" data-runevel-copy="seo.action.preview">'
                . esc_html(Runevel_Copy::text('seo.action.preview')) . '</button>';
        }
        echo '</form></div>';
    }

    private static function robots_preview(array $preview): void
    {
        echo '<div class="runevel-card" data-runevel-index-preview="robots"><h3 data-runevel-copy="seo.action.preview">'
            . esc_html(Runevel_Copy::text('seo.action.preview')) . '</h3>';
        foreach (array('before', 'after') as $side) {
            $copy = $side === 'before' ? 'seo.field.before' : 'seo.field.after';
            echo '<h4 data-runevel-copy="' . esc_attr($copy) . '">' . esc_html(Runevel_Copy::text($copy)) . '</h4><textarea class="runevel-literal-copy" readonly spellcheck="false" rows="10" aria-label="' . esc_attr(Runevel_Copy::text($copy)) . '">'
                . esc_textarea((string) $preview['rendered_' . $side]) . '</textarea>';
            echo '<p data-runevel-copy="seo.field.query_policy">'
                . esc_html(Runevel_Copy::text('seo.field.query_policy')) . '</p><textarea class="runevel-literal-copy" readonly spellcheck="false" rows="10" aria-label="' . esc_attr(Runevel_Copy::text('seo.field.query_policy')) . '">'
                . esc_textarea((string) wp_json_encode($preview[$side]['query_map'],
                    JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_HEX_AMP)) . '</textarea>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-runevel-indexing-form="confirm-robots">';
        echo '<input type="hidden" name="action" value="runevel_virtual_robots_confirm">';
        echo '<input type="hidden" name="token" value="' . esc_attr($preview['token']) . '">';
        wp_nonce_field('navira_virtual_robots_confirm', 'runevel_index_nonce');
        echo '<button class="button button-primary" type="submit" data-runevel-copy="seo.action.approve">'
            . esc_html(Runevel_Copy::text('seo.action.approve')) . '</button></form></div>';
    }

    private static function notice(string $id): void
    {
        echo '<p class="runevel-state" data-runevel-copy="' . esc_attr($id) . '" role="status">'
            . esc_html(Runevel_Copy::text($id)) . '</p>';
    }

    private static function error_notice(string $reason, string $phase): void
    {
        $caption = Runevel_Copy::error_message($reason, $phase);
        echo '<p class="runevel-state" role="alert" data-runevel-copy="' . esc_attr($caption['message_id'])
            . '">' . esc_html($caption['message']) . '</p>';
    }

    private static function authorize_capability(): void
    {
        if (!current_user_can('runevel_manage_settings')) {
            Runevel_Site::send_protocol_header('Error-Code', 'navira_seo_indexing_forbidden');
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
        }
    }

    private static function redirect_result(WP_Error $error, string $kind = '', string $id = '', string $phase = 'preview'): void
    {
        $data = $error->get_error_data();
        $status = is_array($data) ? (int) ($data['status'] ?? 409) : 409;
        wp_safe_redirect(self::target_url($kind, $id, array(
            'runevel_index_status' => $status === 409 ? 'conflict' : 'error',
            'runevel_index_reason' => sanitize_key($error->get_error_code()),
            'runevel_index_phase' => $phase,
        )));
        exit;
    }

    private static function revision($value): ?int
    {
        if (!is_string($value) || strlen($value) > 19 || !ctype_digit($value)) { return null; }
        $parsed = filter_var(ltrim($value, '0') ?: '0', FILTER_VALIDATE_INT, array('options' => array('min_range' => 0)));
        return is_int($parsed) ? $parsed : null;
    }

    public static function preview_policy(): void
    {
        self::authorize_capability();
        check_admin_referer('navira_index_policy_preview', Runevel_Site::client_nonce_field('navira_index_nonce'));
        $submitted = $_POST;
        $kind = isset($submitted['kind']) && is_string($submitted['kind']) ? sanitize_key(wp_unslash($submitted['kind'])) : '';
        $id = isset($submitted['id']) && is_string($submitted['id']) ? sanitize_text_field(wp_unslash($submitted['id'])) : '';
        if (!is_array($submitted['policy'] ?? null)) {
            self::redirect_result(new WP_Error('navira_seo_indexing_input', '', array('status' => 400)), $kind, $id);
            return;
        }
        $raw = wp_unslash($submitted['policy']);
        $version = self::revision(isset($submitted['expected_version']) && is_string($submitted['expected_version'])
            ? wp_unslash($submitted['expected_version']) : null);
        $inherit = $submitted['policy_inherit'] ?? array();
        if ($version === null || !is_array($inherit) || array_diff(array_keys($inherit), array('max_snippet', 'max_video_preview'))
            || array_diff(array_keys($raw), array(
            'index', 'follow', 'max_snippet', 'max_image_preview', 'max_video_preview', 'canonical_mode')) !== array()) {
            self::redirect_result(new WP_Error('navira_seo_indexing_input', '', array('status' => 400)), $kind, $id);
        }
        foreach (array('max_snippet', 'max_video_preview') as $field) {
            if (isset($inherit[$field]) && $inherit[$field] !== '1') {
                self::redirect_result(new WP_Error('navira_seo_indexing_input', '', array('status' => 400)), $kind, $id);
            }
            if (($inherit[$field] ?? '') === '1') {
                $raw[$field] = 'inherit';
            }
            if (isset($raw[$field]) && !is_scalar($raw[$field])) {
                self::redirect_result(new WP_Error('navira_seo_indexing_input', '', array('status' => 400)), $kind, $id);
            }
            if (isset($raw[$field]) && $raw[$field] !== 'inherit') {
                $number = filter_var($raw[$field], FILTER_VALIDATE_INT, array('options' => array('min_range' => -1)));
                if ($number === false) {
                    self::redirect_result(new WP_Error('navira_seo_indexing_input', '', array('status' => 400)), $kind, $id);
                }
                $raw[$field] = $number;
            }
        }
        $preview = Runevel_SEO_Metadata::preview_batch(array(array(
            'kind' => $kind, 'id' => $id, 'expected_version' => $version,
            'fields' => array('indexing' => $raw),
        )));
        if (is_wp_error($preview)) {
            self::redirect_result($preview, $kind, $id);
        }
        wp_safe_redirect(self::target_url($kind, $id, array('runevel_index_token' => $preview['token'])));
        exit;
    }

    public static function confirm_policy(): void
    {
        self::authorize_capability();
        check_admin_referer('navira_index_policy_confirm', Runevel_Site::client_nonce_field('navira_index_nonce'));
        $token = isset($_POST['token']) && is_string($_POST['token']) ? sanitize_text_field(wp_unslash($_POST['token'])) : '';
        $kind = isset($_POST['kind']) && is_string($_POST['kind']) ? sanitize_key(wp_unslash($_POST['kind'])) : '';
        $id = isset($_POST['id']) && is_string($_POST['id']) ? sanitize_text_field(wp_unslash($_POST['id'])) : '';
        $result = Runevel_SEO_Metadata::confirm_batch($token);
        if (is_wp_error($result)) {
            self::redirect_result($result, $kind, $id, 'confirm');
        }
        wp_safe_redirect(self::target_url($kind, $id, array(
            'runevel_index_status' => 'saved', 'runevel_index_batch' => $result['batch_id'])));
        exit;
    }

    public static function rollback_policy(): void
    {
        self::authorize_capability();
        check_admin_referer('navira_index_policy_rollback', Runevel_Site::client_nonce_field('navira_index_nonce'));
        $batch_id = isset($_POST['batch_id']) && is_string($_POST['batch_id']) ? sanitize_text_field(wp_unslash($_POST['batch_id'])) : '';
        $kind = isset($_POST['kind']) && is_string($_POST['kind']) ? sanitize_key(wp_unslash($_POST['kind'])) : '';
        $id = isset($_POST['id']) && is_string($_POST['id']) ? sanitize_text_field(wp_unslash($_POST['id'])) : '';
        $result = Runevel_SEO_Metadata::rollback_batch($batch_id);
        if (is_wp_error($result)) {
            self::redirect_result($result, $kind, $id, 'rollback');
        }
        wp_safe_redirect(self::target_url($kind, $id, array('runevel_index_status' => 'rolled_back')));
        exit;
    }

    public static function preview_robots(): void
    {
        self::authorize_capability();
        check_admin_referer('navira_virtual_robots_preview', Runevel_Site::client_nonce_field('navira_index_nonce'));
        $submitted = $_POST;
        foreach (array('robots_text', 'query_map', 'expected_version') as $field) {
            if (isset($submitted[$field]) && !is_string($submitted[$field])) {
                self::redirect_result(new WP_Error('navira_seo_indexing_input', '', array('status' => 400)));
            }
        }
        $mode = isset($submitted['mode']) && is_string($submitted['mode']) ? sanitize_key(wp_unslash($submitted['mode'])) : '';
        $text = isset($submitted['robots_text']) ? (string) wp_unslash($submitted['robots_text']) : '';
        $map = isset($submitted['query_map']) ? (string) wp_unslash($submitted['query_map']) : '';
        $version = self::revision(isset($submitted['expected_version']) && is_string($submitted['expected_version'])
            ? wp_unslash($submitted['expected_version']) : null);
        if ($version === null) {
            self::redirect_result(new WP_Error('navira_seo_indexing_version', '', array('status' => 400)));
        }
        $preview = Runevel_SEO_Indexing::preview_virtual($mode, $text, $map, $version);
        if (is_wp_error($preview)) {
            self::redirect_result($preview);
        }
        wp_safe_redirect(self::target_url('', '', array('runevel_robots_token' => $preview['token'])));
        exit;
    }

    public static function confirm_robots(): void
    {
        self::authorize_capability();
        check_admin_referer('navira_virtual_robots_confirm', Runevel_Site::client_nonce_field('navira_index_nonce'));
        $token = isset($_POST['token']) && is_string($_POST['token']) ? sanitize_text_field(wp_unslash($_POST['token'])) : '';
        $result = Runevel_SEO_Indexing::confirm_virtual($token);
        if (is_wp_error($result)) {
            self::redirect_result($result, '', '', 'confirm');
        }
        wp_safe_redirect(self::target_url('', '', array('runevel_index_status' => 'saved')));
        exit;
    }
}
