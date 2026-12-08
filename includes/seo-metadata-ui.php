<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Native metadata controls for Navira Pages and both WordPress post editors. */
final class Runevel_SEO_Metadata_UI
{
    private const LABELS = array(
        'title_template' => 'seo.field.title_template',
        'description_template' => 'seo.field.description_template',
        'canonical' => 'seo.field.canonical',
        'social_title_template' => 'seo.field.social_title',
        'social_description_template' => 'seo.field.social_description',
        'social_image_id' => 'seo.field.social_image',
        'social_image_alt' => 'seo.field.alt',
    );
    private const OUTPUT_LABELS = array(
        'title' => 'seo.metadata.final_title',
        'description' => 'seo.metadata.final_description',
        'canonical' => 'seo.metadata.final_canonical',
        'social_title' => 'seo.metadata.final_social_title',
        'social_description' => 'seo.metadata.final_social_description',
        'social_image_url' => 'seo.metadata.final_social_image',
        'social_image_alt' => 'seo.metadata.final_alt',
    );

    public static function register(): void
    {
        Runevel_Site::register_client_action('admin_post_runevel_seo_metadata_preview', array(__CLASS__, 'handle_preview'));
        Runevel_Site::register_client_action('admin_post_runevel_seo_metadata_confirm', array(__CLASS__, 'handle_confirm'));
        Runevel_Site::register_client_action('admin_post_runevel_seo_metadata_rollback', array(__CLASS__, 'handle_rollback'));
        add_action('add_meta_boxes', array(__CLASS__, 'add_post_box'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue_editor'));
        Runevel_Site::register_client_action('wp_ajax_runevel_seo_metadata_preview', array(__CLASS__, 'ajax_preview'));
        Runevel_Site::register_client_action('wp_ajax_runevel_seo_metadata_confirm', array(__CLASS__, 'ajax_confirm'));
        Runevel_Site::register_client_action('wp_ajax_runevel_seo_metadata_rollback', array(__CLASS__, 'ajax_rollback'));
    }

    private static function copy_configuration(): void
    {
        $ids = array('loading' => 'common.loading', 'preview' => 'seo.metadata.preview_title',
            'saved' => 'common.saved', 'rolledBack' => 'seo.state.rolled_back',
            'error' => 'error.apply_unconfirmed', 'previewError' => 'error.preview_unavailable',
            'rollbackError' => 'error.rollback', 'requestAuth' => 'seo.reason.request_auth',
            'mediaTitle' => 'seo.metadata.media_title', 'mediaUse' => 'seo.metadata.media_use');
        $labels = array_map(static fn(string $id): string => Runevel_Copy::text($id), $ids);
        $fields = array_map(static fn(string $id): string => Runevel_Copy::text($id), self::OUTPUT_LABELS);
        echo '<script type="application/json" data-runevel-metadata-copy>'
            . wp_json_encode(array('labels' => $labels, 'fields' => $fields, 'ids' => $ids),
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)
            . '</script>';
    }

    private static function target_url(string $kind = '', string $id = '', array $extra = array()): string
    {
        return add_query_arg(array_merge(array('page' => 'runevel', 'view' => 'pages',
            'runevel_meta_kind' => $kind, 'runevel_meta_id' => $id), $extra), admin_url('admin.php'))
            . '#runevel-metadata';
    }

    /** Render localized archive choices while submitting the original scope ID. */
    public static function scope_identifier(string $prefix, string $name, string $kind, string $id): void
    {
        $archive = $kind === 'archive';
        echo '<label for="' . esc_attr($prefix . '-id') . '" data-runevel-scope-ordinary'
            . ($archive ? ' hidden' : '') . '><span data-runevel-copy="seo.scope.identifier">'
            . esc_html(Runevel_Copy::text('seo.scope.identifier')) . '</span> <input type="text" id="'
            . esc_attr($prefix . '-id') . '" name="' . esc_attr($name) . '" value="'
            . esc_attr($kind === 'site' ? '0' : $id) . '" aria-describedby="'
            . esc_attr($prefix . '-help') . '" required' . disabled($archive, true, false)
            . ($kind === 'site' ? ' readonly' : '') . '></label> ';
        echo '<label for="' . esc_attr($prefix . '-archive') . '" data-runevel-scope-archive'
            . (!$archive ? ' hidden' : '') . '><span data-runevel-copy="seo.scope.identifier">'
            . esc_html(Runevel_Copy::text('seo.scope.identifier')) . '</span> <select id="'
            . esc_attr($prefix . '-archive') . '" name="' . esc_attr($name)
            . '" aria-describedby="' . esc_attr($prefix . '-help') . '"'
            . disabled(!$archive, true, false) . '>';
        foreach (Runevel_Copy::map('archive_type') as $value => $copy_id) {
            echo '<option value="' . esc_attr($value) . '" data-runevel-copy="' . esc_attr($copy_id)
                . '"' . selected($id, $value, false) . '>' . esc_html(Runevel_Copy::text($copy_id)) . '</option>';
        }
        echo '</select></label><p id="' . esc_attr($prefix . '-help') . '" data-runevel-copy="seo.scope.identifier_help">'
            . esc_html(Runevel_Copy::text('seo.scope.identifier_help')) . '</p>';
    }

    /** Render a real product section in the Pages screen. */
    public static function render_pages(): void
    {
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $kind = (Runevel_Site::client_query('navira_meta_kind') !== null) ? sanitize_key(wp_unslash(Runevel_Site::client_query('navira_meta_kind'))) : '';
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $id = (Runevel_Site::client_query('navira_meta_id') !== null) ? sanitize_text_field(wp_unslash(Runevel_Site::client_query('navira_meta_id'))) : '';
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $token = (Runevel_Site::client_query('navira_meta_token') !== null) ? sanitize_text_field(wp_unslash(Runevel_Site::client_query('navira_meta_token'))) : '';
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $batch_id = (Runevel_Site::client_query('navira_meta_batch') !== null) ? sanitize_text_field(wp_unslash(Runevel_Site::client_query('navira_meta_batch'))) : '';
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $status = (Runevel_Site::client_query('navira_meta_status') !== null) ? sanitize_key(wp_unslash(Runevel_Site::client_query('navira_meta_status'))) : '';
        $can_manage = current_user_can('runevel_manage_settings');
        $record = $kind !== '' && $id !== '' ? Runevel_SEO_Metadata::read($kind, $id) : null;
        $resolved = is_array($record) ? Runevel_SEO_Metadata::resolve($kind, $id) : null;
        $preview = $token !== '' && $can_manage ? Runevel_SEO_Metadata::pending_preview($token) : null;
        $state = is_wp_error($record) || is_wp_error($resolved) || is_wp_error($preview)
            ? 'conflict' : (!$can_manage ? 'readonly'
                : ($status === 'error' ? 'error' : ($status === 'saved' || $status === 'rolled_back'
                    ? 'success' : ($record === null ? 'empty' : 'success'))));
        echo '<section class="runevel-section runevel-metadata" id="runevel-metadata" data-runevel-section="metadata" data-runevel-locale="'
            . esc_attr(Runevel_Copy::locale()) . '" data-runevel-state="' . esc_attr($state) . '">';
        self::copy_configuration();
        echo '<h2 data-runevel-copy="seo.section.metadata">' . esc_html(Runevel_Copy::text('seo.section.metadata')) . '</h2>';
        echo '<p data-runevel-copy="seo.help.metadata">' . esc_html(Runevel_Copy::text('seo.help.metadata')) . '</p>';
        echo '<p class="runevel-state" data-runevel-slot="loading" data-runevel-copy="common.loading" hidden>'
            . esc_html(Runevel_Copy::text('common.loading')) . '</p>';
        if ($state === 'readonly') {
            self::notice('seo.state.readonly');
        } elseif ($state === 'empty') {
            self::notice('seo.state.empty');
        } elseif ($state === 'conflict') {
            $error = is_wp_error($record) ? $record : (is_wp_error($resolved) ? $resolved : $preview);
            $phase = is_wp_error($record) || is_wp_error($resolved) ? 'read' : 'preview';
            $caption = self::error_caption($error, $phase);
            echo '<p class="runevel-state" role="alert" data-runevel-copy="' . esc_attr($caption['message_id']) . '">'
                . esc_html($caption['message']) . '</p><details><summary data-runevel-copy="common.technical_details">'
                . esc_html(Runevel_Copy::text('common.technical_details')) . '</summary><code>'
                . esc_html($error->get_error_code()) . '</code></details>';
        } elseif ($state === 'error') {
            self::notice('seo.state.error');
        } elseif ($status === 'rolled_back') {
            self::notice('seo.state.rolled_back');
        } elseif ($status === 'saved') {
            self::notice('seo.state.success');
        }
        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" class="runevel-metadata-target">';
        echo '<input type="hidden" name="page" value="runevel"><input type="hidden" name="view" value="pages">';
        echo '<label for="runevel-meta-scope-kind"><span data-runevel-copy="seo.scope.label">'
            . esc_html(Runevel_Copy::text('seo.scope.label')) . '</span> <select id="runevel-meta-scope-kind" name="runevel_meta_kind" data-runevel-scope-kind>';
        foreach (Runevel_Copy::map('seo_scope') as $choice => $copy_id) {
            echo '<option value="' . esc_attr($choice) . '" data-runevel-copy="' . esc_attr($copy_id)
                . '"' . selected($kind, $choice, false) . '>' . esc_html(Runevel_Copy::text($copy_id)) . '</option>';
        }
        echo '</select></label> ';
        self::scope_identifier('runevel-meta-scope', 'runevel_meta_id', $kind, $id);
        echo '<button class="button" type="submit" data-runevel-copy="seo.scope.open">'
            . esc_html(Runevel_Copy::text('seo.scope.open')) . '</button></form>';
        if (is_array($record) && is_array($resolved)) {
            echo '<p><span data-runevel-copy="seo.field.version">' . esc_html(Runevel_Copy::text('seo.field.version'))
                . '</span>: <code>' . esc_html((string) $record['version']) . '</code></p>';
            self::render_editor_form($kind, $id, $record);
            self::render_result($resolved);
        }
        if (is_array($preview)) {
            self::render_preview($preview);
        }
        if ($batch_id !== '' && $can_manage && $status === 'saved') {
            self::render_rollback_form($batch_id, $kind, $id);
        }
        echo '</section>';
    }

    private static function render_editor_form(string $kind, string $id, array $record): void
    {
        $can_manage = current_user_can('runevel_manage_settings');
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="runevel-metadata-form">';
        echo '<input type="hidden" name="action" value="runevel_seo_metadata_preview">';
        echo '<input type="hidden" name="kind" value="' . esc_attr($kind) . '">';
        echo '<input type="hidden" name="id" value="' . esc_attr($id) . '">';
        echo '<input type="hidden" name="expected_version" value="' . esc_attr((string) $record['version']) . '">';
        wp_nonce_field('navira_seo_metadata_preview', 'runevel_meta_nonce');
        echo '<p class="runevel-metadata-inheritance" id="runevel-meta-inheritance">' . esc_html(Runevel_Copy::text('seo.metadata.inheritance_help')) . '</p><div class="runevel-metadata-fields">';
        foreach (self::LABELS as $field => $copy_id) {
            $value = $record['payload'][$field] ?? '';
            $label = Runevel_Copy::text($copy_id);
            if ($field === 'social_image_id') {
                $label = Runevel_Copy::text('seo.metadata.local_image_id');
            }
            if ($field === 'social_image_id') {
                echo '<div class="runevel-metadata-field runevel-metadata-field--social_image_id"><label for="runevel-meta-page-image"><span>'
                    . esc_html($label) . '</span></label><div class="runevel-metadata-image-control">';
                echo '<input id="runevel-meta-page-image" type="text" name="fields[social_image_id]" value="'
                    . esc_attr(str_replace('&', '&amp;', (string) ((string) $value))) . '"' . disabled(!$can_manage, true, false) . '>';
                if ($can_manage) {
                    echo '<button type="button" class="button" data-runevel-media-select="runevel-meta-page-image">'
                        . esc_html(Runevel_Copy::text('seo.metadata.select_image')) . '</button>';
                }
                echo '</div></div>';
            } else {
                echo '<label class="runevel-metadata-field runevel-metadata-field--' . esc_attr($field) . '"><span data-runevel-copy="' . esc_attr($copy_id) . '">'
                    . esc_html($label) . '</span>';
                if ($field === 'description_template' || $field === 'social_description_template') {
                    echo '<textarea name="fields[' . esc_attr($field) . ']" rows="3" aria-describedby="runevel-meta-inheritance"' . disabled(!$can_manage, true, false) . '>' . esc_textarea((string) $value) . '</textarea></label>';
                } else {
                    echo '<input type="text" name="fields[' . esc_attr($field) . ']" value="' . esc_attr(str_replace('&', '&amp;', (string) ((string) $value))) . '" aria-describedby="runevel-meta-inheritance"' . disabled(!$can_manage, true, false) . '></label>';
                }
            }
        }
        echo '</div><div class="runevel-metadata-options"><label class="runevel-metadata-choice"><input type="checkbox" name="fields[canonical_external_approval]" value="1"'
            . checked(!empty($record['payload']['canonical_external_approval']), true, false)
            . disabled(!$can_manage, true, false) . '> '
            . esc_html(Runevel_Copy::text('seo.metadata.external_confirm')) . '</label>';
        echo '<label class="runevel-metadata-choice"><input type="checkbox" name="fields[watermark_enabled]" value="1"'
            . checked(!empty($record['payload']['watermark_enabled']), true, false)
            . disabled(!$can_manage, true, false) . '> '
            . esc_html(Runevel_Copy::text('seo.metadata.watermark')) . '</label>';
        echo '</div><details class="runevel-metadata-bulk"><summary>' . esc_html(Runevel_Copy::text('seo.metadata.bulk_ids')) . '</summary><label class="runevel-metadata-field"><span>' . esc_html(Runevel_Copy::text('seo.metadata.bulk_ids'))
            . '</span><textarea name="bulk_ids" rows="2"' . disabled(!$can_manage, true, false) . '></textarea></label>';
        echo '</details>';
        if ($can_manage) {
            echo '<button class="button button-primary" type="submit" data-runevel-copy="seo.action.preview">'
                . esc_html(Runevel_Copy::text('seo.action.preview')) . '</button>';
        }
        echo '</form>';
    }

    private static function render_result(array $value): void
    {
        echo '<div class="runevel-card runevel-metadata-result"><h3>'
            . esc_html(Runevel_Copy::text('seo.metadata.preview_title')) . '</h3>';
        foreach (self::OUTPUT_LABELS as $field => $labels) {
            echo '<p><strong>' . esc_html(Runevel_Copy::text($labels)) . '</strong>: <span' . (preg_match('/[\r\n\t]| {2}|^ | $/', (string) ((string) ($value[$field] ?? ''))) === 1 ? ' class="runevel-literal-text"' : '') . '>'
                . esc_html(str_replace('&', '&amp;', (string) ((string) ($value[$field] ?? '')))) . '</span></p>';
        }
        if (!empty($value['canonical_external_warning'])) {
            echo '<p class="runevel-state" role="status">'
                . esc_html((string) $value['canonical_external_warning']) . '</p>';
        }
        echo '<p>' . esc_html(Runevel_Copy::text('seo.metadata.search_warning')) . '</p></div>';
    }

    /** Existing edits remain reachable after leaving the saved-editor URL. */
    public static function render_history(): void
    {
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $page = (Runevel_Site::client_query('navira_meta_history_page') !== null) ? max(1, (int) Runevel_Site::client_query('navira_meta_history_page')) : 1;
        $history = Runevel_SEO_Metadata::history_page($page);
        if (($history['read_available'] ?? true) === false) {
            echo '<section class="runevel-section" id="runevel-metadata-history"><h3 data-runevel-copy="seo.field.history">' . esc_html(Runevel_Copy::text('seo.field.history')) . '</h3>';
            echo '<p class="runevel-state" role="alert" data-runevel-copy="error.read_unavailable">' . esc_html(Runevel_Copy::text('error.read_unavailable')) . '</p></section>';
            return;
        }
        if ($history['rows'] === array() && $history['invalid_rows'] === 0) {
            return;
        }
        echo '<section class="runevel-section" id="runevel-metadata-history"><h3 data-runevel-copy="seo.field.history">'
            . esc_html(Runevel_Copy::text('seo.field.history')) . '</h3>';
        if ($history['invalid_rows'] > 0) {
            self::notice('status.source_review');
        }
        $scope = Runevel_Copy::map('seo_scope');
        foreach ($history['rows'] as $row) {
            $first = $row['changes'][0];
            $date = Runevel_Format::date_time($row['created_at'] . ' UTC', wp_timezone_string());
            $date_label = $date['long_date'] === Runevel_Format::unknown()
                ? $date['long_date'] : $date['long_date'] . ' ' . $date['time'];
            $label = Runevel_Copy::text($scope[$first['kind']] ?? 'field.object');
            $name = $first['kind'] === 'post' ? get_the_title((int) $first['id']) : '';
            echo '<details class="runevel-card" data-runevel-metadata-history="1"><summary>'
                . esc_html($label . ' ' . $first['id'] . ($name !== '' ? ' - ' . $name : '')) . ' · '
                . esc_html($date_label)
                . ' · ' . esc_html(Runevel_Copy::text($row['state'] === 'rolled_back' ? 'seo.state.rolled_back' : 'seo.state.success'))
                . '</summary>';
            $actor = get_userdata($row['actor_id']);
            echo '<p><strong data-runevel-copy="field.author">' . esc_html(Runevel_Copy::text('field.author'))
                . '</strong>: ' . esc_html($actor ? $actor->display_name : Runevel_Copy::text('common.unknown')) . '</p>';
            self::render_preview(array('changes' => $row['changes']), false, $row['state']);
            if ($row['can_rollback']) {
                self::render_rollback_form($row['batch_id'], $first['kind'], $first['id']);
            }
            echo '</details>';
        }
        if ($history['pages'] > 1) {
            echo '<nav class="runevel-pagination" aria-label="' . esc_attr(Runevel_Copy::text('seo.field.history')) . '">';
            foreach (array(-1 => 'action.previous', 1 => 'action.next') as $delta => $copy_id) {
                $next = $history['page'] + $delta;
                if ($next < 1 || $next > $history['pages']) {
                    continue;
                }
                $url = add_query_arg(array('page' => 'runevel', 'view' => 'history', 'runevel_meta_history_page' => $next), admin_url('admin.php'));
                echo '<a class="button" href="' . esc_url($url) . '">' . esc_html(Runevel_Copy::text($copy_id)) . '</a> ';
            }
            echo '</nav>';
        }
        echo '</section>';
    }

    private static function render_rollback_form(string $batch_id, string $kind, string $id): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="runevel_seo_metadata_rollback">';
        echo '<input type="hidden" name="batch_id" value="' . esc_attr($batch_id) . '">';
        echo '<input type="hidden" name="kind" value="' . esc_attr($kind) . '">';
        echo '<input type="hidden" name="id" value="' . esc_attr($id) . '">';
        wp_nonce_field('navira_seo_metadata_rollback', 'runevel_meta_nonce');
        echo '<p class="submit"><button class="button" type="submit" data-runevel-copy="seo.action.rollback">'
            . esc_html(Runevel_Copy::text('seo.action.rollback')) . '</button></p></form>';
    }

    private static function render_preview(array $preview, bool $confirmation = true, string $history_state = 'applied'): void
    {
        $heading = $confirmation ? 'seo.action.preview' : 'seo.field.history';
        echo '<div class="runevel-card" ' . ($confirmation ? 'data-runevel-meta-preview' : 'data-runevel-meta-history-preview') . '="1">';
        if ($confirmation) {
            echo '<h3 data-runevel-copy="' . esc_attr($heading) . '">' . esc_html(Runevel_Copy::text($heading)) . '</h3>';
        }
        foreach ($preview['changes'] as $change) {
            $identity = $change['kind'] . ':' . $change['id'];
            $version = (string) $change['expected_version'];
            if (!$confirmation) {
                $scope = Runevel_Copy::map('seo_scope');
                $identity = Runevel_Copy::text($scope[$change['kind']] ?? 'field.object') . ' ' . $change['id'];
                $version .= ' → ' . ($change['expected_version'] + 1);
                if ($history_state === 'rolled_back') {
                    $version .= ' → ' . ($change['expected_version'] + 2);
                }
            }
            echo '<h4>' . ($confirmation ? '<code>' : '') . esc_html($identity) . ($confirmation ? '</code>' : '') . '</h4>';
            echo '<p><span data-runevel-copy="seo.field.version">' . esc_html(Runevel_Copy::text('seo.field.version'))
                . '</span>: <code>' . esc_html($version) . '</code></p>';
            foreach (self::OUTPUT_LABELS as $field => $labels) {
                echo '<div><strong>' . esc_html(Runevel_Copy::text($labels)) . '</strong>';
                echo '<p data-runevel-copy="seo.field.before">' . esc_html(Runevel_Copy::text('seo.field.before')) . '</p><textarea class="runevel-literal-copy" readonly spellcheck="false" rows="10" aria-label="' . esc_attr(Runevel_Copy::text('seo.field.before')) . '">'
                    . esc_textarea((string) ($change['before_render'][$field] ?? '')) . '</textarea>';
                echo '<p data-runevel-copy="seo.field.after">' . esc_html(Runevel_Copy::text('seo.field.after')) . '</p><textarea class="runevel-literal-copy" readonly spellcheck="false" rows="10" aria-label="' . esc_attr(Runevel_Copy::text('seo.field.after')) . '">'
                    . esc_textarea((string) ($change['after_render'][$field] ?? '')) . '</textarea></div>';
            }
            if (!empty($change['after_render']['canonical_external_warning'])) {
                echo '<p class="runevel-state" role="status">'
                    . esc_html(str_replace('&', '&amp;', (string) ((string) $change['after_render']['canonical_external_warning']))) . '</p>';
            }
        }
        if (!$confirmation) {
            echo '</div>';
            return;
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="runevel_seo_metadata_confirm">';
        echo '<input type="hidden" name="token" value="' . esc_attr($preview['token']) . '">';
        echo '<input type="hidden" name="kind" value="' . esc_attr($preview['changes'][0]['kind']) . '">';
        echo '<input type="hidden" name="id" value="' . esc_attr($preview['changes'][0]['id']) . '">';
        wp_nonce_field('navira_seo_metadata_confirm', 'runevel_meta_nonce');
        echo '<button class="button button-primary" type="submit" data-runevel-copy="seo.action.approve">'
            . esc_html(Runevel_Copy::text('seo.action.approve')) . '</button></form></div>';
    }

    private static function notice(string $copy_id): void
    {
        echo '<p class="runevel-state" role="status" data-runevel-copy="' . esc_attr($copy_id) . '">'
            . esc_html(Runevel_Copy::text($copy_id)) . '</p>';
    }

    /** @return array<int,array<string,mixed>>|WP_Error */
    private static function posted_changes(bool $ajax = false)
    {
        if ($ajax) {
            if (!is_string($_POST['nonce'] ?? null)) { wp_die(-1, '', array('response' => 403)); }
            check_ajax_referer('navira_seo_metadata_preview', 'nonce');
        } else {
            check_admin_referer('navira_seo_metadata_preview', Runevel_Site::client_nonce_field('navira_meta_nonce'));
        }
        $submitted = $_POST;
        $kind = isset($submitted['kind']) ? sanitize_key(wp_unslash($submitted['kind'])) : '';
        $id = isset($submitted['id']) ? sanitize_text_field(wp_unslash($submitted['id'])) : '';
        $version_raw = isset($submitted['expected_version']) && is_scalar($submitted['expected_version'])
            ? (string) wp_unslash($submitted['expected_version']) : '';
        if ($version_raw === '' || !ctype_digit($version_raw)) {
            return new WP_Error('navira_seo_metadata_version_input', Runevel_Copy::text('seo.state.conflict'), array('status' => 400));
        }
        $expected = (int) $version_raw;
        if (!is_array($submitted['fields'] ?? null)
            || ($submitted['fields'] !== array() && array_is_list($submitted['fields']))) {
            return new WP_Error('navira_seo_metadata_field_input', Runevel_Copy::text('seo.error.validation'), array('status' => 400));
        }
        $input = wp_unslash($submitted['fields']);
        foreach (array('watermark_enabled', 'canonical_external_approval') as $flag) {
            if (array_key_exists($flag, $input) && (!is_string($input[$flag])
                || !in_array($input[$flag], array('', '0', '1'), true))) {
                return new WP_Error('navira_seo_metadata_field_input', Runevel_Copy::text('seo.error.validation'), array('status' => 400));
            }
        }
        $fields = array();
        foreach (self::LABELS as $field => $_) {
            if (isset($input[$field])) {
                if (!is_scalar($input[$field])) {
                    return new WP_Error('navira_seo_metadata_field_input', Runevel_Copy::text('seo.state.conflict'), array('status' => 400));
                }
                $raw = (string) $input[$field];
                if ($field === 'social_image_id') {
                    if ($raw !== '' && !ctype_digit($raw)) {
                        return new WP_Error('navira_seo_metadata_image_input', Runevel_Copy::text('seo.state.conflict'), array('status' => 400));
                    }
                    $fields[$field] = $raw === '' ? 0 : (int) $raw;
                } else {
                    $fields[$field] = $raw;
                }
            }
        }
        $fields['watermark_enabled'] = ($input['watermark_enabled'] ?? '') === '1';
        $fields['canonical_external_approval'] = ($input['canonical_external_approval'] ?? '') === '1'
            ? (string) ($fields['canonical'] ?? '') : '';
        if (isset($submitted['bulk_ids']) && !is_scalar($submitted['bulk_ids'])) {
            return new WP_Error('navira_seo_metadata_bulk_ids', Runevel_Copy::text('seo.state.conflict'), array('status' => 400));
        }
        $ids = array($id);
        if (isset($submitted['bulk_ids']) && trim((string) $submitted['bulk_ids']) !== '') {
            if ($kind !== 'post') {
                return new WP_Error('navira_seo_metadata_bulk_type', Runevel_Copy::text('seo.state.conflict'), array('status' => 400));
            }
            $ids = array_values(array_filter(array_map('trim', preg_split('/[,\s]+/',
                (string) wp_unslash($submitted['bulk_ids'])) ?: array())));
        }
        if (count($ids) < 1 || count($ids) > 100 || count($ids) !== count(array_unique($ids))) {
            return new WP_Error('navira_seo_metadata_bulk_ids', Runevel_Copy::text('seo.state.conflict'), array('status' => 400));
        }
        $changes = array();
        foreach ($ids as $item_id) {
            $row = Runevel_SEO_Metadata::read($kind, $item_id);
            if (is_wp_error($row)) {
                return $row;
            }
            $changes[] = array('kind' => $kind, 'id' => $item_id,
                'expected_version' => count($ids) === 1 ? $expected : $row['version'],
                'fields' => $fields);
        }
        return $changes;
    }

    public static function handle_preview(): void
    {
        self::authorize_capability();
        $changes = self::posted_changes();
        $preview = is_wp_error($changes) ? $changes : Runevel_SEO_Metadata::preview_batch($changes);
        if (is_wp_error($preview)) {
            self::fail($preview, 'preview');
        }
        wp_safe_redirect(self::target_url($changes[0]['kind'], $changes[0]['id'],
            array('runevel_meta_token' => $preview['token'])));
        exit;
    }

    public static function handle_confirm(): void
    {
        self::authorize_capability();
        check_admin_referer('navira_seo_metadata_confirm', Runevel_Site::client_nonce_field('navira_meta_nonce'));
        $token = isset($_POST['token']) ? sanitize_text_field(wp_unslash($_POST['token'])) : '';
        $result = Runevel_SEO_Metadata::confirm_batch($token);
        if (is_wp_error($result)) {
            self::fail($result, 'confirm');
        }
        $kind = isset($_POST['kind']) ? sanitize_key(wp_unslash($_POST['kind'])) : '';
        $id = isset($_POST['id']) ? sanitize_text_field(wp_unslash($_POST['id'])) : '';
        wp_safe_redirect(self::target_url($kind, $id,
            array('runevel_meta_status' => 'saved', 'runevel_meta_batch' => $result['batch_id'])));
        exit;
    }

    public static function handle_rollback(): void
    {
        self::authorize_capability();
        check_admin_referer('navira_seo_metadata_rollback', Runevel_Site::client_nonce_field('navira_meta_nonce'));
        $batch_id = isset($_POST['batch_id']) ? sanitize_text_field(wp_unslash($_POST['batch_id'])) : '';
        $result = Runevel_SEO_Metadata::rollback_batch($batch_id);
        if (is_wp_error($result)) {
            self::fail($result, 'rollback');
        }
        $kind = isset($_POST['kind']) ? sanitize_key(wp_unslash($_POST['kind'])) : '';
        $id = isset($_POST['id']) ? sanitize_text_field(wp_unslash($_POST['id'])) : '';
        wp_safe_redirect(self::target_url($kind, $id, array('runevel_meta_status' => 'rolled_back')));
        exit;
    }

    private static function authorize_capability(): void
    {
        if (!current_user_can('runevel_manage_settings')) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
        }
    }

    private static function error_caption(WP_Error $error, string $phase): array
    {
        $data = $error->get_error_data();
        $field = is_array($data) ? (string) ($data['field'] ?? '') : '';
        return Runevel_Copy::error_message($error->get_error_code(), $phase, self::LABELS[$field] ?? '');
    }

    private static function fail(WP_Error $error, string $phase): void
    {
        $data = $error->get_error_data();
        $status = is_array($data) ? (int) ($data['status'] ?? 409) : 409;
        Runevel_Site::send_protocol_header('Error-Code', sanitize_key($error->get_error_code()));
        $caption = self::error_caption($error, $phase);
        // Match the WordPress admin navigation opt-in on this standalone response.
        $transition = '<style>@media(prefers-reduced-motion:no-preference){@view-transition{navigation:auto}}</style>';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- transition is a fixed reduced-motion style literal; every following message/identifier is escaped.
        wp_die($transition . '<p data-runevel-copy="' . esc_attr($caption['message_id']) . '">'
            . esc_html($caption['message']) . '</p><details><summary data-runevel-copy="common.technical_details">'
            . esc_html(Runevel_Copy::text('common.technical_details')) . '</summary><code>'
            . esc_html($error->get_error_code()) . '</code></details>',
            '', array('response' => (int) $status));
    }

    public static function add_post_box(): void
    {
        foreach (get_post_types(array('public' => true), 'names') as $type) {
            add_meta_box('runevel-metadata-metabox', Runevel_Copy::text('seo.section.metadata'),
                array(__CLASS__, 'render_post_box'), $type, 'normal', 'default',
                array('__block_editor_compatible_meta_box' => true));
        }
    }

    public static function render_post_box(WP_Post $post): void
    {
        $row = Runevel_SEO_Metadata::read('post', (string) $post->ID);
        if (is_wp_error($row)) {
            self::notice('seo.state.conflict');
            return;
        }
        $can_manage = current_user_can('runevel_manage_settings') && current_user_can('edit_post', $post->ID);
        echo '<div class="runevel-editor-metadata" data-runevel-metadata-post="' . esc_attr((string) $post->ID)
            . '" data-runevel-ajax="' . esc_url(admin_url('admin-ajax.php'))
            . '" data-runevel-locale="' . esc_attr(Runevel_Copy::locale())
            . '" data-runevel-nonce-preview="' . esc_attr(wp_create_nonce('navira_seo_metadata_preview'))
            . '" data-runevel-nonce-confirm="' . esc_attr(wp_create_nonce('navira_seo_metadata_confirm'))
            . '" data-runevel-nonce-rollback="' . esc_attr(wp_create_nonce('navira_seo_metadata_rollback'))
            . '" data-runevel-version="' . esc_attr((string) $row['version']) . '">';
        self::copy_configuration();
        echo '<p data-runevel-copy="seo.help.metadata">' . esc_html(Runevel_Copy::text('seo.help.metadata')) . '</p>';
        foreach (self::LABELS as $field => $copy_id) {
            $value = $row['payload'][$field] ?? '';
            $label = $field === 'social_image_id'
                ? Runevel_Copy::text('seo.metadata.local_image_id')
                : Runevel_Copy::text($copy_id);
            if ($field === 'social_image_id') {
                $image_input_id = 'runevel-meta-image-post-' . $post->ID;
                echo '<div class="runevel-metadata-field"><label for="' . esc_attr($image_input_id) . '"><span>'
                    . esc_html($label) . '</span></label><div class="runevel-metadata-image-control">';
                echo '<input id="' . esc_attr($image_input_id) . '" type="text" data-runevel-meta-field="social_image_id" value="'
                    . esc_attr(str_replace('&', '&amp;', (string) ((string) $value))) . '"' . disabled(!$can_manage, true, false) . '>';
                if ($can_manage) {
                    echo '<button type="button" class="button" data-runevel-media-select="' . esc_attr($image_input_id) . '">'
                        . esc_html(Runevel_Copy::text('seo.metadata.select_image')) . '</button>';
                }
                echo '</div></div>';
            } else {
                echo '<label class="runevel-metadata-field"><span data-runevel-copy="' . esc_attr($copy_id) . '">'
                    . esc_html($label) . '</span><input type="text" data-runevel-meta-field="'
                    . esc_attr($field) . '" value="' . esc_attr(str_replace('&', '&amp;', (string) ((string) $value))) . '"'
                    . disabled(!$can_manage, true, false) . '></label>';
            }
        }
        echo '<label class="runevel-metadata-choice"><input type="checkbox" data-runevel-meta-field="canonical_external_approval"'
            . checked(!empty($row['payload']['canonical_external_approval']), true, false)
            . disabled(!$can_manage, true, false) . '> '
            . esc_html(Runevel_Copy::text('seo.metadata.external_confirm')) . '</label>';
        echo '<label class="runevel-metadata-choice"><input type="checkbox" data-runevel-meta-field="watermark_enabled"'
            . checked(!empty($row['payload']['watermark_enabled']), true, false)
            . disabled(!$can_manage, true, false) . '> '
            . esc_html(Runevel_Copy::text('seo.metadata.watermark')) . '</label>';
        if ($can_manage) {
            echo '<div class="runevel-metadata-actions">';
            echo '<button type="button" class="button" data-runevel-meta-action="preview">'
                . esc_html(Runevel_Copy::text('seo.action.preview')) . '</button>';
            echo '<button type="button" class="button button-primary" data-runevel-meta-action="confirm" hidden>'
                . esc_html(Runevel_Copy::text('seo.action.approve')) . '</button>';
            echo '<button type="button" class="button" data-runevel-meta-action="rollback" hidden>'
                . esc_html(Runevel_Copy::text('seo.action.rollback')) . '</button></div>';
        } else {
            self::notice('seo.state.readonly');
        }
        echo '<div role="status" data-runevel-meta-status></div><textarea class="runevel-literal-copy" readonly spellcheck="false" rows="10" aria-label="'
            . esc_attr(Runevel_Copy::text('seo.metadata.preview_title')) . '" data-runevel-meta-result hidden></textarea></div>';
    }

    public static function enqueue_editor(string $hook): void
    {
        $is_editor = Runevel_Site::is_public_post_editor($hook);
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $is_pages = in_array($hook, array('toplevel_page_runevel', 'admin_page_navira'), true) && isset($_GET['page'], $_GET['view'])
            /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ && in_array(sanitize_key(wp_unslash($_GET['page'])), array('runevel', 'navira'), true)
            /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ && sanitize_key(wp_unslash($_GET['view'])) === 'pages';
        if (!$is_editor && !$is_pages) {
            return;
        }
        wp_enqueue_media();
        wp_enqueue_script('runevel-metadata-editor', RUNEVEL_URL . 'assets/runevel-metadata-editor.js',
            array(), RUNEVEL_VERSION . '.' . (string) filemtime(RUNEVEL_DIR . 'assets/runevel-metadata-editor.js'), true);
        wp_enqueue_style('runevel', RUNEVEL_URL . 'assets/runevel.css', array(), RUNEVEL_VERSION);
    }

    private static function authorize_ajax_post(): void
    {
        if (!current_user_can('runevel_manage_settings')) {
            wp_send_json_error(array_merge(array('code' => 'navira_seo_metadata_forbidden'),
                Runevel_Copy::error_message('navira_seo_metadata_forbidden', 'read')), 403);
        }
        if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
            wp_die(-1, '', array('response' => 405));
        }
    }

