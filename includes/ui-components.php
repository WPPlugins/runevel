<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Catalog-bound text for one confirmed product state, never a list of alternatives. */
final class Runevel_UI_Component
{
    /** Author blocks are nonempty Markdown lines, independent of optional blank separators. */
    private static function guide_blocks(string $document): array
    {
        $lines = preg_split('/\r\n|\r|\n/u', trim($document)) ?: array();
        return array_values(array_filter(array_map('trim', $lines), static fn(string $line): bool => $line !== ''));
    }

    /** Resolve section-backed topics in the selected locale, without changing author text. */
    private static function topic_guide_blocks(array $topic, array $blocks, array $index): array
    {
        foreach ((array) ($index['guide_sections'] ?? array()) as $section) {
            if (!is_array($section) || ($section['id'] ?? '') !== ($topic['id'] ?? null)) {
                continue;
            }
            $title = $section[Runevel_Copy::guide_locale()] ?? null;
            if (!is_string($title)) { continue; }
            foreach ($blocks as $position => $block) {
                if (preg_match('/^(#{1,3})\s+(.+)$/u', $block, $match) !== 1 || $match[2] !== $title) {
                    continue;
                }
                $level = strlen($match[1]);
                $end = $position + 1;
                while ($end < count($blocks)) {
                    if (preg_match('/^(#{1,3})\s+/u', $blocks[$end], $next) === 1 && strlen($next[1]) <= $level) { break; }
                    ++$end;
                }
                return range($position, $end - 1);
            }
        }
        return array_values(array_filter((array) ($topic['guide_blocks'] ?? array()), 'is_int'));
    }
    /** Render escaped Markdown tables while preserving every existing guide block index. */
    private static function guide_tables(array $blocks): array
    {
        $tables = array();
        for ($i = 0; $i + 1 < count($blocks); ++$i) {
            if (!str_starts_with($blocks[$i], '|') || preg_match('/^\|(?:\s*:?-+:?\s*\|)+$/D', $blocks[$i + 1]) !== 1) {
                continue;
            }
            $headers = array_map('trim', explode('|', trim($blocks[$i], '|')));
            $start = $i;
            $end = $i + 2;
            $rows = array();
            while ($end < count($blocks) && str_starts_with($blocks[$end], '|')) {
                $cells = array_map('trim', explode('|', trim($blocks[$end], '|')));
                if (count($cells) !== count($headers)) { break; }
                $rows[] = $cells;
                ++$end;
            }
            if (!$rows) { continue; }
            $html = '<div class="runevel-table-wrap" role="region" tabindex="0" aria-label="' . esc_attr(Runevel_Copy::text('seo.documentation.editions')) . '"><table class="widefat runevel-responsive-table"><thead><tr>';
            foreach ($headers as $header) { $html .= '<th scope="col">' . esc_html($header) . '</th>'; }
            $html .= '</tr></thead><tbody>';
            foreach ($rows as $row) {
                $html .= '<tr>';
                foreach ($row as $column => $value) { $html .= '<td data-label="' . esc_attr($headers[$column]) . '">' . esc_html($value) . '</td>'; }
                $html .= '</tr>';
            }
            $html .= '</tbody></table></div>';
            for ($position = $start; $position < $end; ++$position) { $tables[$position] = $position === $start ? $html : ''; }
            $i = $end - 1;
        }
        return $tables;
    }

    /** Escape and display the exact author guide without inventing paragraphs. */
    public static function guide(): string
    {
        $document = Runevel_Copy::guide();
        if ($document === null) {
            return '<p data-runevel-copy="error.read_unavailable">'
                . esc_html(Runevel_Copy::text('error.read_unavailable')) . '</p>';
        }
        $locale = Runevel_Copy::guide_locale();
        $index = self::documentation_index();
        $html = '<section class="runevel-section runevel-guide" id="release" data-runevel-section="release"'
            . ' data-runevel-document-locale="' . esc_attr($locale) . '" lang="' . esc_attr(str_replace('_', '-', $locale)) . '">';
        $blocks = self::guide_blocks($document);
        $tables = self::guide_tables($blocks);
        $list_open = false;
        foreach ($blocks as $position => $block) {
            if (preg_match('/^([0-9]{1,3})\.\s+(.+)$/u', $block, $item) === 1) {
                if (!$list_open) {
                    $html .= '<ol class="runevel-guide-steps" start="' . (int) $item[1] . '">';
                    $list_open = true;
                }
                $html .= '<li data-runevel-guide-block="' . $position . '">' . esc_html($item[2]) . '</li>';
                continue;
            }
            if ($list_open) { $html .= '</ol>'; $list_open = false; }
            if (array_key_exists($position, $tables)) { $html .= $tables[$position]; continue; }
            if (preg_match('/^(#{1,3})\s+([^\r\n]+)$/u', $block, $match) === 1) {
                $tag = 'h' . (strlen($match[1]) + 1);
                $anchor = self::guide_anchor($position, $match[2], $index, $locale);
                $html .= '<' . $tag . ' id="' . esc_attr($anchor) . '">' . esc_html($match[2]) . '</' . $tag . '>';
            } else {
                $html .= '<p>' . esc_html($block) . '</p>';
            }
        }
        if ($list_open) { $html .= '</ol>'; }
        return $html . '</section>';
    }


