<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Native, progressively enhanced bulk editing; preview never implies apply. */
final class Runevel_Media_UI
{
    private const ACTIONS = array('preview', 'approve', 'apply', 'rollback', 'cancel');
    private const PREFIX = 'navira_media_ui_';

    public static function register(): void
    {
        foreach (self::ACTIONS as $action) { Runevel_Site::register_client_action('admin_post_runevel_media_' . $action, array(__CLASS__, 'handle')); }
        add_action('admin_enqueue_scripts', array(__CLASS__, 'assets'));
    }

    public static function assets(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only local admin asset selection using closed literal page/view values; no state-changing request is processed here.
        if (isset($_GET['page'], $_GET['view']) && in_array($_GET['page'], array('runevel', 'navira'), true) && $_GET['view'] === 'pages') {
            wp_enqueue_script('runevel-media-editor', RUNEVEL_URL . 'assets/runevel-media-editor.js', array(), RUNEVEL_VERSION, true);
            if (current_user_can('upload_files') && current_user_can('runevel_manage_settings')) { wp_enqueue_media(); }
        }
    }

    private static function caption(string $id): string
    {
        return '<span data-runevel-copy="' . esc_attr($id) . '">' . esc_html(Runevel_Copy::text($id)) . '</span>';
    }
    private static function scalar(array $input, string $key): string { return isset($input[$key]) && is_string($input[$key]) ? $input[$key] : ''; }
    private static function integer($value): ?int
    {
        if (!is_string($value) || strlen($value) > strlen((string) PHP_INT_MAX)
            || preg_match('/^(?:0|[1-9][0-9]*)$/D', $value) !== 1) { return null; }
        $number = (int) $value;
        return (string) $number === $value ? $number : null;
    }
    private static function target(array $extra = array()): string
    {
        return add_query_arg(array_merge(array('page' => 'runevel', 'view' => 'pages', 'runevel_media_open' => '1'), $extra), admin_url('admin.php')) . '#media';
    }
    private static function redirect(array $extra): void { wp_safe_redirect(self::target($extra)); exit; }

    private static function notice(string $phase, ?WP_Error $error = null): string
    {
        $token = bin2hex(random_bytes(24)); $record = Runevel_Media_Store::read();
        $value = array('actor' => get_current_user_id(), 'blog' => get_current_blog_id(), 'origin' => Runevel_Redirect_Model::origin(),
            'phase' => $phase, 'record_sha256' => is_wp_error($record) ? null : hash('sha256', $record['_raw'] ?? ''),
            'error' => $error ? $error->get_error_code() : null);
        if (!Runevel_Client_Options::set_transient(self::PREFIX . $token, $value, 600)) { wp_die(esc_html(Runevel_Copy::text('error.apply_unconfirmed')), '', array('response' => 503)); }
        return $token;
    }

    private static function input(array $post)
    {
        if (!is_array($post['rows'] ?? null) || count($post['rows']) > Runevel_Media_Model::MAX_BATCH) { return Runevel_Media_Model::error('input'); }
        $requests = array();
        foreach ($post['rows'] as $id => $row) {
            if (!is_array($row)) { return Runevel_Media_Model::error('input'); }
            foreach (array('selected', 'version', 'verified') as $field) {
                if (array_key_exists($field, $row) && !is_string($row[$field])) { return Runevel_Media_Model::error('input'); }
            }
            if (self::scalar($row, 'selected') !== '1') { continue; }
            $image_id = self::integer((string) $id); if ($image_id === null || $image_id < 1) { return Runevel_Media_Model::error('attachment'); }
            $image = Runevel_Media_Model::image($image_id); if (is_wp_error($image)) { return $image; }
            $fields = array();
            foreach (Runevel_Media_Model::FIELDS as $field) {
                if (!isset($row[$field]) || !is_string($row[$field])) { return Runevel_Media_Model::error($field); }
                if ($row[$field] !== $image[$field] || ($field === 'alt' && !$image['alt_present'])) { $fields[$field] = $row[$field]; }
            }
            $request = array('attachment_id' => $image_id, 'version' => self::scalar($row, 'version'), 'fields' => $fields,
                'source' => array('kind' => 'editor', 'verified' => self::scalar($row, 'verified') === '1'), 'occurrences' => array());
            if (isset($row['occurrences']) && !is_array($row['occurrences'])) { return Runevel_Media_Model::error('occurrence'); }
            foreach (($row['occurrences'] ?? array()) as $occurrence) {
                if (!is_array($occurrence)) { return Runevel_Media_Model::error('occurrence'); }
                foreach (array('selected', 'post_id', 'index', 'version', 'alt', 'title', 'decorative') as $field) {
                    if (array_key_exists($field, $occurrence) && !is_string($occurrence[$field])) { return Runevel_Media_Model::error('occurrence'); }
                }
                if (self::scalar($occurrence, 'selected') !== '1') { continue; }
                $post_id = self::integer(self::scalar($occurrence, 'post_id')); $index = self::integer(self::scalar($occurrence, 'index'));
                if ($post_id === null || $index === null) { return Runevel_Media_Model::error('occurrence'); }
                $request['occurrences'][] = array('post_id' => $post_id, 'index' => $index, 'version' => self::scalar($occurrence, 'version'),
                    'fields' => array('alt' => self::scalar($occurrence, 'alt'), 'title' => self::scalar($occurrence, 'title')),
                    'decorative' => self::scalar($occurrence, 'decorative') === '1');
            }
            $requests[] = $request;
        }
        return $requests;
    }

