<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Site-owned mappings. All writes pass through the typed store after capability and nonce checks. */
final class Runevel_Entity_UI
{
    private static int $input_sequence = 0;
    private static bool $invalid_import = false;
    private static bool $invalid_source_fields = false;
    private static array $retained_import = array();

    public static function register(): void
    {
        Runevel_Site::register_client_action('admin_post_runevel_entity_type', array(__CLASS__, 'handle_type'));
        Runevel_Site::register_client_action('admin_post_runevel_entity_field', array(__CLASS__, 'handle_field'));
        Runevel_Site::register_client_action('admin_post_runevel_entity_import', array(__CLASS__, 'handle_import'));
    }

    public static function render(string $return_view): void
    {
        if (!current_user_can('runevel_manage_sources')) {
            return;
        }
        echo '<section class="runevel-section" id="runevel-entity-mapping" data-runevel="entity-mapping">';
        echo '<h2 data-runevel-copy="field.object_type">' . esc_html(Runevel_Copy::text('field.object_type')) . '</h2>';
        self::$invalid_import = false;
        self::$invalid_source_fields = false;
        self::$retained_import = array();
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $status = (Runevel_Site::client_query('navira_entity_status') !== null) ? sanitize_key(wp_unslash(Runevel_Site::client_query('navira_entity_status'))) : '';
        if ($status === 'saved') {
            echo '<div class="notice notice-success"><p data-runevel-copy="common.saved">' . esc_html(Runevel_Copy::text('common.saved')) . '</p></div>';
        } elseif ($status === 'error') {
            /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $code = (Runevel_Site::client_query('navira_entity_error') !== null) ? sanitize_key(wp_unslash(Runevel_Site::client_query('navira_entity_error'))) : 'navira_entity_input';
            $context = self::import_error_context($return_view, $code);
            self::$retained_import = $context['input'] ?? array();
            self::$invalid_import = in_array($code, array('navira_entity_import_input', 'navira_entity_source_json'), true);
            self::$invalid_source_fields = $code === 'navira_entity_source_json'
                || ($code === 'navira_entity_import_input' && ($context['field'] ?? null) === 'source_fields_json');
            $message_id = self::$invalid_import ? 'seo.error.validation' : (in_array($code, array(
                'navira_field_schema_input', 'navira_field_entity_type', 'navira_entity_import_input',
                'navira_entity_source_json', 'navira_entity_related_ref',
            ), true) ? 'error.mapping' : (str_ends_with($code, '_conflict') || $code === 'navira_entity_version'
                ? 'error.version' : 'error.schema'));
            if (self::$invalid_source_fields) {
                echo '<div class="runevel-context-help runevel-entity-error-summary" id="runevel-entity-error-summary">'
                    . '<p data-runevel-copy="' . esc_attr($message_id) . '">' . esc_html(Runevel_Copy::text($message_id))
                    . '</p><a class="button" href="#runevel-import-source-fields" data-runevel-copy="field.source">'
                    . esc_html(Runevel_Copy::text('field.source')) . '</a></div>';
            } else {
                echo '<div class="notice notice-error" id="runevel-entity-error" role="alert"><p data-runevel-copy="' . esc_attr($message_id) . '">'
                    . esc_html(Runevel_Copy::text($message_id)) . '</p></div>';
            }
            echo '<details><summary data-runevel-copy="common.technical_details">'
                . esc_html(Runevel_Copy::text('common.technical_details')) . '</summary><code>'
                . esc_html($code) . '</code></details>';
        }
        if (!Runevel_Entity_Store::active()) {
            echo '<p class="notice notice-warning" data-runevel-copy="error.migration">'
                . esc_html(Runevel_Copy::text('error.migration')) . '</p></section>';
            return;
        }
        global $wpdb;
        $types = Runevel_Entity_Store::registered_types();
        if ($wpdb->last_error !== '') {
            echo '<p class="runevel-state" role="alert" data-runevel-copy="error.read_unavailable">' . esc_html(Runevel_Copy::text('error.read_unavailable')) . '</p></section>';
            return;
        }
        $imports = array_filter($types, static fn(array $type): bool => $type['kind'] === 'import');
        self::type_form($return_view);
        self::field_form($return_view, $types);
        self::import_form($return_view, $imports);
        echo '<details><summary data-runevel-copy="common.technical_details">'
            . esc_html(Runevel_Copy::text('common.technical_details')) . '</summary><ul>';
        foreach ($types as $type) {
            echo '<li><span data-runevel-runtime-data="entity-type-label">' . esc_html(str_replace('&', '&amp;', (string) ((string) $type['label'])))
                . '</span> <code>' . esc_html((string) $type['entity_type']) . '</code>';
            $schemas = Runevel_Entity_Store::field_schemas((string) $type['entity_type']);
            if ($wpdb->last_error !== '') {
                echo '</li></ul></details><p class="runevel-state" role="alert" data-runevel-copy="error.read_unavailable">' . esc_html(Runevel_Copy::text('error.read_unavailable')) . '</p></section>';
                return;
            }
            if ($schemas) {
                echo '<ul>';
                foreach ($schemas as $schema) {
                    echo '<li><span data-runevel-runtime-data="field-label">' . esc_html(str_replace('&', '&amp;', (string) ((string) $schema['display_label'])))
                        . '</span> <code>' . esc_html((string) $schema['field_key']) . ' ← '
                        . esc_html((string) $schema['source_field']) . ' (' . esc_html((string) $schema['field_type']) . ')</code></li>';
                }
                echo '</ul>';
            }
            echo '</li>';
        }
        echo '</ul></details></section>';
    }

