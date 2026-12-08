<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Shared content analyzer for Pages, Classic and Gutenberg. */
final class Runevel_SEO_Content_UI
{
    private const FOCUS_META = '_runevel_content_focus';
    private const FOCUS_NONCE = 'runevel_seo_content_focus_save';
    private const CORNERSTONE_META = '_runevel_cornerstone';
    private const CORNERSTONE_ACTION = 'runevel_seo_cornerstone_save';
    private const CORNERSTONE_FILTER = 'runevel_cornerstone_filter';
    private const CORNERSTONE_STALE_DAYS = 180;
    private const LINK_COUNTS_FILTER = 'runevel_link_counts';
    private const LINK_COUNTS_ORPHANS = 'orphan';
    private const LINK_COUNTS_COLUMNS = array(
        'runevel-links-incoming' => 'incoming',
        'runevel-links-outgoing' => 'outgoing',
        'runevel-links-external' => 'external',
    );

    private const METRICS = array('word_count' => 'seo.metric.word_count', 'sentence_count' => 'seo.metric.sentence_count',
        'long_sentences' => 'seo.metric.long_sentences', 'paragraph_length' => 'seo.content.paragraph_length',
        'duplicate_description' => 'seo.content.duplicate_description_count');

    private const PREVIOUS_BOX_IDS = array(
        'navira-content-analysis' => 'runevel-content-analysis',
        'navira-metadata-metabox' => 'runevel-metadata-metabox',
    );

    private static ?array $link_list_report = null;

