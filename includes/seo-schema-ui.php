<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Typed Pages editor. Imports and edits are candidates until own-content approval. */
final class Runevel_Schema_UI
{
    private const UI_PREFIX = 'navira_schema_ui_';

    public static function register(): void
    {
        foreach (array('preview', 'confirm', 'rollback', 'import') as $action) {
            Runevel_Site::register_client_action('admin_post_runevel_schema_' . $action, array(__CLASS__, 'handle_' . $action));
        }
        add_action('admin_enqueue_scripts', array(__CLASS__, 'assets'));
    }

    public static function assets(): void
    {
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ if (isset($_GET['page'], $_GET['view']) && in_array($_GET['page'], array('runevel', 'navira'), true) && $_GET['view'] === 'pages') {
            wp_enqueue_script('runevel-schema-editor', RUNEVEL_URL . 'assets/runevel-schema-editor.js', array(), RUNEVEL_VERSION, true);
        }
    }

    private static function text(string $ru, string $en): string
    {
        return Runevel_Copy::locale() === 'en_US' ? $en : $ru;
    }

    private static function target(int $post_id, array $extra = array()): string
    {
        return add_query_arg(array_merge(array('page' => 'runevel', 'view' => 'pages',
            'runevel_schema_post' => $post_id), $extra), admin_url('admin.php')) . '#runevel-schema';
    }

    private static function scalar(array $input, string $key): string
    {
        return isset($input[$key]) && is_string($input[$key]) ? $input[$key] : '';
    }

    private static function error(string $code, string $field, int $status = 400): WP_Error
    {
        return new WP_Error('navira_schema_editor_' . $code, Runevel_Copy::text('seo.error.schema_type'),
            array('status' => $status, 'field' => $field, 'reason' => $code));
    }

    private static function integer(array $input, string $key): ?int
    {
        $value = self::scalar($input, $key);
        return preg_match('/^(?:0|[1-9][0-9]{0,9})$/D', $value) === 1 ? (int) $value : null;
    }

    /** Pure candidate construction from explicitly selected native mappings or typed literals. */
    public static function editor_candidate(int $post_id, array $nodes)
    {
        $source = Runevel_Schema_Store::source_snapshot($post_id);
        if (is_wp_error($source)) {
            return $source;
        }
        if (!array_is_list($nodes) || count($nodes) < 1 || count($nodes) > Runevel_Schema_Graph::MAX_NODES) {
            return self::error('nodes', '@graph');
        }
        $post = $source['post'];
        $native = array('native_title' => $post->post_title, 'native_excerpt' => $post->post_excerpt,
            'native_url' => (string) get_permalink($post),
            'native_date_published' => Runevel_Schema_Graph::cms_date($post) ?? '',
            'native_date_modified' => Runevel_Schema_Graph::cms_date($post, true) ?? '');
        $graph = array();
        foreach ($nodes as $index => $input) {
            if (!is_array($input) || !is_array($input['fields'] ?? null) || !array_is_list($input['fields'])
                || count($input['fields']) > Runevel_Schema_Graph::MAX_PROPERTIES) {
                return self::error('fields', '@graph.' . $index);
            }
            foreach (array('key', 'type') as $field) {
                if (array_key_exists($field, $input) && !is_string($input[$field])) { return self::error('type', '@graph.' . $index); }
            }
            $id = Runevel_Schema_Graph::stable_id($post_id, self::scalar($input, 'key'));
            $type = Runevel_Schema_Graph::type(self::scalar($input, 'type'));
            if ($id === null || $type === null) {
                return self::error('type', '@graph.' . $index . '.@type');
            }
            $node = array('@id' => $id, '@type' => $type);
            foreach ($input['fields'] as $field_index => $field) {
                if (!is_array($field)) {
                    return self::error('field', '@graph.' . $index . '.' . $field_index);
                }
                foreach (array('property', 'label', 'kind', 'source', 'value') as $key) {
                    if (array_key_exists($key, $field) && !is_string($field[$key])) {
                        return self::error('field', '@graph.' . $index . '.' . $field_index);
                    }
                }
                $property = self::scalar($field, 'property');
                $label = self::scalar($field, 'label');
                $kind = self::scalar($field, 'kind');
                $mapping = self::scalar($field, 'source');
                $raw = $mapping === 'literal' ? self::scalar($field, 'value') : ($native[$mapping] ?? null);
                if ($raw === null || Runevel_Schema_Graph::editor_label($label) === null
                    || !in_array($kind, Runevel_Schema_Graph::EDITOR_KINDS, true)
                    || ($property !== '' && !Runevel_Schema_Graph::editor_property($property)) || isset($node[$property])) {
                    return self::error('field', '@graph.' . $index . '.fields.' . $field_index);
                }
                if ($raw === '') {
                    continue; // Required factual fields are reported by the graph validator, not defaulted.
                }
                $value = self::typed_value($post_id, $kind, $raw, '@graph.' . $index . '.' . $property);
                if (is_wp_error($value)) {
                    return $value;
                }
                $node[$property] = $value;
            }
            $graph[] = $node;
        }
        return Runevel_Schema_Graph::validate(array('@context' => 'https://schema.org', '@graph' => $graph));
    }

