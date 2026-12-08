<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Individual, explicit approval for each SEO output group. */
final class Runevel_SEO_Owner_UI
{
    private const LABELS = array(
        'title' => 'seo.field.title_template',
        'description' => 'seo.field.description_template',
        'canonical' => 'seo.field.canonical',
        'robots' => 'seo.field.robots',
        'social' => 'seo.field.social_title',
        'schema' => 'seo.section.structured_data',
        'sitemap' => 'seo.section.sitemaps',
        'breadcrumbs' => 'seo.section.navigation',
        'redirects' => 'seo.section.redirects',
    );

    public static function register(): void
    {
        Runevel_Site::register_client_action('admin_post_runevel_seo_owner_preview', array(__CLASS__, 'handle_preview'));
        Runevel_Site::register_client_action('admin_post_runevel_seo_owner_confirm', array(__CLASS__, 'handle_confirm'));
    }

    public static function render(): void
    {
        if (!current_user_can('runevel_read') && !current_user_can('manage_options')) {
            return;
        }
        $map = Runevel_SEO_Owner::view();
        $can_manage = current_user_can('runevel_manage_settings');
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $status = (Runevel_Site::client_query('navira_seo_owner_status') !== null) ? sanitize_key(wp_unslash(Runevel_Site::client_query('navira_seo_owner_status'))) : '';
        $preview = null;
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ if (!is_wp_error($map) && $can_manage && (Runevel_Site::client_query('navira_seo_owner_token') !== null)) {
            /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $token = sanitize_text_field(wp_unslash(Runevel_Site::client_query('navira_seo_owner_token')));
            $preview = Runevel_SEO_Owner::pending_preview($token);
        }
        $state = is_wp_error($map) || is_wp_error($preview) ? 'conflict'
            : (!$can_manage ? 'readonly' : ($status === 'saved' ? 'success'
                : ((int) $map['version'] === 0 ? 'empty' : 'success')));
        echo '<section class="runevel-section" id="runevel-seo-owner" data-runevel-section="seo-owner" data-runevel-state="' . esc_attr($state) . '">';
        echo '<h2 data-runevel-copy="seo.section.ownership">' . esc_html(Runevel_Copy::text('seo.section.ownership')) . '</h2>';
        if ($can_manage) { echo '<p data-runevel-copy="seo.help.ownership">' . esc_html(Runevel_Copy::text('seo.help.ownership')) . '</p>'; }
        echo '<p class="runevel-state" data-runevel-slot="loading" data-runevel-copy="seo.state.loading" role="status" hidden>'
            . esc_html(Runevel_Copy::text('seo.state.loading')) . '</p>';
        echo '<p class="runevel-state" data-runevel-slot="action-status" role="alert" hidden></p>';
        if (is_wp_error($map)) {
            self::notice($map->get_error_code() === 'navira_seo_owner_read' ? 'error.read_unavailable' : 'seo.state.conflict', $map->get_error_code());
            echo '</section>';
            return;
        }
        if (!$can_manage) {
            self::notice('seo.state.readonly');
        } elseif ($state === 'empty') {
            self::notice('seo.state.empty');
        }
        if ($status === 'saved' && $state === 'success') {
            self::notice('seo.state.success');
        }
        echo '<div class="runevel-table-wrap"><table class="widefat striped runevel-owner-table"><thead><tr>';
        echo '<th data-runevel-copy="seo.field.output">' . esc_html(Runevel_Copy::text('seo.field.output')) . '</th>';
        echo '<th data-runevel-copy="seo.field.owner">' . esc_html(Runevel_Copy::text('seo.field.owner')) . '</th>';
        echo '<th data-runevel-copy="seo.field.operation">' . esc_html(Runevel_Copy::text('seo.field.operation')) . '</th>';
        echo '</tr></thead><tbody>';
        foreach (Runevel_SEO_Owner::GROUPS as $group) {
            $entry = $map['groups'][$group];
            $mode = $entry['mode'];
            $configured_mode = $entry['configured_mode'] ?? $mode;
            $mode_id = $configured_mode !== $mode ? 'seo.state.conflict'
                : ($mode === 'active' ? 'seo.mode.manage' : 'seo.mode.observe');
            $target = $configured_mode === 'active' ? 'observe' : 'active';
            $action_id = $configured_mode === 'active' ? 'seo.action.rollback' : 'seo.action.preview';
            $label_id = self::LABELS[$group];
            echo '<tr data-runevel-owner-group="' . esc_attr($group) . '"><th scope="row" data-runevel-copy="' . esc_attr($label_id) . '">'
                . esc_html(Runevel_Copy::text($label_id)) . '</th><td data-runevel-copy="' . esc_attr($mode_id) . '">'
                . esc_html(Runevel_Copy::text($mode_id)) . '</td><td>';
            if ($can_manage) {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
                echo '<input type="hidden" name="action" value="runevel_seo_owner_preview">';
                echo '<input type="hidden" name="group" value="' . esc_attr($group) . '">';
                echo '<input type="hidden" name="target_mode" value="' . esc_attr($target) . '">';
                wp_nonce_field('navira_seo_owner_preview', 'runevel_seo_owner_nonce');
                echo '<button class="button button-secondary" type="submit" data-runevel-copy="' . esc_attr($action_id) . '">'
                    . esc_html(Runevel_Copy::text($action_id)) . '</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
        if ($preview !== null) {
            if (is_wp_error($preview)) {
                self::notice('seo.state.conflict', $preview->get_error_code());
            } else {
                self::render_preview($preview);
            }
        }
        echo '</section>';
    }

    public static function handle_preview(): void
    {
        self::authorize_capability();
        check_admin_referer('navira_seo_owner_preview', Runevel_Site::client_nonce_field('navira_seo_owner_nonce'));
        $group = isset($_POST['group']) ? sanitize_key(wp_unslash($_POST['group'])) : '';
        $target = isset($_POST['target_mode']) ? sanitize_key(wp_unslash($_POST['target_mode'])) : '';
        $preview = Runevel_SEO_Owner::preview($group, $target);
        if (is_wp_error($preview)) {
            self::fail($preview);
        }
        wp_safe_redirect(add_query_arg(array(
            'page' => 'runevel', 'view' => 'settings',
            'runevel_seo_owner_token' => $preview['token'],
        ), admin_url('admin.php')) . '#runevel-seo-owner');
        exit;
    }

    public static function handle_confirm(): void
    {
        self::authorize_capability();
        check_admin_referer('navira_seo_owner_confirm', Runevel_Site::client_nonce_field('navira_seo_owner_nonce'));
        $token = isset($_POST['token']) ? sanitize_text_field(wp_unslash($_POST['token'])) : '';
        $result = Runevel_SEO_Owner::confirm($token);
        if (is_wp_error($result)) {
            self::fail($result);
        }
        wp_safe_redirect(add_query_arg(array(
            'page' => 'runevel', 'view' => 'settings',
            'runevel_seo_owner_status' => 'saved',
        ), admin_url('admin.php')) . '#runevel-seo-owner');
        exit;
    }

    private static function authorize_capability(): void
    {
        if (!current_user_can('runevel_manage_settings')) {
            Runevel_Site::send_protocol_header('Error-Code', 'navira_seo_owner_forbidden');
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
        }
    }

    private static function fail(WP_Error $error): void
    {
        $data = $error->get_error_data();
        $status = is_array($data) ? (int) ($data['status'] ?? 409) : 409;
        Runevel_Site::send_protocol_header('Error-Code', sanitize_key($error->get_error_code()));
        wp_die(esc_html($error->get_error_message()) . ' <code>' . esc_html($error->get_error_code()) . '</code>', '', array('response' => (int) $status));
    }

    private static function notice(string $message_id, string $code = ''): void
    {
        echo '<p class="runevel-state" data-runevel-slot="owner-status" data-runevel-copy="' . esc_attr($message_id) . '">'
            . esc_html(Runevel_Copy::text($message_id)) . '</p>';
        if ($code !== '') {
            echo '<details><summary data-runevel-copy="common.technical_details">'
                . esc_html(Runevel_Copy::text('common.technical_details')) . '</summary><code>'
                . esc_html($code) . '</code></details>';
        }
    }

    /** @param array<string,mixed> $preview */
    private static function render_preview(array $preview): void
    {
        $group = (string) $preview['group'];
        echo '<div class="runevel-card" data-runevel-owner-preview="' . esc_attr($group) . '">';
        echo '<h3 data-runevel-copy="seo.action.preview">' . esc_html(Runevel_Copy::text('seo.action.preview')) . '</h3>';
        echo '<dl class="runevel-preview">';
        echo '<div><dt data-runevel-copy="seo.field.output">' . esc_html(Runevel_Copy::text('seo.field.output')) . '</dt><dd data-runevel-copy="'
            . esc_attr(self::LABELS[$group]) . '">' . esc_html(Runevel_Copy::text(self::LABELS[$group])) . '</dd></div>';
        echo '<div><dt data-runevel-copy="seo.field.owner">' . esc_html(Runevel_Copy::text('seo.field.owner')) . '</dt><dd>'
            . esc_html(self::owner_label((string) $preview['current_owner'])) . '</dd></div>';
        echo '</dl>';
        echo '<details open><summary data-runevel-copy="common.technical_details">'
            . esc_html(Runevel_Copy::text('common.technical_details')) . '</summary>';
        echo '<ul>';
        foreach ($preview['outputs'] as $output) {
            echo '<li><code>' . esc_html(str_replace('&', '&amp;', (string) ((string) $output))) . '</code></li>';
        }
        echo '</ul></details>';
        echo '<div class="runevel-owner-diff">';
        foreach ($preview['diff']['before'] as $index => $before) {
            $after = $preview['diff']['after'][$index] ?? array('output' => array());
            echo '<div class="runevel-card"><p><code>' . esc_html(str_replace('&', '&amp;', (string) ((string) $before['url']))) . '</code></p>';
            echo '<h4 data-runevel-copy="seo.field.before">' . esc_html(Runevel_Copy::text('seo.field.before')) . '</h4><textarea class="runevel-literal-copy" readonly spellcheck="false" rows="10" aria-label="' . esc_attr(Runevel_Copy::text('seo.field.before')) . '">'
                . esc_textarea(implode("\n", (array) $before['output'])) . '</textarea>';
            echo '<h4 data-runevel-copy="seo.field.after">' . esc_html(Runevel_Copy::text('seo.field.after')) . '</h4><textarea class="runevel-literal-copy" readonly spellcheck="false" rows="10" aria-label="' . esc_attr(Runevel_Copy::text('seo.field.after')) . '">'
                . esc_textarea(implode("\n", (array) $after['output'])) . '</textarea></div>';
        }
        echo '</div>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="runevel_seo_owner_confirm">';
        echo '<input type="hidden" name="token" value="' . esc_attr((string) $preview['token']) . '">';
        wp_nonce_field('navira_seo_owner_confirm', 'runevel_seo_owner_nonce');
        $action_id = $preview['target_mode'] === 'observe' ? 'seo.action.rollback' : 'seo.action.approve';
        echo '<button class="button button-primary" type="submit" data-runevel-copy="' . esc_attr($action_id) . '">'
            . esc_html(Runevel_Copy::text($action_id)) . '</button></form></div>';
    }

    private static function owner_label(string $owner): string
    {
        if ($owner === 'navira') {
            return Runevel_Copy::text('common.brand');
        }
        if ($owner === 'wordpress_core') {
            return 'WordPress';
        }
        if ($owner === 'none') {
            return Runevel_Copy::text('common.none');
        }
        return Runevel_Copy::text('seo.error.ownership');
    }
}