    public static function register(): void
    {
        add_action('add_meta_boxes', array(__CLASS__, 'add_boxes'));
        add_action('current_screen', array(__CLASS__, 'register_editor_preferences'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue'));
        Runevel_Site::register_client_action('wp_ajax_runevel_seo_content_preview', array(__CLASS__, 'ajax_preview'));
        if (RUNEVEL_EDITION === 'pro') {
            Runevel_Site::register_client_action('wp_ajax_runevel_seo_content_focus_save', array(__CLASS__, 'ajax_focus_save'));
            Runevel_Site::register_client_action('wp_ajax_' . self::CORNERSTONE_ACTION, array(__CLASS__, 'ajax_cornerstone_save'));
            add_action('restrict_manage_posts', array(__CLASS__, 'render_cornerstone_filter'), 10, 2);
            add_action('pre_get_posts', array(__CLASS__, 'filter_cornerstone_posts'));
            add_action('current_screen', array(__CLASS__, 'register_link_counts'));
            add_action('restrict_manage_posts', array(__CLASS__, 'render_link_counts_filter'), 10, 2);
            add_action('pre_get_posts', array(__CLASS__, 'filter_orphaned_content'), 20);
        }
    }

    private static function cornerstone_post_type(string $post_type): bool
    {
        $type = get_post_type_object($post_type);
        return RUNEVEL_EDITION === 'pro' && $post_type !== 'attachment' && $type?->public === true && $type->show_ui === true;
    }

    private static function cornerstone_state(int $id): ?string
    {
        return match (get_post_meta($id, self::CORNERSTONE_META, false)) {
            array(), array('0') => '0',
            array('1') => '1',
            default => null,
        };
    }

    private static function link_counts_filter(): string
    {
        $filter = Runevel_Site::client_query(self::LINK_COUNTS_FILTER);
        return in_array($filter, array('1', self::LINK_COUNTS_ORPHANS), true) ? $filter : '0';
    }

    private static function link_list_report(): array
    {
        return self::$link_list_report ??= Runevel_Internal_Links::public_link_report();
    }

    public static function register_link_counts(WP_Screen $screen): void
    {
        $post_type = (string) $screen->post_type;
        if ($screen->base !== 'edit' || !self::cornerstone_post_type($post_type) || !current_user_can('runevel_read')
            || self::link_counts_filter() === '0') {
            return;
        }
        add_filter('manage_' . $post_type . '_posts_columns', array(__CLASS__, 'append_link_columns'));
        add_action('manage_' . $post_type . '_posts_custom_column', array(__CLASS__, 'render_link_count'), 10, 2);
        add_filter('manage_' . $screen->id . '_sortable_columns', array(__CLASS__, 'sortable_link_columns'));
        add_filter('posts_orderby', array(__CLASS__, 'order_by_link_count'), 10, 2);
    }

    public static function append_link_columns(array $columns): array
    {
        foreach (self::LINK_COUNTS_COLUMNS as $column => $direction) {
            $columns[$column] = Runevel_Copy::text('seo.graph.count_' . $direction);
        }
        return $columns;
    }

    public static function sortable_link_columns(array $columns): array
    {
        foreach (array_keys(self::LINK_COUNTS_COLUMNS) as $column) {
            $columns[$column] = array($column, false);
        }
        return $columns;
    }

    public static function order_by_link_count(string $orderby, WP_Query $query): string
    {
        $key = $query->get('orderby');
        $direction = is_string($key) ? (self::LINK_COUNTS_COLUMNS[$key] ?? null) : null;
        if ($direction === null || !$query->is_main_query()) {
            return $orderby;
        }

        global $wpdb;
        $fallback = "{$wpdb->posts}.post_date DESC, {$wpdb->posts}.ID DESC";
        $groups = array();
        foreach (self::link_list_report()['counts'] as $id => $counts) {
            if (isset($counts[$direction]) && current_user_can('read_post', $id)) {
                $groups[(int) $counts[$direction]][] = (int) $id;
            }
        }
        if ($groups === array()) {
            return $orderby !== '' ? $orderby : $fallback;
        }

        $descending = strtoupper((string) $query->get('order')) === 'DESC';
        // Rank real zero counts ahead of rows with no measured count in both directions.
        $cases = array();
        foreach ($groups as $count => $ids) {
            $cases[] = sprintf('WHEN %s.ID IN (%s) THEN %d', $wpdb->posts, implode(',', $ids), $count);
        }
        $missing = $descending ? -1 : PHP_INT_MAX;
        $order = $descending ? 'DESC' : 'ASC';
        return 'CASE ' . implode(' ', $cases) . " ELSE {$missing} END {$order}, {$fallback}";
    }

    public static function render_link_counts_filter(string $post_type, string $which): void
    {
        if ($which !== 'top' || !self::cornerstone_post_type($post_type) || !current_user_can('runevel_read')) {
            return;
        }
        $filter = self::link_counts_filter();
        $label = Runevel_Copy::text('seo.link_count.show');
        echo '<label class="screen-reader-text" for="runevel-link-counts">' . esc_html($label) . '</label>'
            . '<select id="runevel-link-counts" name="' . esc_attr(self::LINK_COUNTS_FILTER) . '">';
        $options = array('0' => 'seo.link_count.hide', '1' => 'seo.link_count.show', self::LINK_COUNTS_ORPHANS => 'seo.link_count.orphans');
        foreach ($options as $value => $key) {
            echo '<option value="' . esc_attr((string) $value) . '"' . selected($filter, (string) $value, false) . '>'
                . esc_html(Runevel_Copy::text($key)) . '</option>';
        }
        echo '</select>';
        if ($filter === self::LINK_COUNTS_ORPHANS && !self::link_list_report()['complete']) {
            echo '<p class="description clear" role="status">' . esc_html(Runevel_Copy::text('seo.link_count.incomplete')) . '</p>';
        } elseif ($filter !== '0') {
            echo '<p class="description clear">' . esc_html(Runevel_Copy::text('seo.link_count.scope')) . '</p>';
        }
    }

    public static function render_link_count(string $column, int $post_id): void
    {
        $direction = self::LINK_COUNTS_COLUMNS[$column] ?? null;
        if ($direction === null || !current_user_can('read_post', $post_id)) { return; }
        $report = self::link_list_report();
        $value = $report['counts'][$post_id][$direction] ?? null;
        if ($value === null) {
            echo '&mdash;';
            return;
        }

        $count = number_format_i18n($value);
        $url = $report['urls'][$post_id] ?? '';
        if ($value === 0 || $url === '') {
            echo esc_html($count);
            return;
        }

        $target = add_query_arg(array(
            'page' => 'runevel',
            'view' => 'links',
            'graph_direction' => 'count_' . $direction,
            'graph_url' => rawurlencode($url),
        ), admin_url('admin.php')) . '#graph';
        echo '<a href="' . esc_url($target) . '" aria-label="'
            . esc_attr(Runevel_Copy::text('seo.graph.count_' . $direction) . ' ' . $count) . '">' . esc_html($count) . '</a>';
    }

    public static function filter_orphaned_content(WP_Query $query): void
    {
        if (!is_admin() || !$query->is_main_query() || self::link_counts_filter() !== self::LINK_COUNTS_ORPHANS
            || !function_exists('get_current_screen') || !current_user_can('runevel_read')) {
            return;
        }
        $screen = get_current_screen();
        if ($screen?->base !== 'edit' || !self::cornerstone_post_type((string) $screen->post_type)) { return; }
        $ids = self::link_list_report()['orphans'];
        $included = array_map('absint', (array) $query->get('post__in', array()));
        $excluded = array_map('absint', (array) $query->get('post__not_in', array()));
        if ($included) {
            $ids = array_intersect($ids, $included);
        }
        // WordPress ignores post__not_in when post__in is set and treats an empty post__in as unfiltered.
        $ids = array_values(array_diff($ids, $excluded));
        $query->set('post__in', $ids ?: array(0));
    }

    public static function is_cornerstone(int $id): bool
    {
        return RUNEVEL_EDITION === 'pro' && $id > 0 && self::cornerstone_state($id) === '1';
    }

    private static function cornerstone_filter(): string
    {
        $filter = Runevel_Site::client_query(self::CORNERSTONE_FILTER);
        return in_array($filter, array('marked', 'stale'), true) ? $filter : '';
    }

    public static function render_cornerstone_filter(string $post_type, string $which): void
    {
        if ($which !== 'top' || !self::cornerstone_post_type($post_type) || !current_user_can('runevel_read')) {
            return;
        }
        $selected = self::cornerstone_filter();
        $label = Runevel_Copy::text('seo.cornerstone.marked');
        echo '<label class="screen-reader-text" for="runevel-cornerstone-filter">' . esc_html($label) . '</label>'
            . '<select id="runevel-cornerstone-filter" name="' . esc_attr(self::CORNERSTONE_FILTER) . '">';
        foreach (array('' => 'seo.cornerstone.filter', 'marked' => 'seo.cornerstone.marked', 'stale' => 'seo.cornerstone.stale') as $value => $key) {
            echo '<option value="' . esc_attr($value) . '"' . selected($selected, $value, false) . '>'
                . esc_html(Runevel_Copy::text($key)) . '</option>';
        }
        echo '</select>';
    }

    public static function filter_cornerstone_posts(WP_Query $query): void
    {
        if (!is_admin() || !$query->is_main_query() || !function_exists('get_current_screen') || !current_user_can('runevel_read')) {
            return;
        }
        $screen = get_current_screen();
        $filter = self::cornerstone_filter();
        if ($filter === '' || $screen?->base !== 'edit' || !self::cornerstone_post_type((string) $screen->post_type)) {
            return;
        }
        $mark = array('key' => self::CORNERSTONE_META, 'value' => '1');
        $existing = (array) $query->get('meta_query');
        $query->set('meta_query', $existing ? array('relation' => 'AND', $existing, $mark) : array($mark));
        if ($filter === 'stale') {
            $age = array('column' => 'post_modified_gmt', 'before' => gmdate('Y-m-d H:i:s', time() - self::CORNERSTONE_STALE_DAYS * DAY_IN_SECONDS),
                'after' => '1970-01-01 00:00:00');
            $existing = (array) $query->get('date_query');
            $query->set('date_query', $existing ? array('relation' => 'AND', $existing, $age) : array($age));
        }
    }

    /** Keep the user's saved classic-editor layout readable under the current box IDs. */
    public static function register_editor_preferences($screen): void
    {
        if (!$screen instanceof WP_Screen || $screen->base !== 'post') {
            return;
        }
        foreach (array('metaboxhidden_', 'closedpostboxes_') as $option) {
            add_filter('get_user_option_' . $option . $screen->id, array(__CLASS__, 'resolve_box_list'));
        }
        add_filter('get_user_option_meta-box-order_' . $screen->id, array(__CLASS__, 'resolve_box_order'));
    }

    private static function existing_current_box_ids(array $ids): array
    {
        return array_fill_keys(array_intersect(array_values(self::PREVIOUS_BOX_IDS), $ids), true);
    }

    private static function resolve_box_ids(array $ids, array &$used): array
    {
        $resolved = array();
        foreach ($ids as $id) {
            $current = is_string($id) ? (self::PREVIOUS_BOX_IDS[$id] ?? null) : null;
            if ($current !== null) {
                if (isset($used[$current])) {
                    continue;
                }
                $used[$current] = true;
                $id = $current;
            }
            $resolved[] = $id;
        }
        return $resolved;
    }

    public static function resolve_box_list($ids)
    {
        if (!is_array($ids)) {
            return $ids;
        }
        $used = self::existing_current_box_ids(array_filter($ids, 'is_string'));
        return self::resolve_box_ids($ids, $used);
    }

    public static function resolve_box_order($order)
    {
        if (!is_array($order)) {
            return $order;
        }
        $ids = array();
        foreach ($order as $value) {
            if (is_string($value)) {
                $ids = array_merge($ids, explode(',', $value));
            }
        }
        $used = self::existing_current_box_ids($ids);
        foreach ($order as $context => $value) {
            if (is_string($value)) {
                $order[$context] = implode(',', self::resolve_box_ids(explode(',', $value), $used));
            }
        }
        return $order;
    }

    private static function caption(string $id, string $slot, string $tag = 'span'): void
    {
        echo '<' . tag_escape($tag) . ' data-runevel-slot="' . esc_attr($slot) . '"><span data-runevel-copy="' . esc_attr($id) . '">'
            . esc_html(Runevel_Copy::text($id)) . '</span></' . tag_escape($tag) . '>';
    }

    private static function aria(string $id, string $slot): string
    {
        return ' data-runevel-slot="' . esc_attr($slot) . '" data-runevel-copy-aria-label="' . esc_attr($id)
            . '" aria-label="' . esc_attr(Runevel_Copy::text($id)) . '"';
    }

    private static function status(string $id, string $slot): void
    {
        echo '<p role="status" data-runevel-slot="' . esc_attr($slot) . '" data-runevel-copy="' . esc_attr($id) . '">'
            . esc_html(Runevel_Copy::text($id)) . '</p>';
    }

    /** Superglobal IDs must not coerce an array, negative value or overflow into another post. */
    private static function post_id($value): ?int
    {
        if (!is_string($value) || strlen($value) > 32 || preg_match('/^[0-9]+$/D', $value) !== 1) { return null; }
        $id = filter_var(ltrim($value, '0') ?: '0', FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
        return is_int($id) ? $id : null;
    }

    private static function can_save_focus(WP_Post $post, bool $supported): bool
    {
        return $supported && RUNEVEL_EDITION === 'pro' && get_post_type_object($post->post_type)?->public === true
            && !in_array($post->post_status, array('auto-draft', 'trash'), true)
            && current_user_can('runevel_read') && current_user_can('edit_post', $post->ID);
    }

    private static function focus_version(array $phrases): string
    {
        return hash('sha256', Runevel_Data_Contract::canonical_json($phrases));
    }

    private static function focus_fields(array $phrases): array
    {
        return array(
            'focus_phrase' => implode("\n", array_column($phrases, 'phrase')),
            'variants' => implode("\n", array_map(static fn(array $item): string => implode(' | ', $item['variants']), $phrases)),
        );
    }

    private static function saved_focus(int $id): ?array
    {
        $rows = get_post_meta($id, self::FOCUS_META, false);
        if ($rows === array()) { return array(); }
        $phrases = count($rows) === 1 && is_array($rows[0]) ? $rows[0] : null;
        if ($phrases === null || Runevel_SEO_Content_Model::validate_phrases($phrases) !== $phrases) {
            return null;
        }
        foreach ($phrases as $item) {
            if (!isset($item['variants']) || ($item['confirmed'] ?? null) !== true) { return null; }
        }
        return $phrases;
    }

    private static function post_locale(WP_Post $post): string
    {
        $tag = Runevel_Languages_Output::assigned_language('post', (int) $post->ID)
            ?? Runevel_SEO_Content_Model::declared_language($post->post_content)
            ?? (get_option('WPLANG') ?: 'en_US');
        $parts = explode('_', str_replace('-', '_', is_string($tag) ? strtolower($tag) : ''));
        if (isset($parts[1])) {
            if ($parts[0] === 'zh' && $parts[1] === 'hant' && count($parts) === 2) { return 'zh'; }
            $region = strlen($parts[1]) === 4 ? ($parts[2] ?? '') : $parts[1];
            if (preg_match('/^[a-z]{2}$/D', $region)) { return $parts[0] . '_' . strtoupper($region); }
        }
        foreach (array_keys(Runevel_Locale::CONTENT_LANGUAGES) as $locale) {
            if ($parts[0] === strtolower(explode('_', $locale)[0])) { return $locale; }
        }
        return preg_match('/^[a-z]{2,3}$/D', $parts[0]) ? $parts[0] : 'en_US';
    }

    private static function focus_watch_allowed(WP_Post $post): bool
    {
        return $post->post_status === 'publish' && $post->post_password === '' && is_post_type_viewable($post->post_type)
            && current_user_can('read_post', $post->ID) && current_user_can('runevel_manage_sources');
    }

    public static function watch_focus(int $id, string $version): ?array
    {
        $post = get_post($id);
        if (!$post instanceof WP_Post || !self::focus_watch_allowed($post)
            || !self::can_save_focus($post, Runevel_SEO_Content_Model::builder_supported($post, $post->post_content))) {
            return null;
        }
        $focus = self::saved_focus($id);
        return $focus !== null && hash_equals(self::focus_version($focus), $version) ? array_column($focus, 'phrase') : null;
    }

    public static function pane(int $id, bool $standalone = false): void
    {
        $post = get_post($id); if (!$post instanceof WP_Post || !current_user_can('runevel_read') || !current_user_can('read_post', $id)) { self::status('error.read_unavailable', 'load-error-status'); return; }
        $post_locale = self::post_locale($post);
        $can_edit = current_user_can('edit_post', $id); $supported = Runevel_SEO_Content_Model::builder_supported($post, $post->post_content);
        $can_save_focus = self::can_save_focus($post, $supported);
        $focus = $can_save_focus ? self::saved_focus($id) : array();
        $fields = self::focus_fields($focus ?? array());
        $focus_attributes = $can_save_focus && $focus !== null
            ? ' data-runevel-focus-nonce="' . esc_attr(wp_create_nonce(self::FOCUS_NONCE . ':' . $id))
                . '" data-runevel-focus-version="' . esc_attr(self::focus_version($focus)) . '"'
            : '';
        echo '<div data-runevel-screen="pages"><section class="runevel-content-pane" data-runevel-section="content" data-runevel-content-post="'
            . esc_attr((string) $id) . '" data-runevel-ajax="' . esc_url(admin_url('admin-ajax.php')) . '" data-runevel-nonce="'
            . esc_attr(wp_create_nonce('navira_seo_content_preview')) . '" data-runevel-locale="' . esc_attr($post_locale) . '"'
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each attribute value above is escaped with esc_attr().
            . $focus_attributes . '>';
        self::render_cornerstone($post, $can_edit);
        foreach (array('rules_help', 'scope_help', 'variants_help') as $help) { self::caption('seo.content.' . $help, $help . '-help', 'p'); }
        if (!$can_edit) { self::status('seo.state.readonly', 'readonly-status'); }
        if (!$supported) { self::status('seo.content.unsupported_builder', 'unsupported_builder-status'); }
        $prefix = 'runevel-content-' . $id;
        foreach (array('focus_phrase' => 'seo.field.focus_phrase', 'variants' => 'seo.field.variants') as $field => $label) {
            echo '<label for="' . esc_attr($prefix . '-' . $field) . '">'; self::caption($label, 'seo-field-' . $field . '-field');
            echo '</label><textarea id="' . esc_attr($prefix . '-' . $field) . '" rows="3" maxlength="2000" data-runevel-content-field="'
                // HTML discards the first newline after the start tag. Preserve empty variant rows.
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
                . esc_attr($field) . '"' . self::aria($label, 'seo-field-' . $field) . ">\n"
                . esc_textarea($fields[$field]) . '</textarea>';
        }
        if ($focus_attributes !== '') {
            self::caption('seo.content.focus_lines', 'focus-lines-help', 'p');
            echo '<button type="button" class="button" data-runevel-focus-save data-runevel-copy="seo.content.focus_save">'
                . esc_html(Runevel_Copy::text('seo.content.focus_save')) . '</button><div data-runevel-focus-result aria-live="polite"></div>';
            if (self::focus_watch_allowed($post) && class_exists('Runevel_Query_Positions', false)) {
                if ($standalone) {
                    Runevel_Query_Positions::focus_form($id, array_column($focus, 'phrase'), self::focus_version($focus));
                } else {
                    $url = add_query_arg(array('runevel_content_post' => $id, 'runevel_focus_watch' => '1'),
                        Runevel_Site::screen_post_url('pages')) . '#runevel-focus-watch-' . $id;
                    echo '<p><a href="' . esc_url($url) . '">' . esc_html(Runevel_Copy::text('seo.query_positions.focus_title')) . '</a></p>';
                }
            }
        } elseif ($can_save_focus) {
            self::status('seo.content.focus_unavailable', 'focus-error-status');
        }
        echo '<label for="' . esc_attr($prefix . '-locale') . '" data-runevel-copy="seo.field.locale">' . esc_html(Runevel_Copy::text('seo.field.locale'))
            . '</label><select id="' . esc_attr($prefix . '-locale') . '" data-runevel-content-field="locale">';
        $languages = Runevel_Locale::CONTENT_LANGUAGES + array($post_locale => $post_locale);
        foreach ($languages as $locale => $name) { echo '<option value="' . esc_attr($locale) . '"'
            . selected($post_locale, $locale, false) . '>' . esc_html($name) . '</option>'; } echo '</select>';
        echo '<details><summary data-runevel-copy="seo.field.content">' . esc_html(Runevel_Copy::text('seo.field.content')) . '</summary><label for="'
            . esc_attr($prefix . '-source') . '">'; self::caption('seo.field.content', 'seo-field-content-field');
        echo '</label><textarea id="' . esc_attr($prefix . '-source') . '" data-runevel-content-field="content" rows="8" maxlength="1048576"'
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
            . self::aria('seo.field.content', 'seo-field-content') . (!$supported || !$can_edit ? ' readonly' : '') . '>'
            . esc_textarea($post->post_content) . '</textarea></details>';
        echo '<button type="button" class="button" data-runevel-content-preview data-runevel-copy="seo.action.preview">'
            . esc_html(Runevel_Copy::text('seo.action.preview')) . '</button><div data-runevel-content-browser></div><div data-runevel-content-result aria-live="polite">';
        if (trim($post->post_content) === '') { self::status('seo.state.empty', 'empty-status'); }
        echo '</div>';
        $ids = array('loading' => 'common.loading', 'error' => 'error.read_unavailable', 'saved' => 'common.saved',
            'focus_error' => 'seo.content.focus_unavailable');
        if ($focus_attributes !== '' && class_exists('Runevel_SEO_Content_Lexicon', false)) {
            $ids += array('synonym_added' => 'seo.content.synonym_added', 'synonym_stale' => 'seo.content.synonym_stale',
                'synonym_limit' => 'seo.content.synonym_limit');
        }
        echo '<script type="application/json" data-runevel-content-copy>' . wp_json_encode(array('ids' => $ids,
            'labels' => array_map(static fn($id) => Runevel_Copy::text($id), $ids)), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . '</script></section></div>';
    }

    public static function result(array $value, bool $can_apply_synonyms = false): void
    {
        if (($value['dictionary_available'] ?? true) === false) {
            self::status('seo.content.dictionary_unavailable', 'dictionary-unavailable-status');
        }
        if (($value['word_count_available'] ?? true) === false) {
            self::status('seo.content.word_break_unavailable', 'word-break-unavailable-status');
        }
        if (!$value['language_supported']) { self::status('seo.content.unsupported_language', 'unsupported_language-status'); }
        if (!$value['visibility_verified']) { self::status('error.read_unavailable', 'load-error-status'); }
        if (!$value['builder_supported']) { self::status('seo.content.unsupported_builder', 'unsupported_builder-status'); }
        echo '<dl class="runevel-content-metrics">';
        foreach (self::METRICS as $field => $label) {
            if (!array_key_exists($field, $value['metrics'])) { continue; }
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
            self::caption($label, $field . '-field', 'dt'); echo '<dd><output' . self::aria($label, $field) . '>'
                . esc_html($value['metrics'][$field] === null ? Runevel_Copy::text('common.unknown') : (string) $value['metrics'][$field]) . '</output><details><summary data-runevel-copy="seo.content.formula">'
                . esc_html(Runevel_Copy::text('seo.content.formula')) . '</summary><code>' . esc_html($value['formulas'][$field]) . '</code></details></dd>';
        } echo '</dl>';
        foreach ($value['phrases'] as $index => $phrase) {
            echo '<div class="runevel-content-phrase"><strong>' . esc_html(str_replace('&', '&amp;', (string) ($phrase['phrase']))) . '</strong><dl>';
            foreach (array('exact_matches', 'normalized_matches') as $field) { self::caption('seo.content.' . $field, $field . '-field', 'dt');
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
                echo '<dd><output' . self::aria('seo.content.' . $field, $field) . '>' . ($phrase[$field] === null ? '-' : esc_html((string) $phrase[$field])) . '</output></dd>'; }
            echo '</dl>';
            if (!empty($phrase['synonym_suggestions'])) {
                self::caption('seo.content.synonyms', 'synonym-heading', 'p');
                echo '<ul class="runevel-content-synonyms" translate="no">';
                foreach ($phrase['synonym_suggestions'] as $group) {
                    echo '<li>';
                    if ($can_apply_synonyms) {
                        foreach ($group as $synonym) {
                            echo '<button type="button" class="button" data-runevel-synonym-index="' . esc_attr((string) $index)
                                . '" data-runevel-synonym="' . esc_attr($synonym) . '">' . esc_html($synonym) . '</button>';
                        }
                    } else { echo esc_html(implode(', ', $group)); }
                    echo '</li>';
                }
                echo '</ul>';
                if ($can_apply_synonyms) { echo '<div data-runevel-synonym-status aria-live="polite"></div>'; }
            }
            $examples = count($phrase['matches']);
            if ($phrase['normalized_matches'] > $examples) {
                echo '<p>' . esc_html(Runevel_Copy::text('seo.content.fragment')) . ' '
                    . esc_html($examples . ' / ' . $phrase['normalized_matches']) . '</p>';
            }
            foreach ($phrase['matches'] as $match) { echo '<p>' . esc_html(str_replace('&', '&amp;', (string) ($match['fragment']))) . '</p><code>'
                . esc_html($match['locator'] . ' @' . $match['word_offset']) . '</code>'; }
            echo '</div>';
        }
        $observations_complete = ($value['metadata_observations']['title_scan']['complete'] ?? true)
            && ($value['metadata_observations']['links_complete'] ?? true);
        if (!$observations_complete) { self::status('error.read_unavailable', 'load-error-status'); }
        if (!$value['findings'] && $value['language_supported'] && $value['visibility_verified'] && ($value['word_count_available'] ?? true) && $observations_complete) { self::status('seo.content.no_findings', 'no_findings-status'); }
        foreach ($value['findings'] as $finding) {
            echo '<article class="runevel-content-finding"><dl>'; self::caption('seo.content.finding_type', 'finding_type-field', 'dt');
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
            echo '<dd><output' . self::aria('seo.content.finding_type', 'finding_type') . '><span data-runevel-slot="'
                . esc_attr($finding['type'] . '-option') . '" data-runevel-copy="seo.content.' . esc_attr($finding['type']) . '">'
                . esc_html(Runevel_Copy::text('seo.content.' . $finding['type'])) . '</span></output></dd>';
            $fragment_label = match ($finding['rule']) {
                'seo.metadata.final_title' => 'seo.metadata.final_title',
                'seo.metadata.final_description', 'seo.content.duplicate_description' => 'seo.metadata.final_description',
                default => 'seo.content.fragment',
            };
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
            self::caption($fragment_label, 'fragment-field', 'dt'); echo '<dd><output' . self::aria($fragment_label, 'fragment') . '>'
                . esc_html($finding['fragment'] === '' ? '-' : str_replace('&', '&amp;', (string) ($finding['fragment']))) . '</output><br><code>' . esc_html($finding['locator']) . '</code>';
            if (isset($finding['related_post_id'])) {
                $id = $finding['related_post_id'];
                $edit = get_edit_post_link($id, 'raw');
                $url = $edit ?: get_permalink($id);
                if (is_string($url) && $url !== '') {
                    echo ' <a href="' . esc_url($url) . '">' . esc_html(Runevel_Copy::text($edit ? 'action.open_editor' : 'action.open_page')) . '</a>';
                }
            }
            echo '</dd>';
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
            self::caption('seo.content.formula', 'formula-field', 'dt'); echo '<dd><output' . self::aria('seo.content.formula', 'formula') . '>'
                . esc_html(Runevel_Copy::text($finding['rule'])) . '</output> <code>' . esc_html($finding['formula']) . '</code></dd>';
            if ($finding['threshold'] !== null) { self::caption('seo.content.threshold', 'threshold-field', 'dt'); echo '<dd><output'
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
                . self::aria('seo.content.threshold', 'threshold') . '>' . esc_html((string) $finding['threshold']) . '</output></dd>'; }
            echo '</dl></article>';
        }
        echo '<details><summary data-runevel-copy="seo.action.source">' . esc_html(Runevel_Copy::text('seo.action.source')) . '</summary>';
        foreach (array('source', 'rendered') as $origin) { echo '<code>' . esc_html($origin . ' SHA256 ' . $value[$origin . '_sha256']) . '</code><ul>';
            foreach ($value[$origin]['blocks'] as $block) { echo '<li><code>' . esc_html($block['locator']) . '</code><p>' . esc_html(str_replace('&', '&amp;', (string) ($block['text']))) . '</p></li>'; }
            echo '</ul>'; }
        foreach ($value['source_findings'] as $finding) { echo '<p><span data-runevel-copy="seo.content.' . esc_attr($finding['type']) . '">'
            . esc_html(Runevel_Copy::text('seo.content.' . $finding['type'])) . '</span>: ' . esc_html(Runevel_Copy::text($finding['rule']))
            . '</p><p>' . esc_html(str_replace('&', '&amp;', (string) ($finding['fragment']))) . '</p><code>' . esc_html($finding['locator'] . ' ' . $finding['formula']) . '</code>'; }
        echo '<textarea class="runevel-literal-copy" readonly spellcheck="false" rows="10" aria-label="' . esc_attr(Runevel_Copy::text('common.technical_details')) . '">' . esc_textarea(wp_json_encode(array('source_metrics' => $value['source_metrics'], 'source_phrases' => $value['source_phrases'],
            'headings_hierarchy' => $value['headings_hierarchy'], 'metadata_observations' => $value['metadata_observations'],
            'links_to_missing_or_noindex_urls' => $value['links_to_missing_or_noindex_urls']), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_HEX_AMP)) . '</textarea></details>';
    }

    public static function render_pages(): void
    {
        echo '<details class="runevel-card" data-runevel-section="content"';
        if (Runevel_Site::client_query('runevel_focus_watch') === '1') {
            echo ' open';
        }
        echo '><summary data-runevel-copy="seo.section.content_quality">'
            . esc_html(Runevel_Copy::text('seo.section.content_quality')) . '</summary>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only selection: post_id() accepts only a string of at most 32 digits and a positive non-overflowing integer. pane() checks navira_read/read_post and escapes output; loose numeric sanitizers would accept malformed IDs.
        $id = (Runevel_Site::client_query('navira_content_post') !== null) ? (self::post_id(is_string(Runevel_Site::client_query('navira_content_post')) ? wp_unslash(Runevel_Site::client_query('navira_content_post')) : null) ?? 0)
            /* phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only fallback: the kind must equal the closed literal post, and post_id() strictly validates the unslashed string without coercing arrays, markup, negative values or overflow. */ : (((Runevel_Site::client_query('navira_meta_kind') !== null) && Runevel_Site::client_query('navira_meta_kind') === 'post') ? (self::post_id(is_string(Runevel_Site::client_query('navira_meta_id') ?? null) ? wp_unslash(Runevel_Site::client_query('navira_meta_id')) : null) ?? 0) : 0);
        echo '<form class="runevel-form-grid" method="get"><input type="hidden" name="page" value="runevel"><input type="hidden" name="view" value="pages"><label data-runevel-copy="seo.scope.identifier">'
            . esc_html(Runevel_Copy::text('seo.scope.identifier')) . '<input type="number" name="runevel_content_post" min="1" value="'
            . esc_attr((string) $id) . '"></label><button class="button" data-runevel-copy="seo.action.source">'
            . esc_html(Runevel_Copy::text('seo.action.source')) . '</button></form>';
        if ($id) { self::pane($id, true); } else { self::status('seo.state.empty', 'empty-status'); }
        echo '</details>';
        if ($id && class_exists('Runevel_Lead_Path_UI', false)) { Runevel_Lead_Path_UI::render($id); }
    }

    public static function add_boxes(): void
    {
        foreach (get_post_types(array('public' => true), 'names') as $type) {
            $post = $GLOBALS['post'] ?? null;
            if ($post instanceof WP_Post && use_block_editor_for_post($post)) { continue; }
            add_meta_box('runevel-content-analysis', Runevel_Copy::text('seo.section.content_quality'),
                static function (WP_Post $post): void { self::pane($post->ID); }, $type, 'side', 'default');
        }
    }

    public static function enqueue(string $hook): void
    {
        $editor = Runevel_Site::is_public_post_editor($hook);
        $pages = in_array($hook, array('toplevel_page_runevel', 'admin_page_navira'), true)
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only local admin asset selection using closed literal page/view values; no state-changing request is processed here.
            && isset($_GET['page'], $_GET['view']) && in_array($_GET['page'], array('runevel', 'navira'), true) && $_GET['view'] === 'pages';
        if (!$editor && !$pages) { return; }
        $post = $GLOBALS['post'] ?? null; $block = $editor && $post instanceof WP_Post && use_block_editor_for_post($post);
        wp_enqueue_style('runevel', RUNEVEL_URL . 'assets/runevel.css', array(), RUNEVEL_VERSION);
        wp_enqueue_script('runevel-content-editor', RUNEVEL_URL . 'assets/runevel-content-editor.js',
            $block ? array('wp-plugins', 'wp-element', 'wp-editor', 'wp-data') : array(),
            RUNEVEL_VERSION . '.' . (string) filemtime(RUNEVEL_DIR . 'assets/runevel-content-editor.js'), true);
        if ($block && ob_start()) {
            try {
                self::pane($post->ID);
                $html = (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }
            wp_add_inline_script('runevel-content-editor', 'window.RunevelContentSidebar=' . wp_json_encode(array('title' => Runevel_Copy::text('seo.section.content_quality'), 'html' => $html), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . ';', 'before');
        }
    }

    private static function preview_error(string $message_id, int $status, array $params = array()): void
    {
        wp_send_json_error(array('message_id' => $message_id, 'message' => Runevel_Copy::text($message_id, $params)), $status);
    }

    private static function render_cornerstone(WP_Post $post, bool $can_edit): void
    {
        if (!self::cornerstone_post_type($post->post_type) || $post->post_status === 'trash') {
            return;
        }
        $state = self::cornerstone_state($post->ID);
        if ($state === null) {
            if ($can_edit) {
                self::status('error.read_unavailable', 'cornerstone-error-status');
            }
            return;
        }
        if (!$can_edit) {
            if ($state === '1') {
                self::caption('seo.cornerstone.mark', 'cornerstone-label', 'p');
            }
            return;
        }
        $nonce = wp_create_nonce(self::CORNERSTONE_ACTION . ':' . $post->ID);
        echo '<div class="runevel-cornerstone"><button class="button' . ($state === '1' ? ' button-primary' : '')
            . '" type="button" data-runevel-cornerstone-toggle disabled'
            . ' data-runevel-cornerstone-nonce="' . esc_attr($nonce) . '" aria-pressed="' . ($state === '1' ? 'true' : 'false')
            . '" data-runevel-copy="seo.cornerstone.mark">' . esc_html(Runevel_Copy::text('seo.cornerstone.mark'))
            . '</button><div data-runevel-cornerstone-result aria-live="polite"></div>';
        self::caption('seo.cornerstone.help', 'cornerstone-help', 'p');
        echo '</div>';
    }

    public static function ajax_cornerstone_save(): void
    {
        if (Runevel_Site::request_method() !== 'POST') {
            self::preview_error('error.forbidden', 405);
            return;
        }
        $id = self::post_id(isset($_POST['post_id']) && is_string($_POST['post_id'])
            ? filter_var(wp_unslash($_POST['post_id']), FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/\A[1-9][0-9]{0,18}\z/D')))
            : null);
        $post = $id === null ? null : get_post($id);
        $nonce = isset($_POST['nonce']) && is_string($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
        if (!$post instanceof WP_Post || !self::cornerstone_post_type($post->post_type) || $post->post_status === 'trash'
            || !current_user_can('runevel_read') || !current_user_can('edit_post', $post->ID)
            || strlen($nonce) > 64 || !wp_verify_nonce($nonce, self::CORNERSTONE_ACTION . ':' . $id)) {
            self::preview_error('error.forbidden', 403);
            return;
        }
        $values = array();
        foreach (array('previous', 'marked') as $field) {
            $values[$field] = isset($_POST[$field]) && is_string($_POST[$field])
                ? filter_var(wp_unslash($_POST[$field]), FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/\A[01]\z/D')))
                : false;
        }
        if ($values['previous'] === false || $values['marked'] === false) {
            self::preview_error('seo.error.validation', 400);
            return;
        }
        $result = self::write_cornerstone($post->ID, $values['previous'], $values['marked']);
        if (is_wp_error($result)) {
            self::preview_error($result->get_error_code(), $result->get_error_data());
            return;
        }
        wp_send_json_success(array('marked' => $result));
    }

    private static function write_cornerstone(int $id, string $previous, string $next): string|WP_Error
    {
        global $wpdb;
        $lock = 'runevel:cornerstone:' . substr(hash('sha256', DB_NAME . ':' . $wpdb->postmeta . ':' . $id), 0, 40);
        if (Runevel_Database::get_lock($lock, 1) !== '1') {
            return new WP_Error('error.read_unavailable', '', 503);
        }
        try {
            wp_cache_delete($id, 'post_meta');
            $current = self::cornerstone_state($id);
            if ($current === null) {
                return new WP_Error('error.read_unavailable', '', 503);
            }
            if ($current === $next) {
                return $next;
            }
            if ($current !== $previous) {
                return new WP_Error('error.version', '', 409);
            }
            $written = metadata_exists('post', $id, self::CORNERSTONE_META)
                ? update_post_meta($id, self::CORNERSTONE_META, $next, $current)
                : add_post_meta($id, self::CORNERSTONE_META, $next, true);
            return $written && self::cornerstone_state($id) === $next ? $next : new WP_Error('error.read_unavailable', '', 503);
        } finally {
            Runevel_Database::release_lock($lock);
        }
    }

    public static function ajax_focus_save(): void
    {
        if (Runevel_Site::request_method() !== 'POST') { self::preview_error('error.forbidden', 405); return; }
        $id = self::post_id(isset($_POST['post_id']) && is_string($_POST['post_id']) ? filter_var(wp_unslash($_POST['post_id']), FILTER_VALIDATE_REGEXP, array('options'=>array('regexp'=>'/\A[1-9][0-9]{0,18}\z/D'))) : null);
        $post = $id === null ? null : get_post($id);
        $nonce = isset($_POST['nonce']) && is_string($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : null;
        if (!$post instanceof WP_Post || !self::can_save_focus($post, Runevel_SEO_Content_Model::builder_supported($post, $post->post_content))
            || !is_string($nonce) || strlen($nonce) > 64
            || !wp_verify_nonce($nonce, self::FOCUS_NONCE . ':' . $id)) {
            self::preview_error('error.forbidden', 403); return;
        }
        $version = isset($_POST['version']) && is_string($_POST['version']) ? filter_var(wp_unslash($_POST['version']), FILTER_VALIDATE_REGEXP, array('options'=>array('regexp'=>'/\A[a-f0-9]{64}\z/D'))) : '';
        $field = array('field' => Runevel_Copy::text('seo.field.focus_phrase'));
        if (!is_string($version) || preg_match('/^[a-f0-9]{64}$/D', $version) !== 1 || !isset($_POST['phrases']) || !is_string($_POST['phrases'])) {
            self::preview_error('seo.reason.field', 400, $field); return;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parse_phrases decodes a bounded JSON list and validates each phrase against sanitize_text_field without changing the words.
        $phrases = Runevel_SEO_Content_Model::parse_phrases(wp_unslash($_POST['phrases']));
        if (is_wp_error($phrases)) {
            wp_send_json_error(array('message_id' => $phrases->get_error_data()['message_id'] ?? 'seo.reason.field',
                'message' => $phrases->get_error_message()), 400); return;
        }
        $phrases = array_map(static fn(array $item): array => array(
            'phrase' => $item['phrase'], 'variants' => $item['variants'] ?? array(), 'confirmed' => true,
        ), $phrases);
        foreach ($phrases as $item) {
            foreach ($item['variants'] as $variant) {
                if (str_contains($variant, '|')) { self::preview_error('seo.reason.field', 400, $field); return; }
            }
        }
        foreach (self::focus_fields($phrases) as $text) {
            if (preg_match('/^.{0,2000}$/suD', $text) !== 1) {
                self::preview_error('seo.reason.field', 400, $field); return;
            }
        }
        $stored = self::write_focus($id, $version, $phrases);
        if (is_wp_error($stored)) {
            self::preview_error($stored->get_error_code(), $stored->get_error_data()); return;
        }
        wp_send_json_success(array('version' => $stored));
    }

    private static function write_focus(int $id, string $version, array $phrases): string|WP_Error
    {
        global $wpdb;
        $lock = 'runevel:focus:' . substr(hash('sha256', DB_NAME . ':' . $wpdb->postmeta . ':' . $id), 0, 48);
        if (Runevel_Database::get_lock($lock, 1) !== '1') {
            return new WP_Error('seo.content.focus_unavailable', '', 503);
        }
        try {
            wp_cache_delete($id, 'post_meta');
            $current = self::saved_focus($id);
            if ($current === null) { return new WP_Error('seo.content.focus_unavailable', '', 503); }
            if ($current === $phrases) { return self::focus_version($current); }
            if (!hash_equals(self::focus_version($current), $version)) {
                return new WP_Error('seo.content.focus_conflict', '', 409);
            }
            $next = wp_slash($phrases);
            $written = metadata_exists('post', $id, self::FOCUS_META)
                ? update_post_meta($id, self::FOCUS_META, $next, $current)
                : add_post_meta($id, self::FOCUS_META, $next, true);
            return $written && self::saved_focus($id) === $phrases
                ? self::focus_version($phrases) : new WP_Error('seo.content.focus_unavailable', '', 503);
        } finally {
            Runevel_Database::release_lock($lock);
        }
    }

    private static function visibility(string $json, array $ids): ?array
    {
        if (strlen($json) > 400000 || !array_is_list($ids) || count($ids) > Runevel_SEO_Content_Model::MAX_NODES) {
            return null;
        }
        try {
            $object = Runevel_Strict_Json::decode_object($json, 4);
        } catch (JsonException|InvalidArgumentException $error) {
            return null;
        }
        $values = (array) $object;
        if (count($values) !== count($ids)) { return null; }
        foreach ($ids as $index => $id) {
            if ($id !== (string) ($index + 1) || !is_bool($values[$id] ?? null)) { return null; }
        }
        return $values;
    }

    private static function read_preview(string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{48}$/D', $token) !== 1) { return null; }
        $encoded = Runevel_Client_Options::get_transient('navira_content_preview_' . $token);
        if (!is_string($encoded) || strlen($encoded) > 8388608) { return null; }
        $decoded = base64_decode($encoded, true);
        if (!is_string($decoded)) { return null; }
        try {
            $prepared = json_decode($decoded, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            return null;
        }
        if (!is_array($prepared) || ($prepared['schema'] ?? null) !== 'runevel.content-preview.v1'
            || !is_string($prepared['source'] ?? null) || !is_string($prepared['preview_html'] ?? null)
            || strlen($prepared['preview_html']) > Runevel_SEO_Content_Model::MAX_BYTES
            || preg_match('//u', $prepared['preview_html']) !== 1
            || !is_string($prepared['rendered_sha256'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $prepared['rendered_sha256']) !== 1
            || !is_array($prepared['metadata'] ?? null) || !is_string($prepared['metadata']['title'] ?? null)
            || !is_string($prepared['metadata']['description'] ?? null)
            || !Runevel_SEO_Content_Model::valid_metadata($prepared['metadata'])
            || !is_bool($prepared['builder_supported'] ?? null) || !is_array($prepared['visibility_ids'] ?? null)) {
            return null;
        }
        return Runevel_SEO_Content_Model::sanitize_preview_source($prepared['source']) === $prepared['source'] ? $prepared : null;
    }

    public static function ajax_preview(): void
    {
        if (Runevel_Site::request_method() !== 'POST') { self::preview_error('error.forbidden', 405); return; }
        if (!current_user_can('runevel_read')) {
            self::preview_error('error.forbidden', 403);
            return;
        }
        $nonce_field = isset($_POST['nonce']) ? 'nonce' : (isset($_POST['_ajax_nonce']) ? '_ajax_nonce' : '_wpnonce');
        $nonce = isset($_POST[$nonce_field]) && is_string($_POST[$nonce_field])
            ? sanitize_text_field(wp_unslash($_POST[$nonce_field])) : '';
        if (!wp_verify_nonce($nonce, 'navira_seo_content_preview')) {
            wp_die(-1, '', array('response' => 403));
            return;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- post_id() checks the exact numeric form and integer bounds before the ID is read.
        $id = self::post_id(isset($_POST['post_id']) && is_string($_POST['post_id']) ? filter_var(wp_unslash($_POST['post_id']), FILTER_VALIDATE_REGEXP, array('options'=>array('regexp'=>'/\A[1-9][0-9]{0,18}\z/D'))) : null);
        $post = $id === null ? null : get_post($id);
        if (!$post instanceof WP_Post || !current_user_can('read_post', $id)) {
            self::preview_error('error.forbidden', 403); return;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Preserve block bytes for authorization and pass only the cleaned version to consumers below.
        $source = isset($_POST['source']) && is_string($_POST['source']) ? wp_unslash($_POST['source']) : null;
        if ((isset($_POST['source']) && $source === null)
            || ($source !== null && $source !== $post->post_content
                && (!current_user_can('edit_post', $id) || !Runevel_SEO_Content_Model::builder_supported($post, $post->post_content)))) {
            self::preview_error('error.forbidden', 403); return;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The mode must exactly match one of the two allowed literals below.
        $mode = isset($_POST['mode']) && is_string($_POST['mode']) ? wp_unslash($_POST['mode']) : '';
        $locale = !isset($_POST['locale']) ? self::post_locale($post)
            : (is_string($_POST['locale']) ? sanitize_text_field(wp_unslash($_POST['locale'])) : '');
        if (!in_array($mode, array('render', 'analyze'), true) || preg_match('/^[a-z]{2,3}(?:_[A-Z]{2})?$/D', $locale) !== 1
            || (isset($_POST['phrases']) && !is_string($_POST['phrases']))) {
            self::preview_error('seo.reason.field', 400); return;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The bounded JSON is decoded before each phrase, variant and flag is validated and normalized.
        $phrases_json = isset($_POST['phrases']) ? wp_unslash($_POST['phrases']) : '[]';
        $phrases = Runevel_SEO_Content_Model::parse_phrases($phrases_json);
        if (is_wp_error($phrases)) {
            $data = $phrases->get_error_data();
            wp_send_json_error(array('message' => $phrases->get_error_message(), 'message_id' => $data['message_id'] ?? 'seo.reason.field'), 400);
            return;
        }
        if ($mode === 'render') {
            $prepared = Runevel_SEO_Content_Model::prepare_post($id, $source);
            if (is_wp_error($prepared)) {
                wp_send_json_error(array('message_id' => 'error.read_unavailable', 'message' => $prepared->get_error_message()), 400);
                return;
            }
            $token = bin2hex(random_bytes(24));
            $prepared['schema'] = 'runevel.content-preview.v1';
            $prepared['actor_id'] = get_current_user_id();
            $prepared['blog_id'] = get_current_blog_id();
            $prepared['rendered_sha256'] = hash('sha256', $prepared['rendered_raw']);
            unset($prepared['rendered_raw']);
            $encoded = wp_json_encode($prepared, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($encoded) || strlen($encoded) > 6291456
                || !Runevel_Client_Options::set_transient('navira_content_preview_' . $token, base64_encode($encoded), 10 * MINUTE_IN_SECONDS)) {
                self::preview_error('error.read_unavailable', 503); return;
            }
            wp_send_json_success(array('render_token' => $token, 'preview_html' => $prepared['preview_html'],
                'source_sha256' => hash('sha256', $prepared['source']), 'rendered_sha256' => $prepared['rendered_sha256']));
            return;
        }
        $safe_source = Runevel_SEO_Content_Model::sanitize_preview_source($source ?? $post->post_content);
        if (is_wp_error($safe_source)) { self::preview_error('seo.reason.field', 400); return; }
        $token = isset($_POST['render_token']) && is_string($_POST['render_token']) ? sanitize_text_field(wp_unslash($_POST['render_token'])) : '';
        $prepared = self::read_preview($token);
        if ($prepared === null || ($prepared['actor_id'] ?? null) !== get_current_user_id()
            || ($prepared['blog_id'] ?? null) !== get_current_blog_id() || ($prepared['post_id'] ?? null) !== $id
            || ($prepared['target_source_sha256'] ?? null) !== hash('sha256', $post->post_content)
            || $safe_source !== $prepared['source']) {
            self::preview_error('error.read_unavailable', 409); return;
        }
        $visibility = isset($_POST['visibility']) && is_string($_POST['visibility'])
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- visibility() requires a strict JSON object with exactly the saved numeric node IDs and boolean values.
            ? self::visibility(wp_unslash($_POST['visibility']), $prepared['visibility_ids']) : null;
        if ($visibility === null) { self::preview_error('error.read_unavailable', 409); return; }
        $rendered_hash = $prepared['rendered_sha256'];
        $result = Runevel_SEO_Content_Model::analyze($prepared['source'], $prepared['preview_html'], $locale, $phrases,
            $prepared['metadata'], $prepared['builder_supported'], $visibility);
        if (is_wp_error($result)) { $data = $result->get_error_data(); wp_send_json_error(array('message' => $result->get_error_message(), 'message_id' => $data['message_id'] ?? 'seo.reason.field'), (int) ($data['status'] ?? 400)); }
        $result['rendered_original_sha256'] = $rendered_hash;
        try {
            if (!ob_start()) { throw new RuntimeException('content_render_buffer'); }
            try {
                $can_apply_synonyms = self::can_save_focus($post, $prepared['builder_supported']) && self::saved_focus($id) !== null;
                self::result($result, $can_apply_synonyms);
                $html = (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }
        } catch (Throwable $error) {
            wp_send_json_error(array('message_id' => 'error.read_unavailable', 'message' => Runevel_Copy::text('error.read_unavailable')), 503);
            return;
        }
        wp_send_json_success(array('html' => $html, 'actual' => $result), null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