    private static function guide_anchor(int $position, string $title, array $index, string $locale): string
    {
        foreach ((array) ($index['guide_sections'] ?? array()) as $section) {
            if (($section[$locale] ?? null) === $title) { return 'runevel-guide-' . $section['id']; }
        }
        return 'runevel-guide-block-' . $position;
    }

    private static function guide_url(string $locale): string
    {
        return add_query_arg(array('page' => 'runevel', 'view' => 'help', 'runevel_guide_lang' => $locale), admin_url('admin.php'));
    }

    /** Every heading in the selected manual is searchable, including local market guidance. */
    private static function guide_matches(string $query, array $blocks, array $index): string
    {
        $locale = Runevel_Copy::guide_locale();
        $links = array();
        $anchor = '';
        $title = '';
        foreach ($blocks as $position => $block) {
            if (preg_match('/^#{1,3}\s+(.+)$/u', $block, $heading)) {
                $title = $heading[1];
                $anchor = self::guide_anchor($position, $title, $index, $locale);
            }
            if ($anchor !== '' && !isset($links[$anchor]) && preg_match('~' . preg_quote($query, '~') . '~iu', $block)) {
                $links[$anchor] = $title;
            }
        }
        if (!$links) { return ''; }
        $html = '<ul class="runevel-guide-matches" lang="' . esc_attr(str_replace('_', '-', $locale)) . '">';
        $base = self::guide_url($locale);
        foreach ($links as $id => $text) {
            $html .= '<li><a href="' . esc_url($base . '#' . $id) . '">' . esc_html($text) . '</a></li>';
        }
        return $html . '</ul>';
    }

    /** Installed help data must retain its object/list and leaf types. */
    private static function valid_documentation_index(mixed $data): bool
    {
        if (!$data instanceof stdClass || ($data->schema ?? null) !== 'navira.documentation-index.v1'
            || !is_array($data->topics ?? null) || !array_is_list($data->topics)
            || !is_array($data->guide_sections ?? null) || !array_is_list($data->guide_sections)
            || !($data->error_topics ?? null) instanceof stdClass) { return false; }
        foreach ($data->topics as $topic) {
            if (!$topic instanceof stdClass || !is_string($topic->id ?? null)
                || !preg_match('/^[a-z_]+$/D', $topic->id) || !is_string($topic->title ?? null)
                || $topic->title === '') { return false; }
            if (property_exists($topic, 'body') && !is_string($topic->body)) { return false; }
            if (property_exists($topic, 'guide_blocks')) {
                if (!is_array($topic->guide_blocks) || !array_is_list($topic->guide_blocks)) { return false; }
                foreach ($topic->guide_blocks as $position) {
                    if (!is_int($position) || $position < 0) { return false; }
                }
            } elseif (!is_string($topic->body ?? null)) { return false; }
        }
        foreach (get_object_vars($data->error_topics) as $message => $topic) {
            if (!is_string($message) || !is_string($topic) || !preg_match('/^[a-z_]+$/D', $topic)) { return false; }
        }
        foreach ($data->guide_sections as $section) {
            if (!$section instanceof stdClass || !is_string($section->id ?? null)
                || !preg_match('/^[a-z_]+$/D', $section->id)
                || !is_string($section->ru_RU ?? null) || !is_string($section->en_US ?? null)) { return false; }
        }
        $compatibility = $data->compatibility ?? null;
        if (!$compatibility instanceof stdClass || !is_string($compatibility->product_version ?? null)
            || !is_array($compatibility->environments ?? null) || !array_is_list($compatibility->environments)) { return false; }
        foreach ($compatibility->environments as $environment) {
            if (!$environment instanceof stdClass) { return false; }
            foreach (array('wordpress', 'php', 'database', 'theme') as $key) {
                if (!is_string($environment->{$key} ?? null)) { return false; }
            }
            if (!($environment->plugins ?? null) instanceof stdClass) { return false; }
            foreach (get_object_vars($environment->plugins) as $plugin => $version) {
                if (!is_string($plugin) || !is_string($version)) { return false; }
            }
        }
        return true;
    }

