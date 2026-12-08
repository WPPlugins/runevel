<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Native Pages manager: every write passes the existing preview/approval store. */
final class Runevel_Redirect_UI
{
    private const UI_PREFIX = 'navira_redirect_ui_';
    private const ACTIONS = array('preview', 'approve', 'apply', 'rollback', 'import', 'export', 'purge', 'proposal');
    private const PRO_ACTIONS = array('bulk', 'category_manage', 'origins', 'missing', 'site_response_headers', 'log_policy', 'log_purge_selection', 'log_export',
        'native_import_report', 'native_import_preview', 'native_import_file_report', 'native_import_file_preview',
        'debug', 'export_server', 'check_server', 'sync_server');
    private const RULES_PER_PAGE = 100;
    private static int $form_sequence = 0;

    public static function register(): void
    {
        foreach (self::ACTIONS as $action) {
            Runevel_Site::register_client_action('admin_post_runevel_redirect_' . $action, array(__CLASS__, 'handle'));
        }
        if (RUNEVEL_EDITION === 'pro') {
            Runevel_Site::register_client_action('wp_ajax_runevel_redirect_target_search', array(__CLASS__, 'search_targets'));
            Runevel_Site::register_client_action('wp_ajax_runevel_redirect_log_search', array(__CLASS__, 'search_log'));
            foreach (self::PRO_ACTIONS as $action) {
                Runevel_Site::register_client_action('admin_post_runevel_redirect_' . $action, array(__CLASS__, 'handle'));
            }
        }
        add_action('admin_enqueue_scripts', array(__CLASS__, 'assets'));
        add_action('deactivate_plugin', array(Runevel_Redirect_Apache::class, 'on_deactivation'));
        add_action('updated_option', array(Runevel_Redirect_Apache::class, 'on_plugins_updated'), 10, 3);
    }

    public static function assets(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only local admin asset selection using closed literal page/view values; no state-changing request is processed here.
        if (isset($_GET['page'], $_GET['view']) && in_array($_GET['page'], array('runevel', 'navira'), true) && $_GET['view'] === 'pages') {
            wp_enqueue_script('runevel-redirect-editor', RUNEVEL_URL . 'assets/runevel-redirect-editor.js', array(), RUNEVEL_VERSION, true);
        }
    }

    public static function search_targets(): void
    {
        if (RUNEVEL_EDITION !== 'pro' || !current_user_can('runevel_manage_settings')
            || !check_ajax_referer('runevel_redirect_target_search', 'nonce', false)) {
            wp_send_json_error(null, 403);
        }

        $term = isset($_POST['term']) && is_string($_POST['term'])
            ? trim(sanitize_text_field(wp_unslash($_POST['term']))) : '';
        if ($term === '' || strlen($term) > 320) { wp_send_json_error(null, 400); }

        $types = array_filter(get_post_types(array('public' => true), 'objects'), 'is_post_type_viewable');
        unset($types['attachment']);
        if ($types === array()) { wp_send_json_success(array()); }
        $args = array('post_type' => array_keys($types), 'post_status' => 'publish',
            'has_password' => false, 'numberposts' => 8, 'ignore_sticky_posts' => true,
            'update_post_meta_cache' => false, 'update_post_term_cache' => false);
        $posts = array();
        if (ctype_digit($term) && (int) $term > 0) {
            $posts = get_posts($args + array('p' => (int) $term));
        }
        $slug = sanitize_title($term);
        if ($slug !== '') {
            $posts = array_merge($posts, get_posts($args + array('name' => $slug)));
        }
        $posts = array_merge($posts, get_posts($args + array('s' => $term, 'search_columns' => array('post_title'))));

        $results = array();
        foreach ($posts as $post) {
            if ($post->post_status !== 'publish' || $post->post_password !== '' || !isset($types[$post->post_type])) { continue; }
            $url = get_permalink($post);
            if (!is_string($url) || strlen($url) > 1024 || str_contains($url, '#')) { continue; }
            [$address, $query] = array_pad(explode('?', $url, 2), 2, null);
            $path = Runevel_Redirect_Model::editor_source($address, 'exact');
            if (is_wp_error($path) || Runevel_Redirect_Model::protected_path($path)
                || ($query !== null && is_wp_error(Runevel_Redirect_Model::query_condition($query)))) { continue; }

            $title = trim(wp_strip_all_tags(get_the_title($post)));
            $results[$post->ID] = array('label' => ($title !== '' ? $title . ' · ' : '') . '#' . $post->ID, 'url' => $url);
            if (count($results) === 8) { break; }
        }
        wp_send_json_success(array_values($results));
    }