    public static function ajax_preview(): void
    {
        self::authorize_ajax_post();
        $changes = self::posted_changes(true);
        $preview = is_wp_error($changes) ? $changes : Runevel_SEO_Metadata::preview_batch($changes);
        if (is_wp_error($preview)) {
            self::ajax_error($preview, 'preview');
        }
        wp_send_json_success(array('token' => $preview['token'],
            'before_fields' => $preview['changes'][0]['before'],
            'before' => $preview['changes'][0]['before_render'],
            'after' => $preview['changes'][0]['after_render']));
    }

    public static function ajax_confirm(): void
    {
        self::authorize_ajax_post();
        if (!is_string($_POST['nonce'] ?? null)) { wp_die(-1, '', array('response' => 403)); }
        check_ajax_referer('navira_seo_metadata_confirm', 'nonce');
        $token = isset($_POST['token']) ? sanitize_text_field(wp_unslash($_POST['token'])) : '';
        $result = Runevel_SEO_Metadata::confirm_batch($token);
        if (is_wp_error($result)) {
            self::ajax_error($result, 'confirm');
        }
        wp_send_json_success($result);
    }

    public static function ajax_rollback(): void
    {
        self::authorize_ajax_post();
        if (!is_string($_POST['nonce'] ?? null)) { wp_die(-1, '', array('response' => 403)); }
        check_ajax_referer('navira_seo_metadata_rollback', 'nonce');
        $batch_id = isset($_POST['batch_id']) ? sanitize_text_field(wp_unslash($_POST['batch_id'])) : '';
        $result = Runevel_SEO_Metadata::rollback_batch($batch_id);
        if (is_wp_error($result)) {
            self::ajax_error($result, 'rollback');
        }
        wp_send_json_success($result);
    }

    private static function ajax_error(WP_Error $error, string $phase): void
    {
        $data = $error->get_error_data();
        $status = is_array($data) ? (int) ($data['status'] ?? 409) : 409;
        wp_send_json_error(array_merge(array('code' => $error->get_error_code()),
            self::error_caption($error, $phase)), $status);
    }
}