    public static function render_migration_status(): void
    {
        $version = max((int) get_option(Runevel_Client_Options::name('navira_schema_version'), 0), (int) get_option(Runevel_Client_Options::name('navira_schema'), 0));
        $checksum = (string) get_option(Runevel_Client_Options::name(Runevel_Storage::MIGRATION_CHECKSUM_OPTION), '');
        $error = get_option(Runevel_Client_Options::name(Runevel_Storage::MIGRATION_ERROR_OPTION), null);
        $raw_journal = get_option(Runevel_Client_Options::name(Runevel_Migration_003::JOURNAL_OPTION), '');
        try {
            $journal = is_string($raw_journal) && str_starts_with(ltrim($raw_journal), '{')
                ? json_decode($raw_journal, true, 32, JSON_THROW_ON_ERROR) : null;
            Runevel_Data_Contract::canonical_json($journal);
        } catch (Throwable $exception) {
            $journal = null;
        }
        $state = 'pending';
        $code = '';
        if (is_array($error) && is_string($error['code'] ?? null)) {
            $state = 'error';
            $code = sanitize_key($error['code']);
        } elseif ($version === 2 && hash_equals(Runevel_Migration_002::CHECKSUM, $checksum)) {
            $state = 'pending';
        } elseif ($version === 3 && hash_equals(Runevel_Migration_003::CHECKSUM, $checksum)) {
            $schema = Runevel_Migration_003::verify_v3_schema(true);
            if (is_wp_error($schema)) {
                $state = 'error';
                $code = $schema->get_error_code();
            } elseif (is_array($journal)
                && ($journal['migration'] ?? null) === 3
                && ($journal['source_version'] ?? null) === 2
                && ($journal['source_checksum'] ?? null) === Runevel_Migration_002::CHECKSUM
                && ($journal['target_checksum'] ?? null) === Runevel_Migration_003::CHECKSUM
                && is_string($journal['projection_digest'] ?? null)
                && preg_match('/^[a-f0-9]{64}$/D', $journal['projection_digest']) === 1
                && is_int($journal['mapped_rows'] ?? null)
                && $journal['mapped_rows'] >= 0) {
                $state = $journal['mapped_rows'] === 0 ? 'empty' : 'success';
            } else {
                $state = 'conflict';
                $code = 'navira_migration_journal_conflict';
            }
        } else {
            $state = 'conflict';
            $code = 'navira_migration_version_conflict';
        }
        if (!current_user_can('runevel_manage_sources') && !in_array($state, array('error', 'conflict'), true)) {
            $state = 'readonly';
        }
        $copy = array(
            'empty' => 'seo.state.empty', 'error' => 'seo.state.error',
            'success' => 'seo.state.success', 'conflict' => 'error.migration',
            'readonly' => 'seo.state.readonly',
        );
        echo '<section class="runevel-section" id="runevel-migration" data-runevel-section="migration" data-runevel-state="' . esc_attr($state) . '">';
        echo '<h2 data-runevel-copy="seo.section.legacy_migration">'
            . esc_html(Runevel_Copy::text('seo.section.legacy_migration')) . '</h2>';
        echo '<dl class="runevel-preview"><div><dt data-runevel-copy="seo.field.version">'
            . esc_html(Runevel_Copy::text('seo.field.version')) . '</dt><dd><code>' . esc_html((string) $version)
            . '</code></dd></div></dl>';
        echo '<p data-runevel-slot="loading" data-runevel-copy="seo.state.loading" hidden>'
            . esc_html(Runevel_Copy::text('seo.state.loading')) . '</p>';
        if (isset($copy[$state])) {
            echo '<p class="runevel-state" data-runevel-slot="migration-status" data-runevel-copy="'
                . esc_attr($copy[$state]) . '">' . esc_html(Runevel_Copy::text($copy[$state])) . '</p>';
        }
        if ($code !== '') {
            echo '<details><summary data-runevel-copy="common.technical_details">'
                . esc_html(Runevel_Copy::text('common.technical_details')) . '</summary><code>'
                . esc_html($code) . '</code></details>';
        }
        echo '</section>';
    }