    /** Stable links to author-approved help topics and error messages. */
    private static function documentation_index(): array
    {
        $path = RUNEVEL_DIR . 'docs/public/reference.json';
        $raw = is_readable($path) ? file_get_contents($path) : false;
        $data = is_string($raw) && strlen($raw) <= 131072 ? json_decode($raw) : null;
        return self::valid_documentation_index($data) ? json_decode($raw, true) : array();
    }

    private static function help_query(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only literal search: the caller validates type/200-character UTF-8 bounds, preg_quote protects matching, and the form/output are escaped. Preserve invalid input types for validation.
        $value = wp_unslash($_GET['help_query'] ?? '');
        return is_string($value) ? trim($value) : '';
    }

    /** Apply the search field's existing character limit to direct GET requests too. */
    private static function help_query_invalid(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- This read-only validator must preserve non-string input so it can reject it; decoded strings are checked against the 200-character UTF-8 bound below.
        $value = wp_unslash($_GET['help_query'] ?? '');
        return !is_string($value) || preg_match('/\A.{0,200}\z/us', $value) !== 1;
    }

    /** Search the installed author topics through the ordinary Help GET route. */
    public static function help(): string
    {
        $query = self::help_query();
        $invalid = self::help_query_invalid();
        $label = Runevel_Copy::text('common.search');
        $error = $invalid ? Runevel_Copy::text('seo.reason.field', array('field' => $label)) : '';
        $locale = Runevel_Copy::guide_locale();
        $base = self::guide_url($locale);
        $options = '';
        foreach (Runevel_Copy::guide_languages() as $code => $name) {
            $options .= '<option value="' . esc_attr($code) . '" lang="' . esc_attr(str_replace('_', '-', $code)) . '"'
                . selected($code, $locale, false) . '>' . esc_html($name) . '</option>';
        }
        $html = '<div class="runevel-help-actions" data-runevel-slot="actions">'
            . '<a class="button" href="' . esc_url($base . '#release') . '" data-runevel-copy="action.open_help">'
            . esc_html(Runevel_Copy::text('action.open_help')) . '</a></div>';
        if ($invalid) {
            $html .= '<div class="runevel-help-validation" data-runevel-slot="validation-error-status"'
                . ' data-runevel-state="validation_error" role="alert" aria-live="assertive">'
                . '<p data-runevel-copy="seo.reason.field">' . esc_html($error) . '</p>'
                . '<a class="button" href="#runevel-help-search" data-runevel-copy="common.search">'
                . esc_html($label) . '</a></div>';
        }
        $html .= '<form class="runevel-help-search" method="get" action="' . esc_url(admin_url('admin.php')) . '" data-runevel-slot="filters">'
            . '<input type="hidden" name="page" value="runevel"><input type="hidden" name="view" value="help">'
            . '<label for="runevel-guide-language">' . esc_html(Runevel_Copy::text('seo.documentation.guide_language')) . '</label>'
            . '<select id="runevel-guide-language" name="runevel_guide_lang">' . $options . '</select>'
            . '<label for="runevel-help-search" data-runevel-copy="common.search">' . esc_html($label) . '</label>'
            . '<input id="runevel-help-search" type="search" name="help_query" value="' . esc_attr($query) . '" maxlength="200"'
            . ($invalid ? ' aria-invalid="true" aria-describedby="runevel-help-search-error"' : '') . '>'
            . '<button class="button button-primary" type="submit" data-runevel-copy="common.search">' . esc_html($label) . '</button>'
            . ($invalid ? '<p id="runevel-help-search-error" class="runevel-help-field-error" data-runevel-copy="seo.reason.field">' . esc_html($error) . '</p>' : '') . '</form>';
        if ($invalid) {
            return $html;
        }
        $html .= self::help_topics();
        return $html . ($query === '' ? self::guide() : '');
    }

