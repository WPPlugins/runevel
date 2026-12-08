<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Product-only human confirmation; secret input is never rendered back. */
final class Runevel_Integrations_UI
{
    public static function register(): void
    {
        Runevel_Site::register_client_action('admin_post_runevel_integrations', array(__CLASS__, 'handle'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'assets'));
    }
    public static function assets(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only local admin asset selection using closed literal page/view values; no state-changing request is processed here.
        if (isset($_GET['page'], $_GET['view']) && in_array($_GET['page'], array('runevel', 'navira'), true) && $_GET['view'] === 'settings') {
            wp_enqueue_style('runevel-integrations', RUNEVEL_URL . 'assets/runevel-integrations.css', array(), RUNEVEL_VERSION);
            wp_enqueue_script('runevel-integrations', RUNEVEL_URL . 'assets/runevel-integrations.js', array(), RUNEVEL_VERSION, true);
        }
    }
    private static function caption(string $key, array $params = array()): string
    {
        return '<span data-runevel-copy="' . esc_attr($key) . '">' . esc_html(Runevel_Copy::text($key, $params)) . '</span>';
    }
    private static function attrs(string $key, string $slot): string
    {
        return ' data-runevel-slot="' . esc_attr($slot) . '" data-runevel-copy-aria-label="' . esc_attr($key)
            . '" aria-label="' . esc_attr(Runevel_Copy::text($key)) . '"';
    }
    private static function field_error(string $field): WP_Error
    {
        return new WP_Error('navira_integration_field', Runevel_Copy::text('seo.reason.field', array('field' => Runevel_Copy::text($field))),
            array('status' => 400, 'message_key' => 'seo.reason.field', 'field_key' => $field));
    }
    private static function hidden(string $name, $value): void { echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr((string)$value) . '">'; }
    private static function start(string $command): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="runevel-integrations-form">';
        self::hidden('action', 'runevel_integrations'); self::hidden('command', $command); self::hidden('blog_id', get_current_blog_id());
        wp_nonce_field('navira_integrations_' . $command);
    }
    private static function finish(string $key): void
    {
        $slot = in_array($key, array('seo.integrations.check', 'seo.integrations.revoke'), true) ? substr($key, strlen('seo.integrations.')) : '';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
        echo '<button class="button button-primary" type="submit"' . ($slot !== '' ? self::attrs($key, $slot) : '') . '>'
            . ($slot !== '' ? '<span data-runevel-slot="' . esc_attr((string) $slot) . '-action">' : '') . wp_kses_post(self::caption($key)) . ($slot !== '' ? '</span>' : '')
            . '</button><p hidden role="status" data-runevel-slot="loading-status">'
            . wp_kses_post(self::caption('common.loading')) . '</p></form>';
    }
    private static function status(string $key, string $field = ''): void
    {
        $slots = array('seo.state.empty' => 'empty-status', 'seo.state.readonly' => 'readonly-status',
            'error.read_unavailable' => 'load-error-status', 'seo.reason.field' => 'validation-error-status');
        $suffix = str_starts_with($key, 'seo.integrations.') ? substr($key, strlen('seo.integrations.')) : '';
        $error = in_array($suffix, array('forbidden', 'conflict', 'csrf', 'mcp_write'), true) || isset($slots[$key]) && in_array($key, array('error.read_unavailable', 'seo.reason.field'), true);
        $slot = $slots[$key] ?? ($suffix !== '' ? $suffix . ($error ? '-error' : '-status') : str_replace('.', '-', $key) . '-status');
        $params = $key === 'seo.reason.field' ? array('field' => Runevel_Copy::text($field)) : array();
        echo '<p role="' . ($error ? 'alert' : 'status') . '" data-runevel-slot="' . esc_attr($slot) . '">' . wp_kses_post(self::caption($key, $params)) . '</p>';
    }
    public static function render(): void
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
        echo '<section id="runevel-integrations" data-runevel-section="integrations" class="runevel-integrations"><h3 id="integrations"' . self::attrs('seo.integrations.scope', 'scope') . '><span data-runevel-slot="scope-field">' . wp_kses_post(self::caption('seo.integrations.scope')) . '</span></h3>';
        if (current_user_can('runevel_manage_settings')) { echo '<p data-runevel-slot="token_help-help">' . wp_kses_post(self::caption('seo.integrations.token_help')) . '</p>'; }
        if (current_user_can('runevel_manage_settings') && current_user_can('runevel_apply')) { echo '<p data-runevel-slot="mcp_help-help">' . wp_kses_post(self::caption('seo.integrations.mcp_help')) . '</p>'; }
        self::status('seo.integrations.mcp_write');
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
        echo '<dl><div><dt data-runevel-slot="seo-field-endpoint-field">' . wp_kses_post(self::caption('seo.field.endpoint')) . '</dt><dd' . self::attrs('seo.field.endpoint', 'seo-field-endpoint') . '><code>' . esc_html(rest_url('runevel/v1')) . '</code></dd></div>';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
        echo '<div><dt data-runevel-slot="seo-field-token_site-field">' . wp_kses_post(self::caption('seo.field.token_site')) . '</dt><dd' . self::attrs('seo.field.token_site', 'seo-field-token_site') . '>' . esc_html(home_url('/')) . '</dd></div></dl>';
        $read_error_reported = false;
        $flash_key = 'navira_rest_flash_' . get_current_blog_id() . '_' . get_current_user_id(); $flash = Runevel_Client_Options::get_transient($flash_key);
        if (is_array($flash) && in_array($flash['key'] ?? '', array('common.saved', 'success.approved', 'error.read_unavailable', 'seo.reason.field', 'seo.integrations.connected', 'seo.integrations.revoked', 'seo.integrations.forbidden', 'seo.integrations.conflict', 'seo.integrations.csrf'), true)) {
            $field = in_array($flash['field'] ?? '', array('seo.integrations.token_name', 'seo.field.key', 'seo.field.permissions'), true) ? $flash['field'] : '';
            self::status($flash['key'] === 'seo.reason.field' && $field === '' ? 'seo.integrations.forbidden' : $flash['key'], $field); $read_error_reported = $flash['key'] === 'error.read_unavailable'; Runevel_Client_Options::delete_transient($flash_key);
        }
        if (!current_user_can('runevel_manage_settings')) {
            self::status('seo.state.readonly'); echo '</section>'; return;
        }
        $rows = Runevel_Integrations_REST::token_rows();
        $plans = current_user_can('runevel_apply') ? Runevel_Integrations_REST::plan_rows() : array();
        if (is_wp_error($rows) || is_wp_error($plans)) {
            if (!$read_error_reported) { self::status('error.read_unavailable'); }
            echo '</section>'; return;
        }
        if (!$rows) { self::status('seo.state.empty'); self::status('seo.integrations.not_configured'); }
        self::start('issue');
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
        echo '<label><span data-runevel-slot="token_name-field">' . wp_kses_post(self::caption('seo.integrations.token_name')) . '</span><input name="name" type="text" maxlength="120" required' . self::attrs('seo.integrations.token_name', 'token_name') . '></label>';
        echo '<label>' . wp_kses_post(self::caption('seo.field.key')) . '<input name="secret" type="password" autocomplete="new-password" minlength="32" maxlength="256" pattern="[A-Za-z0-9_-]{32,256}" required></label>';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
        echo '<fieldset' . self::attrs('seo.field.permissions', 'seo-field-permissions') . '><legend data-runevel-slot="seo-field-permissions-field">' . wp_kses_post(self::caption('seo.field.permissions')) . '</legend>';
        foreach (array('read', 'preview', 'write') as $scope) {
            echo '<label class="runevel-integration-choice" data-runevel-slot="' . esc_attr((string) $scope) . '-option"><input name="scopes[]" type="checkbox" value="' . esc_attr((string) $scope) . '"' . ($scope === 'read' ? ' checked' : '') . '>' . wp_kses_post(self::caption('seo.integrations.' . $scope)) . '</label>';
        } echo '</fieldset>'; self::finish('action.save');
        foreach ($rows as $row) {
            echo '<article class="runevel-integration-key" data-integration-token="' . esc_attr($row['id']) . '"><h4>' . esc_html($row['name']) . '</h4>';
            self::status($row['revoked'] ? 'seo.integrations.revoked' : 'common.saved');
            echo '<p>' . wp_kses_post(self::caption('seo.field.permissions')) . ': ';
            echo wp_kses_post(implode(', ', array_map(static fn($scope) => wp_kses_post(self::caption('seo.integrations.' . $scope)), $row['scopes']))); echo '</p>';
            if (!$row['revoked']) {
                self::start('check'); self::hidden('id', $row['id']);
                echo '<label>' . wp_kses_post(self::caption('seo.field.key')) . '<input name="secret" type="password" autocomplete="off" minlength="32" maxlength="256" required></label>';
                self::finish('seo.integrations.check');
                self::start('revoke'); self::hidden('id', $row['id']);
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
                echo '<label class="runevel-integration-choice"><input type="checkbox" name="reviewed" value="1" required' . self::attrs('seo.integrations.revoke_confirm', 'revoke_confirm') . '><span data-runevel-slot="revoke_confirm-checkbox">' . wp_kses_post(self::caption('seo.integrations.revoke_confirm')) . '</span></label>';
                self::finish('seo.integrations.revoke');
            } echo '</article>';
        }
        if (current_user_can('runevel_apply')) { foreach ($plans as $plan) {
            echo '<article class="runevel-integration-plan" data-integration-plan="' . esc_attr($plan['id']) . '"><h4>' . wp_kses_post(self::caption('seo.integrations.preview')) . '</h4>';
            $state_key = array('preview' => 'decision.proposed', 'approved' => 'decision.approved',
                'applied' => 'decision.applied', 'rolled_back' => 'decision.rolled_back')[$plan['state']] ?? 'status.unknown';
            echo '<dl><div><dt>' . wp_kses_post(self::caption('field.status')) . '</dt><dd>' . wp_kses_post(self::caption($state_key)) . '</dd></div></dl>';
            if ($plan['state'] === 'approved') { self::status('success.approved'); }
            foreach ($plan['preview']['changes'] as $change) {
                echo '<dl><div><dt>' . wp_kses_post(self::caption('field.object')) . '</dt><dd>' . esc_html($change['kind'] . ':' . $change['id']) . '</dd></div></dl>';
                foreach (array('before_render' => 'seo.field.before', 'after_render' => 'seo.field.after') as $field => $key) {
                    echo '<details open><summary>' . wp_kses_post(self::caption($key)) . '</summary><dl>';
                    $labels = array('title' => 'seo.metadata.final_title', 'description' => 'seo.metadata.final_description',
                        'canonical' => 'seo.metadata.final_canonical', 'social_title' => 'seo.metadata.final_social_title',
                        'social_description' => 'seo.metadata.final_social_description', 'social_image_url' => 'seo.metadata.final_social_image',
                        'social_image_alt' => 'seo.metadata.final_alt', 'social_image_id' => 'seo.metadata.local_image_id', 'watermark_enabled' => 'seo.metadata.watermark');
                    foreach ($labels as $name => $label) {
                        $value = $change[$field][$name] ?? '';
                        if (is_bool($value)) { $value = Runevel_Copy::text($value ? 'common.yes' : 'common.no'); }
                        echo '<div><dt>' . wp_kses_post(self::caption($label)) . '</dt><dd>' . esc_html(str_replace('&', '&amp;', (string) ((string)$value === '' ? '-' : (string)$value))) . '</dd></div>';
                    }
                    if (($change[$field]['canonical_external_warning'] ?? '') !== '') { echo '<p role="alert">' . esc_html(str_replace('&', '&amp;', (string) ($change[$field]['canonical_external_warning']))) . '</p>'; }
                    echo '</dl></details>';
                }
            }
            $operation = array('preview' => 'approve', 'approved' => 'apply', 'applied' => 'rollback')[$plan['state']] ?? null;
            if ($operation !== null) {
                self::start($operation); self::hidden('id', $plan['id']); self::hidden('revision', $plan['revision']);
                if ($operation === 'approve') {
                    echo '<label class="runevel-integration-choice"><input type="checkbox" name="reviewed" value="1" required>' . wp_kses_post(self::caption('action.confirm')) . '</label>';
                }
                self::finish(array('approve' => 'action.confirm', 'apply' => 'action.apply', 'rollback' => 'action.rollback')[$operation]);
            } echo '</article>';
        } }
        echo '</section>';
    }
    public static function handle(): void
    {
        if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
            wp_die(esc_html(Runevel_Copy::text('seo.integrations.forbidden')), '', array('response' => 405));
        }
        $command = self::post_string('command', 8);
        if (!in_array($command, array('issue', 'revoke', 'check', 'approve', 'apply', 'rollback'), true)
            || self::post_string('blog_id', 20) !== (string) get_current_blog_id()
            || !current_user_can('runevel_manage_settings')) {
            wp_die(esc_html(Runevel_Copy::text('seo.integrations.forbidden')), '', array('response' => 403));
        }
        $nonce = isset($_POST['_wpnonce']) && is_string($_POST['_wpnonce'])
            ? sanitize_text_field(wp_unslash($_POST['_wpnonce'])) : '';
        if (!wp_verify_nonce($nonce, 'navira_integrations_' . $command)) {
            wp_die(esc_html(Runevel_Copy::text('seo.integrations.csrf')), '', array('response' => 403));
        }
        $id = self::post_string('id', 32);
        $valid_id = preg_match('/^[a-f0-9]{32}$/D', $id) === 1;
        $reviewed = self::post_string('reviewed', 1);
        $confirmed = $reviewed === '1';
        $result = Runevel_Integrations_REST::error('forbidden');
        if ($command === 'issue') {
            $name = sanitize_text_field(self::post_string('name', 512));
            $secret = self::post_string('secret', 256);
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strict list shape and closed permission values are checked below.
            $scopes = is_array($_POST['scopes'] ?? null) && count($_POST['scopes']) <= 3 ? wp_unslash($_POST['scopes']) : array();
            if (strlen($name) < 1 || strlen($name) > 120) { $result = self::field_error('seo.integrations.token_name'); }
            elseif (preg_match('/^[A-Za-z0-9_-]{32,256}$/D', $secret) !== 1) { $result = self::field_error('seo.field.key'); }
            elseif (!$scopes || !array_is_list($scopes) || array_filter($scopes, 'is_string') !== $scopes || array_diff($scopes, array('read', 'preview', 'write')) || count(array_unique($scopes)) !== count($scopes)) { $result = self::field_error('seo.field.permissions'); }
            else { $result = Runevel_Integrations_REST::issue($name, $secret, $scopes); }
        } elseif ($command === 'revoke') {
            if ($confirmed && $valid_id) { $result = Runevel_Integrations_REST::revoke($id); }
        } elseif ($command === 'check') {
            $secret = self::post_string('secret', 256);
            if (preg_match('/^[A-Za-z0-9_-]{32,256}$/D', $secret) !== 1) { $result = self::field_error('seo.field.key'); }
            elseif ($valid_id) {
                try {
                    $record = Runevel_Client_Options::read_record(Runevel_Integrations_REST::TOKENS, array());
                    if (!is_array($record['value'])) { throw new RuntimeException('integration_store_read'); }
                    $token = $record['value'][hash('sha256', $secret)] ?? null;
                    $rows = Runevel_Integrations_REST::token_rows();
                    if (is_wp_error($rows)) { $result = $rows; }
                    else { foreach ($rows as $row) {
                        if ($row['id'] === $id && !$row['revoked'] && is_array($token) && ($token['id'] ?? '') === $row['id']) {
                            $request = new WP_REST_Request('GET', '/runevel/v1/entities');
                            $request->set_query_params(array('blog_id' => get_current_blog_id())); $request->set_header('Authorization', 'Bearer ' . $secret);
                            $response = rest_do_request($request); $result = $response->is_error() ? $response->as_error() : $response->get_data(); break;
                        }
                    } }
                } catch (Throwable $error) { $result = Runevel_Integrations_REST::error('unavailable', 503); }
            }
        } else {
            $revision = self::post_string('revision', 9);
            if ($valid_id && preg_match('/^[1-9][0-9]{0,8}$/D', $revision)
                && ($command !== 'approve' || $confirmed) && (!isset($_POST['reviewed']) || $confirmed)) {
                $request = new WP_REST_Request('POST', '/runevel/v1/plans/' . $id . '/' . $command);
                $request->set_header('Content-Type', 'application/json'); $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
                $request->set_body(wp_json_encode(array('blog_id' => get_current_blog_id(), 'revision' => (int) $revision, 'reviewed' => $confirmed)));
                $response = rest_do_request($request); $result = $response->is_error() ? $response->as_error() : $response->get_data();
            }
        }
        $field = ''; $status = $command === 'check' ? 'seo.integrations.connected' : ($command === 'approve' ? 'success.approved' : 'common.saved'); if (is_wp_error($result)) {
            $data = $result->get_error_data(); $http_status = $data['status'] ?? 0;
            if (in_array($http_status, array(401, 403), true)) {
                wp_die(esc_html(Runevel_Copy::text('seo.integrations.forbidden')), '', array('response' => (int) $http_status));
            }
            $status = $http_status >= 500 ? 'error.read_unavailable'
                : ($http_status === 409 ? 'seo.integrations.conflict' : 'seo.integrations.forbidden');
            if ($result->get_error_code() === 'navira_integration_field') { $status = 'seo.reason.field'; $field = $data['field_key']; }
        } elseif ($command === 'revoke') { $status = 'seo.integrations.revoked'; }
        Runevel_Client_Options::set_transient('navira_rest_flash_' . get_current_blog_id() . '_' . get_current_user_id(), array('key' => $status, 'field' => $field), 5 * MINUTE_IN_SECONDS);
        wp_safe_redirect(add_query_arg(array('page' => 'runevel', 'view' => 'settings'), admin_url('admin.php')) . '#integrations'); exit;
    }

    private static function post_string(string $key, int $maximum): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The closed command and site selectors have no side effects. The remaining fields are parsed after nonce verification.
        $value = is_string($_POST[$key] ?? null) ? wp_unslash($_POST[$key]) : '';
        return strlen($value) <= $maximum && preg_match('//u', $value) === 1 ? $value : '';
    }
}