    private static function type_form(string $return_view): void
    {
        echo '<form class="runevel-form-grid" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="runevel_entity_type"><input type="hidden" name="return_view" value="' . esc_attr($return_view) . '">';
        wp_nonce_field('navira_entity_type', 'runevel_entity_type_nonce');
        self::input('entity_type', 'field.object_type', 'text', 'import:item');
        self::input('display_label', 'field.name');
        submit_button(Runevel_Copy::text('action.save'), 'secondary', 'navira_entity_type_submit', false);
        echo '</form>';
    }

    /** @param array<string,array<string,mixed>> $types */
    private static function field_form(string $return_view, array $types): void
    {
        echo '<h3 data-runevel-copy="field.attribute">' . esc_html(Runevel_Copy::text('field.attribute')) . '</h3>';
        echo '<form class="runevel-form-grid" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="runevel_entity_field"><input type="hidden" name="return_view" value="' . esc_attr($return_view) . '">';
        wp_nonce_field('navira_entity_field', 'runevel_entity_field_nonce');
        self::type_select('field-entity-type', $types);
        self::input('field_key', 'field.attribute');
        self::input('source_field', 'seo.field.source_field', 'text', 'meta:field_key');
        self::input('display_label', 'field.name');
        echo '<label for="runevel-field-data-type"><span data-runevel-copy="field.data_type">'
            . esc_html(Runevel_Copy::text('field.data_type')) . '</span><select id="runevel-field-data-type" name="field_type">';
        foreach (array('string', 'integer', 'decimal', 'boolean', 'url') as $type) {
            $copy_id = Runevel_Copy::map('entity_field_type')[$type];
            echo '<option value="' . esc_attr($type) . '" data-runevel-copy="' . esc_attr($copy_id)
                . '">' . esc_html(Runevel_Copy::text($copy_id)) . '</option>';
        }
        echo '</select></label>';
        echo '<label class="runevel-checkbox-label"><input type="checkbox" name="nullable" value="1"><span data-runevel-copy="common.optional">'
            . esc_html(Runevel_Copy::text('common.optional')) . '</span></label>';
        self::input('unit', 'field.unit', 'text', '', false);
        self::input('expected_revision', 'field.version', 'number', '0');
        submit_button(Runevel_Copy::text('action.add_field'), 'secondary', 'navira_entity_field_submit', false);
        echo '</form>';
    }