    private static function typed_value(int $post_id, string $kind, string $raw, string $path)
    {
        $custom = str_starts_with($kind, 'custom-');
        $base_kind = $custom ? substr($kind, 7) : $kind;
        if ($base_kind === 'text') {
            $value = sanitize_textarea_field($raw);
            if ($value !== trim($raw)) {
                return self::error('text', $path);
            }
        } elseif (in_array($base_kind, array('url', 'date'), true)) {
            if (!Runevel_Schema_Graph::editor_value($base_kind === 'url' ? 'url' : 'datePublished', $raw)) {
                return self::error($base_kind, $path);
            }
            $value = $raw;
        } elseif ($base_kind === 'number') {
            if (preg_match('/^-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $raw) !== 1 || !is_finite((float) $raw)) {
                return self::error('number', $path);
            }
            $value = str_contains($raw, '.') ? (float) $raw : (int) $raw;
            if (!str_contains($raw, '.') && (string) $value !== $raw && $raw !== '-0') {
                return self::error('number_range', $path);
            }
        } elseif ($base_kind === 'boolean') {
            if (!in_array($raw, array('true', 'false'), true)) {
                return self::error('boolean', $path);
            }
            $value = $raw === 'true';
        } elseif (in_array($base_kind, array('reference', 'references'), true)) {
            $values = $base_kind === 'references' ? preg_split('/\r?\n/', $raw) : array($raw);
            $value = array();
            foreach ($values ?: array() as $key) {
                $key = trim($key);
                $id = str_starts_with($key, home_url('/?p=' . $post_id) . '#runevel-schema-')
                    ? $key : Runevel_Schema_Graph::stable_id($post_id, $key);
                if ($id === null) {
                    return self::error('reference', $path);
                }
                $value[] = array('@id' => $id);
            }
            $value = $base_kind === 'reference' ? ($value[0] ?? array()) : $value;
        } elseif ($base_kind === 'texts') {
            $value = preg_split('/\r?\n/', sanitize_textarea_field($raw)) ?: array();
            if (implode("\n", $value) !== str_replace("\r\n", "\n", trim($raw))) {
                return self::error('text', $path);
            }
        } elseif ($base_kind === 'typed_json') {
            $value = Runevel_Schema_Graph::decode_json($raw, true, 8);
            if (!is_array($value) || !array_is_list($value) || count($value) < 1 || count($value) > 100) {
                return self::error('typed_json', $path);
            }
        } else {
            return self::error('kind', $path);
        }
        if ($custom) {
            $types = array('text' => 'string', 'url' => 'anyURI', 'date' => 'dateTime',
                'number' => 'decimal', 'boolean' => 'boolean');
            if (!isset($types[$base_kind])) {
                return self::error('custom_kind', $path);
            }
            $value = array('@value' => $value, '@type' => 'http://www.w3.org/2001/XMLSchema#' . $types[$base_kind]);
            if ($base_kind === 'date' && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $raw) === 1) {
                $value['@type'] = 'http://www.w3.org/2001/XMLSchema#date';
            }
        }
        return $value;
    }