    public static function help_topics(): string
    {
        $index = self::documentation_index();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Selects an installed help topic only; the query value is type-checked, decoded and sanitized before matching/rendering.
        $selected = is_string($_GET['topic'] ?? '') ? sanitize_key(wp_unslash($_GET['topic'] ?? '')) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Selects an installed error article only; no data is changed and the query value is decoded and sanitized here.
        $error_id = is_string($_GET['help_error'] ?? '') ? sanitize_text_field(wp_unslash($_GET['help_error'] ?? '')) : '';
        if (isset($index['error_topics'][$error_id])) {
            $selected = (string) $index['error_topics'][$error_id];
        }
        $document = Runevel_Copy::guide();
        $blocks = is_string($document) ? self::guide_blocks($document) : array();
        $tables = self::guide_tables($blocks);
        $query = self::help_query();
        $found = 0;
        $html = '<div class="runevel-help-topics" data-runevel-slot="topics">';
        foreach ((array) ($index['topics'] ?? array()) as $topic) {
            if (!is_array($topic) || !preg_match('/^[a-z_]+$/D', (string) ($topic['id'] ?? ''))) {
                continue;
            }
            $id = (string) $topic['id'];
            $positions = self::topic_guide_blocks($topic, $blocks, $index);
            if ($query !== '') {
                $search_text = Runevel_Copy::text((string) $topic['title']);
                foreach ($positions as $position) {
                    if (is_int($position) && isset($blocks[$position])) {
                        $search_text .= ' ' . $blocks[$position];
                    }
                }
                if (isset($topic['body'])) {
                    $search_text .= ' ' . Runevel_Copy::text((string) $topic['body']);
                }
                if (preg_match('~' . preg_quote($query, '~') . '~iu', $search_text) !== 1) {
                    continue;
                }
            }
            $found++;
            $html .= '<details id="runevel-help-' . esc_attr($id) . '" data-runevel-doc-topic="' . esc_attr($id) . '"' . ($selected === $id || $query !== '' ? ' open' : '') . '>';
            $html .= '<summary data-runevel-copy="' . esc_attr((string) $topic['title']) . '">' . esc_html(Runevel_Copy::text((string) $topic['title'])) . '</summary>';
            if (isset($topic['guide_blocks'])) {
                foreach ($positions as $position) {
                    if (is_int($position) && array_key_exists($position, $tables)) { $html .= $tables[$position]; continue; }
                    if (is_int($position) && isset($blocks[$position]) && !str_starts_with($blocks[$position], '#')) {
                        $html .= '<p data-runevel-guide-block="' . $position . '">' . esc_html($blocks[$position]) . '</p>';
                    }
                }
            } else {
                $html .= '<p data-runevel-copy="' . esc_attr((string) $topic['body']) . '">' . esc_html(Runevel_Copy::text((string) $topic['body'])) . '</p>';
            }
            if ($id === 'compatibility' && is_array($index['compatibility'] ?? null)) {
                $facts = $index['compatibility'];
                $html .= '<h4 data-runevel-copy="seo.release.compatibility">' . esc_html(Runevel_Copy::text('seo.release.compatibility')) . '</h4>';
                $html .= '<p data-runevel-copy="seo.release.release_help">' . esc_html(Runevel_Copy::text('seo.release.release_help')) . '</p>';
                $html .= '<p><strong data-runevel-copy="seo.release.product_version">' . esc_html(Runevel_Copy::text('seo.release.product_version')) . '</strong>: ' . esc_html(RUNEVEL_VERSION) . '</p>';
                $html .= '<p><strong data-runevel-copy="seo.release.tested_version">' . esc_html(Runevel_Copy::text('seo.release.tested_version')) . '</strong>: ' . esc_html((string) ($facts['product_version'] ?? '')) . '</p>';
                $html .= '<strong data-runevel-copy="common.technical_details">' . esc_html(Runevel_Copy::text('common.technical_details')) . '</strong><ul data-runevel-doc-compatibility>';
                foreach ((array) ($facts['environments'] ?? array()) as $environment) {
                    if (!is_array($environment)) { continue; }
                    $values = array('WordPress ' . (string) ($environment['wordpress'] ?? ''), 'PHP ' . (string) ($environment['php'] ?? ''), (string) ($environment['database'] ?? ''), (string) ($environment['theme'] ?? ''));
                    foreach ((array) ($environment['plugins'] ?? array()) as $plugin => $version) {
                        $values[] = (string) $plugin . ' ' . (string) $version;
                    }
                    $html .= '<li style="overflow-wrap:anywhere">' . esc_html(implode('; ', $values)) . '</li>';
                }
                $html .= '</ul>';
            }
            if ($id === 'privacy') {
                $html .= '<p><span data-runevel-screen="shared-help"><span data-runevel-slot="note-privacy"><span data-runevel-copy="summary.privacy">' . esc_html(Runevel_Copy::text('summary.privacy')) . '</span></span></span></p>';
            }
            $html .= '<ul class="runevel-help-errors">';
            $error_groups = array();
            foreach ((array) ($index['error_topics'] ?? array()) as $message => $article) {
                if ($article !== $id) { continue; }
                $captions = Runevel_Copy::variants((string) $message);
                $key = serialize($captions);
                if (!isset($error_groups[$key])) {
                    $error_groups[$key] = array('messages' => array(), 'captions' => $captions);
                }
                $error_groups[$key]['messages'][] = (string) $message;
            }
            foreach ($error_groups as $group) {
                // Один текст в теме, но каждый прежний адрес ошибки остаётся доступным.
                foreach ($group['messages'] as $position => $message) {
                    $tag = $position === 0 ? 'li' : 'div';
                    $html .= '<' . $tag . ' id="runevel-help-error-'
                        . esc_attr(str_replace('.', '-', $message))
                        . '" data-runevel-help-error="' . esc_attr($message) . '">';
                }
                foreach ($group['captions'] as $caption) {
                    $html .= '<p>' . esc_html($caption) . '</p>';
                }
                $html .= str_repeat('</div>', count($group['messages']) - 1) . '</li>';
            }
            $html .= '</ul></details>';
        }
        $matches = $query !== '' ? self::guide_matches($query, $blocks, $index) : '';
        if ($query !== '' && $found === 0 && $matches === '') {
            return '<section class="runevel-state" data-runevel-slot="empty" data-runevel-state="empty">'
                . '<h2 data-runevel-copy="screen.help.empty">' . esc_html(Runevel_Copy::text('screen.help.empty')) . '</h2>'
                . '<p data-runevel-copy="screen.help.empty_hint">' . esc_html(Runevel_Copy::text('screen.help.empty_hint')) . '</p></section>';
        }
        return $html . $matches . '</div>';
    }