    /** @param array<string,array<string,mixed>> $types */
    private static function import_form(string $return_view, array $types): void
    {
        if (!$types) {
            return;
        }
        echo '<h3 data-runevel-copy="action.import">' . esc_html(Runevel_Copy::text('action.import')) . '</h3>';
        echo '<form class="runevel-form-grid" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="runevel_entity_import"><input type="hidden" name="return_view" value="' . esc_attr($return_view) . '">';
        wp_nonce_field('navira_entity_import', 'runevel_entity_import_nonce');
        self::type_select('import-entity-type', $types, self::retained('entity_type'));
        self::input('entity_id', 'field.object_id', 'text', '', true, self::retained('entity_id'));
        self::input('title', 'field.object', 'text', '', true, self::retained('title'));
        self::input('url', 'field.source_url', 'url', '', false, self::retained('url'));
        self::input('source_service', 'field.source_name', 'text', '', true, self::retained('source_service'));
        echo '<label for="runevel-import-status"><span data-runevel-copy="field.status">'
            . esc_html(Runevel_Copy::text('field.status')) . '</span><select id="runevel-import-status" name="status">';
        foreach (array('public', 'draft', 'private', 'deleted') as $status) {
            $copy_id = Runevel_Copy::map('entity_status')[$status];
            echo '<option value="' . esc_attr($status) . '" data-runevel-copy="' . esc_attr($copy_id)
                . '"' . (self::retained('status') !== null ? selected($status, self::retained('status'), false) : '')
                . '>' . esc_html(Runevel_Copy::text($copy_id)) . '</option>';
        }
        echo '</select></label>';
        self::input('related_selector', 'field.related_entity', 'text', 'n3.…', false, self::retained('related_selector'));
        echo '<label for="runevel-import-source-fields"><span data-runevel-copy="field.source">'
            . esc_html(Runevel_Copy::text('field.source')) . '</span> <code>JSON</code>'
            . '<textarea id="runevel-import-source-fields" name="source_fields_json" rows="5" required'
            . (self::$invalid_source_fields ? ' aria-invalid="true" aria-describedby="runevel-entity-error"' : '') . '>'
            . esc_textarea(self::retained('source_fields_json') ?? '{}') . '</textarea></label>';
        if (self::$invalid_source_fields) {
            echo '<p class="runevel-entity-source-field-error" id="runevel-entity-error" role="alert" data-runevel-copy="seo.error.validation">'
                . esc_html(Runevel_Copy::text('seo.error.validation')) . '</p>';
        }
        self::input('expected_version', 'field.version', 'text', '', false, self::retained('expected_version'));
        submit_button(Runevel_Copy::text('action.import'), 'primary', 'navira_entity_import_submit', false);
        echo '</form>';
    }

    /** @param array<string,array<string,mixed>> $types */
    private static function type_select(string $id, array $types, ?string $selected_type = null): void
    {
        echo '<label for="runevel-' . esc_attr($id) . '"><span data-runevel-copy="field.object_type">'
            . esc_html(Runevel_Copy::text('field.object_type')) . '</span><select id="runevel-'
            . esc_attr($id) . '" name="entity_type" required>';
        foreach ($types as $type) {
            echo '<option value="' . esc_attr((string) $type['entity_type']) . '"'
                . ($selected_type !== null ? selected((string) $type['entity_type'], $selected_type, false) : '') . '>'
                . esc_html(str_replace('&', '&amp;', (string) ((string) $type['label']))) . '</option>';
        }
        echo '</select></label>';
    }

    private static function input(string $name, string $message, string $type = 'text', string $placeholder = '', bool $required = true, ?string $value = null): void
    {
        $id = 'runevel-entity-' . $name . '-' . (++self::$input_sequence);
        echo '<label for="' . esc_attr($id) . '"><span data-runevel-copy="' . esc_attr($message) . '">'
            . esc_html(Runevel_Copy::text($message)) . '</span><input id="' . esc_attr($id)
            . '" name="' . esc_attr($name) . '" type="' . esc_attr($type)
            . '"' . ($value !== null ? ' value="' . esc_attr(str_replace('&', '&amp;', (string) ($value))) . '"' : '')
            . ' placeholder="' . esc_attr($placeholder) . '"' . ($required ? ' required' : '') . '></label>';
    }

    private static function retained(string $name): ?string
    {
        return is_string(self::$retained_import[$name] ?? null) ? self::$retained_import[$name] : null;
    }

    private static function import_error_key(string $view): string
    {
        return 'navira_entity_ui_error_' . get_current_blog_id() . '_' . get_current_user_id() . '_' . $view;
    }

    private static function import_error_context(string $view, string $code): array
    {
        $context = Runevel_Client_Options::get_transient(self::import_error_key($view));
        if (!is_array($context) || ($context['schema'] ?? null) !== 'runevel.entity-import-error.v1'
            || ($context['actor'] ?? null) !== get_current_user_id()
            || ($context['blog'] ?? null) !== get_current_blog_id() || ($context['view'] ?? null) !== $view
            || ($context['code'] ?? null) !== $code || !is_array($context['input'] ?? null)) {
            return array();
        }
        return $context;
    }