    public static function search_log(): void
    {
        if (RUNEVEL_EDITION !== 'pro' || !current_user_can('runevel_manage_settings')
            || !check_ajax_referer('runevel_redirect_log_search', 'nonce', false)) {
            wp_send_json_error(null, 403);
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- lookup() applies the exact same-origin path validator before using the value.
        $source = is_string($_POST['path'] ?? null) ? wp_unslash($_POST['path']) : '';
        if ($source === '' || strlen($source) > 1024) { wp_send_json_error(null, 400); }
        $found = Runevel_Redirect_Log::lookup($source);
        if (is_wp_error($found)) {
            wp_send_json_error(null, $found->get_error_code() === 'navira_redirect_log_search_path' ? 400 : 503);
        }
        wp_send_json_success($found);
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

    private static function lines(string $value): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $value) ?: array()),
            static fn($line) => $line !== ''));
    }

    private static function target(array $extra = array(), string $section = 'runevel-redirects'): string
    {
        return add_query_arg(array_merge(array('page'=>'runevel','view'=>'pages','runevel_redirects_open'=>'1'), $extra),
            admin_url('admin.php')) . '#' . $section;
    }

    public static function rule_url(string $id): string
    {
        return self::target(array('runevel_redirect_rule' => $id), 'runevel-redirect-editor');
    }

    public static function post_url(int $post_id): string
    {
        return self::target(array('runevel_redirect_post' => $post_id), 'runevel-redirect-editor');
    }

    private static function return_to(array $extra, string $section = 'runevel-redirects'): void
    {
        wp_safe_redirect(self::target($extra, $section));
        exit;
    }

    private static function remember(string $event, ?WP_Error $error = null, array $draft = array(),
        ?array $checked_record = null, ?array $server_check = null): string
    {
        $record = $checked_record ?? Runevel_Redirect_Store::read();
        $token = bin2hex(random_bytes(24));
        $data = $error === null ? array() : $error->get_error_data();
        $value = array('actor'=>get_current_user_id(),'blog'=>get_current_blog_id(),
            'origin'=>Runevel_Redirect_Model::origin(),'event'=>$event,'draft'=>$draft,
            'record_sha256'=>is_wp_error($record) ? null : hash('sha256', $record['_raw'] ?? ''),
            'version'=>is_wp_error($record) ? null : $record['version'],
            'error'=>$error === null ? null : array('code'=>$error->get_error_code(),
                'status'=>is_array($data) ? (int)($data['status'] ?? 400) : 400));
        if ($server_check !== null) {
            $value['server_check'] = $server_check;
        }
        if (!Runevel_Client_Options::set_transient(self::UI_PREFIX . $token, $value, 10 * MINUTE_IN_SECONDS)) {
            wp_die(esc_html(Runevel_Copy::text('seo.state.error')), '', array('response'=>503));
        }
        return $token;
    }

    private static function fail(WP_Error $error, bool $remember = true, array $extra = array()): void
    {
        if (!$remember || in_array((int) ($error->get_error_data()['status'] ?? 0), array(401, 403), true)) {
            Runevel_Site::reject_request($error);
            return;
        }
        // Invalid submitted URLs/queries are never retained in a server UI cache.
        self::return_to(array_merge($extra, array('runevel_redirect_ui' => self::remember('error', $error))));
    }

    private static function additional_sources(array $input): array|WP_Error
    {
        if (!array_key_exists('additional_sources', $input)) { return array(); }
        $posted = $input['additional_sources'];
        if (RUNEVEL_EDITION !== 'pro' || !is_array($posted) || count($posted) >= self::RULES_PER_PAGE) {
            return Runevel_Redirect_Model::error('additional_sources');
        }
        $sources = array();
        foreach ($posted as $row) {
            if (!is_array($row) || !is_string($row['source'] ?? null) || !is_string($row['mode'] ?? null)
                || $row['mode'] === 'site' || (isset($row['ignore_case']) && $row['ignore_case'] !== '1')) {
                return Runevel_Redirect_Model::error('additional_sources');
            }
            $source = trim($row['source']);
            if ($source === '') { continue; }
            $path = Runevel_Redirect_Model::editor_source($source, $row['mode']);
            if (is_wp_error($path)) { return $path; }
            $sources[] = array('source' => $path, 'mode' => $row['mode'], 'ignore_case' => isset($row['ignore_case']));
        }
        return $sources;
    }

    /** Build one edit or a group against the current version; preserve all other rules. */
    private static function edited_rules(array $input, array $record)
    {
        $id = self::scalar($input, 'rule_id');
        $selected = null;
        foreach ($record['rules'] as $rule) {
            if ($rule['id'] === $id) { $selected = $rule; break; }
        }
        if ($id !== '' && $selected === null) { return Runevel_Redirect_Model::error('version', 409); }
        $rules = array_values(array_filter($record['rules'], static fn($r) => $r['id'] !== $id));
        if (self::scalar($input, 'remove') === '1' && $selected !== null) {
            return array('rules' => $rules, 'samples' => null);
        }
        $additional = self::additional_sources($input);
        if (is_wp_error($additional)) { return $additional; }
        if ($selected === null && $additional === array() && self::scalar($input,'source') === '' && self::scalar($input,'target') === '') {
            return array('rules' => $rules, 'samples' => null);
        }
        $status = self::integer($input, 'status');
        $priority = self::integer($input, 'priority');
        if ($status === null || $priority === null
            || (RUNEVEL_EDITION !== 'pro' && in_array($status, Runevel_Redirect_Model::PRO_EXTRA_STATUSES, true)
                && ($selected['status'] ?? null) !== $status)) { return Runevel_Redirect_Model::error('rule'); }
        $mode = self::scalar($input, 'mode');
        $source = self::scalar($input, 'source');
        if (RUNEVEL_EDITION === 'pro') {
            $source = Runevel_Redirect_Model::editor_source(trim($source), $mode);
            if (is_wp_error($source)) { return $source; }
        }
        $target = self::scalar($input, 'target');
        if (RUNEVEL_EDITION !== 'pro' && str_contains($target, '?') && ($selected['target'] ?? '') !== $target) {
            return Runevel_Redirect_Model::error('target');
        }
        $query_mode = self::scalar($input, 'query_mode');
        if (RUNEVEL_EDITION !== 'pro' && $query_mode === 'preserve_lowercase'
            && ($selected['query_mode'] ?? '') !== $query_mode) {
            return Runevel_Redirect_Model::error('query_mode');
        }
        if (RUNEVEL_EDITION !== 'pro' && in_array($mode, Runevel_Redirect_Model::LITERAL_MATCH_MODES, true)
            && ($mode !== ($selected['mode'] ?? null) || $source !== ($selected['source'] ?? null)
                || (str_contains($target, Runevel_Redirect_Model::PATH_REMAINDER)
                    && !str_contains($selected['target'] ?? '', Runevel_Redirect_Model::PATH_REMAINDER)))) {
            return Runevel_Redirect_Model::error('rule');
        }
        $rules[] = array('mode'=>$mode,'source'=>$source,
            'target'=>$target,'status'=>$status,'priority'=>$priority,
            // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Redirect URL-path exceptions for rule/CSV/editor data; this array is never passed to a WordPress query.
            'enabled'=>self::scalar($input,'enabled') === '1','exclude'=>self::lines(self::scalar($input,'exclude')),
            'query_mode'=>$query_mode, 'query_allowlist'=>$query_mode === 'allowlist'
                ? self::lines(self::scalar($input,'query_allowlist')) : array());
        $last = array_key_last($rules);
        if (RUNEVEL_EDITION === 'pro' && array_key_exists('cache_seconds', $input) && $input['cache_seconds'] !== '') {
            $seconds = self::integer($input, 'cache_seconds');
            if (!Runevel_Redirect_Model::valid_cache_seconds($seconds)) { return Runevel_Redirect_Model::error('cache_seconds'); }
            $rules[$last]['cache_seconds'] = $seconds;
        } elseif ((RUNEVEL_EDITION !== 'pro' || !array_key_exists('cache_seconds', $input)) && isset($selected['cache_seconds'])
            && !Runevel_Redirect_Model::terminal_status($status) && $mode !== 'site') {
            $rules[$last]['cache_seconds'] = $selected['cache_seconds'];
        }
        $header_key = Runevel_Redirect_Response_Headers::FIELD;
        if (RUNEVEL_EDITION === 'pro' && array_key_exists($header_key, $input)) {
            $headers = is_string($input[$header_key]) ? Runevel_Redirect_Response_Headers::parse($input[$header_key])
                : Runevel_Redirect_Model::error('response_headers');
            if (is_wp_error($headers)) { return $headers; }
            if ($headers !== array()) { $rules[$last][$header_key] = $headers; }
        } elseif (isset($selected[$header_key])) {
            $rules[$last][$header_key] = $selected[$header_key];
        }
        if (RUNEVEL_EDITION === 'pro' && array_key_exists('legal_notice', $input)) {
            $rules[$last]['legal_notice'] = $input['legal_notice'];
        } elseif ($status === 451 && isset($selected['legal_notice'])) {
            $rules[$last]['legal_notice'] = $selected['legal_notice'];
        }
        if (RUNEVEL_EDITION === 'pro' && array_key_exists('query_match_mode', $input)) {
            if (!in_array($input['query_match_mode'], array('any', 'exact'), true)
                || ($input['query_match_mode'] === 'exact' && !is_string($input['match_query'] ?? null))) {
                return Runevel_Redirect_Model::error('query');
            }
            if ($input['query_match_mode'] === 'exact') { $rules[$last]['match_query'] = trim($input['match_query']); }
        } elseif (isset($selected['match_query'])) {
            $rules[$last]['match_query'] = $selected['match_query'];
        }
        if (RUNEVEL_EDITION === 'pro' && array_key_exists('case_mode', $input)) {
            if (!in_array($input['case_mode'], array('sensitive', 'insensitive'), true)) {
                return Runevel_Redirect_Model::error('case_mode');
            }
            if ($input['case_mode'] === 'insensitive') { $rules[$last]['ignore_case'] = true; }
        } elseif ($mode !== 'site' && isset($selected['ignore_case'])) {
            $rules[$last]['ignore_case'] = true;
        }
        if (RUNEVEL_EDITION === 'pro' && array_key_exists('condition', $input)) {
            $condition = $input['condition'];
            if ($condition !== '' && !Runevel_Redirect_Model::valid_condition_id($condition)) {
                return Runevel_Redirect_Model::error('condition');
            }
            if ($condition !== '') { $rules[$last]['condition'] = $condition; }
        } elseif (isset($selected['condition'])) {
            $rules[$last]['condition'] = $selected['condition'];
        }
        if (RUNEVEL_EDITION === 'pro' && self::scalar($input, 'request_conditions_present') === '1') {
            $rows = $input['request_conditions'] ?? array();
            $conditions = is_array($rows) ? Runevel_Redirect_Request_Conditions::normalize(array_values($rows))
                : Runevel_Redirect_Model::error('request_conditions');
            if (is_wp_error($conditions)) { return $conditions; }
            if ($conditions !== array()) { $rules[$last]['request_conditions'] = $conditions; }
        } elseif (isset($selected['request_conditions'])) {
            $rules[$last]['request_conditions'] = $selected['request_conditions'];
        }
        foreach (Runevel_Redirect_Model::SCHEDULE_FIELDS as $field) {
            if (RUNEVEL_EDITION !== 'pro' || !array_key_exists($field, $input)) {
                if (isset($selected[$field])) { $rules[$last][$field] = $selected[$field]; }
                continue;
            }
            $value = $input[$field];
            if ($value === '') { continue; }
            $timestamp = is_string($value) ? Runevel_Redirect_Model::schedule_time($value) : null;
            if ($timestamp === null) { return Runevel_Redirect_Model::error('schedule'); }
            $rules[$last][$field] = $timestamp;
        }
        $category = $selected['category'] ?? '';
        if (RUNEVEL_EDITION === 'pro' && array_key_exists('category', $input)) {
            $category = self::posted_category($input, 'category');
            if ($category === null) { return Runevel_Redirect_Model::error('category'); }
        }
        if ($category !== '') { $rules[$last]['category'] = $category; }
        if (RUNEVEL_EDITION === 'pro' && array_key_exists('audience', $input)) {
            $rules[$last]['audience'] = self::scalar($input, 'audience');
        } elseif (isset($selected['audience'])) {
            $rules[$last]['audience'] = $selected['audience'];
        }
        $alternate = RUNEVEL_EDITION === 'pro' && array_key_exists('signed_in_target', $input)
            ? self::scalar($input, 'signed_in_target')
            : ($selected['signed_in_target'] ?? '');
        if ($alternate !== '' && (!Runevel_Redirect_Model::terminal_status($status) && $mode !== 'site'
            && ($rules[$last]['audience'] ?? 'everyone') === 'everyone')) {
            $rules[$last]['signed_in_target'] = $alternate;
        } elseif (RUNEVEL_EDITION === 'pro' && self::scalar($input, 'signed_in_target') !== '') {
            return Runevel_Redirect_Model::error('target');
        }
        if ($additional === array()) { return array('rules' => $rules, 'samples' => null); }
        if (isset($rules[$last]['match_query'])) {
            $query = Runevel_Redirect_Model::query_condition($rules[$last]['match_query']);
            if (is_wp_error($query)) { return $query; }
            $rules[$last]['match_query'] = $query;
        }
        $group = array($rules[$last]);
        foreach ($additional as $source_rule) {
            $group[] = array_replace($rules[$last], $source_rule);
        }
        $examples = self::selected_samples(array('bulk_samples' => self::scalar($input, 'samples')), $group);
        return is_wp_error($examples) ? $examples
            : array('rules' => array_merge(array_slice($rules, 0, $last), $group), 'samples' => $examples);
    }

    private static function posted_category(array $input, string $field): ?string
    {
        return is_string($input[$field] ?? null) ? Runevel_Redirect_Model::category_path($input[$field]) : null;
    }

    /** Use the same site and pattern matcher as the normal redirect preview. */
    private static function selected_samples(array $input, array $rules): array|WP_Error
    {
        $samples = self::lines(self::scalar($input, 'bulk_samples'));
        if (count($samples) > self::RULES_PER_PAGE) {
            return Runevel_Redirect_Model::error('samples');
        }
        $sample_paths = array();
        foreach ($samples as $sample) {
            $request = Runevel_Redirect_Model::trace(array(), $sample);
            if (is_wp_error($request)) { return $request; }
            $path = wp_parse_url($request['terminal'], PHP_URL_PATH);
            if (!is_string($path) || !empty($request['protected'])) {
                return Runevel_Redirect_Model::error('bulk_examples');
            }
            $query = wp_parse_url($request['terminal'], PHP_URL_QUERY);
            $sample_paths[] = array($path, is_string($query) ? $query : '');
        }
        foreach ($rules as $rule) {
            if ($rule['mode'] === 'exact') {
                $samples[] = Runevel_Redirect_Model::source_example($rule);
                continue;
            }
            $matches = array_filter($sample_paths, static fn(array $sample): bool =>
                Runevel_Redirect_Model::source_matches($rule, $sample[0], $sample[1]));
            if ($matches === array()) {
                return Runevel_Redirect_Model::error('bulk_examples');
            }
        }
        return array_values(array_unique($samples));
    }

    private static function archive_rules(array $record, array $removed): array
    {
        $trash = $record['trash'] ?? array();
        $removed_at = time();
        foreach ($removed as $rule) {
            $trash[] = array('id' => hash('sha256', $record['version'] . ':' . $rule['id']),
                'removed_at' => $removed_at, 'rule' => $rule);
        }
        return $trash;
    }

    private static function restore_rules(array $record, array $selected, array $input): array|WP_Error
    {
        $trash = array();
        $rules = array_column($record['rules'], null, 'id');
        $restored = array();
        foreach ($record['trash'] ?? array() as $entry) {
            if (!isset($selected[$entry['id']])) {
                $trash[] = $entry;
                continue;
            }
            unset($selected[$entry['id']]);
            $rule = $entry['rule'];
            if (isset($rules[$rule['id']])) {
                return Runevel_Redirect_Model::error('trash_conflict');
            }
            $rules[$rule['id']] = $rule;
            $restored[] = $rule;
        }
        if ($selected !== array()) {
            return Runevel_Redirect_Model::error('version', 409);
        }
        $samples = self::selected_samples($input, $restored);
        return is_wp_error($samples) ? $samples : array('rules' => array_values($rules), 'samples' => $samples, 'trash' => $trash);
    }

    /** Build one complete candidate from selected rules and the currently approved settings. */
    private static function bulk_changes(array $input, array $record): array|WP_Error
    {
        $ids = $input['bulk_rule_ids'] ?? null;
        $operation = self::scalar($input, 'bulk_operation');
        if (!in_array($operation, array('activate', 'deactivate', 'remove', 'restore', 'category', 'target'), true)
            || !is_array($ids) || !array_is_list($ids) || $ids === array() || count($ids) > self::RULES_PER_PAGE) {
            return Runevel_Redirect_Model::error('bulk_selection');
        }
        $selected = array();
        foreach ($ids as $id) {
            if (!is_string($id) || preg_match('/^[a-f0-9]{64}$/D', $id) !== 1 || isset($selected[$id])) {
                return Runevel_Redirect_Model::error('bulk_selection');
            }
            $selected[$id] = true;
        }
        if ($operation === 'restore') {
            return self::restore_rules($record, $selected, $input);
        }
        $rules = $changed = array();
        $enabled = $operation === 'activate';
        $category = $operation === 'category' ? self::posted_category($input, 'bulk_category') : '';
        if ($category === null) { return Runevel_Redirect_Model::error('category'); }
        $target = $operation === 'target' ? trim(self::scalar($input, 'bulk_target')) : '';
        if ($operation === 'target' && $target === '') { return Runevel_Redirect_Model::error('bulk_target'); }
        foreach ($record['rules'] as $rule) {
            $id = $rule['id'];
            if (!isset($selected[$id])) {
                $rules[] = $rule;
                continue;
            }
            unset($selected[$id]);
            if ($operation === 'category') {
                if (($rule['category'] ?? '') !== $category) {
                    $changed[] = $rule;
                    if ($category === '') {
                        unset($rule['category']);
                    } else {
                        $rule['category'] = $category;
                    }
                }
                $rules[] = $rule;
            } elseif ($operation === 'remove') {
                $changed[] = $rule;
            } elseif ($operation === 'target') {
                if (Runevel_Redirect_Model::terminal_status($rule['status'])) { return Runevel_Redirect_Model::error('bulk_target_status'); }
                if ($rule['target'] !== $target) {
                    $changed[] = $rule;
                    $rule['target'] = $target;
                }
                $rules[] = $rule;
            } else {
                if (($rule['enabled'] ?? true) !== $enabled) {
                    $changed[] = $rule;
                    $rule['enabled'] = $enabled;
                }
                $rules[] = $rule;
            }
        }
        if ($selected !== array()) {
            return Runevel_Redirect_Model::error('version', 409);
        }
        if ($changed === array()) {
            return Runevel_Redirect_Model::error('bulk_no_changes');
        }
        $samples = self::selected_samples($input, $changed);
        $trash = $operation === 'remove' ? self::archive_rules($record, $changed) : null;
        return is_wp_error($samples) ? $samples : array('rules' => $rules, 'samples' => $samples, 'trash' => $trash);
    }

    private static function category_change(array $input, array $record): array|WP_Error
    {
        $operation = self::scalar($input, 'category_operation');
        $catalog = $record['categories'] ?? array();
        $rules = $record['rules'];
        $trash = $record['trash'] ?? array();
        $options = self::category_options(array_merge($rules, array_column($trash, 'rule')), $catalog);
        $path = $operation === 'remove' ? '' : self::posted_category($input, 'category_new');
        if ($path === null || ($path === '' && $operation !== 'remove')
            || !in_array($operation, array('add', 'rename', 'remove'), true)) {
            return Runevel_Redirect_Model::error('category');
        }
        $key = mb_strtolower($path, 'UTF-8');
        if ($operation === 'add') {
            if (isset($options[$key])) { return Runevel_Redirect_Model::error('category_exists'); }
            $catalog[] = $path;
            return array('rules' => $rules, 'trash' => $trash, 'catalog' => $catalog);
        }
        $branch = Runevel_Redirect_Model::category_path(self::scalar($input, 'category_old'));
        $branch_key = mb_strtolower($branch ?? '', 'UTF-8');
        if (!isset($options[$branch_key])) { return Runevel_Redirect_Model::error('category'); }
        if ($operation === 'rename' && $key !== $branch_key
            && (isset($options[$key]) || str_starts_with($key, $branch_key . '/'))) {
            return Runevel_Redirect_Model::error('category_exists');
        }
        $levels = count(explode('/', $branch));
        $replace = static function (string $current) use ($branch_key, $path, $levels): string {
            $key = mb_strtolower($current, 'UTF-8');
            if ($key !== $branch_key && !str_starts_with($key, $branch_key . '/')) {
                return $current;
            }
            if ($path === '') { return ''; }
            return implode('/', array_merge(array($path), array_slice(explode('/', $current), $levels)));
        };
        $update = static function (array $rule) use ($replace): array {
            $next = $replace($rule['category'] ?? '');
            if ($next === '') {
                unset($rule['category']);
            } else {
                $rule['category'] = $next;
            }
            return $rule;
        };
        foreach ($trash as &$entry) { $entry['rule'] = $update($entry['rule']); }
        unset($entry);
        return array('rules' => array_map($update, $rules), 'trash' => $trash,
            'catalog' => array_values(array_filter(array_map($replace, $catalog), static fn(string $value): bool => $value !== '')));
    }

    public static function handle(): void
    {
        $input = wp_unslash($_POST);
        $hookAction = Runevel_Site::legacy_client_action(self::scalar($input, 'action'));
        $action = str_starts_with($hookAction, 'navira_redirect_') ? substr($hookAction, strlen('navira_redirect_')) : '';
        $pro_action = RUNEVEL_EDITION === 'pro' && in_array($action, self::PRO_ACTIONS, true);
        if ((!$pro_action && !in_array($action, self::ACTIONS, true))
            || !current_user_can('runevel_manage_settings')) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response'=>403));
        }
        $remember_error = in_array($action, array('bulk', 'category_manage', 'origins', 'missing', 'site_response_headers', 'log_policy', 'log_purge_selection',
            'native_import_report', 'native_import_preview', 'native_import_file_report', 'native_import_file_preview', 'preview', 'import'), true);
        check_admin_referer('navira_redirect_' . $action, Runevel_Site::client_nonce_field('navira_redirect_nonce'));
        if ($action === 'log_export') {
            self::download_log($input);
            return;
        }
        if ($action === 'debug') {
            $mode = self::scalar($input, 'debug_mode');
            if (!in_array($mode, array('enable', 'disable'), true)) {
                wp_die(esc_html(Runevel_Copy::text('seo.error.validation')), '', array('response' => 400));
            }
            if (!Runevel_Redirect_Debug::set_active($mode === 'enable')) {
                wp_die(esc_html(Runevel_Copy::text('seo.state.error')), '', array('response' => 503));
            }
            self::return_to(array());
        }
        $record = Runevel_Redirect_Store::read();
        if (is_wp_error($record)) { self::fail($record, $remember_error); }
        $version = self::integer($input, 'expected_version');
        if ($version === null || $version !== $record['version']) {
            if ($action === 'native_import_file_preview') {
                self::fail(Runevel_Redirect_Model::error('native_import_file_changed', 409), true, array('runevel_redirect_native_open' => '1'));
                return;
            }
            self::fail(Runevel_Redirect_Model::error('version', 409), $remember_error);
            return;
        }
        if ($action === 'native_import_report' || $action === 'native_import_preview') {
            $open = array('runevel_redirect_native_open' => '1');
            $snapshot = Runevel_Redirect_Native_Import::snapshot(self::scalar($input, 'native_vendor'));
            if (is_wp_error($snapshot)) { self::fail($snapshot, $remember_error, $open); return; }
            $source = array('vendor' => $snapshot['vendor'], 'digest' => $snapshot['digest']);
            if ($action === 'native_import_report') {
                self::return_to($open + array('runevel_redirect_ui' => self::remember('native_import_report', null, $source, $record)),
                    'runevel-redirect-native-import');
            }
            if (!hash_equals($source['digest'], self::scalar($input, 'native_digest'))) {
                self::fail(Runevel_Redirect_Model::error('native_import_changed', 409), $remember_error, $open);
                return;
            }
            self::preview_native_import($record, Runevel_Redirect_Native_Import::report($snapshot, $record), $input, $source);
            return;
        }
        if ($action === 'native_import_file_report' || $action === 'native_import_file_preview') {
            self::handle_native_import_file($action, $record, $input);
            return;
        }
        if ($action === 'site_response_headers') {
            $open = array('runevel_redirect_headers_open' => '1');
            $samples = self::scalar($input, 'headers_samples');
            if (!is_string($input['site_response_headers'] ?? null) || !is_string($input['headers_samples'] ?? null)
                || strlen($samples) > 16384) {
                self::fail(Runevel_Redirect_Model::error('response_headers'), $remember_error, $open);
                return;
            }
            $headers = Runevel_Redirect_Response_Headers::parse($input['site_response_headers']);
            if (is_wp_error($headers)) { self::fail($headers, $remember_error, $open); return; }
            $preview = Runevel_Redirect_Store::preview($version, $record['rules'], $record['allowlist'],
                $record['log_enabled'], self::lines($samples), site_headers: $headers);
            if (is_wp_error($preview)) { self::fail($preview, $remember_error, $open); return; }
            self::return_to($open + array('runevel_redirect_token' => $preview['token']));
        }
        if ($action === 'log_policy') {
            $open = array('runevel_redirect_log_open' => '1');
            $exclude = self::scalar($input, 'log_exclude');
            if (!is_string($input['log_exclude'] ?? null) || strlen($exclude) > 16384) {
                self::fail(Runevel_Redirect_Model::error('log_exclude'), $remember_error, $open);
                return;
            }
            // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- These are log retention settings, not a query for posts.
            $policy = array('days' => self::integer($input, 'log_days'), 'exclude' => self::lines($exclude));
            $preview = Runevel_Redirect_Store::preview($version, $record['rules'], $record['allowlist'],
                self::scalar($input, 'log_enabled') === '1', array(), log_policy: $policy);
            if (is_wp_error($preview)) { self::fail($preview, $remember_error, $open); return; }
            self::return_to($open + array('runevel_redirect_token' => $preview['token']));
        }
        if ($action === 'missing') {
            $open = array('runevel_redirect_missing_open' => '1');
            $samples = self::scalar($input, 'missing_samples');
            if (!is_string($input['missing_samples'] ?? null) || strlen($samples) > 16384) {
                self::fail(Runevel_Redirect_Model::error('missing_example'), $remember_error, $open);
                return;
            }
            $policy = array('parent' => self::scalar($input, 'missing_parent') === '1',
                'products' => self::scalar($input, 'missing_products') === '1', 'slug' => self::scalar($input, 'missing_slug') === '1',
                'fallback' => self::scalar($input, 'missing_fallback'), 'target' => self::scalar($input, 'missing_target'),
                'status' => self::integer($input, 'missing_status'));
            $preview = Runevel_Redirect_Store::preview($version, $record['rules'], $record['allowlist'],
                $record['log_enabled'], self::lines($samples), missing_redirect: $policy);
            if (is_wp_error($preview)) { self::fail($preview, $remember_error, $open); return; }
            self::return_to($open + array('runevel_redirect_token' => $preview['token']));
        }
        if ($action === 'origins') {
            if (!is_string($input['origin_aliases'] ?? null) || strlen($input['origin_aliases']) > 6800) {
                self::fail(Runevel_Redirect_Model::error('origin_invalid'), $remember_error);
                return;
            }
            $origins = array('aliases' => self::lines($input['origin_aliases']),
                'https' => self::scalar($input, 'origin_https') === '1', 'www' => self::scalar($input, 'origin_www') === '1',
                'keep_query' => self::scalar($input, 'origin_keep_query') === '1');
            $preview = Runevel_Redirect_Store::preview($version, $record['rules'], $record['allowlist'],
                $record['log_enabled'], array(), origin_redirects: $origins);
            if (is_wp_error($preview)) { self::fail($preview, $remember_error); return; }
            self::return_to(array('runevel_redirect_token' => $preview['token'], 'runevel_redirect_origins_open' => '1'));
        }
        if ($action === 'export_server') {
            self::download_server_rules($record, self::scalar($input, 'server_format'));
        }
        if ($action === 'sync_server') {
            $mode = self::scalar($input, 'server_sync_mode');
            if (!in_array($mode, array('install', 'remove'), true)) {
                self::fail(Runevel_Redirect_Model::error('server_format'), false);
                return;
            }
            $result = Runevel_Redirect_Store::synchronize_apache($version, $mode === 'install');
            if (is_wp_error($result) && ($result->get_error_data()['status'] ?? null) === 403) {
                self::fail($result, false);
                return;
            }
            $server_check = is_wp_error($result)
                ? array('result' => 'sync_error', 'code' => $result->get_error_code())
                : $result;
            $server_check['activation'] = Runevel_Redirect_Apache::active_token();
            $token = self::remember('server_sync', null, array(), $record, $server_check);
            self::return_to(array('runevel_redirect_ui' => $token), 'runevel-server-export');
        }
        if ($action === 'check_server') {
            $owner = Runevel_SEO_Owner::read();
            if (is_wp_error($owner) || ($owner['groups']['redirects']['mode'] ?? '') !== 'active') {
                self::fail(Runevel_Redirect_Model::error('ownership', 409), false);
                return;
            }
            if (Runevel_Redirect_Server_Export::partition($record['rules'], $record[Runevel_Redirect_Response_Headers::CONFIG] ?? array())['exportable'] === array()) {
                self::fail(Runevel_Redirect_Model::error('server_empty', 409), false);
                return;
            }
            $activation = Runevel_Redirect_Apache::active_token();
            $result = Runevel_Redirect_Server_Export::check($record, $activation) + array('activation' => $activation);
            $token = self::remember('server_check', null, array(), $record, $result);
            self::return_to(array('runevel_redirect_ui' => $token), 'runevel-server-export');
        }
        if ($action === 'bulk') {
            $change = self::bulk_changes($input, $record);
            if (is_wp_error($change)) { self::fail($change); }
            $preview = Runevel_Redirect_Store::preview($version, $change['rules'], $record['allowlist'],
                $record['log_enabled'], $change['samples'], $change['trash']);
            if (is_wp_error($preview)) { self::fail($preview); }
            self::return_to(array('runevel_redirect_token' => $preview['token']));
        }
        if ($action === 'category_manage') {
            $change = self::category_change($input, $record);
            if (is_wp_error($change)) { self::fail($change); }
            $preview = Runevel_Redirect_Store::preview($version, $change['rules'], $record['allowlist'],
                $record['log_enabled'], array(), $change['trash'], $change['catalog']);
            if (is_wp_error($preview)) { self::fail($preview); }
            self::return_to(array('runevel_redirect_token' => $preview['token']));
        }
        if ($action === 'export') {
            $bytes = Runevel_Redirect_Model::export_csv($record['rules']);
            nocache_headers();
            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="runevel-redirects.csv"');
            header('X-Content-Type-Options: nosniff');
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Authorized nonced text/csv download with nosniff; escaping would corrupt CSV data.
            echo $bytes;
            exit;
        }
        if (in_array($action, array('approve','apply'), true)) {
            $token = self::scalar($input,'token');
            $pending = Runevel_Redirect_Store::pending_preview($token);
            if (is_wp_error($pending)) { self::fail($pending, $remember_error); }
            if ($pending['expected_version'] !== $version || $pending['before_raw'] !== $record['_raw']) {
                self::fail(Runevel_Redirect_Model::error('version',409), $remember_error);
            }
            $result = $action === 'approve'
                ? Runevel_Redirect_Store::approve($token, self::scalar($input,'approved') === '1')
                : Runevel_Redirect_Store::confirm($token);
            if (is_wp_error($result)) { self::fail($result, $remember_error); }
            $open = match (true) {
                self::log_policy_changed($pending) => array('runevel_redirect_log_open' => '1'),
                self::site_headers_changed($pending) => array('runevel_redirect_headers_open' => '1'),
                default => array(),
            };
            if ($action === 'approve') { self::return_to($open + array('runevel_redirect_token' => $token)); }
            self::return_to($open + array('runevel_redirect_ui' => self::remember('applied', null, array(), null, $result['server_check'] ?? null)));
        }
        if ($action === 'rollback') {
            if (self::scalar($input,'approved') !== '1') { self::fail(Runevel_Redirect_Model::error('approval_required'), $remember_error); }
            $result = Runevel_Redirect_Store::rollback($version, self::scalar($input,'batch_id'));
            if (is_wp_error($result)) { self::fail($result, $remember_error); }
            self::return_to(array('runevel_redirect_ui'=>self::remember('rolled_back', null, array(), null, $result['server_check'] ?? null)));
        }
        if ($action === 'log_purge_selection') {
            $open = array('runevel_redirect_log_open' => '1');
            if (!is_array($input['log_entries'] ?? null)) {
                self::fail(Runevel_Redirect_Model::error('log_selection'), $remember_error, $open);
                return;
            }
            $result = Runevel_Redirect_Log::purge(self::scalar($input, 'approved') === '1', $input['log_entries']);
            if (is_wp_error($result)) { self::fail($result, $remember_error, $open); return; }
            self::return_to($open + array('runevel_redirect_ui' => self::remember('purged_selected')));
        }
        if ($action === 'purge') {
            $result = Runevel_Redirect_Log::purge(self::scalar($input,'approved') === '1');
            if (is_wp_error($result)) { self::fail($result, $remember_error); }
            if (Runevel_Redirect_Log::read() !== array()) { self::fail(Runevel_Redirect_Model::error('log_changed',409), $remember_error); }
            self::return_to(array('runevel_redirect_ui'=>self::remember('purged')));
        }
        if ($action === 'proposal') {
            $item = Runevel_Redirect_Store::current_suggestion(self::scalar($input,'suggestion_id'));
            if ($item === null) {
                self::fail(Runevel_Redirect_Model::error('suggestions',409), $remember_error);
                return;
            }
            $draft = $item['rule'];
            if (isset($item['event'])) {
                $draft['suggestion_id'] = $item['id'];
            }
            self::return_to(array('runevel_redirect_ui'=>self::remember('draft',null,$draft)));
        }
        $allowlist = self::lines(self::scalar($input,'allowlist'));
        $edit = $action === 'import' ? array('rules' => array(), 'samples' => null) : self::edited_rules($input, $record);
        if (is_wp_error($edit)) { self::fail($edit, $remember_error); return; }
        $rules = $edit['rules'];
        $edit_samples = $edit['samples'];
        if ($action === 'import') {
            $bytes = self::uploaded_redirect_file();
            $import = is_wp_error($bytes) ? $bytes : Runevel_Redirect_Model::import_csv($bytes, $record['rules'], $allowlist);
            if (is_wp_error($import)) { self::fail($import, $remember_error); }
            $rules = $import['rules'];
            if (RUNEVEL_EDITION !== 'pro') {
                $existing = array_column($record['rules'], null, 'id');
                foreach ($rules as $rule) {
                    $previous = $existing[$rule['id']] ?? null;
                    if (isset($rule['signed_in_target']) && ($previous['signed_in_target'] ?? '') !== $rule['signed_in_target']) {
                        self::fail(Runevel_Redirect_Model::error('target'), $remember_error);
                        return;
                    }
                    if (str_contains($rule['target'], '?') && ($previous['target'] ?? '') !== $rule['target']) {
                        self::fail(Runevel_Redirect_Model::error('target'), $remember_error);
                        return;
                    }
                    if (in_array($rule['status'], Runevel_Redirect_Model::PRO_EXTRA_STATUSES, true)
                        && ($previous['status'] ?? null) !== $rule['status']) {
                        self::fail(Runevel_Redirect_Model::error('rule'), $remember_error);
                        return;
                    }
                    if (($rule['query_mode'] ?? '') === 'preserve_lowercase' && ($previous['query_mode'] ?? '') !== 'preserve_lowercase') {
                        self::fail(Runevel_Redirect_Model::error('query_mode'), $remember_error);
                        return;
                    }
                    if (in_array($rule['mode'], Runevel_Redirect_Model::LITERAL_MATCH_MODES, true)
                        && ($previous === null || (str_contains($rule['target'], Runevel_Redirect_Model::PATH_REMAINDER)
                            && !str_contains($previous['target'], Runevel_Redirect_Model::PATH_REMAINDER)))) {
                        self::fail(Runevel_Redirect_Model::error('rule'), $remember_error);
                    }
                }
            }
        }
        if (is_wp_error($rules)) { self::fail($rules, $remember_error); }
        $samples = $edit_samples ?? self::lines(self::scalar($input,'samples'));
        $trash = null;
        if (RUNEVEL_EDITION === 'pro' && $action === 'preview' && self::scalar($input, 'remove') === '1') {
            foreach ($record['rules'] as $rule) {
                if ($rule['id'] === self::scalar($input, 'rule_id')) {
                    $trash = self::archive_rules($record, array($rule));
                    break;
                }
            }
        }
        $suggestion_id = $action === 'preview' ? self::scalar($input, 'suggestion_id') : '';
        $preview = Runevel_Redirect_Store::preview($version, $rules, $allowlist,
            self::scalar($input, 'log_enabled') === '1', $samples, $trash, null,
            $suggestion_id === '' ? null : $suggestion_id);
        if (is_wp_error($preview)) { self::fail($preview, $remember_error); }
        self::return_to(array('runevel_redirect_token'=>$preview['token']));
    }

    private static function uploaded_redirect_file(string $field = 'redirect_csv'): string|WP_Error
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- Callers already checked permissions and nonce. Only the upload descriptor is read and compared to the PHP upload registry. The private parser is called only from the authorized redirect form after its action nonce is verified.
        $file = $_FILES[$field] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])
            || ($file['size'] ?? 0) < 1 || $file['size'] > Runevel_Redirect_Model::MAX_CSV) {
            return Runevel_Redirect_Model::error('csv');
        }
        $bytes = file_get_contents($file['tmp_name'], false, null, 0, Runevel_Redirect_Model::MAX_CSV + 1);
        return is_string($bytes) ? $bytes : Runevel_Redirect_Model::error('csv');
    }

    private static function apache_import_text(array $input): string|WP_Error
    {
        $text = self::scalar($input, 'native_apache_text');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- Only PHP's upload state is inspected here. The authorized import action verifies its nonce before selecting the text or upload input.
        $upload = $_FILES['redirect_apache']['error'] ?? UPLOAD_ERR_NO_FILE;
        if (trim($text) !== '') {
            return $upload === UPLOAD_ERR_NO_FILE ? $text : Runevel_Redirect_Model::error('native_import_apache_format');
        }
        $file = self::uploaded_redirect_file('redirect_apache');
        return is_wp_error($file) ? Runevel_Redirect_Model::error('native_import_apache_format') : $file;
    }

    private static function handle_native_import_file(string $action, array $record, array $input): void
    {
        $open = array('runevel_redirect_native_open' => '1');
        if ($action === 'native_import_file_report') {
            $vendor = self::scalar($input, 'native_file_vendor');
            $bytes = $vendor === Runevel_Redirect_Apache_Import::FORMAT
                ? self::apache_import_text($input) : self::uploaded_redirect_file();
            if (is_wp_error($bytes)) { self::fail($bytes, true, $open); return; }
            $entries = Runevel_Redirect_File_Import::entries($vendor, $bytes, $record['allowlist']);
            if (is_wp_error($entries)) { self::fail($entries, true, $open); return; }
            $ui = self::remember('native_import_file_report', null, array('vendor' => $vendor, 'entries' => $entries), $record);
            self::return_to($open + array('runevel_redirect_ui' => $ui), 'runevel-redirect-native-import');
            return;
        }
        $ui = self::read_ui(self::scalar($input, 'native_report_token'));
        if (($ui['event'] ?? '') !== 'native_import_file_report' || $ui['version'] !== $record['version']
            || $ui['record_sha256'] !== hash('sha256', $record['_raw'] ?? '')) {
            self::fail(Runevel_Redirect_Model::error('native_import_file_changed', 409), true, $open);
            return;
        }
        self::preview_native_import($record, $ui['draft']['entries'], $input);
    }

    private static function preview_native_import(array $record, array $entries, array $input, ?array $source = null): void
    {
        $open = array('runevel_redirect_native_open' => '1');
        $selection = is_array($input['native_import_ids'] ?? null) ? $input['native_import_ids'] : array();
        $merged = Runevel_Redirect_Native_Import::merge($entries, $selection, $record);
        if (is_wp_error($merged)) { self::fail($merged, true, $open); return; }
        $preview = Runevel_Redirect_Store::preview($record['version'], $merged['rules'], $record['allowlist'], $record['log_enabled'],
            $merged['samples'], native_import: $source);
        if (is_wp_error($preview)) { self::fail($preview, true, $open); return; }
        self::return_to($open + array('runevel_redirect_token' => $preview['token']));
    }

    private static function caption(string $id, array $params = array()): string
    {
        $id = Runevel_Copy::canonical_id($id);
        return '<span data-runevel-copy="' . esc_attr($id) . '">' . esc_html(Runevel_Copy::text($id,$params)) . '</span>';
    }

    private static function copy(string $id, array $params = array()): string
    {
        return Runevel_Copy::text('seo.redirect_editor.' . $id,$params);
    }

    private static function download_log(array $input): void
    {
        if (!is_string($input['log_export_from'] ?? null) || !is_string($input['log_export_to'] ?? null)) {
            self::fail(Runevel_Redirect_Log::export_period_error(), false);
            return;
        }
        $rows = Runevel_Redirect_Log::export_rows($input['log_export_from'], $input['log_export_to']);
        if (is_wp_error($rows)) {
            self::fail($rows, false);
            return;
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Stream the authorized CSV directly to the response without creating a stored copy.
        $stream = fopen('php://output', 'wb');
        if ($stream === false) {
            self::fail(Runevel_Redirect_Model::error('log_export', 503), false);
            return;
        }
        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="runevel-404-log.csv"');
        header('X-Content-Type-Options: nosniff');
        fputcsv($stream, array('path_shape', 'visits', 'first_seen_utc', 'last_seen_utc'), ',', '"', '', "\r\n");
        foreach ($rows as $row) {
            fputcsv($stream, array(Runevel_Redirect_Log::shape($row['path_shape']), (int) $row['visits'],
                $row['first_seen'], $row['last_seen']), ',', '"', '', "\r\n");
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the response stream opened above.
        fclose($stream);
        exit;
    }

    private static function form(string $action,?int $version,string $extra=''): void
    {
        self::$form_sequence++;
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Private form/input callers pass literal enctype/required/length attributes; dynamic values are escaped separately.
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="runevel-redirect-form" ' . $extra . '>';
        echo '<input type="hidden" name="action" value="runevel_redirect_' . esc_attr($action) . '">';
        if ($version !== null) {
            echo '<input type="hidden" name="expected_version" value="' . esc_attr((string)$version) . '">';
        }
        wp_nonce_field('navira_redirect_' . $action,'runevel_redirect_nonce');
    }

    private static function button(string $id,string $class='button'): void
    {
        $id = Runevel_Copy::canonical_id($id);
        echo '<button type="submit" class="' . esc_attr($class) . '" data-runevel-copy="' . esc_attr($id) . '">'
            . esc_html(Runevel_Copy::text($id)) . '</button>';
    }

    private static function input(string $name,string $id,string $value,string $type='text',string $extra=''): void
    {
        $control = 'runevel-redirect-' . self::$form_sequence . '-' . $name;
        $file = $type === 'file';
        $description = 'runevel-redirect-help runevel-redirect-status' . ($file ? ' ' . $control . '-name' : '');
        echo '<label class="runevel-redirect-field" for="' . esc_attr($control) . '">' . wp_kses_post(self::caption($id))
            . ($file ? '<span class="runevel-file-control">' : '')
            . '<input id="' . esc_attr($control) . '" type="' . esc_attr($type) . '" name="'
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Private form/input callers pass literal enctype/required/length attributes; dynamic values are escaped separately.
            . esc_attr($name) . '" value="' . esc_attr(str_replace('&', '&amp;', (string) ($value))) . '" aria-describedby="' . esc_attr($description) . '" ' . $extra . '>';
        if ($file) {
            echo '<span id="' . esc_attr($control . '-name') . '" class="runevel-file-name" data-runevel-copy="common.none" role="status" aria-live="polite">'
                . esc_html(Runevel_Copy::text('common.none')) . '</span></span>';
        }
        echo '</label>';
    }

    private static function textarea(string $name,string $id,string $value,int $rows=3, ?int $maxlength = null): void
    {
        $control = 'runevel-redirect-' . self::$form_sequence . '-' . $name;
        echo '<label class="runevel-redirect-field" for="' . esc_attr($control) . '">' . wp_kses_post(self::caption($id))
            . '<textarea id="' . esc_attr($control) . '" name="' . esc_attr($name) . '" rows="'
            . esc_attr((string)$rows) . '"' . ($maxlength === null ? '' : ' maxlength="' . esc_attr((string)$maxlength) . '"')
            . ' aria-describedby="runevel-redirect-help runevel-redirect-status">' . esc_textarea($value) . '</textarea></label>';
    }

    private static function choice(string $name,string $id,bool $checked=false,bool $required=false): void
    {
        echo '<label class="runevel-redirect-choice"><input type="checkbox" name="' . esc_attr($name) . '" value="1" aria-describedby="runevel-redirect-help runevel-redirect-status"'
            . checked($checked,true,false) . ($required?' required':'') . '>' . wp_kses_post(self::caption($id)) . '</label>';
    }

    private static function select(string $name,string $id,array $choices,string $value): void
    {
        $control = 'runevel-redirect-' . self::$form_sequence . '-' . $name;
        echo '<label class="runevel-redirect-field" for="' . esc_attr($control) . '">' . wp_kses_post(self::caption($id))
            . '<select id="' . esc_attr($control) . '" name="' . esc_attr($name) . '" aria-describedby="runevel-redirect-help runevel-redirect-status">';
        foreach ($choices as $key=>$label) {
            echo '<option value="' . esc_attr((string)$key) . '"' . selected((string)$key,$value,false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></label>';
    }

    private static function ui_payload(array $value): bool
    {
        if (array_diff(array('event', 'draft', 'record_sha256', 'version', 'error'), array_keys($value))
            || !is_string($value['event']) || !is_array($value['draft'])
            || ($value['version'] !== null && (!is_int($value['version']) || $value['version'] < 0))
            || ($value['record_sha256'] !== null && (!is_string($value['record_sha256'])
                || preg_match('/^[a-f0-9]{64}$/D', $value['record_sha256']) !== 1))
            || ($value['error'] !== null && (!is_array($value['error']) || !is_string($value['error']['code'] ?? null)
                || !is_int($value['error']['status'] ?? null)))) { return false; }
        $draft = $value['draft'];
        if ($value['event'] === 'native_import_report') {
            return RUNEVEL_EDITION === 'pro' && array_keys($draft) === array('vendor', 'digest')
                && is_string($draft['vendor']) && isset(Runevel_Redirect_Native_Import::VENDORS[$draft['vendor']])
                && is_string($draft['digest']) && preg_match('/^[a-f0-9]{64}$/D', $draft['digest']) === 1;
        }
        if ($value['event'] === 'native_import_file_report') {
            return RUNEVEL_EDITION === 'pro' && array_keys($draft) === array('vendor', 'entries')
                && is_string($draft['vendor']) && isset(Runevel_Redirect_File_Import::FORMATS[$draft['vendor']])
                && is_array($draft['entries']) && count($draft['entries']) <= Runevel_Redirect_Model::MAX_RULES;
        }
        if ($draft === array()) { return true; }
        foreach (array('source', 'target', 'mode') as $field) { if (!is_string($draft[$field] ?? null)) { return false; } }
        if (!is_int($draft['status'] ?? null) || !is_array($draft['exclude'] ?? null)
            || count(array_filter($draft['exclude'], 'is_string')) !== count($draft['exclude'])) { return false; }
        if (isset($draft['suggestion_id']) && (!is_string($draft['suggestion_id'])
            || preg_match('/^[a-f0-9]{64}$/D', $draft['suggestion_id']) !== 1)) { return false; }
        foreach (array('id', 'query_mode', 'match_query') as $field) { if (isset($draft[$field]) && !is_string($draft[$field])) { return false; } }
        if ((isset($draft['priority']) && !is_int($draft['priority']))
            || (isset($draft['enabled']) && !is_bool($draft['enabled']))
            || (array_key_exists('ignore_case', $draft) && $draft['ignore_case'] !== true)
            || (array_key_exists('condition', $draft) && !Runevel_Redirect_Model::valid_condition_id($draft['condition']))
            || (array_key_exists('request_conditions', $draft)
                && Runevel_Redirect_Request_Conditions::normalize($draft['request_conditions']) !== $draft['request_conditions'])) { return false; }
        return !isset($draft['query_allowlist']) || (is_array($draft['query_allowlist'])
            && count(array_filter($draft['query_allowlist'], 'is_string')) === count($draft['query_allowlist']));
    }

    private static function read_ui(string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{48}$/D', $token) !== 1) { return null; }
        $ui = Runevel_Client_Options::get_transient(self::UI_PREFIX . $token);
        return is_array($ui) && ($ui['actor'] ?? null) === get_current_user_id() && ($ui['blog'] ?? null) === get_current_blog_id()
            && ($ui['origin'] ?? '') === Runevel_Redirect_Model::origin() && self::ui_payload($ui) ? $ui : null;
    }

    public static function render_pages(): void
    {
        /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view, pagination or validated selector; it does not authorize a command. Mutations use separate capability-checked POST handlers with nonce verification. */ $get = Runevel_Site::client_query_values(wp_unslash($_GET), array('navira_redirect_page', 'navira_redirect_rule', 'navira_redirect_post', 'navira_redirect_origins_open', 'navira_redirect_token', 'navira_redirects_open', 'navira_redirect_search', 'navira_redirect_status', 'navira_redirect_category', 'navira_redirect_trash_page'));
        $can = current_user_can('runevel_manage_settings');
        $record = Runevel_Redirect_Store::read();
        $owner = Runevel_SEO_Owner::read();
        $active = !is_wp_error($owner) && ($owner['groups']['redirects']['mode'] ?? '') === 'active';
        $token = self::scalar($get,'navira_redirect_token');
        $preview = $can && $token !== '' ? Runevel_Redirect_Store::pending_preview($token) : null;
        $raw_ui_token = Runevel_Site::client_field($get, 'navira_redirect_ui');
        $ui_token = is_string($raw_ui_token) ? $raw_ui_token : '';
        $ui = $can ? self::read_ui($ui_token) : null;
        $probe_failed = ($ui['error']['code'] ?? '') === 'navira_redirect_probe_http';
        $headers_conflict = ($ui['error']['code'] ?? '') === 'navira_redirect_response_headers_observation';
        $import_changed = ($ui['error']['code'] ?? '') === 'navira_redirect_native_import_changed'
            || (is_wp_error($preview) && $preview->get_error_code() === 'navira_redirect_native_import_changed');
        $schedule_changed = ($ui['error']['code'] ?? '') === 'navira_redirect_schedule_changed'
            || (is_wp_error($preview) && $preview->get_error_code() === 'navira_redirect_schedule_changed');
        $state = !$can ? 'readonly' : (is_array($record) && $record['version'] > 0 ? 'success' : 'empty');
        if (is_wp_error($record) || is_wp_error($owner) || is_wp_error($preview)) { $state = 'conflict'; }
        if (is_array($ui)) {
            if (is_array($ui['error'])) {
                $state = $ui['error']['status'] === 409 && !$probe_failed ? 'conflict' : 'error';
            }
            elseif (!is_array($record) || $ui['record_sha256'] !== hash('sha256',$record['_raw'] ?? '')
                || $ui['version'] !== $record['version']) { $state = 'conflict'; }
            elseif ($ui['event'] === 'draft') {
                $state = isset($ui['draft']['suggestion_id'])
                    && Runevel_Redirect_Store::current_suggestion($ui['draft']['suggestion_id']) === null ? 'conflict' : 'draft';
            }
            else { $state = 'success'; }
        }
        if (is_array($preview)) {
            if (!is_array($record) || $preview['before_raw'] !== $record['_raw'] || $preview['owner_raw'] !== ($owner['_raw'] ?? null)) {
                $state = 'conflict'; $preview = null;
            } else { $state = 'draft'; }
        }
        $status_id = match ($state) {
            'draft' => is_array($preview)
                ? ((self::origin_changed($preview) || self::missing_changed($preview) || self::log_policy_changed($preview)) ? 'status.draft'
                    : ($preview['traces'] === array() ? 'seo.redirect_editor.category_preview_note' : 'seo.redirect_editor.preview_note'))
                : 'status.draft',
            'error' => $probe_failed ? 'seo.redirect_editor.probe_unavailable' : 'seo.state.error',
            'conflict' => match (true) {
                $schedule_changed => 'seo.redirect_editor.schedule_changed',
                $headers_conflict => 'seo.redirect_editor.headers_conflict',
                $import_changed => 'seo.redirect_editor.native_import_changed',
                ($ui['error']['code'] ?? '') === 'navira_redirect_native_import_file_changed' => 'seo.redirect_editor.native_import_file_changed',
                default => 'seo.state.conflict',
            },
            default => $state === 'success' && ($ui['event'] ?? '') === 'purged_selected'
                ? 'seo.redirect_editor.log_delete_done' : 'seo.state.' . $state,
        };
        $open = self::scalar($get,'navira_redirects_open') === '1' || $token !== '' || $ui_token !== '';
        echo '<details id="runevel-redirects" class="runevel-seo-panel runevel-redirect-manager" data-runevel-redirect-state="'
            . esc_attr($state) . '" data-runevel-locale="' . esc_attr(Runevel_Copy::locale()) . '" data-runevel-loading="'
            . esc_attr(Runevel_Copy::text('common.loading')) . '"' . ($open?' open':'') . '>';
        echo '<summary><h2>' . wp_kses_post(self::caption('seo.section.redirects')) . '</h2></summary>';
        echo '<p id="runevel-redirect-help">' . wp_kses_post(self::caption('seo.help.redirects')) . '</p>';
        echo '<p id="runevel-redirect-status" class="runevel-state runevel-redirect-status" role="'
            . (in_array($state,array('error','conflict'),true)?'alert':'status') . '" aria-live="polite" data-runevel-copy="'
            . esc_attr($status_id) . '">' . esc_html(Runevel_Copy::text($status_id)) . '</p>';
        if (!is_array($record)) { echo '</details>'; return; }
        echo '<p class="runevel-redirect-version">' . wp_kses_post(self::caption('seo.redirect_editor.version')) . ': '
            . esc_html((string)$record['version']) . ' · ' . wp_kses_post(self::caption('seo.redirect_editor.published')) . ': '
            . esc_html((string)count($record['rules'])) . '</p>';
        if (!$active && $can) {
            echo '<p class="runevel-redirect-owner">' . wp_kses_post(self::caption('seo.redirect_editor.owner_observe')) . ' <a href="'
                . esc_url(add_query_arg(array('page'=>'runevel','view'=>'settings'),admin_url('admin.php')) . '#runevel-seo-owner')
                . '">' . wp_kses_post(self::caption('seo.redirect_editor.open_ownership')) . '</a></p>';
        }
        if (RUNEVEL_EDITION === 'pro' && $can) {
            self::debug_control($active);
        }
        $categories = RUNEVEL_EDITION === 'pro' ? self::category_options(
            array_merge($record['rules'], array_column($record['trash'] ?? array(), 'rule')), $record['categories'] ?? array()
        ) : array();
        self::rules_table($record, $get, $can, $active, $categories);
        if (!$can) { echo '</details>'; return; }
        if (is_array($ui) && is_array($ui['error']) && $ui['error']['status'] !== 409) {
            $id = match ($ui['error']['code']) {
                'navira_redirect_query_private' => 'seo.redirect_editor.unsafe_query',
                'navira_redirect_bulk_selection' => 'seo.redirect_editor.bulk_selection',
                'navira_redirect_bulk_examples' => 'seo.redirect_editor.bulk_examples',
                'navira_redirect_literal_example' => 'seo.redirect_editor.literal_example',
                'navira_redirect_query_example' => 'seo.redirect_editor.query_example',
                'navira_redirect_case_mode' => 'seo.redirect_editor.case_mode_error',
                'navira_redirect_case_example' => 'seo.redirect_editor.case_example',
                'navira_redirect_condition' => 'seo.redirect_editor.condition_invalid',
                'navira_redirect_condition_missing' => 'seo.redirect_editor.condition_missing',
                'navira_redirect_condition_example' => 'seo.redirect_editor.condition_example',
                'navira_redirect_request_conditions' => 'seo.redirect_editor.request_conditions_invalid',
                'navira_redirect_request_conditions_duplicate' => 'seo.redirect_editor.request_conditions_duplicate',
                'navira_redirect_request_conditions_role' => 'seo.redirect_editor.request_conditions_role_guest',
                'navira_redirect_request_conditions_role_missing' => 'seo.redirect_editor.request_conditions_role_missing',
                'navira_redirect_request_conditions_example' => 'seo.redirect_editor.request_conditions_example',
                'navira_redirect_additional_sources' => 'seo.redirect_editor.additional_sources_invalid',
                'navira_redirect_bulk_target' => 'seo.redirect_editor.bulk_target_required',
                'navira_redirect_bulk_target_status' => 'seo.redirect_editor.bulk_target_status',
                'navira_redirect_legal_notice' => 'seo.redirect_editor.legal_invalid',
                'navira_redirect_legal_target' => 'seo.redirect_editor.legal_target',
                'navira_redirect_legal_example' => 'seo.redirect_editor.legal_example',
                'navira_redirect_site_move_source' => 'seo.redirect_editor.site_move_source',
                'navira_redirect_site_move_target' => 'seo.redirect_editor.site_move_target',
                'navira_redirect_site_move_example' => 'seo.redirect_editor.site_move_example',
                'navira_redirect_site_move_server' => 'seo.redirect_editor.site_move_server',
                'navira_redirect_origin_invalid' => 'seo.redirect_editor.origin_invalid',
                'navira_redirect_origin_unchanged' => 'seo.redirect_editor.origin_unchanged',
                'navira_redirect_origin_move_conflict' => 'seo.redirect_editor.origin_move_conflict',
                'navira_redirect_origin_server' => 'seo.redirect_editor.origin_server',
                'navira_redirect_missing_config' => 'seo.redirect_editor.missing_config',
                'navira_redirect_missing_target' => 'seo.redirect_editor.missing_target',
                'navira_redirect_missing_unchanged' => 'seo.redirect_editor.missing_unchanged',
                'navira_redirect_missing_example' => 'seo.redirect_editor.missing_example',
                'navira_redirect_log_policy' => 'seo.redirect_editor.log_policy',
                'navira_redirect_log_exclude' => 'seo.redirect_editor.log_exclude_invalid',
                'navira_redirect_log_policy_unchanged' => 'seo.redirect_editor.log_policy_unchanged',
                'navira_redirect_log_selection' => 'seo.redirect_editor.log_delete_select',
                'navira_redirect_native_import_source' => 'seo.redirect_editor.native_import_unavailable',
                'navira_redirect_native_import_unavailable' => 'seo.redirect_editor.native_import_unavailable',
                'navira_redirect_native_import_format' => 'seo.redirect_editor.native_import_format',
                'navira_redirect_native_import_file_format' => 'seo.redirect_editor.native_import_file_format_error',
                'navira_redirect_native_import_apache_format' => 'seo.redirect_editor.native_import_apache_format_error',
                'navira_redirect_native_import_limit' => 'seo.redirect_editor.native_import_limit',
                'navira_redirect_native_import_selection' => 'seo.redirect_editor.native_import_select',
                'navira_redirect_native_import_conflict' => 'seo.redirect_editor.native_import_conflict',
                'navira_redirect_native_import_unchanged' => 'seo.redirect_editor.native_import_unchanged',
                'navira_redirect_response_headers' => 'seo.redirect_editor.headers_invalid',
                'navira_redirect_response_headers_unchanged' => 'seo.redirect_editor.headers_unchanged',
                'navira_redirect_response_headers_example' => 'seo.redirect_editor.headers_example',
                'navira_redirect_response_headers_server' => 'seo.redirect_editor.headers_server',
                'navira_redirect_cache_seconds' => 'seo.redirect_editor.cache_invalid',
                'navira_redirect_cache_example' => 'seo.redirect_editor.cache_example',
                'navira_redirect_section_path' => 'seo.redirect_editor.section_path_help',
                'navira_redirect_bulk_no_changes' => 'seo.redirect_editor.bulk_no_changes',
                'navira_redirect_trash_conflict' => 'seo.redirect_editor.trash_conflict',
                'navira_redirect_schedule' => 'seo.redirect_editor.schedule_invalid',
                'navira_redirect_category' => 'seo.redirect_editor.category_invalid',
                'navira_redirect_category_exists' => 'seo.redirect_editor.category_exists',
                default => 'seo.error.validation',
            };
            echo '<p class="runevel-redirect-error" role="alert">' . wp_kses_post(self::caption($id)) . '</p>';
        }
        if (is_array($preview)) { self::render_preview($preview,$record['version']); }
        if (RUNEVEL_EDITION === 'pro') {
            if ($active) {
                self::origin_editor($record, $get);
                self::response_headers_editor($record, $get);
                self::render_category_manager($record['version'], $categories);
            }
            self::render_trash($record, $get, $active);
        }
        $selected = null;
        foreach ($record['rules'] as $rule) { if ($rule['id'] === self::scalar($get,'navira_redirect_rule')) { $selected = $rule; break; } }
        if ($state === 'draft' && is_array($ui['draft'] ?? null) && $ui['draft'] !== array()) { $selected = $ui['draft']; }
        $post_sample = '';
        $post_id = self::scalar($get, 'navira_redirect_post');
        if (RUNEVEL_EDITION === 'pro' && $selected === null && $preview === null && $post_id !== ''
            && ctype_digit($post_id) && (int) $post_id > 0) {
            $selected = Runevel_Redirect_Publication::editor_rule((int) $post_id, $record['rules']);
            if ($selected !== null) { $post_sample = Runevel_Redirect_Model::source_example($selected); }
        }
        self::editor($selected,$record,$active,$post_sample);
        if (RUNEVEL_EDITION === 'pro') {
            echo '<datalist id="runevel-redirect-categories">';
            foreach ($categories as $label) { echo '<option value="' . esc_attr($label) . '"></option>'; }
            echo '</datalist>';
        }
        $server_check = RUNEVEL_EDITION === 'pro' && is_array($ui['server_check'] ?? null) ? $ui['server_check'] : null;
        if ($server_check !== null && ($state === 'conflict' || (array_key_exists('activation', $server_check)
            && $server_check['activation'] !== Runevel_Redirect_Apache::active_token()))) {
            $server_check = array('result' => 'expired');
        }
        if ($active && RUNEVEL_EDITION === 'pro') { self::native_import($record, $get, $state === 'success' ? $ui : null, $ui_token); }
        self::imports($record,$active,$server_check);
        self::proposals($record['version']);
        if ($active && RUNEVEL_EDITION === 'pro') { self::missing_editor($record, $get); }
        self::log_panel($record, $get, $active);
        if ($record['last_batch'] !== null) {
            $batch = null; foreach ($record['history'] as $item) { if ($item['id'] === $record['last_batch']) { $batch = $item; break; } }
            if (is_array($batch) && $batch['state'] === 'applied') {
                self::form('rollback',$record['version']);
                echo '<input type="hidden" name="batch_id" value="' . esc_attr($record['last_batch']) . '">';
                self::choice('approved','seo.redirect_editor.rollback_confirm',false,true);
                self::button('seo.action.rollback'); echo '</form>';
            }
        }
        echo '</details>';
    }

    private static function debug_control(bool $owns_redirects): void
    {
        $enabled = Runevel_Redirect_Debug::active();
        if (!$enabled && !$owns_redirects) {
            return;
        }
        self::form('debug', null);
        echo '<input type="hidden" name="debug_mode" value="' . ($enabled ? 'disable' : 'enable') . '">';
        self::button('seo.redirect_editor.' . ($enabled ? 'debug_disable' : 'debug_enable'));
        if ($enabled) {
            echo '<p role="status">' . esc_html(self::copy('debug_active')) . '</p>';
        }
        echo '</form>';
    }

    private static function category_label(string $path): string
    {
        return $path === '' ? self::copy('category_none') : str_replace('/', ' / ', $path);
    }

    private static function category_options(array $rules, array $catalog = array()): array
    {
        $options = array();
        foreach (array_merge($catalog, array_column($rules, 'category')) as $path) {
            $prefix = '';
            foreach (explode('/', $path) as $part) {
                $prefix = $prefix === '' ? $part : $prefix . '/' . $part;
                $options[mb_strtolower($prefix, 'UTF-8')] ??= self::category_label($prefix);
            }
        }
        ksort($options, SORT_NATURAL);
        return $options;
    }

    private static function render_category_manager(int $version, array $categories): void
    {
        echo '<details class="runevel-redirect-extra" id="runevel-redirect-category-manager"><summary>'
            . esc_html(self::copy('category_manage')) . '</summary>';
        self::form('category_manage', $version);
        echo '<input type="hidden" name="category_operation" value="add">';
        self::input('category_new', 'seo.redirect_editor.category_name', '', 'text', 'maxlength="420" required');
        echo '<p>' . esc_html(self::copy('category_create_help')) . '</p>';
        self::button('seo.redirect_editor.category_add');
        echo '</form>';
        if ($categories !== array()) {
            self::form('category_manage', $version);
            self::select('category_old', 'seo.redirect_editor.category_existing',
                array('' => Runevel_Copy::text('common.none')) + $categories, '');
            self::select('category_operation', 'seo.redirect_editor.category_operation',
                array('rename' => self::copy('category_rename'), 'remove' => self::copy('category_remove')), 'rename');
            self::input('category_new', 'seo.redirect_editor.category_name', '', 'text', 'maxlength="420"');
            echo '<p>' . esc_html(self::copy('category_manage_help')) . '</p>';
            self::button('seo.action.preview');
            echo '</form>';
        }
        echo '</details>';
    }

    private static function rule_filters(string $search, string $status, string $category, array $categories): void
    {
        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" class="runevel-redirect-filters">'
            . '<input type="hidden" name="page" value="runevel"><input type="hidden" name="view" value="pages">'
            . '<input type="hidden" name="runevel_redirects_open" value="1">';
        self::$form_sequence++;
        self::input('runevel_redirect_search', 'seo.redirect_editor.filter_search', $search, 'search', 'maxlength="512"');
        self::select('runevel_redirect_status', 'seo.redirect_editor.enabled', array('' => Runevel_Copy::text('common.all'),
            'active' => Runevel_Copy::text('common.yes'), 'inactive' => Runevel_Copy::text('common.no')), $status);
        self::select('runevel_redirect_category', 'seo.redirect_editor.category', array(
            '' => self::copy('category_all'), '#uncategorized' => self::copy('category_none'),
        ) + $categories, $category);
        self::button('seo.redirect_editor.filter_apply');
        if ($search !== '' || $status !== '' || $category !== '') {
            echo '<a href="' . esc_url(self::target()) . '">' . esc_html(Runevel_Copy::text('action.reset_filters')) . '</a>';
        }
        echo '</form>';
    }

    private static function rules_table(array $record, array $get, bool $can, bool $active, array $categories): void
    {
        $rules = $record['rules'];
        if ($rules === array()) { return; }
        $pro = RUNEVEL_EDITION === 'pro';
        $bulk = $pro && $can && $active;
        $filters = array();
        if ($pro) {
            $search = trim(self::scalar($get, 'navira_redirect_search'));
            if (strlen($search) > 512 || preg_match('/[\x00-\x1f\x7f]/', $search) !== 0
                || !mb_check_encoding($search, 'UTF-8')) {
                $search = '';
            }
            $status = self::scalar($get, 'navira_redirect_status');
            if (!in_array($status, array('active', 'inactive'), true)) { $status = ''; }
            $choice = self::scalar($get, 'navira_redirect_category');
            $path = Runevel_Redirect_Model::category_path($choice) ?? '';
            $category = $choice === '#uncategorized' ? $choice : mb_strtolower($path, 'UTF-8');
            if ($path !== '' && !isset($categories[$category])) {
                $categories[$category] = self::category_label($path);
            }
            self::rule_filters($search, $status, $category, $categories);
            if ($search !== '' || $status !== '' || $category !== '') {
                $needle = rawurldecode($search);
                if (!mb_check_encoding($needle, 'UTF-8')) { $needle = $search; }
                $rules = array_values(array_filter($rules, static function (array $rule) use ($needle, $status, $category): bool {
                    $state = ($rule['enabled'] ?? true) ? 'active' : 'inactive';
                    $group = mb_strtolower($rule['category'] ?? '', 'UTF-8');
                    $matches_category = $category === '#uncategorized' ? $group === ''
                        : ($category === '' || $group === $category || str_starts_with($group, $category . '/'));
                    return $matches_category && ($status === '' || $state === $status) && ($needle === ''
                        || mb_stripos(rawurldecode($rule['source']), $needle) !== false
                        || mb_stripos(rawurldecode($rule['target']), $needle) !== false);
                }));
                $filters = array('runevel_redirect_search' => $search, 'runevel_redirect_status' => $status,
                    'runevel_redirect_category' => $category);
            }
            if ($rules === array()) {
                echo '<p role="status">' . esc_html(self::copy('filter_empty')) . '</p>';
                return;
            }
        }
        $page = max(1, self::integer($get, 'navira_redirect_page') ?? 1);
        $pages = max(1, (int) ceil(count($rules) / self::RULES_PER_PAGE));
        $page = min($page, $pages);
        $page_rules = array_slice($rules, ($page - 1) * self::RULES_PER_PAGE, self::RULES_PER_PAGE);
        $condition_labels = array_column($page_rules, 'condition') === array() ? array()
            : array_map(static fn(array $entry): string => $entry['label'], Runevel_Redirect_Model::registered_conditions());
        $show_stats = $pro && $can;
        $creation = $record['rule_creation']['rules'] ?? array();
        $metrics = $show_stats ? self::read_stats($page_rules, $creation) : null;
        if ($bulk) {
            self::form('bulk', $record['version'], 'data-runevel-bulk-redirects');
            echo '<label class="runevel-redirect-choice" data-runevel-bulk-toggle hidden>
                <input type="checkbox" data-runevel-bulk-all> ' . esc_html(self::copy('bulk_select_page')) . '</label>';
        }
        echo '<div class="runevel-redirect-table-wrap"><table class="widefat striped"><thead><tr>';
        if ($bulk) {
            echo '<th scope="col" class="runevel-redirect-pick"><span class="screen-reader-text">'
                . esc_html(self::copy('bulk_select_rule')) . '</span></th>';
        }
        foreach (array('seo.field.source_path','seo.field.target_url','seo.field.http_status','seo.redirect_editor.enabled') as $id) {
            echo '<th scope="col">' . wp_kses_post(self::caption($id)) . '</th>';
        }
        if ($pro) {
            echo '<th scope="col">' . esc_html(self::copy('category')) . '</th>';
        }
        if ($show_stats) { echo '<th scope="col">' . esc_html(self::copy('stats')) . '</th>'; }
        echo '</tr></thead><tbody>';
        foreach ($page_rules as $rule) {
            $url = self::target(array('runevel_redirect_rule' => $rule['id']) + $filters);
            echo '<tr>';
            if ($bulk) {
                echo '<td class="runevel-redirect-pick"><input type="checkbox" name="bulk_rule_ids[]" value="'
                    . esc_attr($rule['id']) . '" aria-label="' . esc_attr(self::copy('bulk_select_rule') . ' ' . $rule['source']) . '"></td>';
            }
            echo '<td data-label="' . esc_attr(Runevel_Copy::text('seo.field.source_path')) . '">'
                . ($can ? '<a href="' . esc_url(str_replace('&', '&amp;', (string) ($url))) . '">' . esc_html(str_replace('&', '&amp;', (string) ($rule['source']))) . '</a>' : esc_html(str_replace('&', '&amp;', (string) ($rule['source']))));
            if (in_array($rule['mode'], Runevel_Redirect_Model::LITERAL_MATCH_MODES, true) || $rule['mode'] === 'site') {
                echo '<br><small>' . esc_html(self::copy('mode_' . $rule['mode'])) . '</small>';
            }
            if (isset($rule['ignore_case'])) {
                echo '<br><small>' . esc_html(self::copy('case_insensitive')) . '</small>';
            }
            if (isset($rule['condition'])) {
                $label = $condition_labels[$rule['condition']] ?? (self::copy('condition_missing_label') . ' · ' . $rule['condition']);
                echo '<br><small>' . esc_html($label) . '</small>';
            }
            if (!empty($rule['request_conditions'])) { self::show_request_conditions($rule['request_conditions']); }
            if (isset($rule['match_query'])) {
                echo '<br><small>' . esc_html($rule['match_query'] === '' ? self::copy('query_match_empty')
                    : '?' . $rule['match_query']) . '</small>';
            }
            echo '</td><td data-label="' . esc_attr(Runevel_Copy::text('seo.field.target_url')) . '">'
                . esc_html(str_replace('&', '&amp;', (string) ($rule['target'])));
            if (isset($rule['signed_in_target'])) {
                echo '<br><small>' . esc_html(self::copy('audience_signed_in') . ' · ' . $rule['signed_in_target']) . '</small>';
            }
            echo '</td><td data-label="' . esc_attr(Runevel_Copy::text('seo.field.http_status')) . '">'
                . esc_html((string)$rule['status']) . '</td><td data-label="' . esc_attr(self::copy('enabled')) . '">'
                . wp_kses_post(self::caption(($rule['enabled'] ?? true)?'common.yes':'common.no'));
            if ($pro && (isset($rule['starts_at']) || isset($rule['ends_at']))) {
                echo '<br><small>' . esc_html(self::schedule_summary($rule)) . '</small>';
            }
            if (isset($rule['audience'])) {
                echo '<br><small>' . esc_html(self::copy('audience_' . $rule['audience'])) . '</small>';
            }
            echo '</td>';
            if ($pro) {
                echo '<td data-label="' . esc_attr(self::copy('category')) . '">' . esc_html(self::category_label($rule['category'] ?? '')) . '</td>';
            }
            if ($show_stats) {
                $id = $rule['id'];
                self::stats_cell($creation[$id] ?? null, $metrics === null ? null : ($metrics[$id] ?? array()));
            }
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        if ($bulk) {
            self::select('bulk_operation', 'seo.redirect_editor.bulk_action', array('' => Runevel_Copy::text('common.none'),
                'activate' => self::copy('bulk_activate'), 'deactivate' => self::copy('bulk_deactivate'),
                'remove' => self::copy('bulk_remove'), 'category' => self::copy('category_assign'),
                'target' => self::copy('bulk_change_target')), '');
            echo '<div data-runevel-bulk-category>';
            self::input('bulk_category', 'seo.redirect_editor.category_target', '', 'text',
                'list="runevel-redirect-categories" maxlength="420"');
            echo '<p>' . esc_html(self::copy('category_bulk_help')) . '</p></div>';
            echo '<div data-runevel-bulk-target>';
            self::input('bulk_target', 'seo.field.target_url', '', 'text', 'maxlength="1024"');
            echo '</div>';
            self::textarea('bulk_samples', 'seo.redirect_editor.bulk_samples', '', 2);
            echo '<p>' . esc_html(self::copy('bulk_samples_help')) . '</p>';
            self::button('seo.action.preview', 'button button-primary');
            echo '</form>';
        }
        if ($pages > 1) {
            echo '<nav class="runevel-redirect-pagination" aria-label="' . esc_attr(Runevel_Copy::text('common.pagination')) . '">';
            for ($number=1;$number<=$pages;$number++) {
                echo '<a class="button" href="' . esc_url(self::target(array('runevel_redirect_page'=>$number) + $filters)) . '"'
                    . ($number===$page?' aria-current="page"':'') . '>' . esc_html((string)$number) . '</a>';
            } echo '</nav>';
        }
    }

    private static function read_stats(array $entries, array $creation): ?array
    {
        $keys = array();
        foreach ($entries as $entry) {
            $id = $entry['id'];
            $keys[$id] = Runevel_Redirect_Stats::key($entry['rule']['id'] ?? $id, $creation[$id] ?? null);
        }
        $metrics = Runevel_Redirect_Stats::read(array_values($keys));
        if ($metrics === null) { return null; }
        return array_map(static fn(string $key): array => $metrics[$key] ?? array(), $keys);
    }

    private static function stats_time(?int $time, string $fallback): void
    {
        if ($time === null) {
            echo esc_html(self::copy($fallback));
            return;
        }
        $format = get_option('date_format') . ' ' . get_option('time_format');
        echo '<time datetime="' . esc_attr(gmdate('c', $time)) . '">' . esc_html(wp_date($format, $time)) . '</time>';
    }

    private static function stats_cell(?array $creation, ?array $stats): void
    {
        $last = isset($stats['last_hit']) ? strtotime($stats['last_hit'] . ' UTC') : false;
        echo '<td data-label="' . esc_attr(self::copy('stats')) . '"><dl class="runevel-redirect-stats">';
        echo '<div><dt>' . esc_html(self::copy('stats_hits')) . '</dt><dd data-runevel-redirect-stat="hits">'
            . esc_html($stats === null ? self::copy('stats_unavailable') : number_format_i18n((int) ($stats['hits'] ?? 0))) . '</dd></div>';
        echo '<div><dt>' . esc_html(self::copy('stats_created')) . '</dt><dd data-runevel-redirect-stat="created">';
        self::stats_time($creation['created_at'] ?? null, 'stats_unknown');
        echo '</dd></div><div><dt>' . esc_html(self::copy('stats_last')) . '</dt><dd data-runevel-redirect-stat="last">';
        self::stats_time($last === false ? null : $last, $stats === null ? 'stats_unavailable' : 'stats_no_hits');
        echo '</dd></div></dl></td>';
    }

    private static function schedule_summary(array $rule): string
    {
        $times = array();
        foreach (array('starts_at' => 'schedule_start', 'ends_at' => 'schedule_end') as $field => $copy) {
            if (isset($rule[$field])) {
                $times[] = self::copy($copy) . ' ' . gmdate('Y-m-d H:i', $rule[$field]);
            }
        }
        return $times === array() ? self::copy('schedule_unset') : implode(' · ', $times);
    }

    private static function group_source_fields(array $modes, ?int $index = null): void
    {
        $name = static fn(string $field): string => 'additional_sources[' . $index . '][' . $field . ']';
        echo '<div data-runevel-source-row><div class="runevel-redirect-grid runevel-redirect-grid--two">'
            . '<label class="runevel-redirect-field">' . wp_kses_post(self::caption('seo.field.source_path'))
            . '<input type="text" maxlength="512" data-runevel-source-field="source"' . ($index === null ? '' : ' name="'.esc_attr($name('source')).'"') . '></label>'
            . '<label class="runevel-redirect-field">' . wp_kses_post(self::caption('seo.field.pattern'))
            . '<select data-runevel-source-field="mode"' . ($index === null ? '' : ' name="'.esc_attr($name('mode')).'"') . '>';
        foreach ($modes as $mode => $label) {
            echo '<option value="' . esc_attr($mode) . '">' . esc_html($label) . '</option>';
        }
        echo '</select></label></div><label class="runevel-redirect-choice">'
            . '<input type="checkbox" value="1" data-runevel-source-field="ignore_case"' . ($index === null ? '' : ' name="'.esc_attr($name('ignore_case')).'"') . '> '
            . esc_html(self::copy('case_insensitive')) . '</label>'
            . '<button type="button" class="button" data-runevel-source-remove hidden>'
            . wp_kses_post(self::caption('seo.redirect_editor.additional_sources_remove')) . '</button></div>';
    }

    private static function request_conditions_fields(array $conditions): void
    {
        echo '<details class="runevel-redirect-extra" data-runevel-request-conditions="'
            . esc_attr((string) Runevel_Redirect_Request_Conditions::MAX) . '">';
        echo '<summary>' . esc_html(self::copy('request_conditions_title')) . '</summary><p>'
            . esc_html(self::copy('request_conditions_help')) . '</p>';
        echo '<input type="hidden" name="request_conditions_present" value="1"><div data-runevel-request-rows>';
        foreach ($conditions ?: array(array('type' => '', 'value' => '')) as $index => $condition) {
            self::request_condition_row($condition, $index);
        }
        echo '</div><template data-runevel-request-template>';
        self::request_condition_row(array('type' => '', 'value' => ''), null);
        echo '</template><datalist id="runevel-redirect-request-roles">';
        foreach (wp_roles()->get_names() as $key => $name) {
            echo '<option value="' . esc_attr($key) . '" label="' . esc_attr(translate_user_role($name)) . '"></option>';
        }
        echo '</datalist><button type="button" class="button" data-runevel-request-add hidden>'
            . esc_html(self::copy('request_conditions_add')) . '</button></details>';
    }

    private static function request_condition_row(array $condition, ?int $index): void
    {
        echo '<div data-runevel-request-row><div class="runevel-redirect-grid runevel-redirect-grid--two">';
        echo '<label class="runevel-redirect-field"><span>' . esc_html(self::copy('request_conditions_type'))
            . '</span><select data-runevel-request-field="type"' . ($index === null ? '' : ' name="'.esc_attr('request_conditions['.$index.'][type]').'"') . '><option value="">'
            . esc_html(Runevel_Copy::text('common.none')) . '</option>';
        foreach (Runevel_Redirect_Request_Conditions::TYPES as $type) {
            echo '<option value="' . esc_attr($type) . '" data-example="' . esc_attr(self::copy('request_hint_' . $type)) . '"'
                . selected($condition['type'], $type, false) . '>' . esc_html(self::copy('request_type_' . $type)) . '</option>';
        }
        echo '</select></label><label class="runevel-redirect-field"><span>'
            . esc_html(self::copy('request_conditions_value')) . '</span><input type="text" maxlength="320" data-runevel-request-field="value"'
            . ($index === null ? '' : ' name="'.esc_attr('request_conditions['.$index.'][value]').'"') . ' value="' . esc_attr($condition['value']) . '"></label></div>';
        echo '<button type="button" class="button" data-runevel-request-remove hidden>'
            . esc_html(self::copy('request_conditions_remove')) . '</button></div>';
    }

    private static function show_request_conditions(array $conditions): void
    {
        echo '<ul class="runevel-redirect-request-summary">';
        foreach ($conditions as $condition) {
            echo '<li>' . esc_html(self::copy('request_type_' . $condition['type'])) . ' <code>'
                . esc_html($condition['value']) . '</code></li>';
        }
        echo '</ul>';
    }

    private static function target_search(): void
    {
        $id = 'runevel-redirect-target-search-' . self::$form_sequence;
        echo '<details class="runevel-redirect-extra" data-runevel-target-search hidden data-url="'
            . esc_url(admin_url('admin-ajax.php')) . '" data-nonce="' . esc_attr(wp_create_nonce('runevel_redirect_target_search'))
            . '" data-empty="' . esc_attr(Runevel_Copy::text('common.no_results'))
            . '" data-error="' . esc_attr(Runevel_Copy::text('seo.redirect_editor.target_lookup_error')) . '">';
        echo '<summary>' . esc_html(Runevel_Copy::text('seo.redirect_editor.target_lookup')) . '</summary>';
        echo '<label class="runevel-redirect-field" for="' . esc_attr($id) . '"><span>'
            . esc_html(Runevel_Copy::text('seo.redirect_editor.target_lookup_label')) . '</span><input type="search" id="'
            . esc_attr($id) . '" maxlength="80" autocomplete="off"></label>';
        echo '<button type="button" class="button" data-runevel-search-submit>'
            . esc_html(Runevel_Copy::text('common.search')) . '</button>';
        echo '<p role="status" data-runevel-search-status></p><ul data-runevel-search-results></ul></details>';
    }

    private static function editor(?array $selected,array $record,bool $active,string $post_sample = ''): void
    {
        // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Redirect URL-path exceptions for rule/CSV/editor data; this array is never passed to a WordPress query.
        $rule = $selected ?? array('mode'=>'exact','source'=>'','target'=>'','status'=>301,'exclude'=>array());
        // A suggestion's stable source may already exist: edit that identity, never duplicate it.
        $id = ''; foreach ($record['rules'] as $r) { if ($r['id'] === ($rule['id'] ?? '')) { $id = $r['id']; break; } }
        echo '<h3 id="runevel-redirect-editor">' . wp_kses_post(self::caption($id === ''?'seo.redirect_editor.add_rule':'seo.redirect_editor.edit_rule')) . '</h3>';
        self::form('preview', $record['version'], 'data-runevel-main-redirect-form');
        if (isset($rule['suggestion_id'])) {
            echo '<input type="hidden" name="suggestion_id" value="' . esc_attr($rule['suggestion_id']) . '">';
        }
        echo '<input type="hidden" name="rule_id" value="' . esc_attr($id) . '"><fieldset' . (!$active?' disabled':'') . '>';
        echo '<div class="runevel-redirect-grid">';
        self::input('source','seo.field.source_path',$rule['source'],'text','maxlength="512"');
        self::input('target','seo.field.target_url',$rule['target'],'text','maxlength="1024"');
        if (RUNEVEL_EDITION === 'pro') {
            self::input('signed_in_target', 'seo.redirect_editor.signed_in_target', $rule['signed_in_target'] ?? '', 'text', 'maxlength="1024"');
        }
        $statuses = array();
        $pro_statuses = array(451, ...Runevel_Redirect_Model::PRO_EXTRA_STATUSES);
        foreach (Runevel_Redirect_Model::RESPONSE_STATUSES as $code) {
            if (RUNEVEL_EDITION === 'pro' || $code === $rule['status'] || !in_array($code, $pro_statuses, true)) {
                $statuses[$code] = (string) $code;
            }
        }
        self::select('status', 'seo.field.http_status', $statuses, (string) $rule['status']);
        $modes = array('exact' => self::copy('mode_exact'), 'pattern' => self::copy('mode_pattern'));
        foreach (Runevel_Redirect_Model::LITERAL_MATCH_MODES as $mode) {
            if (RUNEVEL_EDITION === 'pro' || $rule['mode'] === $mode) {
                $modes[$mode] = self::copy('mode_' . $mode);
            }
        }
        if (RUNEVEL_EDITION === 'pro' || $rule['mode'] === 'site') {
            $modes['site'] = self::copy('mode_site');
        }
        self::select('mode', 'seo.field.pattern', $modes, $rule['mode']);
        self::input('priority','seo.field.priority',(string)($rule['priority'] ?? 0),'number','required min="0" max="10000"');
        $query_mode = $rule['query_mode'] ?? 'drop';
        $query_modes = array('drop' => self::copy('query_drop'), 'preserve' => self::copy('query_preserve'),
            'allowlist' => self::copy('query_allowlist'));
        if (RUNEVEL_EDITION === 'pro' || $query_mode === 'preserve_lowercase') {
            $query_modes['preserve_lowercase'] = self::copy('query_preserve_lowercase');
        }
        self::select('query_mode', 'seo.redirect_editor.query_mode', $query_modes, $query_mode);
        if (RUNEVEL_EDITION === 'pro') {
            self::select('case_mode', 'seo.redirect_editor.case_mode', array(
                'sensitive' => self::copy('case_sensitive'), 'insensitive' => self::copy('case_insensitive')),
                isset($rule['ignore_case']) ? 'insensitive' : 'sensitive');
            $audiences = array();
            foreach (Runevel_Redirect_Model::AUDIENCES as $audience) {
                $audiences[$audience] = self::copy('audience_' . $audience);
            }
            self::select('audience', 'seo.redirect_editor.audience', $audiences, $rule['audience'] ?? 'everyone');
            $choices = array_map(static fn(array $entry): string => $entry['label'], Runevel_Redirect_Model::registered_conditions());
            $condition = $rule['condition'] ?? '';
            if ($condition !== '' && !isset($choices[$condition])) {
                $choices[$condition] = self::copy('condition_missing_label') . ' · ' . $condition;
            }
            if ($choices !== array()) {
                self::select('condition', 'seo.redirect_editor.condition', array('' => self::copy('condition_none')) + $choices, $condition);
            }
        }
        echo '</div>';
        if (RUNEVEL_EDITION === 'pro') {
            if ($active) { self::target_search(); }
            self::request_conditions_fields($rule['request_conditions'] ?? array());
            echo '<div data-runevel-site-move><p>' . esc_html(self::copy('site_move_help')) . '</p></div>';
            unset($modes['site']);
            echo '<details class="runevel-redirect-extra" data-runevel-source-group="'
                . esc_attr((string) (self::RULES_PER_PAGE - 1)) . '"><summary>'
                . wp_kses_post(self::caption('seo.redirect_editor.additional_sources')) . '</summary><p>'
                . wp_kses_post(self::caption('seo.redirect_editor.additional_sources_help')) . '</p><div data-runevel-source-rows>';
            self::group_source_fields($modes, 0);
            echo '</div><template data-runevel-source-template>';
            self::group_source_fields($modes);
            echo '</template><button type="button" class="button" data-runevel-source-add hidden>'
                . wp_kses_post(self::caption('seo.redirect_editor.additional_sources_add')) . '</button></details>';
            echo '<div data-runevel-legal-notice>';
            self::textarea('legal_notice', 'seo.redirect_editor.legal_notice', $rule['legal_notice'] ?? '', 4,
                Runevel_Redirect_Model::MAX_LEGAL_NOTICE);
            echo '<p>' . esc_html(self::copy('legal_help')) . '</p></div><div data-runevel-cache-policy>';
            self::input('cache_seconds', 'seo.redirect_editor.cache_seconds',
                isset($rule['cache_seconds']) ? (string) $rule['cache_seconds'] : '', 'number',
                'min="0" max="' . (string) Runevel_Redirect_Model::MAX_CACHE_SECONDS . '" step="1"');
            echo '<p>' . esc_html(self::copy('cache_help')) . '</p></div><details class="runevel-redirect-extra">'
                . '<summary>' . esc_html(self::copy('headers_rule_title')) . '</summary>';
            $header_key = Runevel_Redirect_Response_Headers::FIELD;
            self::response_header_fields($header_key, $rule[$header_key] ?? array());
            echo '</details>';
        }
        $base_path = Runevel_Redirect_Model::site_home_path() ?? '/';
        $short_target = (string) get_option('permalink_structure') === '/%postname%' ? '{1}' : '{1}/';
        echo '<p>' . wp_kses_post(self::caption('seo.redirect_editor.pattern_help', array(
            'month_pattern' => $base_path . '%year%/%monthnum%/%postname%/',
            'day_pattern' => $base_path . '%year%/%monthnum%/%day%/%postname%/',
            'html_pattern' => $base_path . '%year%/%monthnum%/%day%/%postname%.html',
            'short_target' => $base_path . $short_target,
        ))) . '</p><p>'
            . wp_kses_post(self::caption('seo.redirect_editor.query_help')) . '</p>';
        if (count($modes) > 2) {
            echo '<p>' . esc_html(self::copy('literal_match_help')) . '</p>';
        }
        if (RUNEVEL_EDITION === 'pro' || str_contains($rule['target'], Runevel_Redirect_Model::PATH_REMAINDER)) {
            echo '<p>' . esc_html(self::copy('section_path_help')) . '</p>';
        }
        if ($id === '') { echo '<p>' . wp_kses_post(self::caption('seo.redirect_editor.blank_rule_note')) . '</p>'; }
        echo '<div class="runevel-redirect-grid runevel-redirect-grid--two">';
        self::textarea('exclude','seo.redirect_editor.exclude',implode("\n",$rule['exclude']),2);
        self::textarea('query_allowlist','seo.redirect_editor.query_keys',implode("\n",$rule['query_allowlist'] ?? array()),2);
        echo '</div>';
        if (RUNEVEL_EDITION === 'pro') {
            echo '<div class="runevel-redirect-grid runevel-redirect-grid--two">';
            self::select('query_match_mode', 'seo.redirect_editor.query_match_mode', array(
                'any' => self::copy('query_match_any'), 'exact' => self::copy('query_match_exact')),
                isset($rule['match_query']) ? 'exact' : 'any');
            self::input('match_query', 'seo.redirect_editor.query_match_value', $rule['match_query'] ?? '', 'text', 'maxlength="2048"');
            echo '</div><p>' . wp_kses_post(self::caption('seo.redirect_editor.query_match_help')) . '</p>';
        }
        self::choice('enabled','seo.redirect_editor.enabled',$rule['enabled'] ?? true);
        if (RUNEVEL_EDITION === 'pro') {
            echo '<div class="runevel-redirect-grid runevel-redirect-grid--two">';
            self::input('starts_at', 'seo.redirect_editor.schedule_start',
                isset($rule['starts_at']) ? gmdate('Y-m-d\TH:i', $rule['starts_at']) : '', 'datetime-local');
            self::input('ends_at', 'seo.redirect_editor.schedule_end',
                isset($rule['ends_at']) ? gmdate('Y-m-d\TH:i', $rule['ends_at']) : '', 'datetime-local');
            echo '</div><p>' . wp_kses_post(self::caption('seo.redirect_editor.schedule_help')) . '</p>';
            self::input('category', 'seo.redirect_editor.category', isset($rule['category']) ? self::category_label($rule['category']) : '',
                'text', 'list="runevel-redirect-categories" maxlength="420"');
            echo '<p>' . wp_kses_post(self::caption('seo.redirect_editor.category_help')) . '</p>';
        }
        if ($id !== '') { self::choice('remove','seo.redirect_editor.remove_rule'); }
        self::textarea('allowlist','seo.redirect_editor.allowlist',implode("\n",$record['allowlist']),2);
        echo '<p>' . wp_kses_post(self::caption('seo.redirect_editor.allowlist_help')) . '</p>';
        self::choice('log_enabled','seo.redirect_editor.log_enabled',$record['log_enabled']);
        self::textarea('samples','seo.redirect_editor.samples',$post_sample,3);
        echo '<p>' . wp_kses_post(self::caption('seo.redirect_editor.samples_help')) . '</p>';
        self::button('seo.action.preview','button button-primary'); echo '</fieldset></form>';
    }

    private static function origin_editor(array $record, array $get): void
    {
        $canonical = $record['origin'];
        $config = $record[Runevel_Redirect_Origins::CONFIG] ?? array();
        $open = self::scalar($get, 'navira_redirect_origins_open') === '1';
        echo '<details id="runevel-redirect-origins" class="runevel-redirect-extra"' . ($open ? ' open' : '') . '>';
        echo '<summary>' . esc_html(self::copy('origins_title')) . '</summary>';
        echo '<p>' . esc_html(self::copy('origins_help')) . '</p><p>' . esc_html(self::copy('origin_canonical')) . ' <code>'
            . esc_html($canonical) . '</code></p>';
        self::form('origins', $record['version']);
        self::textarea('origin_aliases', 'seo.redirect_editor.origin_aliases', implode("\n", $config['aliases'] ?? array()), 3, 6800);
        echo '<p>' . esc_html(self::copy('origin_aliases_help')) . '</p>';
        if (str_starts_with($canonical, 'https://')) {
            self::choice('origin_https', 'seo.redirect_editor.origin_https', $config['https'] ?? false);
        }
        if (Runevel_Redirect_Origins::can_swap_www($canonical)) {
            self::choice('origin_www', 'seo.redirect_editor.origin_www', $config['www'] ?? false);
        }
        self::choice('origin_keep_query', 'seo.redirect_editor.origin_keep_query', $config['keep_query'] ?? true);
        self::button('seo.action.preview', 'button button-primary');
        echo '</form></details>';
    }

    private static function render_origin_changes(array $before, array $after): void
    {
        $canonical = Runevel_Redirect_Model::origin();
        echo '<h4>' . esc_html(self::copy('origin_preview')) . '</h4><p>' . esc_html(self::copy('origin_preview_help')) . '</p>';
        echo '<div class="runevel-redirect-traces">';
        foreach (array('before' => $before, 'after' => $after) as $side => $config) {
            $sources = Runevel_Redirect_Origins::sources($config, $canonical);
            echo '<div><h4>' . esc_html(self::copy($side)) . '</h4>';
            if (!$sources) {
                echo '<p>' . esc_html(self::copy($side === 'after' ? 'origin_removed' : 'origin_none')) . '</p>';
            } else {
                echo '<ul class="runevel-redirect-origin-list">';
                foreach ($sources as $source) {
                    echo '<li><code>' . esc_html($source) . '</code> → <code>' . esc_html($canonical) . '</code> · 301</li>';
                }
                echo '</ul><p>' . esc_html(self::copy($config['keep_query'] ? 'query_preserve' : 'query_drop')) . '</p>';
            }
            echo '</div>';
        }
        echo '</div>';
    }

    private static function origin_changed(array $preview): bool
    {
        $key = Runevel_Redirect_Origins::CONFIG;
        return ($preview['before_config'][$key] ?? array()) !== ($preview['after_config'][$key] ?? array());
    }

    private static function missing_choices(): array
    {
        return array('none' => self::copy('missing_none'), 'home' => self::copy('missing_home'), 'custom' => self::copy('missing_custom'));
    }

    private static function missing_editor(array $record, array $get): void
    {
        $config = $record[Runevel_Redirect_Missing::CONFIG] ?? array();
        $open = self::scalar($get, 'runevel_redirect_missing_open') === '1';
        echo '<details id="runevel-redirect-missing" class="runevel-redirect-extra"' . ($open ? ' open' : '') . '>';
        echo '<summary>' . esc_html(self::copy('missing_title')) . '</summary><p>' . esc_html(self::copy('missing_help')) . '</p>';
        self::form('missing', $record['version']);
        foreach (array('slug', 'products', 'parent') as $flag) {
            self::choice('missing_' . $flag, 'seo.redirect_editor.missing_' . $flag, $config[$flag] ?? false);
        }
        echo '<div class="runevel-redirect-grid">';
        self::select('missing_fallback', 'seo.redirect_editor.missing_fallback', self::missing_choices(), $config['fallback'] ?? 'none');
        self::input('missing_target', 'seo.field.target_url', $config['target'] ?? '', 'text', 'maxlength="1024"');
        $statuses = array(301 => '301', 302 => '302', 307 => '307', 308 => '308');
        self::select('missing_status', 'seo.field.http_status', $statuses, (string) ($config['status'] ?? 302));
        echo '</div>';
        self::textarea('missing_samples', 'seo.redirect_editor.missing_samples', '', 3, 16384);
        self::button('seo.action.preview', 'button button-primary');
        echo '</form></details>';
    }

    private static function render_missing_changes(array $before, array $after): void
    {
        echo '<h4>' . esc_html(self::copy('missing_title')) . '</h4><div class="runevel-redirect-traces">';
        $choices = self::missing_choices();
        foreach (array('before' => $before, 'after' => $after) as $side => $config) {
            echo '<div><h4>' . esc_html(self::copy($side)) . '</h4>';
            if (!$config) {
                echo '<p>' . esc_html(self::copy('missing_disabled')) . '</p></div>';
                continue;
            }
            echo '<ul class="runevel-redirect-origin-list">';
            foreach (array('slug', 'products', 'parent') as $flag) {
                if ($config[$flag]) { echo '<li>' . esc_html(self::copy('missing_' . $flag)) . '</li>'; }
            }
            echo '<li>' . esc_html($choices[$config['fallback']]);
            if ($config['fallback'] === 'custom') { echo ' <code>' . esc_html($config['target']) . '</code>'; }
            echo '</li><li>' . esc_html(Runevel_Copy::text('seo.field.http_status')) . ' <strong>'
                . esc_html((string) $config['status']) . '</strong></li></ul></div>';
        }
        echo '</div>';
    }

    private static function missing_changed(array $preview): bool
    {
        $key = Runevel_Redirect_Missing::CONFIG;
        return ($preview['before_config'][$key] ?? array()) !== ($preview['after_config'][$key] ?? array());
    }

    private static function log_policy_changed(array $preview): bool
    {
        $key = Runevel_Redirect_Log::CONFIG;
        $before = $preview['before_config'];
        $after = $preview['after_config'];
        return ($before[$key] ?? array()) !== ($after[$key] ?? array())
            || ($preview['traces'] === array() && $before['log_enabled'] !== $after['log_enabled']);
    }

    private static function render_log_changes(array $before, array $after): void
    {
        echo '<h4>' . esc_html(self::copy('log_title')) . '</h4><div class="runevel-redirect-traces">';
        $shorter = Runevel_Redirect_Log::retention_days($before) > Runevel_Redirect_Log::retention_days($after);
        foreach (array('before' => $before, 'after' => $after) as $side => $config) {
            $exclude = $config[Runevel_Redirect_Log::CONFIG]['exclude'] ?? array();
            echo '<div><h4>' . esc_html(self::copy($side)) . '</h4><p>'
                . esc_html(self::copy($config['log_enabled'] ? 'log_active' : 'log_inactive')) . '</p><dl><dt>' . esc_html(self::copy('log_days'))
                . '</dt><dd>' . esc_html((string) Runevel_Redirect_Log::retention_days($config)) . '</dd><dt>'
                . esc_html(self::copy('log_exclude')) . '</dt><dd>';
            if (!$exclude) {
                echo esc_html(Runevel_Copy::text('common.none'));
            } else {
                echo '<ul class="runevel-redirect-origin-list">';
                foreach ($exclude as $path) { echo '<li><code>' . esc_html($path) . '</code></li>'; }
                echo '</ul>';
            }
            echo '</dd></dl></div>';
        }
        echo '</div>';
        if ($shorter) { echo '<p>' . esc_html(self::copy('log_retention_shorten')) . '</p>'; }
    }

    private static function native_import(array $record, array $get, ?array $ui, string $token): void
    {
        $open = self::scalar($get, 'runevel_redirect_native_open') === '1';
        echo '<details id="runevel-redirect-native-import" class="runevel-redirect-extra"' . ($open ? ' open' : '') . '>'
            . '<summary>' . esc_html(self::copy('native_import_title')) . '</summary><p>' . esc_html(self::copy('native_import_help')) . '</p>';
        $choice = Runevel_Redirect_Native_Import::VENDORS;
        $draft = ($ui['event'] ?? '') === 'native_import_report' ? $ui['draft'] : array();
        $vendor = self::scalar($draft, 'vendor');
        self::form('native_import_report', $record['version']);
        self::select('native_vendor', 'seo.redirect_editor.native_import_plugin', $choice, $vendor);
        self::button('seo.redirect_editor.native_import_inspect');
        echo '</form>';
        if ($vendor !== '') {
            $snapshot = Runevel_Redirect_Native_Import::snapshot($vendor);
            if (is_wp_error($snapshot) || !hash_equals(self::scalar($draft, 'digest'), $snapshot['digest'])) {
                echo '<p role="alert">' . esc_html(self::copy('native_import_changed')) . '</p>';
            } else {
                self::render_native_import_report(Runevel_Redirect_Native_Import::VENDORS[$vendor] . ' ' . $snapshot['version'],
                    Runevel_Redirect_Native_Import::report($snapshot, $record), $record, 'native_import_preview',
                    array('native_vendor' => $vendor, 'native_digest' => $snapshot['digest']));
            }
        }
        $file = ($ui['event'] ?? '') === 'native_import_file_report' ? $ui['draft'] : null;
        echo '<h3>' . esc_html(self::copy('native_import_file_title')) . '</h3><p>'
            . esc_html(self::copy('native_import_file_help')) . '</p>';
        self::form('native_import_file_report', $record['version'], 'enctype="multipart/form-data"');
        $apache_format = Runevel_Redirect_Apache_Import::FORMAT;
        $file_formats = array_diff_key(Runevel_Redirect_File_Import::FORMATS, array($apache_format => true));
        $vendor = $file['vendor'] ?? '';
        self::select('native_file_vendor', 'seo.redirect_editor.native_import_file_format', $file_formats,
            isset($file_formats[$vendor]) ? $vendor : 'yoast');
        self::input('redirect_csv', 'seo.redirect_editor.native_import_file_upload', '', 'file',
            'required accept=".csv,.json,text/csv,application/json"');
        self::button('seo.redirect_editor.native_import_file_check');
        echo '</form>';
        if (isset($file_formats[$vendor])) {
            $label = $file_formats[$vendor];
            if (!in_array($vendor, array('aioseo', Runevel_Redirect_File_Import::AIOSEO_JSON), true)) { $label .= ' · CSV'; }
            self::render_native_import_report($label, $file['entries'], $record, 'native_import_file_preview',
                array('native_report_token' => $token));
        }

        echo '<h3>' . esc_html(self::copy('native_import_apache_title')) . '</h3><p>'
            . esc_html(self::copy('native_import_apache_help')) . '</p>';
        self::form('native_import_file_report', $record['version'], 'enctype="multipart/form-data"');
        echo '<input type="hidden" name="native_file_vendor" value="' . esc_attr($apache_format) . '">';
        self::input('redirect_apache', 'seo.redirect_editor.native_import_apache_file', '', 'file', 'accept=".htaccess,.conf,.txt,text/plain"');
        self::textarea('native_apache_text', 'seo.redirect_editor.native_import_apache_text', '', 5, Runevel_Redirect_Model::MAX_CSV);
        self::button('seo.redirect_editor.native_import_apache_check');
        echo '</form>';
        if ($vendor === $apache_format) {
            self::render_native_import_report(Runevel_Redirect_File_Import::FORMATS[$vendor], $file['entries'],
                $record, 'native_import_file_preview', array('native_report_token' => $token));
        }
        echo '</details>';
    }

    private static function render_native_import_report(string $label, array $entries, array $record, string $action, array $fields): void
    {
        echo '<p>' . esc_html($label) . '</p>';
        if ($entries === array()) {
            echo '<p>' . esc_html(self::copy('native_import_empty')) . '</p>';
            return;
        }

        self::form($action, $record['version']);
        foreach ($fields as $name => $value) {
            echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">';
        }
        $number = $action === 'native_import_file_preview' ? 'native_import_file_line' : 'native_import_number';
        $columns = array('seo.redirect_editor.' . $number, 'seo.field.source_path', 'seo.field.target_url',
            'seo.field.http_status', 'seo.redirect_editor.native_import_result');
        echo '<div class="runevel-redirect-table-wrap runevel-redirect-native-table"><table class="widefat striped"><caption class="screen-reader-text">'
            . wp_kses_post(self::caption('seo.redirect_editor.native_import_title')) . '</caption><thead><tr><th scope="col" class="runevel-redirect-pick">'
            . '<span class="screen-reader-text">' . esc_html(self::copy('native_import_choose')) . '</span></th>';
        foreach ($columns as $column) { echo '<th scope="col">' . wp_kses_post(self::caption($column)) . '</th>'; }
        echo '</tr></thead><tbody>';
        foreach ($entries as $entry) {
            $rules = $entry['rules'] ?? array();
            echo '<tr><td class="runevel-redirect-pick">';
            if ($rules) {
                echo '<input type="checkbox" name="native_import_ids[]" value="' . esc_attr($entry['id'])
                    . '" aria-label="' . esc_attr(self::copy('native_import_choose') . ' ' . $entry['id']) . '">';
            }
            echo '</td>';
            $reason = match ($entry['reason'] ?? '') {
                '' => ($rules[0]['enabled'] ?? true) ? 'native_import_ready' : 'native_import_inactive',
                'navira_redirect_native_import_format' => 'native_import_format',
                'navira_redirect_native_import_trashed' => 'native_import_trashed',
                'navira_redirect_native_import_category' => 'native_import_file_category',
                'navira_redirect_native_import_apache_scope' => 'native_import_apache_scope',
                'navira_redirect_native_import_apache_directive' => 'native_import_apache_directive',
                'navira_redirect_native_import_apache_tail' => 'native_import_apache_tail',
                'navira_redirect_native_import_apache_order' => 'native_import_apache_order',
                'navira_redirect_target', 'navira_redirect_foreign_target' => 'native_import_target',
                default => 'native_import_match',
            };
            $sources = implode(', ', array_map(array(Runevel_Redirect_Model::class, 'source_example'), $rules));
            $rule = $rules[0] ?? array();
            $values = array($entry['id'], $sources, $rule['target'] ?? '', (string) ($rule['status'] ?? ''));
            foreach ($values as $index => $value) {
                echo '<td data-label="' . esc_attr(Runevel_Copy::text($columns[$index])) . '">' . esc_html($value);
                if ($index === 2 && isset($rule['signed_in_target'])) {
                    echo '<small>' . esc_html(self::copy('audience_signed_in') . ' · ' . $rule['signed_in_target']) . '</small>';
                }
                echo '</td>';
            }
            echo '<td data-label="' . esc_attr(self::copy('native_import_result')) . '">' . esc_html(self::copy($reason));
            $conditions = array();
            if (isset($rule['audience'])) { $conditions[] = self::copy('audience_' . $rule['audience']); }
            if (!empty($rule['ignore_case'])) { $conditions[] = self::copy('case_insensitive'); }
            if (($rule['match_query'] ?? null) === '') { $conditions[] = self::copy('query_match_empty'); }
            if (in_array($rule['query_mode'] ?? '', array('preserve', 'preserve_lowercase'), true)) {
                $conditions[] = self::copy('query_' . $rule['query_mode']);
            }
            if (isset($rule['category'])) { $conditions[] = self::category_label($rule['category']); }
            if ($conditions) { echo '<small>' . esc_html(implode(' · ', $conditions)) . '</small>'; }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
        if (array_column($entries, 'rules') !== array()) {
            echo '<p>' . esc_html(self::copy('native_import_select')) . '</p>';
            self::button('seo.redirect_editor.native_import_preview', 'button button-primary');
        }
        echo '</form>';
    }

    private static function response_header_fields(string $name, array $headers): void
    {
        echo '<div data-runevel-response-headers data-invalid-origin="' . esc_attr(self::copy('headers_cors_invalid')) . '">';
        self::textarea($name, 'seo.redirect_editor.headers_fields', Runevel_Redirect_Response_Headers::lines($headers), 4, 7500);
        echo '<p>' . esc_html(self::copy('headers_fields_help')) . '</p><div data-runevel-header-presets hidden>'
            . '<button type="button" class="button" data-runevel-header-security>' . esc_html(self::copy('headers_security')) . '</button>'
            . '<details><summary>' . esc_html(self::copy('headers_cors')) . '</summary>';
        self::input('headers_cors_origin', 'seo.redirect_editor.headers_cors_origin', '', 'text', 'maxlength="280" inputmode="url"');
        echo '<button type="button" class="button" data-runevel-header-cors>' . esc_html(self::copy('headers_cors_add')) . '</button>'
            . '<p role="status" data-runevel-header-status></p></details></div></div>';
    }

    private static function response_headers_editor(array $record, array $get): void
    {
        $open = self::scalar($get, 'runevel_redirect_headers_open') === '1';
        echo '<details id="runevel-redirect-response-headers" class="runevel-redirect-extra"' . ($open ? ' open' : '') . '>'
            . '<summary>' . esc_html(self::copy('headers_site_title')) . '</summary><p>' . esc_html(self::copy('headers_site_help')) . '</p>';
        self::form('site_response_headers', $record['version']);
        self::response_header_fields('site_response_headers', $record[Runevel_Redirect_Response_Headers::CONFIG] ?? array());
        self::textarea('headers_samples', 'seo.redirect_editor.headers_samples', '/', 3, 16384);
        self::button('seo.action.preview', 'button button-primary');
        echo '</form></details>';
    }

    private static function site_headers_changed(array $preview): bool
    {
        $key = Runevel_Redirect_Response_Headers::CONFIG;
        return ($preview['before_config'][$key] ?? array()) !== ($preview['after_config'][$key] ?? array());
    }

    private static function header_values(array $fields): void
    {
        if (!$fields) {
            echo '<p>' . esc_html(Runevel_Copy::text('common.none')) . '</p>';
            return;
        }
        echo '<ul class="runevel-redirect-origin-list">';
        foreach ($fields as $name => $value) {
            echo '<li><code>' . esc_html(Runevel_Redirect_Response_Headers::display_name($name) . ': ' . $value) . '</code></li>';
        }
        echo '</ul>';
    }

    private static function render_preview(array $preview,int $version): void
    {
        echo '<div class="runevel-redirect-preview"><h3>' . wp_kses_post(self::caption('seo.action.preview')) . '</h3>';
        if (RUNEVEL_EDITION === 'pro' && isset($preview['native_import'])) {
            $vendor = $preview['native_import']['vendor'];
            echo '<p>' . esc_html(self::copy('native_import_title') . ' · ' . Runevel_Redirect_Native_Import::VENDORS[$vendor]) . '</p>';
        }
        $origin_changed = self::origin_changed($preview);
        $missing_changed = self::missing_changed($preview);
        $log_policy_changed = self::log_policy_changed($preview);
        $site_headers_changed = self::site_headers_changed($preview);
        $category_only = !$origin_changed && !$missing_changed && !$log_policy_changed && $preview['traces'] === array();
        if (RUNEVEL_EDITION === 'pro') {
            if ($origin_changed) {
                $key = Runevel_Redirect_Origins::CONFIG;
                self::render_origin_changes($preview['before_config'][$key] ?? array(), $preview['after_config'][$key] ?? array());
            }
            if ($missing_changed) {
                $key = Runevel_Redirect_Missing::CONFIG;
                self::render_missing_changes($preview['before_config'][$key] ?? array(), $preview['after_config'][$key] ?? array());
            }
            if ($log_policy_changed) { self::render_log_changes($preview['before_config'], $preview['after_config']); }
            if ($site_headers_changed) {
                $key = Runevel_Redirect_Response_Headers::CONFIG;
                echo '<h4>' . esc_html(self::copy('headers_site_title')) . '</h4><div class="runevel-redirect-traces">';
                foreach (array('before', 'after') as $side) {
                    echo '<div><h4>' . esc_html(self::copy($side)) . '</h4>';
                    self::header_values($preview[$side . '_config'][$key] ?? array());
                    echo '</div>';
                }
                echo '</div>';
            }
            self::render_rule_changes($preview['before_config'], $preview['after_config']);
            $before_rules = array_column($preview['before_config']['rules'], null, 'id');
            foreach ($preview['after_config']['rules'] as $rule) {
                $previous = $before_rules[$rule['id']] ?? array();
                $cache = $rule['cache_seconds'] ?? null;
                if (($previous['cache_seconds'] ?? null) !== $cache) {
                    $value = $cache === null ? self::copy('cache_default')
                        : ($cache === 0 ? self::copy('cache_disabled') : self::copy('cache_duration', array('seconds' => $cache)));
                    echo '<dl><dt>' . esc_html($rule['source'] . ' · ' . self::copy('cache_seconds')) . '</dt><dd>'
                        . esc_html($value) . '</dd></dl>';
                }
                if ($rule['status'] !== 451) { continue; }
                if (($previous['status'] ?? null) === 451
                    && ($previous['legal_notice'] ?? null) === ($rule['legal_notice'] ?? null)) { continue; }
                echo '<dl><dt>' . esc_html($rule['source'] . ' · ' . self::copy('legal_notice')) . '</dt><dd>'
                    . wp_kses_post(nl2br(esc_html($rule['legal_notice'] ?? self::copy('legal_unavailable')))) . '</dd></dl>';
            }
            if ($category_only) {
                $old = $preview['before_config']['categories'] ?? array();
                $new = $preview['after_config']['categories'] ?? array();
                echo '<ul class="runevel-redirect-change-list">';
                foreach (array('category_added' => array_diff($new, $old), 'category_removed' => array_diff($old, $new)) as $message => $paths) {
                    foreach ($paths as $path) {
                        echo '<li>' . esc_html(self::copy($message)) . ' <code>' . esc_html(self::category_label($path)) . '</code></li>';
                    }
                }
                echo '</ul>';
            }
        }
        $has_forecast = array_column($preview['traces'], 'at') !== array();
        foreach ($preview['traces'] as $row) {
            echo '<details open><summary>' . esc_html($row['url']);
            if (isset($row['signed_in'])) {
                echo ' · ' . esc_html(self::copy($row['signed_in'] ? 'audience_signed_in' : 'audience_guest'));
            }
            if (isset($row['at'])) {
                echo ' · ' . esc_html(self::copy('schedule_forecast')) . ' <time datetime="'
                    . esc_attr(gmdate('c', $row['at'])) . '">' . esc_html(gmdate('Y-m-d H:i', $row['at'])) . ' UTC</time>';
            } elseif ($has_forecast) {
                echo ' · ' . esc_html(self::copy('schedule_current'));
            }
            echo '</summary>';
            if (isset($row['request_profile'])) {
                echo '<p>' . esc_html(self::copy('request_conditions_case')) . '</p>';
                self::show_request_conditions($row['request_profile']);
            }
            echo '<div class="runevel-redirect-traces">';
            foreach (array('before','after') as $side) {
                $trace = $row[$side];
                echo '<div><h4>' . wp_kses_post(self::caption('seo.redirect_editor.' . $side)) . '</h4><ol>';
                foreach ($trace['steps'] as $step) {
                    echo '<li><strong>' . esc_html((string)$step['status']) . '</strong> ' . esc_html(str_replace('&', '&amp;', (string) ($step['location']))) . '</li>';
                }
                echo '</ol><p>' . wp_kses_post(self::caption('seo.redirect_editor.terminal')) . ': ';
                if (isset($trace['observation_error'])) { echo wp_kses_post(self::caption('common.unknown')); }
                else { echo '<strong>' . esc_html((string)($trace['status'] ?? '')) . '</strong> ' . esc_html($trace['terminal'] ?? ''); }
                echo '</p>';
                foreach ($trace['response_headers'] ?? array() as $observed) {
                    echo '<p>' . esc_html(self::copy('headers_observed')) . ' <code>' . esc_html($observed['url']) . '</code></p>';
                    self::header_values($observed['fields']);
                }
                echo '</div>';
            }
            echo '</div></details>';
        }
        self::form($preview['approved']?'apply':'approve',$version);
        echo '<input type="hidden" name="token" value="' . esc_attr($preview['token']) . '">';
        if (!$preview['approved']) {
            $approval = match (true) {
                $origin_changed => 'seo.redirect_editor.origin_approval',
                $missing_changed => 'seo.redirect_editor.missing_approval',
                $log_policy_changed => 'seo.redirect_editor.log_policy_approval',
                $site_headers_changed => 'seo.redirect_editor.headers_approval',
                $category_only => 'seo.redirect_editor.category_approval',
                default => 'seo.redirect_editor.approval',
            };
            self::choice('approved', $approval, false, true);
        }
        else { echo '<p>' . wp_kses_post(self::caption('seo.redirect_editor.approved_note')) . '</p>'; }
        self::button($preview['approved']?'seo.action.apply':'seo.action.approve','button button-primary');
        echo '</form></div>';
    }

    private static function render_rule_changes(array $before, array $after): void
    {
        $next = array_column($after['rules'], null, 'id');
        $previous = array_column($before['rules'], null, 'id');
        $changes = array();
        foreach ($before['rules'] as $rule) {
            $candidate = $next[$rule['id']] ?? null;
            if ($candidate === null) {
                $changes[] = array($rule['source'], 'bulk_remove');
            } elseif (($rule['enabled'] ?? true) !== ($candidate['enabled'] ?? true)) {
                $changes[] = array($rule['source'], ($candidate['enabled'] ?? true) ? 'bulk_activate' : 'bulk_deactivate');
            }
        }
        $remaining = array_column($after['trash'] ?? array(), null, 'id');
        foreach ($before['trash'] ?? array() as $entry) {
            $rule = $entry['rule'];
            if (!isset($remaining[$entry['id']]) && ($next[$rule['id']] ?? null) === $rule) {
                $changes[] = array($rule['source'], 'trash_restore');
            } elseif (isset($remaining[$entry['id']])
                && ($rule['category'] ?? '') !== ($remaining[$entry['id']]['rule']['category'] ?? '')) {
                $changes[] = array($rule['source'], 'category_archived',
                    self::category_label($rule['category'] ?? '') . ' → '
                    . self::category_label($remaining[$entry['id']]['rule']['category'] ?? ''));
            }
        }
        $fields = array_flip(Runevel_Redirect_Model::SCHEDULE_FIELDS);
        foreach ($next as $id => $candidate) {
            $old = $previous[$id] ?? array();
            if (array_intersect_key($old, $fields) !== array_intersect_key($candidate, $fields)) {
                $changes[] = array($candidate['source'], 'schedule_updated',
                    self::schedule_summary($old) . ' → ' . self::schedule_summary($candidate));
            }
            if (($old['category'] ?? '') !== ($candidate['category'] ?? '')) {
                $changes[] = array($candidate['source'], 'category_updated',
                    self::category_label($old['category'] ?? '') . ' → ' . self::category_label($candidate['category'] ?? ''));
            }
            if (($old['audience'] ?? 'everyone') !== ($candidate['audience'] ?? 'everyone')) {
                $changes[] = array($candidate['source'], 'audience_updated',
                    self::copy('audience_' . ($old['audience'] ?? 'everyone')) . ' → '
                    . self::copy('audience_' . ($candidate['audience'] ?? 'everyone')));
            }
        }
        if ($changes === array()) { return; }
        echo '<h4>' . esc_html(self::copy('bulk_changed_rules')) . '</h4><ul class="runevel-redirect-change-list">';
        foreach ($changes as $change) {
            echo '<li><code>' . esc_html($change[0]) . '</code> <span>' . esc_html(self::copy($change[1])) . '</span>';
            if (isset($change[2])) { echo '<br><small>' . esc_html($change[2]) . '</small>'; }
            echo '</li>';
        }
        echo '</ul>';
    }

    private static function render_trash(array $record, array $get, bool $active): void
    {
        $trash = array_reverse($record['trash'] ?? array());
        $page = self::integer($get, 'navira_redirect_trash_page');
        echo '<details id="runevel-redirect-trash" data-runevel-redirect-trash' . ($page !== null ? ' open' : '') . '>'
            . '<summary>' . esc_html(self::copy('trash_title')) . '</summary>';
        if ($trash === array()) {
            echo '<p>' . esc_html(self::copy('trash_empty')) . '</p></details>';
            return;
        }
        $pages = (int) ceil(count($trash) / self::RULES_PER_PAGE);
        $page = min(max(1, $page ?? 1), $pages);
        $entries = array_slice($trash, ($page - 1) * self::RULES_PER_PAGE, self::RULES_PER_PAGE);
        $creation = $record['rule_creation']['trash'] ?? array();
        $metrics = self::read_stats($entries, $creation);
        if ($active) {
            self::form('bulk', $record['version'], 'data-runevel-bulk-redirects');
            echo '<input type="hidden" name="bulk_operation" value="restore">'
                . '<label class="runevel-redirect-choice" data-runevel-bulk-toggle hidden><input type="checkbox" data-runevel-bulk-all> '
                . esc_html(self::copy('bulk_select_page')) . '</label>';
        }
        echo '<div class="runevel-redirect-table-wrap"><table class="widefat striped"><thead><tr>';
        if ($active) {
            echo '<th scope="col" class="runevel-redirect-pick"><span class="screen-reader-text">'
                . esc_html(self::copy('bulk_select_rule')) . '</span></th>';
        }
        $headings = array('seo.field.source_path', 'seo.field.target_url', 'seo.field.http_status',
            'seo.redirect_editor.trash_date', 'seo.redirect_editor.category');
        foreach ($headings as $heading) {
            echo '<th scope="col">' . esc_html(Runevel_Copy::text($heading)) . '</th>';
        }
        echo '<th scope="col">' . esc_html(self::copy('stats')) . '</th></tr></thead><tbody>';
        foreach ($entries as $entry) {
            $rule = $entry['rule'];
            $date = wp_date(get_option('date_format') . ' ' . get_option('time_format'), $entry['removed_at']);
            echo '<tr>';
            if ($active) {
                echo '<td class="runevel-redirect-pick"><input type="checkbox" name="bulk_rule_ids[]" value="' . esc_attr($entry['id'])
                    . '" aria-label="' . esc_attr(self::copy('bulk_select_rule') . ' ' . $rule['source'] . ' ' . $date) . '"></td>';
            }
            foreach (array($rule['source'], $rule['target'], (string) $rule['status'], $date,
                self::category_label($rule['category'] ?? '')) as $i => $value) {
                echo '<td data-label="' . esc_attr(Runevel_Copy::text($headings[$i])) . '">' . esc_html($value) . '</td>';
            }
            $id = $entry['id'];
            self::stats_cell($creation[$id] ?? null, $metrics === null ? null : ($metrics[$id] ?? array()));
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        if ($active) {
            self::textarea('bulk_samples', 'seo.redirect_editor.bulk_samples', '', 2);
            echo '<p>' . esc_html(self::copy('bulk_samples_help')) . '</p>';
            self::button('seo.redirect_editor.trash_preview', 'button button-primary');
            echo '</form>';
        }
        if ($pages > 1) {
            echo '<nav class="runevel-redirect-pagination" aria-label="' . esc_attr(self::copy('trash_title')) . '">';
            for ($number = 1; $number <= $pages; $number++) {
                $target = self::target(array('runevel_redirect_trash_page' => $number));
                echo '<a class="button" href="' . esc_url(str_replace('#runevel-redirects', '#runevel-redirect-trash', $target)) . '"'
                    . ($number === $page ? ' aria-current="page"' : '') . '>' . esc_html((string) $number) . '</a>';
            }
            echo '</nav>';
        }
        echo '</details>';
    }

    private static function imports(array $record, bool $active, ?array $server_check): void
    {
        echo '<details class="runevel-redirect-extra"><summary>' . wp_kses_post(self::caption('seo.redirect_editor.csv_title')) . '</summary>';
        echo '<p>' . wp_kses_post(self::caption('seo.redirect_editor.csv_note')) . '</p>';
        self::form('import',$record['version'],'enctype="multipart/form-data"');
        echo '<fieldset' . (!$active?' disabled':'') . '>';
        self::input('redirect_csv','seo.redirect_editor.csv_file','','file','required accept=".csv,text/csv"');
        self::textarea('allowlist','seo.redirect_editor.allowlist',implode("\n",$record['allowlist']),2);
        self::choice('log_enabled','seo.redirect_editor.log_enabled',$record['log_enabled']);
        self::textarea('samples','seo.redirect_editor.samples','',3);
        self::button('seo.redirect_editor.import_csv'); echo '</fieldset></form>';
        self::form('export',$record['version']);self::button('seo.redirect_editor.export_csv');echo '</form></details>';
        if (RUNEVEL_EDITION === 'pro' && $active) {
            self::server_export($record, $server_check);
        }
    }

    private static function server_export(array $record, ?array $server_check): void
    {
        $selection = Runevel_Redirect_Server_Export::partition($record['rules'], $record[Runevel_Redirect_Response_Headers::CONFIG] ?? array());
        $count = count($selection['exportable']);
        echo '<details id="runevel-server-export" class="runevel-redirect-extra notranslate" translate="no" lang="'
            . esc_attr(str_replace('_', '-', Runevel_Copy::locale())) . '"' . ($server_check === null ? '' : ' open') . '><summary>'
            . esc_html(self::copy('server_title')) . '</summary>';
        if (current_user_can('manage_options')) {
            if ($count > 0 && Runevel_Redirect_Apache::supported()) {
                echo '<p>' . esc_html(self::copy('server_sync_help')) . '</p>';
                self::form('sync_server', $record['version']);
                echo '<input type="hidden" name="server_sync_mode" value="install">';
                self::button('seo.redirect_editor.server_sync_install');
                echo '</form>';
            }
            if (Runevel_Redirect_Apache::has_block()) {
                self::form('sync_server', $record['version']);
                echo '<input type="hidden" name="server_sync_mode" value="remove">';
                self::button('seo.redirect_editor.server_sync_remove');
                echo '</form>';
            }
        }
        if ($count === 0) {
            echo '<p>' . esc_html(self::copy('server_no_rules')) . '</p>';
        } else {
            self::server_download_controls($record['version'], $selection);
        }
        if ($server_check !== null) {
            $message = self::server_feedback($server_check);
            if ($message !== '') {
                echo '<p role="status">' . esc_html($message) . '</p>';
            }
        }
        echo '</details>';
    }

    private static function server_download_controls(int $version, array $selection): void
    {
        echo '<p>' . esc_html(self::copy('server_summary', array('exported' => count($selection['exportable']),
            'wordpress' => $selection['wordpress'], 'disabled' => $selection['disabled']))) . '</p>';
        echo '<p>' . esc_html(self::copy('server_only_static')) . '</p>';
        echo '<p>' . esc_html(self::copy('server_apply')) . '</p><p>'
            . esc_html(self::copy('server_php')) . '</p>';
        self::form('export_server', $version);
        self::select('server_format', 'seo.redirect_editor.server_format',
            array('apache' => 'Apache (.htaccess)', 'nginx' => 'Nginx (.conf)'), 'apache');
        self::button('seo.redirect_editor.server_download');
        echo '</form>';
        self::form('check_server', $version);
        self::button('seo.redirect_editor.server_check');
        echo '</form>';
    }

    private static function server_feedback(array $check): string
    {
        $result = $check['result'] ?? '';
        $formats = array('apache' => 'Apache', 'nginx' => 'Nginx');
        $server = $check['format'] ?? '';
        $format = is_string($server) ? ($formats[$server] ?? '') : '';
        $version = $check['version'] ?? null;
        return match ($result) {
            'current', 'different' => $format !== '' && is_int($version)
                ? self::copy('server_check_' . $result, array('server' => $format, 'version' => $version)) : '',
            'unconfirmed', 'unavailable', 'expired' => self::copy('server_check_' . $result),
            'php' => self::copy('server_sync_php'),
            'sync_fallback' => self::copy('server_sync_fallback'),
            'sync_error' => self::copy(match ($check['code'] ?? '') {
                'navira_redirect_server_sync_unsupported' => 'server_sync_unsupported',
                'navira_redirect_server_sync_conflict' => 'server_sync_conflict',
                'navira_redirect_server_sync_verify' => 'server_sync_verify',
                'navira_redirect_server_empty' => 'server_no_rules',
                default => 'server_sync_storage',
            }),
            default => '',
        };
    }

    private static function download_server_rules(array $record, string $format): void
    {
        $owner = Runevel_SEO_Owner::read();
        if (is_wp_error($owner) || ($owner['groups']['redirects']['mode'] ?? '') !== 'active') {
            self::fail(Runevel_Redirect_Model::error('ownership', 409), false);
            return;
        }
        $file = Runevel_Redirect_Server_Export::file($record, $format);
        if (is_wp_error($file)) {
            self::fail($file, false);
            return;
        }
        nocache_headers();
        header('Content-Type: text/plain; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $file['name'] . '"');
        header('X-Content-Type-Options: nosniff');
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Authorized nonced text download built from an allowlisted configuration grammar.
        echo $file['bytes'];
        exit;
    }

    private static function proposals(int $version): void
    {
        $items = Runevel_Redirect_Store::suggestions();
        $current = is_wp_error($items) ? array() : array_filter($items['items'], array(Runevel_Redirect_Store::class, 'suggestion_is_current'));
        if ($current === array()) { return; }
        echo '<details class="runevel-redirect-extra"><summary>' . wp_kses_post(self::caption('seo.redirect_editor.proposal_title')) . '</summary>'
            . '<p>' . wp_kses_post(self::caption('seo.redirect_editor.proposal_note')) . '</p>';
        foreach ($current as $item) {
            $target = $item['rule']['target'] === '' ? self::copy('proposal_gone') : $item['rule']['target'];
            echo '<p>' . esc_html(str_replace('&', '&amp;', (string) ($item['rule']['source']))) . ' → '
                . esc_html(str_replace('&', '&amp;', $target)) . '</p>';
            self::form('proposal',$version);echo '<input type="hidden" name="suggestion_id" value="' . esc_attr($item['id']) . '">';
            self::button('seo.redirect_editor.proposal_add');echo '</form>';
        } echo '</details>';
    }

    private static function log_search(): void
    {
        echo '<div data-runevel-log-search hidden data-url="' . esc_url(admin_url('admin-ajax.php')) . '" data-nonce="'
            . esc_attr(wp_create_nonce('runevel_redirect_log_search')) . '" data-not-found="' . esc_attr(self::copy('log_search_none'))
            . '" data-invalid="' . esc_attr(self::copy('log_search_invalid')) . '" data-error="' . esc_attr(self::copy('log_search_error'))
            . '" data-draft-busy="' . esc_attr(self::copy('log_search_draft_busy')) . '">';
        self::input('journal_path', 'seo.redirect_editor.log_search_path', '', 'search', 'maxlength="1024"');
        echo '<button type="button" class="button" data-runevel-log-find>' . esc_html(self::copy('log_search')) . '</button>'
            . '<p role="status" data-runevel-log-message></p><div data-runevel-log-result hidden><p>'
            . esc_html(self::copy('log_search_visits')) . ' <strong data-runevel-log-visits></strong></p>'
            . '<button type="button" class="button" data-runevel-log-draft>' . esc_html(self::copy('log_search_draft')) . '</button></div></div>';
    }

    private static function log_panel(array $record, array $get, bool $active): void
    {
        $open = self::scalar($get, 'runevel_redirect_log_open') === '1';
        echo '<details id="runevel-redirect-log" class="runevel-redirect-extra"' . ($open ? ' open' : '')
            . '><summary>' . wp_kses_post(self::caption('seo.redirect_editor.log_title')) . '</summary>'
            . '<p>' . wp_kses_post(self::caption('seo.redirect_editor.log_help')) . '</p>';
        $version = $record['version'];
        $days = Runevel_Redirect_Log::retention_days($record);
        $manage = $active && RUNEVEL_EDITION === 'pro';
        if ($manage) {
            self::form('log_policy', $version);
            self::choice('log_enabled', 'seo.redirect_editor.log_enabled', $record['log_enabled']);
            $exclude = $record[Runevel_Redirect_Log::CONFIG]['exclude'] ?? array();
            self::input('log_days', 'seo.redirect_editor.log_days', (string) $days, 'number', 'min="1" max="30" step="1" required');
            self::textarea('log_exclude', 'seo.redirect_editor.log_exclude', implode("\n", $exclude), 3, 16384);
            echo '<p>' . esc_html(self::copy('log_exclude_help')) . '</p>';
            self::button('seo.action.preview', 'button button-primary');
            echo '</form>';
            self::log_search();
        } else {
            echo '<dl><dt>' . esc_html(self::copy('log_days')) . '</dt><dd>' . esc_html((string) $days) . '</dd></dl>';
        }
        $rows = Runevel_Redirect_Log::read();
        if (is_wp_error($rows)) { echo '<p role="alert">' . wp_kses_post(self::caption($rows->get_error_code() === 'navira_redirect_log_read' ? 'error.read_unavailable' : 'seo.state.conflict')) . '</p></details>'; return; }
        if ($manage) {
            self::form('log_export', null);
            echo '<p>' . esc_html(self::copy('log_export_help')) . '</p>';
            self::input('log_export_from', 'seo.redirect_editor.log_export_from', '', 'date');
            self::input('log_export_to', 'seo.redirect_editor.log_export_to', '', 'date');
            self::button('seo.redirect_editor.log_export');
            echo '</form>';
        }
        if ($rows === array()) { echo '<p>' . wp_kses_post(self::caption('seo.redirect_editor.log_empty')) . '</p></details>'; return; }
        if ($manage) { self::form('log_purge_selection', $version); }
        echo '<div class="runevel-redirect-table-wrap"><table class="widefat striped"><caption class="screen-reader-text">'
            . wp_kses_post(self::caption('seo.redirect_editor.log_title')) . '</caption><thead><tr>';
        if ($manage) {
            echo '<th class="runevel-redirect-pick" scope="col"><span class="screen-reader-text">'
                . esc_html(self::copy('log_select')) . '</span></th>';
        }
        foreach (array('path_shape','visits','first','last') as $key) { echo '<th scope="col">' . wp_kses_post(self::caption('seo.redirect_editor.' . $key)) . '</th>'; }
        echo '</tr></thead><tbody>';
        foreach ($rows as $index => $row) {
            echo '<tr>';
            if ($manage) {
                echo '<td class="runevel-redirect-pick"><input type="checkbox" name="log_entries[]" value="'
                    . esc_attr($row['path_hash']) . '" aria-label="' . esc_attr(self::copy('log_select') . ' ' . ($index + 1)) . '"></td>';
            }
            foreach (array('path_shape'=>'path_shape','visits'=>'visits','first_seen'=>'first','last_seen'=>'last') as $key=>$label) {
                echo '<td data-label="' . esc_attr(self::copy($label)) . '">' . esc_html(str_replace('&', '&amp;', (string) ((string)$row[$key]))) . '</td>';
            }echo '</tr>';
        }
        echo '</tbody></table></div>';
        if ($manage) {
            self::choice('approved','seo.redirect_editor.log_delete_confirm',false,true);
            self::button('seo.redirect_editor.log_delete');
            echo '</form>';
        }
        self::form('purge',$version);self::choice('approved','seo.redirect_editor.purge_confirm',false,true);
        self::button('seo.redirect_editor.purge_log');echo '</form></details>';
    }
}