    /** @param array<string,scalar> $params */
    public static function render(string $screen, string $component, string $code, array $params = array()): string
    {
        $catalog = Runevel_Copy::catalog();
        $definition = $catalog['reusable_components'][$component] ?? null;
        if (!is_array($definition)
            || !in_array($screen, (array) ($definition['instances'] ?? array()), true)
            || !in_array($code, (array) ($definition['keys'] ?? array()), true)
        ) {
            throw new InvalidArgumentException('navira_ui_component_binding_invalid');
        }
        $slot = (string) ($definition['slot'] ?? '');
        $message = $catalog['messages'][$code] ?? null;
        if ($slot === '' || !is_array($message)) {
            throw new InvalidArgumentException('navira_ui_component_catalog_invalid');
        }
        foreach ((array) ($message['params'] ?? array()) as $name) {
            if (!array_key_exists((string) $name, $params)) {
                throw new InvalidArgumentException('navira_ui_component_param_missing');
            }
        }
        $bound = false;
        foreach ((array) ($catalog['placements'] ?? array()) as $placement) {
            if (is_array($placement)
                && ($placement['screen'] ?? '') === $screen
                && ($placement['slot'] ?? '') === $slot
                && ($placement['message'] ?? '') === $code
                && ($placement['attribute'] ?? '') === 'textContent'
            ) {
                $bound = true;
                break;
            }
        }
        if (!$bound) {
            throw new InvalidArgumentException('navira_ui_component_placement_missing');
        }
        $role = $component === 'errors' ? ' role="alert"' : ($component === 'success' ? ' role="status"' : '');
        $class = $component === 'errors' ? 'notice notice-error runevel-component' : ($component === 'success' ? 'notice notice-success runevel-component' : 'runevel-component');
        $tag = in_array($component, array('errors', 'success'), true) ? 'p' : 'span';
        $text = Runevel_Copy::text($code, $params);
        return '<div class="' . esc_attr($class) . '" data-runevel-slot="' . esc_attr($slot) . '"' . $role . '><' . $tag . ' data-runevel-copy="' . esc_attr($code) . '">' . esc_html($text) . '</' . $tag . '></div>';
    }
}