    public static function handle_type(): void
    {
        self::authorize('type');
        $result = Runevel_Entity_Store::register_import_type(self::posted('entity_type', 64) ?? '',
            sanitize_text_field(self::posted('display_label', 800) ?? ''));
        self::finish($result, self::return_view());
    }

    public static function handle_field(): void
    {
        self::authorize('field');
        $maximum = (string) (PHP_INT_MAX - 1);
        $revision = self::posted('expected_revision', strlen($maximum));
        if ($revision === null
            || preg_match('/^(?:0|[1-9][0-9]*)$/D', $revision) !== 1
            || (strlen($revision) === strlen($maximum) && strcmp($revision, $maximum) > 0)) {
            self::finish(self::input_error('navira_field_schema_version'), self::return_view());
            return;
        }
        $nullable = self::posted('nullable', 1, '');
        $unit = self::posted('unit', 32, '');
        $fields = array(
            'entity_type' => self::posted('entity_type', 64), 'field_key' => self::posted('field_key', 64),
            'source_field' => self::posted('source_field', 512),
            'display_label' => sanitize_text_field(self::posted('display_label', 800) ?? ''),
            'field_type' => self::posted('field_type', 16), 'nullable' => $nullable === '1',
            'unit' => $unit === '' ? null : $unit,
        );
        $result = $unit === null || !in_array($nullable, array('', '1'), true)
            ? self::input_error('navira_field_schema_input') : Runevel_Entity_Store::bind_field($fields, (int) $revision);
        self::finish($result, self::return_view());
    }