    private static function authorize(array $input): int
    {
        $post_id = self::integer($input, 'post_id');
        if ($post_id === null || $post_id < 1 || !current_user_can('runevel_manage_settings')
            || !current_user_can('edit_post', $post_id)) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
        }
        return $post_id;
    }

    private static function form_nodes(int $post_id, array $nodes): array
    {
        if (!array_is_list($nodes) || count($nodes) > Runevel_Schema_Graph::MAX_NODES) {
            return array();
        }
        $snapshot = array();
        foreach ($nodes as $node) {
            if (!is_array($node) || !is_array($node['fields'] ?? null) || !array_is_list($node['fields'])) {
                continue;
            }
            $key = self::scalar($node, 'key');
            if (isset($snapshot[$key]) || Runevel_Schema_Graph::stable_id($post_id, $key) === null) {
                continue;
            }
            $type = Runevel_Schema_Graph::type(self::scalar($node, 'type')) ?? '';
            $fields = array();
            foreach (array_slice($node['fields'], 0, Runevel_Schema_Graph::MAX_PROPERTIES) as $field) {
                if (!is_array($field)) {
                    continue;
                }
                $property = self::scalar($field, 'property');
                if ($property !== '' && !Runevel_Schema_Graph::editor_property($property)) {
                    continue;
                }
                $kind = self::scalar($field, 'kind');
                $valid_kind = in_array($kind, Runevel_Schema_Graph::EDITOR_KINDS, true);
                $source = self::scalar($field, 'source');
                $valid_source = in_array($source, Runevel_Schema_Graph::EDITOR_SOURCES, true);
                $label = Runevel_Schema_Graph::editor_label(self::scalar($field, 'label')) ?? '';
                $raw = $valid_kind && $source === 'literal' && $property !== '' ? self::scalar($field, 'value') : '';
                $value = '';
                if ($raw !== '' && strlen($raw) <= Runevel_Schema_Graph::MAX_BYTES) {
                    $typed = self::typed_value($post_id, $kind, $raw, $property);
                    if (!is_wp_error($typed) && Runevel_Schema_Graph::editor_value($property, $typed)) {
                        $value = match ($kind) {
                            'text' => $typed,
                            'custom-text' => $typed['@value'],
                            'texts' => implode("\n", $typed),
                            'typed_json' => Runevel_Schema_Graph::serialize($typed),
                            default => trim($raw),
                        };
                    }
                }
                $fields[] = array('property' => $property, 'label' => $label, 'kind' => $valid_kind ? $kind : 'text',
                    'source' => $valid_source ? $source : 'literal',
                    'value' => is_string($value) ? $value : '');
            }
            $snapshot[$key] = array('key' => $key, 'type' => $type, 'fields' => $fields);
        }
        return array_values($snapshot);
    }

    private static function error_field(string $field): string
    {
        $field = sanitize_text_field($field);
        return strlen($field) <= 300 ? $field : '$';
    }

    private static function remember(int $post_id, ?array $document, ?WP_Error $error, array $nodes = array()): string
    {
        $token = bin2hex(random_bytes(24));
        $data = $error === null ? array() : $error->get_error_data();
        Runevel_Client_Options::set_transient(self::UI_PREFIX . $token, array('actor' => get_current_user_id(),
            'blog' => get_current_blog_id(), 'post_id' => $post_id, 'document' => $document,
            'nodes' => self::form_nodes($post_id, $nodes),
            'error' => $error === null ? null : array('code' => $error->get_error_code(),
                'field' => is_array($data) ? self::error_field((string) ($data['field'] ?? '')) : '',
                'status' => is_array($data) ? (int) ($data['status'] ?? 400) : 400)), 10 * MINUTE_IN_SECONDS);
        return $token;
    }

    private static function return_error(int $post_id, WP_Error $error, array $nodes = array(), bool $remember = true): void
    {
        if (!$remember || in_array((int) ($error->get_error_data()['status'] ?? 0), array(401, 403), true)) {
            Runevel_Site::reject_request($error);
            return;
        }
        $token = self::remember($post_id, null, $error, $nodes);
        wp_safe_redirect(self::target($post_id, array('runevel_schema_ui' => $token)));
        exit;
    }

    public static function handle_preview(): void
    {
        check_admin_referer('navira_schema_preview', Runevel_Site::client_nonce_field('navira_schema_nonce'));
        $input = wp_unslash($_POST);
        $post_id = self::authorize($input);
        $version = self::integer($input, 'expected_version');
        $clear = self::scalar($input, 'clear') === '1';
        $nodes = $clear ? array() : Runevel_Schema_Graph::decode_json(self::scalar($input, 'editor_json'), true);
        $candidate = $clear ? null
            : (is_array($nodes) ? self::editor_candidate($post_id, $nodes) : self::error('json', 'editor'));
        if ($version === null || is_wp_error($candidate)) {
            self::return_error($post_id, $version === null ? self::error('version', 'version', 409) : $candidate,
                is_array($nodes) ? $nodes : array());
        }
        $labels = array();
        $definitions = array();
        foreach (is_array($nodes) && $candidate !== null ? $nodes : array() as $node) {
            $id = is_array($node) ? Runevel_Schema_Graph::stable_id($post_id, self::scalar($node, 'key')) : null;
            foreach (is_array($node) ? ($node['fields'] ?? array()) : array() as $field) {
                $property = is_array($field) ? self::scalar($field, 'property') : '';
                $label = is_array($field) ? Runevel_Schema_Graph::editor_label(self::scalar($field, 'label')) : null;
                $actual = null;
                foreach ($candidate['@graph'] as $graph_node) {
                    if ($graph_node['@id'] === $id) {
                        $actual = $graph_node;
                        break;
                    }
                }
                if ($id !== null && $label !== null && $label !== '' && $label !== $property && is_array($actual)
                    && array_key_exists($property, $actual)) {
                    $labels[$id][$property] = $label;
                }
                if ($id !== null && is_array($actual) && array_key_exists($property, $actual)) {
                    $definitions[$id][$property] = array('kind' => self::scalar($field, 'kind'),
                        'source' => self::scalar($field, 'source'));
                }
            }
        }
        $preview = Runevel_Schema_Store::preview($post_id, $version, $candidate, $labels, $definitions);
        if (is_wp_error($preview)) {
            self::return_error($post_id, $preview, is_array($nodes) ? $nodes : array());
        }
        wp_safe_redirect(self::target($post_id, array('runevel_schema_token' => $preview['token'])));
        exit;
    }

    public static function handle_confirm(): void
    {
        check_admin_referer('navira_schema_confirm', Runevel_Site::client_nonce_field('navira_schema_nonce'));
        $input = wp_unslash($_POST);
        $post_id = self::authorize($input);
        $raw_token = self::scalar($input, 'token');
        $token = sanitize_text_field($raw_token);
        if ($token !== $raw_token || preg_match('/^[a-f0-9]{48}$/D', $token) !== 1) {
            self::return_error($post_id, self::error('token', 'preview', 409), array(), false);
            return;
        }
        $pending = Runevel_Schema_Store::pending_preview($token);
        if (is_wp_error($pending) || $pending['post_id'] !== $post_id) {
            self::return_error($post_id, self::error('token', 'preview', 409), array(), false);
        }
        $approval = Runevel_Schema_Store::approve($token, self::scalar($input, 'own_content_verified') === '1');
        $result = is_wp_error($approval) ? $approval : Runevel_Schema_Store::confirm($token);
        if (is_wp_error($result)) {
            self::return_error($post_id, $result, array(), false);
        }
        wp_safe_redirect(self::target($post_id, array('runevel_schema_batch' => $result['batch_id'])));
        exit;
    }

    public static function handle_rollback(): void
    {
        check_admin_referer('navira_schema_rollback', Runevel_Site::client_nonce_field('navira_schema_nonce'));
        $input = wp_unslash($_POST);
        $post_id = self::authorize($input);
        $version = self::integer($input, 'expected_version');
        $result = $version === null ? self::error('version', 'version', 409)
            : Runevel_Schema_Store::rollback($post_id, self::scalar($input, 'batch_id'), $version);
        if (is_wp_error($result)) {
            self::return_error($post_id, $result, array(), false);
        }
        wp_safe_redirect(self::target($post_id));
        exit;
    }

    public static function handle_import(): void
    {
        check_admin_referer('navira_schema_import', Runevel_Site::client_nonce_field('navira_schema_nonce'));
        $input = wp_unslash($_POST);
        $post_id = self::authorize($input);
        if (self::scalar($input, 'import_kind') === 'file') {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The authorized nonced per-post import validates upload error/tmp_name/is_uploaded_file/size immediately below and caps the read; PHP upload metadata is not user text.
            $file = $_FILES['schema_file'] ?? null;
            if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
                || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])
                || ($file['size'] ?? 0) < 1 || $file['size'] > Runevel_Schema_Graph::MAX_BYTES) {
                self::return_error($post_id, self::error('file', 'import'));
            }
            $raw = file_get_contents($file['tmp_name'], false, null, 0, Runevel_Schema_Graph::MAX_BYTES + 1);
            $candidate = is_string($raw) ? Runevel_Schema_Import::candidate_bytes($post_id, $raw)
                : self::error('file', 'import');
        } elseif (self::scalar($input, 'import_kind') === 'url') {
            $url = Runevel_Schema_Import::approved_url(self::scalar($input, 'import_url'));
            if ($url === null) {
                self::return_error($post_id, self::error('url', 'import'));
                return;
            }
            $candidate = Runevel_Schema_Import::public_url($post_id, $url,
                self::scalar($input, 'url_approved') === '1' ? $url : '');
        } else {
            $candidate = self::error('import_kind', 'import');
        }
        if (is_wp_error($candidate)) {
            self::return_error($post_id, $candidate);
        }
        $token = self::remember($post_id, $candidate, null);
        wp_safe_redirect(self::target($post_id, array('runevel_schema_ui' => $token)));
        exit;
    }

    private static function copy(string $key): string
    {
        return Runevel_Copy::text('seo.schema_editor.' . $key);
    }

    private static function caption(string $key): string
    {
        return '<span data-runevel-copy="' . esc_attr(Runevel_Copy::canonical_id('seo.schema_editor.' . $key)) . '">'
            . esc_html(self::copy($key)) . '</span>';
    }

    private static function editor_nodes(int $post_id, ?array $document, array $labels = array(), array $definitions = array()): array
    {
        $result = array();
        $prefix = home_url('/?p=' . $post_id) . '#runevel-schema-';
        foreach ($document['@graph'] ?? array() as $node) {
            $fields = array();
            foreach ($node as $property => $value) {
                if (in_array($property, array('@id', '@type'), true)) {
                    continue;
                }
                $kind = is_bool($value) ? 'boolean' : (is_int($value) || is_float($value) ? 'number' : 'text');
                if (is_string($value)) {
                    $template = Runevel_Schema_Graph::templates()[Runevel_Schema_Graph::type($node['@type'])] ?? array();
                    $kind = $template[$property] ?? (preg_match('~^https?://~i', $value) === 1 ? 'url' : 'text');
                }
                if (is_array($value) && array_key_exists('@value', $value)) {
                    $xsd = substr((string) $value['@type'], strlen('http://www.w3.org/2001/XMLSchema#'));
                    $kind = 'custom-' . (array('string' => 'text', 'decimal' => 'number', 'boolean' => 'boolean',
                        'anyURI' => 'url', 'date' => 'date', 'dateTime' => 'date')[$xsd] ?? 'text');
                    $value = $value['@value'];
                } elseif (is_array($value) && array_keys($value) === array('@id')) {
                    $kind = 'reference';
                    $value = $value['@id'];
                } elseif (is_array($value)) {
                    $all_refs = count(array_filter($value, static fn($item): bool => is_array($item)
                        && array_keys($item) === array('@id'))) === count($value);
                    $all_texts = count(array_filter($value, 'is_string')) === count($value);
                    $kind = $all_refs ? 'references' : ($all_texts ? 'texts' : 'typed_json');
                    $value = $all_refs ? implode("\n", array_column($value, '@id'))
                        : ($all_texts ? implode("\n", $value) : Runevel_Schema_Graph::serialize($value));
                }
                if (is_bool($value)) {
                    $value = $value ? 'true' : 'false';
                }
                $definition = $definitions[$node['@id']][$property] ?? array();
                $fields[] = array('property' => $property, 'label' => $labels[$node['@id']][$property] ?? '',
                    'kind' => $definition['kind'] ?? $kind, 'source' => $definition['source'] ?? 'literal', 'value' => (string) $value);
            }
            $result[] = array('key' => substr($node['@id'], strlen($prefix)),
                'type' => Runevel_Schema_Graph::type($node['@type']), 'fields' => $fields);
        }
        return $result;
    }

    private static function form_start(string $action, int $post_id, int $version, string $extra = ''): void
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Private form callers pass only literal data marker or multipart enctype.
        echo '<form class="runevel-schema-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" ' . $extra . '>';
        echo '<input type="hidden" name="action" value="runevel_schema_' . esc_attr($action) . '">';
        echo '<input type="hidden" name="post_id" value="' . esc_attr((string) $post_id) . '">';
        echo '<input type="hidden" name="expected_version" value="' . esc_attr((string) $version) . '">';
        wp_nonce_field('navira_schema_' . $action, 'runevel_schema_nonce');
    }

    private static function graph_details(string $key, ?array $document): void
    {
        $label = self::copy($key);
        // WordPress's emoji parser changes text nodes inside pre into images.
        // A readonly textarea preserves the exact Unicode JSON for review/copy.
        echo '<details class="runevel-schema-details"><summary>' . wp_kses_post(self::caption($key))
            . '</summary><textarea class="runevel-schema-json" readonly spellcheck="false" rows="'
            . ($document === null ? '2' : '12') . '" aria-label="' . esc_attr($label) . '">'
            . esc_textarea($document === null ? 'null' : (string) wp_json_encode($document,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</textarea></details>';
    }

    private static function ui_json_value($value, int $depth = 0): bool
    {
        if ($depth > 512) { return false; }
        if (is_array($value) || $value instanceof stdClass) {
            foreach ($value instanceof stdClass ? get_object_vars($value) : $value as $part) {
                if (!self::ui_json_value($part, $depth + 1)) { return false; }
            }
            return true;
        }
        return $value === null || is_bool($value) || is_int($value)
            || (is_float($value) && is_finite($value)) || (is_string($value) && preg_match('//u', $value) === 1);
    }

    private static function ui_payload(array $value): bool
    {
        if (array_diff(array('document', 'nodes', 'error'), array_keys($value)) || !is_array($value['nodes'])
            || !array_is_list($value['nodes']) || count($value['nodes']) > Runevel_Schema_Graph::MAX_NODES
            || !self::ui_json_value($value['nodes'])
            || ($value['error'] !== null && (!is_array($value['error']) || !is_string($value['error']['code'] ?? null)
                || !is_string($value['error']['field'] ?? null) || !is_int($value['error']['status'] ?? null)))) { return false; }
        if ($value['document'] !== null) {
            if (!is_array($value['document']) || !self::ui_json_value($value['document'])) { return false; }
            try { if (is_wp_error(Runevel_Schema_Graph::validate($value['document']))) { return false; } }
            catch (Throwable $error) { return false; }
        }
        foreach ($value['nodes'] as $node) {
            if (!is_array($node) || !is_string($node['key'] ?? null) || !is_string($node['type'] ?? null)
                || !is_array($node['fields'] ?? null) || !array_is_list($node['fields'])
                || count($node['fields']) > Runevel_Schema_Graph::MAX_PROPERTIES) { return false; }
            foreach ($node['fields'] as $field) {
                if (!is_array($field)) { return false; }
                foreach (array('property', 'label', 'kind', 'source', 'value') as $key) {
                    if (array_key_exists($key, $field) && !is_string($field[$key])) { return false; }
                }
            }
        }
        return true;
    }

    public static function render_pages(): void
    {
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $get = Runevel_Site::client_query_values(wp_unslash($_GET), array('navira_schema_batch', 'navira_schema_post', 'navira_schema_token'));
        $post_id = self::integer($get, 'navira_schema_post') ?? 0;
        $editable = $post_id > 0 && current_user_can('runevel_manage_settings') && current_user_can('edit_post', $post_id);
        $record = $editable ? Runevel_Schema_Store::read($post_id) : null;
        $source = $editable ? Runevel_Schema_Store::source_snapshot($post_id) : null;
        $raw_token = self::scalar($get, 'navira_schema_token');
        $token = sanitize_text_field($raw_token);
        $preview = null;
        if ($editable && $raw_token !== '') {
            $preview = $raw_token === $token && preg_match('/^[a-f0-9]{48}$/D', $token) === 1
                ? Runevel_Schema_Store::pending_preview($token) : self::error('token', 'preview', 409);
        }
        if (is_array($preview) && $preview['post_id'] !== $post_id) {
            $preview = self::error('token', 'preview', 409);
        }
        $raw_ui_token = Runevel_Site::client_field($get, 'navira_schema_ui');
        $ui_token = is_string($raw_ui_token) ? $raw_ui_token : '';
        $ui = $editable && preg_match('/^[a-f0-9]{48}$/D', $ui_token) === 1
            ? Runevel_Client_Options::get_transient(self::UI_PREFIX . $ui_token) : null;
        if (!is_array($ui) || ($ui['actor'] ?? null) !== get_current_user_id()
            || ($ui['blog'] ?? null) !== get_current_blog_id() || ($ui['post_id'] ?? null) !== $post_id || !self::ui_payload($ui)) {
            $ui = null;
        }
        if (is_array($ui) && is_array($ui['error'])) {
            $ui['nodes'] = self::form_nodes($post_id, $ui['nodes']);
            $ui['error']['field'] = self::error_field($ui['error']['field']);
        }
        $state = !current_user_can('runevel_manage_settings') || ($post_id > 0 && !$editable) ? 'readonly' : 'empty';
        if (is_wp_error($record) || is_wp_error($source) || is_wp_error($preview)) {
            $state = 'conflict';
        } elseif (is_array($ui) && is_array($ui['error'])) {
            $state = $ui['error']['status'] === 409 ? 'conflict' : 'error';
        } elseif (is_array($record)) {
            $batch = self::scalar($get, 'navira_schema_batch');
            if ((is_array($record['graph']) && $record['source_revision'] !== $source['sha256'])
                || ($batch !== '' && $record['last_batch'] !== $batch)) {
                $state = 'conflict';
            } elseif ($batch !== '' || is_array($record['graph'])) {
                $state = 'success';
            }
        }
        $status_copy = 'seo.state.' . $state;
        if (!in_array($state, array('readonly', 'conflict', 'error'), true)) {
            if (is_array($preview)) {
                $state = 'draft';
                $status_copy = 'seo.schema_editor.preview_note';
            } elseif (is_array($ui) && is_array($ui['document'])) {
                $state = 'draft';
                $status_copy = 'seo.schema_editor.import_candidate_note';
            }
        }
        echo '<section id="runevel-schema" class="runevel-seo-panel runevel-schema-editor" data-runevel-schema-state="'
            . esc_attr($state) . '" data-runevel-locale="' . esc_attr(Runevel_Copy::locale()) . '">';
        echo '<h2 data-runevel-copy="seo.section.structured_data">' . esc_html(Runevel_Copy::text('seo.section.structured_data')) . '</h2>';
        echo '<p data-runevel-copy="seo.help.structured_data">' . esc_html(Runevel_Copy::text('seo.help.structured_data')) . '</p>';
        echo '<p class="runevel-schema-note" data-runevel-copy="seo.note.schema">' . esc_html(Runevel_Copy::text('seo.note.schema')) . '</p>';
        echo '<p class="runevel-state runevel-schema-status" role="status" data-runevel-copy="' . esc_attr($status_copy) . '">'
            . esc_html(Runevel_Copy::text($status_copy)) . '</p>';
        if (is_array($ui) && is_array($ui['error'])) {
            $error_copy = match ($ui['error']['code']) {
                'navira_schema_required' => 'seo.error.schema_type',
                'navira_schema_import_curl' => 'error.php_curl',
                'navira_schema_import_html_parser' => 'error.php_dom',
                'navira_schema_import_dns', 'navira_schema_import_transport', 'navira_schema_import_response' => 'error.read_unavailable',
                default => 'seo.error.validation',
            };
            echo '<p class="runevel-schema-field-error" role="alert"><span data-runevel-copy="' . esc_attr($error_copy) . '">'
                . esc_html(Runevel_Copy::text($error_copy)) . '</span><br><span data-runevel-copy="seo.schema_editor.technical_details">'
                . esc_html(self::copy('technical_details')) . '</span>: <code>' . esc_html($ui['error']['field'])
                . '</code> <code>' . esc_html($ui['error']['code']) . '</code></p>';
        }
        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '#runevel-schema" class="runevel-schema-target">'
            . '<input type="hidden" name="page" value="runevel"><input type="hidden" name="view" value="pages">';
        echo '<label>' . wp_kses_post(self::caption('choose_page')) . '<input type="number" min="1" name="runevel_schema_post" value="'
            . ($post_id > 0 ? esc_attr((string) $post_id) : '') . '"></label>';
        echo '<button class="button" type="submit" data-runevel-copy="seo.schema_editor.open_editor">' . esc_html(self::copy('open_editor')) . '</button></form>';
        if (!$editable || !is_array($record) || !is_array($source)) {
            echo '</section>';
            return;
        }
        echo '<h3>' . esc_html(str_replace('&', '&amp;', (string) ($source['post']->post_title))) . '</h3><p>' . wp_kses_post(self::caption('version'))
            . ': <strong>' . esc_html((string) $record['version']) . '</strong> · <a href="'
            . esc_url((string) get_permalink($source['post'])) . '" target="_blank" rel="noopener">'
            . esc_html(Runevel_Copy::text('action.open_page')) . '</a></p>';
        if (is_array($preview)) {
            echo '<div class="runevel-schema-preview"><p>' . wp_kses_post(self::caption('preview_note')) . '</p>';
            self::graph_details('graph_before', $preview['before_graph']);
            self::graph_details('graph_after', $preview['after_graph']);
            self::form_start('confirm', $post_id, $record['version']);
            echo '<input type="hidden" name="token" value="' . esc_attr($preview['token']) . '">';
            echo '<label class="runevel-schema-choice"><input type="checkbox" name="own_content_verified" value="1" required> '
                . wp_kses_post(self::caption('own_content_confirm')) . '</label>';
            echo '<button class="button button-primary" type="submit">' . esc_html(Runevel_Copy::text('seo.action.approve')) . '</button></form></div>';
        }
        $document = is_array($preview) ? $preview['after_graph'] : ($ui['document'] ?? $record['graph']);
        $labels = is_array($preview) ? $preview['after_editor_labels'] : $record['editor_labels'];
        $definitions = is_array($preview) ? $preview['after_editor_fields'] : $record['editor_fields'];
        $nodes = is_array($ui) && !empty($ui['nodes']) ? $ui['nodes'] : self::editor_nodes($post_id, $document, $labels, $definitions);
        $labels = array();
        foreach (Runevel_Copy::message_ids() as $message_id) {
            if (str_starts_with($message_id, 'seo.schema_editor.')) {
                $labels[substr($message_id, strlen('seo.schema_editor.'))] = Runevel_Copy::text($message_id);
            }
        }
        foreach (Runevel_Copy::aliases() as $alias => $message_id) {
            if (str_starts_with($alias, 'seo.schema_editor.')) {
                $labels[substr($alias, strlen('seo.schema_editor.'))] = Runevel_Copy::text($message_id);
            }
        }
        $enum_ids = array();
        $enum_labels = array();
        foreach (array('schema_types', 'schema_properties', 'schema_boolean') as $map_name) {
            $enum_ids[$map_name] = Runevel_Copy::map($map_name);
            $enum_labels[$map_name] = array_map(static fn(string $id): string => Runevel_Copy::text($id), $enum_ids[$map_name]);
        }
        $configuration = array('post_id' => $post_id, 'id_prefix' => home_url('/?p=' . $post_id) . '#runevel-schema-',
            'native_values' => array('native_title' => $source['post']->post_title,
                'native_excerpt' => $source['post']->post_excerpt, 'native_url' => (string) get_permalink($source['post']),
                'native_date_published' => Runevel_Schema_Graph::cms_date($source['post']) ?? '',
                'native_date_modified' => Runevel_Schema_Graph::cms_date($source['post'], true) ?? ''),
            'nodes' => $nodes, 'templates' => Runevel_Schema_Graph::templates(),
            'types' => Runevel_Schema_Graph::vocabulary()['types'],
            'properties' => array_keys(Runevel_Schema_Graph::vocabulary()['properties']), 'labels' => $labels,
            'copy_ids' => Runevel_Copy::aliases(), 'enum_ids' => $enum_ids, 'enum_labels' => $enum_labels,
            'property_label' => Runevel_Copy::text('seo.field.schema_property'),
            'value_label' => Runevel_Copy::text('seo.field.schema_value'),
            'type_label' => Runevel_Copy::text('seo.field.schema_type'),
            'add_label' => Runevel_Copy::text('action.add_object'),
            'loading_label' => Runevel_Copy::text('seo.state.loading'));
        self::form_start('preview', $post_id, $record['version'], 'data-runevel-schema-edit');
        echo '<input type="hidden" name="editor_json" value="">';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- serialize() uses JSON_HEX_TAG/AMP/APOS/QUOT; HTML escaping would corrupt the application/json document.
        echo '<script type="application/json" data-runevel-schema-config>' . Runevel_Schema_Graph::serialize($configuration) . '</script>';
        echo '<div data-runevel-schema-nodes></div><div class="runevel-schema-add">';
        echo '<label>' . wp_kses_post(self::caption('template')) . '<select data-runevel-schema-template>';
        foreach (array_keys(Runevel_Schema_Graph::templates()) as $type) {
            $copy_id = Runevel_Copy::map('schema_types')[$type] ?? 'seo.field.schema_type';
            echo '<option value="' . esc_attr($type) . '" data-runevel-copy="' . esc_attr($copy_id)
                . '">' . esc_html(Runevel_Copy::text($copy_id)) . '</option>';
        }
        echo '<option value="generic" data-runevel-copy="seo.schema_editor.generic_type">' . esc_html(self::copy('generic_type')) . '</option></select></label>';
        echo '<button class="button" type="button" data-runevel-schema-add>' . esc_html(Runevel_Copy::text('action.add_object')) . '</button></div>';
        echo '<p>' . wp_kses_post(self::caption('custom_help')) . '</p>';
        echo '<label class="runevel-schema-choice"><input type="checkbox" name="clear" value="1"> '
            . wp_kses_post(self::caption('clear_schema')) . '</label>';
        echo '<noscript><p>' . wp_kses_post(self::caption('no_javascript')) . '</p></noscript>';
        echo '<button class="button button-primary" type="submit">' . esc_html(Runevel_Copy::text('seo.action.preview')) . '</button></form>';
        self::graph_details('technical_details', $document);
        self::render_import($post_id, $record['version']);
        if (is_string($record['last_batch'])) {
            self::form_start('rollback', $post_id, $record['version']);
            echo '<input type="hidden" name="batch_id" value="' . esc_attr($record['last_batch']) . '">';
            echo '<button class="button" type="submit">' . esc_html(Runevel_Copy::text('seo.action.rollback')) . '</button></form>';
        }
        echo '</section>';
    }

    private static function render_import(int $post_id, int $version): void
    {
        echo '<div class="runevel-schema-import"><p>' . wp_kses_post(self::caption('import_candidate_note')) . '</p>';
        self::form_start('import', $post_id, $version, 'enctype="multipart/form-data"');
        echo '<input type="hidden" name="import_kind" value="file"><div class="runevel-file-control">'
            . '<label id="runevel-schema-import-file-label" for="runevel-schema-import-file" data-runevel-copy="seo.field.import_file">'
            . esc_html(Runevel_Copy::text('seo.field.import_file')) . '</label>'
            . '<label for="runevel-schema-import-file" class="button runevel-file-picker"><span data-runevel-copy="action.choose_file">'
            . esc_html(Runevel_Copy::text('action.choose_file'))
            . '</span><input id="runevel-schema-import-file" type="file" name="schema_file" accept=".json,.jsonld,application/ld+json,application/json"'
            . ' aria-labelledby="runevel-schema-import-file-label" aria-describedby="runevel-schema-import-file-name" required></label>'
            . '<span id="runevel-schema-import-file-name" class="runevel-file-name" data-runevel-copy="common.none" role="status" aria-live="polite">'
            . esc_html(Runevel_Copy::text('common.none')) . '</span></div>';
        echo '<button class="button" type="submit">' . esc_html(Runevel_Copy::text('action.check_file')) . '</button></form>';
        self::form_start('import', $post_id, $version);
        echo '<input type="hidden" name="import_kind" value="url"><label>' . wp_kses_post(self::caption('public_url'))
            . '<input type="url" name="import_url" required></label>';
        echo '<label class="runevel-schema-choice"><input type="checkbox" name="url_approved" value="1" required> '
            . wp_kses_post(self::caption('url_confirm')) . '</label>';
        echo '<button class="button" type="submit">' . esc_html(Runevel_Copy::text('seo.action.preview')) . '</button></form></div>';
    }
}