    public static function handle(): void
    {
        $post = wp_unslash($_POST); $action = self::scalar($post, 'action');
        $action = Runevel_Site::legacy_client_action($action);
        $name = str_starts_with($action, 'navira_media_') ? substr($action, 13) : '';
        if (!in_array($name, self::ACTIONS, true) || !current_user_can('runevel_manage_settings') || !current_user_can('upload_files')) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
        }
        $raw_nonce = Runevel_Site::client_field($post, 'navira_media_nonce');
        if (!wp_verify_nonce(sanitize_text_field(is_string($raw_nonce) ? $raw_nonce : ''), $action)) {
            wp_die(esc_html(Runevel_Copy::text('error.nonce')), '', array('response' => 403));
        }
        $version = self::integer(self::scalar($post, 'expected_version')); $token = self::scalar($post, 'token');
        if ($version === null) { $result = Runevel_Media_Model::error('version', 409); }
        elseif ($name === 'preview') {
            $requests = self::input($post); $result = is_wp_error($requests) ? $requests : Runevel_Media_Store::preview($version, $requests);
        } elseif ($name === 'rollback') { $result = Runevel_Media_Store::rollback($version, self::scalar($post, 'batch_id'), self::scalar($post, 'approved') === '1'); }
        else {
            $record = Runevel_Media_Store::read();
            if (is_wp_error($record) || $record['version'] !== $version) { $result = Runevel_Media_Model::error('version', 409); }
            elseif ($name === 'approve') { $result = Runevel_Media_Store::approve($token, self::scalar($post, 'approved') === '1'); }
            elseif ($name === 'apply') { $result = Runevel_Media_Store::confirm($token); }
            else { $result = Runevel_Media_Store::cancel($token); }
        }
        if (is_wp_error($result) && ($name !== 'preview'
            || in_array((int) ($result->get_error_data()['status'] ?? 0), array(401, 403), true))) {
            Runevel_Site::reject_request($result);
            return;
        }
        if (is_wp_error($result)) { self::redirect(array('runevel_media_ui' => self::notice($name, $result))); }
        if ($name === 'preview' || $name === 'approve') {
            self::redirect(array('runevel_media_token' => $name === 'preview' ? $result['token'] : $token));
        }
        self::redirect(array('runevel_media_ui' => self::notice($name)));
    }

    private static function form(string $action, int $version, string $token = ''): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="runevel_media_' . esc_attr($action) . '">';
        echo '<input type="hidden" name="expected_version" value="' . esc_attr((string) $version) . '">';
        if ($token !== '') { echo '<input type="hidden" name="token" value="' . esc_attr($token) . '">'; }
        wp_nonce_field('navira_media_' . $action, 'runevel_media_nonce');
    }

    private static function button(string $key): void
    {
        $id = 'seo.action.' . $key; $slot = 'seo-action-' . $key;
        echo '<div data-runevel-slot="' . esc_attr($slot . '-action') . '"><button class="button button-primary" type="submit"'
            . ' data-runevel-slot="' . esc_attr($slot) . '" data-runevel-copy-aria-label="' . esc_attr($id) . '" aria-label="'
            . esc_attr(Runevel_Copy::text($id)) . '">' . wp_kses_post(self::caption($id)) . '</button></div>';
    }

    private static function field(string $name, string $slot, string $id, string $value, string $type = 'text'): void
    {
        $control = 'runevel-media-' . substr(hash('sha256', $name), 0, 16);
        echo '<label class="runevel-media-field" for="' . esc_attr($control) . '" data-runevel-slot="' . esc_attr($slot . '-field') . '">' . wp_kses_post(self::caption($id));
        echo '<input id="' . esc_attr($control) . '" type="' . esc_attr($type) . '" name="' . esc_attr($name) . '" value="' . esc_attr(str_replace('&', '&amp;', (string) ($value)))
            . '" data-runevel-slot="' . esc_attr($slot) . '" data-runevel-copy-aria-label="' . esc_attr($id) . '" aria-label="' . esc_attr(Runevel_Copy::text($id)) . '">';
        echo '</label>';
    }

    private static function choice(string $name, string $slot, string $id, bool $checked = false, bool $required = false): void
    {
        echo '<label class="runevel-media-choice" data-runevel-slot="' . esc_attr($slot . '-checkbox') . '"><input type="checkbox" name="'
            . esc_attr($name) . '" value="1"' . checked($checked, true, false) . ($required ? ' required' : '') . ' data-runevel-slot="'
            . esc_attr($slot) . '" data-runevel-copy-aria-label="' . esc_attr($id) . '" aria-label="' . esc_attr(Runevel_Copy::text($id)) . '">' . wp_kses_post(self::caption($id)) . '</label>';
    }

    private static function datum(string $slot, string $id, string $value): void
    {
        echo '<div class="runevel-media-datum"><dt data-runevel-slot="' . esc_attr($slot . '-mobile-caption') . '">' . wp_kses_post(self::caption($id))
            . '</dt><dd' . (preg_match('/[\r\n\t]| {2}|^ | $/', (string) ($value)) === 1 ? ' class="runevel-literal-text"' : '') . '>' . esc_html(str_replace('&', '&amp;', (string) ($value))) . '</dd></div>';
    }

    private static function image(array $image, bool $can): void
    {
        $id = $image['attachment_id']; $base = 'rows[' . $id . ']';
        echo '<fieldset class="runevel-media-card"><legend>' . wp_kses_post(self::caption('seo.media.attachment')) . ' · ' . esc_html((string) $id) . '</legend>';
        echo wp_get_attachment_image($id, 'thumbnail', false, array('alt' => $image['alt'], 'loading' => 'lazy'));
        echo '<dl>'; self::datum('file_name', 'seo.media.file_name', $image['filename']);
        self::datum('dimensions', 'seo.media.dimensions', $image['width'] . ' × ' . $image['height']);
        self::datum('seo-field-version', 'seo.field.version', $image['version']); echo '</dl>';
        $alt_id = !$image['alt_present'] ? 'seo.media.alt_missing' : ($image['alt'] === '' ? 'seo.media.alt_decorative' : 'seo.media.alt_present');
        echo '<p data-runevel-slot="' . esc_attr(substr($alt_id, 10) . '-status') . '">' . wp_kses_post(self::caption($alt_id)) . '</p>';
        if ($can) {
            self::choice($base . '[selected]', 'attachment', 'seo.media.attachment');
            echo '<input type="hidden" name="' . esc_attr($base . '[version]') . '" value="' . esc_attr($image['version']) . '">';
            foreach (array('alt' => array('seo-field-alt', 'seo.field.alt'), 'title' => array('title', 'seo.media.title'),
                'caption' => array('seo-field-caption', 'seo.field.caption'), 'description' => array('description', 'seo.media.description')) as $key => $label) {
                self::field($base . '[' . $key . ']', $label[0], $label[1], $image[$key]);
            }
            self::choice($base . '[verified]', 'source_verified', 'seo.media.source_verified');
        } else {
            echo '<dl>'; foreach (array('alt' => 'seo.field.alt', 'title' => 'seo.media.title', 'caption' => 'seo.field.caption', 'description' => 'seo.media.description') as $key => $label) {
                self::datum($key, $label, $image[$key]);
            } echo '</dl>';
        }
        if ($image['occurrences'] === array()) { echo '<p data-runevel-slot="no_occurrences-status">' . wp_kses_post(self::caption('seo.media.no_occurrences')) . '</p>'; }
        foreach ($image['occurrences'] as $occurrence) {
            $prefix = $base . '[occurrences][' . $occurrence['post_id'] . '_' . $occurrence['index'] . ']';
            echo '<div class="runevel-media-occurrence"><dl>';
            self::datum('context', 'seo.media.context', $occurrence['context']);
            self::datum('context_url', 'seo.media.context_url', (string) $occurrence['context_url']);
            if (($occurrence['editable'] ?? true) !== true) {
                echo '</dl><p>' . wp_kses_post(self::caption('seo.state.readonly')) . '</p><details><summary>'
                    . wp_kses_post(self::caption('common.technical_details')) . '</summary><code>' . esc_html($occurrence['kind']) . '</code></details></div>';
                continue;
            }
            self::datum('occurrence', 'seo.media.occurrence', (string) ($occurrence['index'] + 1)); echo '</dl>';
            $status = $occurrence['alt'] === null ? 'alt_missing' : ($occurrence['alt'] === '' ? 'alt_decorative' : 'alt_present');
            echo '<p data-runevel-slot="' . esc_attr($status . '-status') . '">' . wp_kses_post(self::caption('seo.media.' . $status)) . '</p>';
            if ($can) {
                self::choice($prefix . '[selected]', 'occurrence', 'seo.media.occurrence');
                foreach (array('post_id', 'index', 'version') as $key) {
                    echo '<input type="hidden" name="' . esc_attr($prefix . '[' . $key . ']') . '" value="' . esc_attr((string) $occurrence[$key]) . '">';
                }
                self::field($prefix . '[alt]', 'seo-field-alt', 'seo.field.alt', (string) $occurrence['alt']);
                self::field($prefix . '[title]', 'title', 'seo.media.title', (string) $occurrence['title']);
                self::choice($prefix . '[decorative]', 'decorative', 'seo.media.decorative', $occurrence['decorative']);
            } else {
                echo '<dl>'; self::datum('seo-field-alt', 'seo.field.alt', (string) $occurrence['alt']);
                self::datum('title', 'seo.media.title', (string) $occurrence['title']); echo '</dl>';
            }
            echo '</div>';
        }
        echo '</fieldset>';
    }

    private static function cards(array $preview): void
    {
        foreach ($preview['candidate']['cards'] as $card) {
            echo '<div class="runevel-media-card"><h3>' . wp_kses_post(self::caption('seo.media.attachment')) . ' · ' . esc_html((string) $card['attachment_id']) . '</h3>';
            if (is_array($card['occurrence'])) { echo '<p>' . esc_html($card['occurrence']['context']) . ' · ' . wp_kses_post(self::caption('seo.media.occurrence')) . ' ' . esc_html((string) ($card['occurrence']['index'] + 1)) . '</p>'; }
            echo '<div class="runevel-media-comparison">';
            foreach (array('before' => 'seo.field.before', 'after' => 'seo.field.after') as $phase => $heading) {
                echo '<div data-runevel-slot="seo-field-' . esc_attr($phase) . '-field"><h4>' . wp_kses_post(self::caption($heading)) . '</h4><dl>';
                foreach (array('alt' => 'seo.field.alt', 'title' => 'seo.media.title', 'caption' => 'seo.field.caption', 'description' => 'seo.media.description') as $field => $label) {
                    if (array_key_exists($field, $card[$phase])) {
                        $value = $card[$phase][$field];
                        if ($field === 'alt' && ($value === null || ($card[$phase]['alt_present'] ?? true) === false)) {
                            $value = Runevel_Copy::text('seo.media.alt_missing');
                        } elseif ($field === 'alt' && $value === '') {
                            $value = Runevel_Copy::text('seo.media.alt_decorative');
                        } elseif ($value === null || $value === '') { $value = '-'; }
                        self::datum($field, $label, (string) $value);
                    }
                }
                echo '</dl></div>';
            }
            echo '</div></div>';
        }
    }

    private static function error_caption(string $code, string $phase): array
    {
        if (in_array($code, array('navira_media_version', 'navira_media_stale'), true)) { return array('version_conflict-error', 'seo.media.version_conflict', array()); }
        if (in_array($code, array('navira_media_context_conflict', 'navira_media_accessible_name', 'navira_media_context'), true)) { return array('context_conflict-error', 'seo.media.context_conflict', array()); }
        foreach (array('alt' => 'seo.field.alt', 'title' => 'seo.media.title', 'caption' => 'seo.field.caption', 'description' => 'seo.media.description', 'source_verified' => 'seo.media.source_verified') as $field => $label) {
            if ($code === 'navira_media_' . $field) { return array('validation-error-status', 'seo.reason.field', array('field' => Runevel_Copy::text($label))); }
        }
        $id = $phase === 'read' ? 'error.read_unavailable' : ($phase === 'rollback' ? 'error.rollback' : ($phase === 'apply' ? 'error.apply_unconfirmed' : 'error.preview_unavailable'));
        return array('error-' . substr($id, 6) . '-status', $id, array());
    }

    private static function ui_payload(array $value): bool
    {
        return array_diff(array('phase', 'record_sha256', 'error'), array_keys($value)) === array()
            && is_string($value['phase']) && ($value['error'] === null || is_string($value['error']))
            && ($value['record_sha256'] === null || (is_string($value['record_sha256'])
                && preg_match('/^[a-f0-9]{64}$/D', $value['record_sha256']) === 1));
    }

    public static function render_pages(): void
    {
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $get = Runevel_Site::client_query_values(wp_unslash($_GET), array('navira_media_attachment', 'navira_media_offset', 'navira_media_open', 'navira_media_token')); $can = current_user_can('runevel_manage_settings') && current_user_can('upload_files');
        $record = Runevel_Media_Store::read(); $token = self::scalar($get, 'navira_media_token');
        $preview = $can && $token !== '' ? Runevel_Media_Store::pending($token) : null;
        $raw_ui_token = Runevel_Site::client_field($get, 'navira_media_ui');
        $ui_token = is_string($raw_ui_token) ? $raw_ui_token : '';
        $ui = preg_match('/^[a-f0-9]{48}$/D', $ui_token) ? Runevel_Client_Options::get_transient(self::PREFIX . $ui_token) : null;
        if (!is_array($ui) || ($ui['actor'] ?? null) !== get_current_user_id() || ($ui['blog'] ?? null) !== get_current_blog_id()
            || ($ui['origin'] ?? '') !== Runevel_Redirect_Model::origin() || !self::ui_payload($ui)) { $ui = null; }
        $open = self::scalar($get, 'navira_media_open') === '1' || $token !== '' || $ui !== null;
        echo '<details id="media" class="runevel-seo-panel runevel-media-manager" data-runevel-section="media" data-runevel-order="83"'
            . ' data-runevel-loading="' . esc_attr(Runevel_Copy::text('common.loading')) . '" data-runevel-media-title="' . esc_attr(Runevel_Copy::text('seo.metadata.media_title'))
            . '" data-runevel-media-use="' . esc_attr(Runevel_Copy::text('seo.metadata.media_use')) . '"' . ($open ? ' open' : '') . '><summary>' . wp_kses_post(self::caption('seo.section.media')) . '</summary>';
        if (!$open) { echo '</details>'; return; }
        $error = is_wp_error($record) ? $record : (is_wp_error($preview) ? $preview : null);
        $phase = is_wp_error($record) ? 'read' : 'preview';
        if ($ui && is_string($ui['error'])) { $error = new WP_Error($ui['error']); $phase = $ui['phase']; }
        if ($ui && !$error && (!is_array($record) || $ui['record_sha256'] !== hash('sha256', $record['_raw'] ?? ''))) { $error = Runevel_Media_Model::error('version'); }
        $status_id = !$can ? 'seo.state.readonly' : 'seo.state.empty';
        $status_slot = !$can ? 'readonly-status' : 'empty-status';
        if ($ui && !$error && $ui['phase'] === 'apply') { $status_id = 'common.saved'; $status_slot = 'common-saved-status'; }
        if ($ui && !$error && $ui['phase'] === 'rollback') { $status_id = 'seo.state.rolled_back'; $status_slot = 'seo-state-rolled_back-status'; }
        if (is_array($preview)) { $status_id = 'seo.action.preview'; $status_slot = 'preview-status'; }
        if ($error) {
            [$slot, $id, $params] = self::error_caption($error->get_error_code(), $phase);
            echo '<p class="runevel-media-status" role="alert" data-runevel-slot="' . esc_attr($slot) . '"><span data-runevel-copy="' . esc_attr($id) . '">'
                . esc_html(Runevel_Copy::text($id, $params)) . '</span></p><details><summary>' . wp_kses_post(self::caption('common.technical_details'))
                . '</summary><code>' . esc_html($error->get_error_code()) . '</code></details>';
            if (!is_array($record)) { echo '</details>'; return; }
        } else {
            $idle = $can && $ui === null && !is_array($preview);
            echo '<p class="runevel-media-status" role="status" data-runevel-slot="' . esc_attr($status_slot) . '"' . ($idle ? ' hidden' : '') . '>' . ($idle ? '' : wp_kses_post(self::caption($status_id))) . '</p>';
        }
        echo '<p data-runevel-slot="selection_help-help">' . wp_kses_post(self::caption('seo.media.selection_help')) . '</p>';
        echo '<p data-runevel-slot="source_help-help">' . wp_kses_post(self::caption('seo.media.source_help')) . '</p>';
        echo '<p data-runevel-slot="decorative_help-help">' . wp_kses_post(self::caption('seo.media.decorative_help')) . '</p>';
        if (is_array($preview)) {
            self::cards($preview);
            $action = $preview['approved'] ? 'apply' : 'approve';
            self::form($action, $record['version'], $token);
            if (!$preview['approved']) { self::choice('approved', 'seo-confirm-apply', 'seo.confirm.apply', false, true); }
            self::button($action); echo '</form>'; self::form('cancel', $record['version'], $token); self::button('cancel'); echo '</form>';
        } else {
            echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '"><input type="hidden" name="page" value="runevel"><input type="hidden" name="view" value="pages"><input type="hidden" name="runevel_media_open" value="1">';
            self::field('runevel_media_attachment', 'attachment', 'seo.media.attachment', self::scalar($get, 'navira_media_attachment'), 'number');
            echo '<div data-runevel-slot="seo-metadata-select_image-field"><button type="submit" class="button" data-runevel-slot="seo-metadata-select_image" aria-label="' . esc_attr(Runevel_Copy::text('seo.metadata.select_image'))
                . '" data-runevel-copy-aria-label="seo.metadata.select_image">' . wp_kses_post(self::caption('seo.metadata.select_image')) . '</button></div></form>';
            $selected = self::integer(self::scalar($get, 'navira_media_attachment'));
            if ($selected !== null && $selected > 0) {
                $image = Runevel_Media_Model::image($selected); $uses = is_wp_error($image) ? $image : Runevel_Media_Model::usages($selected);
                $inventory = is_wp_error($uses) ? $uses : array('items' => array(array_merge(Runevel_Media_Model::public_image($image), array('occurrences' => $uses))), 'next_offset' => null);
            } else { $inventory = Runevel_Media_Model::inventory(self::integer(self::scalar($get, 'navira_media_offset')) ?? 0); }
            if (is_wp_error($inventory)) {
                echo '<p role="alert" data-runevel-slot="load-error-status">' . wp_kses_post(self::caption('error.read_unavailable')) . '</p>';
            } else {
                if ($inventory['items'] === array()) { echo '<p data-runevel-slot="empty-status">' . wp_kses_post(self::caption('seo.state.empty')) . '</p>'; }
                if ($can && $inventory['items'] !== array()) { self::form('preview', $record['version']); }
                foreach ($inventory['items'] as $image) { self::image($image, $can); }
                if ($can && $inventory['items'] !== array()) { self::button('preview'); echo '</form>'; }
                if ($inventory['next_offset'] !== null) { echo '<a class="button" href="' . esc_url(self::target(array('runevel_media_offset' => $inventory['next_offset']))) . '">' . wp_kses_post(self::caption('action.next')) . '</a>'; }
            }
        }
        $last = end($record['history']);
        if ($can && is_array($last) && $last['state'] === 'applied') {
            self::form('rollback', $record['version']); echo '<input type="hidden" name="batch_id" value="' . esc_attr($last['id']) . '">';
            self::choice('approved', 'seo-confirm-rollback', 'seo.confirm.rollback', false, true); self::button('rollback'); echo '</form>';
        }
        echo '</details>';
    }
}