    public static function handle_import(): void
    {
        self::authorize('import');
        $view = self::return_view();
        $retained = array();
        $type = self::posted('entity_type', 64);
        $id = self::posted('entity_id', 128);
        $title = sanitize_text_field(self::posted('title', 4000) ?? '');
        $service = sanitize_text_field(self::posted('source_service', 764) ?? '');
        $status = self::posted('status', 7);
        $version = self::posted('expected_version', 64, '');
        $related = self::posted('related_selector', 512, '');
        $url = self::posted('url', 4096, '');
        $locale = str_replace('_', '-', get_locale());
        $type_valid = is_string($type) && preg_match('/^import:[a-z0-9_:-]{1,57}$/D', $type) === 1
            && isset(Runevel_Entity_Store::registered_types()[$type]);
        $id_valid = is_string($id) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $id) === 1;
        $status_valid = in_array($status, array('public', 'private', 'draft', 'deleted'), true);
        $title_valid = $title !== '' && mb_strlen($title, 'UTF-8') <= 1000;
        $service_valid = $service !== '' && strlen($service) <= 191;
        $version_valid = $version === '' || (is_string($version) && preg_match('/^[a-f0-9]{64}$/D', $version) === 1);
        $reference = is_string($related) && $related !== '' ? Runevel_Entity_Model::parse_selector($related) : null;
        $url = $url === '' ? '' : self::import_url($url);
        foreach (array('entity_type' => $type_valid ? $type : null, 'entity_id' => $id_valid ? $id : null,
            'title' => $title_valid ? $title : null, 'source_service' => $service_valid ? $service : null,
            'status' => $status_valid ? $status : null, 'expected_version' => $version_valid ? $version : null,
            'related_selector' => $reference === null ? null : Runevel_Entity_Model::selector($reference), 'url' => $url) as $key => $value) {
            if ($value !== null && $value !== '') { $retained[$key] = $value; }
        }
        $source = self::import_source();
        if ($source === null) {
            self::finish(self::input_error('navira_entity_source_json'), $view, $retained);
            return;
        }
        if ($type_valid) {
            $receipt = self::import_source_receipt($type, $source);
            if ($receipt !== null) { $retained['source_fields_json'] = $receipt; }
        }
        if ($related !== '' && $reference === null) {
            self::finish(self::input_error('navira_entity_related_ref'), $view, $retained);
            return;
        }
        if (!$type_valid || !$id_valid || !$title_valid || !$service_valid || !$status_valid || !$version_valid || $url === null
            || strlen($locale) > 20 || preg_match('/^[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*$/D', $locale) !== 1) {
            self::finish(self::input_error('navira_entity_import_input'), $view, $retained);
            return;
        }
        $result = Runevel_Entity_Store::import_record(array(
            'entity_type' => $type, 'entity_id' => $id, 'title' => $title, 'url' => $url === '' ? null : $url,
            'status' => $status, 'locale' => $locale, 'source_service' => $service,
            'related_entity_ref' => $reference, 'source_fields' => $source,
        ), $version);
        self::finish($result, $view, $retained);
    }

    private static function input_error(string $code): WP_Error
    {
        return new WP_Error($code, Runevel_Copy::text('error.schema'));
    }

    private static function import_source(): ?array
    {
        $json = self::posted('source_fields_json', 1048576);
        if ($json === null) { return null; }
        try {
            $source = (array) Runevel_Strict_Json::decode_object($json, 8);
        } catch (JsonException|InvalidArgumentException $error) {
            return null;
        }
        foreach ($source as $field => $value) {
            if (!is_string($field) || preg_match('/^[\p{L}_][\p{L}\p{N}_.:-]{0,127}$/Du', $field) !== 1
                || ($value !== null && !is_scalar($value))) { return null; }
        }
        return $source;
    }

    private static function import_source_receipt(string $type, array $source): ?string
    {
        $schemas = Runevel_Entity_Store::field_schemas($type);
        if (!$schemas || array_diff_key($source, array_fill_keys(array_column($schemas, 'source_field'), true))) { return null; }
        try {
            Runevel_Entity_Model::map_attributes($source, $schemas);
        } catch (InvalidArgumentException $error) {
            return null;
        }
        $clean = array_map(static fn($value) => is_string($value) ? sanitize_text_field($value) : $value, $source);
        $json = wp_json_encode((object) $clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        return is_string($json) ? $json : null;
    }

    private static function import_url(?string $value): ?string
    {
        if ($value === null || preg_match('/[\x00-\x20\x7f]/', $value)) { return null; }
        $parts = wp_parse_url($value);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', array('http', 'https'), true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) { return null; }
        $url = esc_url_raw($value, array('http', 'https'));
        return $url === '' ? null : $url;
    }

    private static function authorize(string $action): void
    {
        if (!current_user_can('runevel_manage_sources')) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Method is an exact literal check.
        if (Runevel_Site::request_method() !== 'POST') {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 405));
        }
        $name = 'entity_' . $action . '_nonce';
        $current_name = 'runevel_' . $name;
        $legacy_name = 'navira_' . $name;
        $current = self::posted($current_name, 64, '');
        $legacy = self::posted($legacy_name, 64, '');
        if ($current === null || $legacy === null || (isset($_POST[$current_name], $_POST[$legacy_name]) && $current !== $legacy)) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
            return;
        }
        $nonce = sanitize_text_field($current !== '' ? $current : $legacy);
        if (!wp_verify_nonce($nonce, 'navira_entity_' . $action)) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
        }
    }

    private static function posted(string $key, int $maximum, ?string $default = null): ?string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The handler authorizes first; authorization itself uses this helper only to read its nonce.
        if (!isset($_POST[$key])) { return $default; }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The handler authorizes first and validates or sanitizes each field before using it.
        $value = is_string($_POST[$key]) ? wp_unslash($_POST[$key]) : null;
        return is_string($value) && strlen($value) <= $maximum && preg_match('//u', $value) === 1
            && !preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value) ? trim($value) : null;
    }

    private static function return_view(): string
    {
        return self::posted('return_view', 11) === 'comparisons' ? 'comparisons' : 'settings';
    }

    /** @param array<string,mixed>|WP_Error $result */
    private static function finish($result, string $view, ?array $input = null): void
    {
        if ($input !== null) {
            $key = self::import_error_key($view);
            if (is_wp_error($result)) {
                $data = $result->get_error_data();
                Runevel_Client_Options::set_transient($key, array('schema' => 'runevel.entity-import-error.v1',
                    'actor' => get_current_user_id(), 'blog' => get_current_blog_id(),
                    'view' => $view, 'code' => (string) $result->get_error_code(), 'input' => $input,
                    'field' => is_array($data) && ($data['field'] ?? null) === 'source_fields_json'
                        ? 'source_fields_json' : null), 10 * MINUTE_IN_SECONDS);
            } else {
                Runevel_Client_Options::delete_transient($key);
            }
        }
        $args = array('page' => 'runevel', 'view' => $view,
            'runevel_entity_status' => is_wp_error($result) ? 'error' : 'saved');
        if (is_wp_error($result)) {
            $args['runevel_entity_error'] = sanitize_key($result->get_error_code());
        }
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }
}
