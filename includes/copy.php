<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Fail-closed access to the immutable Navira copy catalog.
 *
 * Visible product code asks for a stable message ID. The catalog remains the
 * single source of ru_RU/en_US values and placement metadata for both editions.
 */
final class Runevel_Copy
{
    private const EMERGENCY_RU = 'Не удалось загрузить язык интерфейса. Обновите страницу.';

    private const BUILTIN_PROFILES = array(
        'ru_RU' => array('label' => 'common.ru', 'decimal' => ',', 'group' => "\u{00A0}",
            'currency_after' => true, 'percent_space' => true, 'table_date' => 'd.m.Y', 'long_date' => 'j F Y',
            'plural_categories' => array('one', 'few', 'many')),
        'en_US' => array('label' => 'common.en', 'decimal' => '.', 'group' => ',',
            'currency_after' => false, 'percent_space' => false, 'table_date' => 'Y-m-d', 'long_date' => 'F j, Y',
            'plural_categories' => array('one', 'other')),
        'en_GB' => array('label' => 'common.en_gb', 'decimal' => '.', 'group' => ',',
            'currency_after' => false, 'percent_space' => false, 'table_date' => 'd/m/Y', 'long_date' => 'j F Y',
            'plural_categories' => array('one', 'other')),
        'zh_CN' => array('label' => 'common.language_zh_cn', 'decimal' => '.', 'group' => ',',
            'currency_after' => false, 'percent_space' => false, 'table_date' => 'Y-m-d', 'long_date' => 'Y年n月j日',
            'plural_categories' => array('other')),
        'ja' => array('label' => 'common.language_ja', 'decimal' => '.', 'group' => ',',
            'currency_after' => false, 'percent_space' => false, 'table_date' => 'Y/m/d', 'long_date' => 'Y年n月j日',
            'plural_categories' => array('other')),
        'ko_KR' => array('label' => 'common.language_ko', 'decimal' => '.', 'group' => ',',
            'currency_after' => false, 'percent_space' => false, 'table_date' => 'Y. m. d.', 'long_date' => 'Y년 n월 j일',
            'plural_categories' => array('other')),
        'es_ES' => array('label' => 'common.language_es_es', 'decimal' => ',', 'group' => '.',
            'currency_after' => true, 'percent_space' => true, 'table_date' => 'd/m/Y', 'long_date' => 'j \d\e F \d\e Y',
            'plural_categories' => array('one', 'other')),
        'es_MX' => array('label' => 'common.language_es_mx', 'decimal' => '.', 'group' => ',',
            'currency_after' => false, 'percent_space' => false, 'table_date' => 'd/m/Y', 'long_date' => 'j \d\e F \d\e Y',
            'plural_categories' => array('one', 'other')),
        'de_DE' => array('label' => 'common.language_de', 'decimal' => ',', 'group' => '.',
            'currency_after' => true, 'percent_space' => true, 'table_date' => 'd.m.Y', 'long_date' => 'j. F Y',
            'plural_categories' => array('one', 'other')),
        'fr_FR' => array('label' => 'common.language_fr', 'decimal' => ',', 'group' => "\u{202F}",
            'currency_after' => true, 'percent_space' => true, 'table_date' => 'd/m/Y', 'long_date' => 'j F Y',
            'plural_categories' => array('one', 'other')),
        'pt_BR' => array('label' => 'common.language_pt_br', 'decimal' => ',', 'group' => '.',
            'currency_after' => false, 'percent_space' => false, 'table_date' => 'd/m/Y', 'long_date' => 'j \d\e F \d\e Y',
            'plural_categories' => array('one', 'other')),
        'hi_IN' => array('label' => 'common.language_hi', 'decimal' => '.', 'group' => ',',
            'currency_after' => false, 'percent_space' => false, 'table_date' => 'd/m/Y', 'long_date' => 'j F Y',
            'plural_categories' => array('one', 'other')),
    );

    /** Approved aliases resolve to the single canonical catalog entry. */
    public static function aliases(): array
    {
        return array(
            'seo.schema_editor.kind_text' => 'option.text',
            'seo.schema_editor.kind_boolean' => 'option.boolean',
            'seo.redirect_editor.add_rule' => 'seo.action.add',
            'seo.redirect_editor.mode_exact' => 'seo.option.exact',
            'seo.redirect_editor.mode_pattern' => 'seo.option.wildcard',
            'seo.redirect_editor.before' => 'seo.field.before',
            'seo.redirect_editor.after' => 'seo.field.after',
            'seo.navigation_editor.before' => 'seo.field.before',
            'seo.navigation_editor.after' => 'seo.field.after',
            'seo.navigation_editor.error_approval_required' => 'error.approval_required',
            'seo.schema_editor.choose_page' => 'seo.scope.post',
            'seo.navigation_editor.post' => 'seo.scope.post',
            'seo.schema_editor.kind_url' => 'option.value_url',
            'seo.schema_editor.value_kind' => 'field.data_type',
            'seo.schema.property.name' => 'field.name',
            'seo.schema.property.price' => 'seo.field.price',
            'seo.schema.property.availability' => 'seo.field.availability',
            'seo.schema.property.address' => 'seo.field.address',
            'seo.schema.property.openinghours' => 'seo.field.hours',
            'seo.schema.property.target' => 'seo.field.target_url',
            'history.object.page' => 'field.page',
            'history.object.query' => 'seo.field.query',
            'history.object.group' => 'field.group',
            'history.object.plan' => 'seo.field.plan',
            'history.object.comparison' => 'field.comparison',
            'history.object.entity' => 'field.object',
            'seo.content.word_count' => 'seo.metric.word_count',
            'seo.content.sentence_count' => 'seo.metric.sentence_count',
            'seo.content.long_sentences' => 'seo.metric.long_sentences',
            'seo.opportunities.absolute_change' => 'seo.metric.absolute_change',
            'seo.languages.interface_language' => 'common.language',
            'seo.external_data.metric' => 'field.metric_name',
            'seo.external_data.value' => 'field.value',
            'seo.external_data.unit' => 'field.unit',
            'seo.measurement.absolute' => 'seo.metric.absolute_change',
            'seo.measurement.complete' => 'field.completeness',
            'seo.documentation.privacy' => 'help.privacy.title',
            'seo.documentation.recovery' => 'help.troubleshooting.title',
        );
    }

    public static function canonical_id(string $id): string
    {
        return self::aliases()[$id] ?? $id;
    }

    /** Human captions for unchanged machine enum values. */
    public static function map(string $name): array
    {
        self::messages();
        $maps = self::$enum_maps ?? (self::catalog()['enum_maps'] ?? array());
        $map = $maps[$name] ?? array();
        return is_array($map) ? array_filter($map, 'is_string') : array();
    }

    /** Present the producer reason without treating an HTTP status as proof. */
    public static function error_message(string $code, string $phase, string $field_id = ''): array
    {
        $fallbacks = array('read' => 'error.read_unavailable', 'preview' => 'error.preview_unavailable',
            'confirm' => 'error.apply_unconfirmed', 'rollback' => 'error.rollback');
        $id = $fallbacks[$phase] ?? 'error.apply_unconfirmed';
        $reason = '';
        foreach (array('metadata', 'indexing') as $module) {
            $prefix = 'navira_seo_' . $module . '_';
            if (str_starts_with($code, $prefix)) {
                $reason = substr($code, strlen($prefix));
                $id = self::catalog()['error_maps'][$module][$reason] ?? $id;
                break;
            }
        }
        if ($code === 'navira_impact_stale') {
            $id = 'seo.impact.stale';
        }
        if ($code === 'navira_seo_metadata_read') {
            $id = 'error.read_unavailable';
        }
        if ($reason === 'version') {
            $id = $phase === 'preview' ? 'seo.indexing.error_reopen'
                : ($phase === 'confirm' ? 'seo.state.conflict' : $id);
        }
        if ($code === 'navira_seo_metadata_batch_id' && $phase === 'rollback') {
            $id = 'error.rollback';
        }
        $params = array();
        if ($id === 'seo.reason.field') {
            $policy_fields = array('policy_index' => 'seo.field.indexable',
                'policy_follow' => 'seo.indexing.follow_label', 'policy_max_image_preview' => 'seo.indexing.max_image',
                'policy_canonical_mode' => 'seo.field.canonical');
            $field_id = $policy_fields[$reason] ?? $field_id;
            $field_id = self::canonical_id($field_id);
            if ($field_id !== '' && isset(self::catalog()['messages'][$field_id])) {
                $params['field'] = self::text($field_id);
            } else {
                $id = 'seo.reason.input';
            }
        }
        return array('message_id' => $id, 'message' => self::text($id, $params));
    }

    /** @var array<string,mixed>|null */
    private static ?array $catalog = null;
    private static ?array $message_catalog = null;
    private static ?array $cookie_catalog = null;
    private static ?array $layout_placements = null;
    private static ?array $enum_maps = null;
    private static array $wordpress_catalogs = array();
    private static array $store_catalogs = array();
    private static bool $loading_wordpress_catalog = false;

    public static function guide_languages(): array
    {
        $languages = Runevel_Locale::CONTENT_LANGUAGES;
        foreach (self::locale_profiles() as $code => $profile) {
            if (!isset($languages[$code]) && preg_match('/^[a-z]{2,3}(?:_[A-Za-z0-9]+)*$/D', $code)) {
                $languages[$code] = self::text($profile['label']);
            }
        }
        return array_filter($languages, static fn($code) => is_readable(RUNEVEL_DIR . 'docs/public/guide.' . $code . '.md'), ARRAY_FILTER_USE_KEY);
    }

    public static function guide_locale(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only choice among installed, allowlisted documents.
        $requested = isset($_GET['runevel_guide_lang']) && is_string($_GET['runevel_guide_lang']) ? sanitize_text_field(wp_unslash($_GET['runevel_guide_lang'])) : '';
        $languages = self::guide_languages();
        if (isset($languages[$requested])) { return $requested; }
        $current = self::locale();
        return isset($languages[$current]) ? $current : 'en_US';
    }

    /** Author-provided long-form copy is preserved separately from message IDs. */
    public static function guide(): ?string
    {
        $path = RUNEVEL_DIR . 'docs/public/guide.' . self::guide_locale() . '.md';
        $text = is_readable($path) ? file_get_contents($path) : false;
        return is_string($text) && $text !== '' && strlen($text) <= 131072
            && preg_match('//u', $text) === 1 ? $text : null;
    }


    /** Validate the program-owned message shape before translations use it. */
    private static function valid_messages(mixed $messages): bool
    {
        if (!$messages instanceof stdClass) { return false; }
        foreach (get_object_vars($messages) as $id => $message) {
            if (!is_string($id) || !preg_match('/^[a-z0-9_.]+$/D', $id)
                || !$message instanceof stdClass || !in_array($message->kind ?? null, array('text', 'plural'), true)
                || !is_array($message->params ?? null) || !array_is_list($message->params)) { return false; }
            foreach ($message->params as $param) {
                if (!is_string($param) || !preg_match('/^[A-Za-z0-9_]+$/D', $param)) { return false; }
            }
            foreach (self::BUILTIN_PROFILES as $locale => $profile) {
                $count = count($profile['plural_categories']);
                $value = $message->{$locale} ?? null;
                if ($message->kind === 'text') {
                    if (!is_string($value) || $value === '') { return false; }
                } elseif (!is_array($value) || !array_is_list($value) || count($value) !== $count
                    || !self::valid_locale_value($value)) { return false; }
            }
            if (property_exists($message, 'literal_tokens')) {
                if (!is_array($message->literal_tokens) || !array_is_list($message->literal_tokens)) { return false; }
                foreach ($message->literal_tokens as $token) {
                    if (!is_string($token) || $token === '') { return false; }
                }
            }
            if (property_exists($message, 'param_types')) {
                if (!$message->param_types instanceof stdClass) { return false; }
                foreach (get_object_vars($message->param_types) as $param => $type) {
                    if (!in_array($param, $message->params, true) || !is_string($type) || $type === '') { return false; }
                }
            }
        }
        return true;
    }

    /** The hash-bound index and the full catalog share the same message validator. */
    private static function valid_catalog(mixed $catalog): bool
    {
        if (!$catalog instanceof stdClass || ($catalog->schema ?? null) !== 'runevel.copy.v2'
            || !self::valid_messages($catalog->messages ?? null) || !is_array($catalog->placements ?? null)
            || !array_is_list($catalog->placements)) { return false; }
        foreach ($catalog->placements as $placement) {
            if (!$placement instanceof stdClass) { return false; }
            foreach (array('screen', 'slot', 'message', 'attribute') as $key) {
                if (!is_string($placement->{$key} ?? null)) { return false; }
            }
            foreach (get_object_vars($placement) as $key => $value) {
                if ($key === 'order' ? !is_int($value) : !is_string($value)) { return false; }
            }
        }
        foreach (array('enum_maps', 'error_maps') as $key) {
            $maps = $catalog->{$key} ?? null;
            if (!$maps instanceof stdClass) { return false; }
            foreach (get_object_vars($maps) as $map) {
                if (!$map instanceof stdClass) { return false; }
                foreach (get_object_vars($map) as $value) {
                    if (!is_string($value) || $value === '') { return false; }
                }
            }
        }
        if (!($catalog->reusable_components ?? null) instanceof stdClass) { return false; }
        foreach (get_object_vars($catalog->reusable_components) as $component) {
            if (!$component instanceof stdClass || !is_string($component->slot ?? null)) { return false; }
            foreach (array('instances', 'keys') as $key) {
                if (!is_array($component->{$key} ?? null) || !array_is_list($component->{$key})) { return false; }
                foreach ($component->{$key} as $value) {
                    if (!is_string($value) || $value === '') { return false; }
                }
            }
        }
        foreach (array('message_count', 'placement_count') as $key) {
            if (property_exists($catalog, $key) && !is_int($catalog->{$key})) { return false; }
        }
        return true;
    }

    /** @return array<string,mixed> */
    public static function catalog(): array
    {
        if (self::$catalog !== null) {
            return self::$catalog;
        }

        $path = RUNEVEL_DIR . 'assets/copy.json';
        if (!is_file($path) || !is_readable($path)) {
            self::$catalog = array();
            return self::$catalog;
        }

        self::$message_catalog = null;
        $raw = file_get_contents($path);
        $document = is_string($raw) ? json_decode($raw) : null;
        if (!self::valid_catalog($document)) {
            self::$catalog = array();
            return self::$catalog;
        }

        unset($document);
        self::$catalog = json_decode($raw, true);
        return self::$catalog;
    }

    /** @return array<string,mixed> Source-bound projection; the full catalog remains authoritative. */
    private static function messages(): array
    {
        if (self::$catalog !== null) {
            return is_array(self::$catalog['messages'] ?? null) ? self::$catalog['messages'] : array();
        }
        if (self::$message_catalog !== null) {
            return self::$message_catalog;
        }
        $decoded = self::read_message_index('copy-messages.json');
        if ($decoded !== null) {
            self::$layout_placements = self::indexed_layout_placements($decoded);
            self::$enum_maps = self::indexed_enum_maps($decoded);
            self::$message_catalog = $decoded['messages'];
            return self::$message_catalog;
        }
        $catalog = self::catalog();
        self::$message_catalog = is_array($catalog['messages'] ?? null) ? $catalog['messages'] : array();
        return self::$message_catalog;
    }

    private static function read_message_index(string $file): ?array
    {
        $source = RUNEVEL_DIR . 'assets/copy.json';
        $index = RUNEVEL_DIR . 'assets/' . $file;
        if (is_readable($source) && is_file($source) && is_readable($index) && is_file($index)) {
            $raw = file_get_contents($index);
            $document = is_string($raw) ? json_decode($raw) : null;
            $valid = $document instanceof stdClass && self::valid_messages($document->messages ?? null);
            unset($document);
            $decoded = $valid ? json_decode($raw, true) : null;
            unset($raw);
            $source_digest = hash_file('sha256', $source);
            $messages = is_array($decoded) ? ($decoded['messages'] ?? null) : null;
            $encoded = is_array($messages)
                ? json_encode($messages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS)
                : false;
            if (is_string($source_digest) && is_array($decoded) && is_array($messages) && is_string($encoded)
                && is_string($decoded['source_sha256'] ?? null)
                && is_string($decoded['messages_sha256'] ?? null)
                && hash_equals($source_digest, $decoded['source_sha256'])
                && hash_equals(hash('sha256', $encoded), $decoded['messages_sha256'])) {
                return $decoded;
            }
        }
        return null;
    }

    /** @return list<array<string,string>>|null */
    private static function indexed_layout_placements(array $decoded): ?array
    {
        $placements = $decoded['layout_placements'] ?? null;
        $digest = $decoded['layout_placements_sha256'] ?? null;
        if (!is_array($placements) || !array_is_list($placements) || !is_string($digest)) { return null; }
        foreach ($placements as $row) {
            if (!is_array($row) || ($row['when'] ?? null) !== 'always'
                || !in_array($row['slot'] ?? null, array('help', 'filters'), true)
                || !is_string($row['message'] ?? null) || !is_string($row['screen'] ?? null)) {
                return null;
            }
        }
        $bytes = json_encode($placements, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS);
        return is_string($bytes) && hash_equals($digest, hash('sha256', $bytes)) ? $placements : null;
    }

    /** @return array<string,array<string,string>>|null */
    private static function indexed_enum_maps(array $decoded): ?array
    {
        $maps = $decoded['enum_maps'] ?? null;
        $digest = $decoded['enum_maps_sha256'] ?? null;
        if (!is_array($maps) || !is_string($digest)) { return null; }
        foreach ($maps as $map) {
            if (!is_array($map)) { return null; }
            foreach ($map as $value) {
                if (!is_string($value) || $value === '') { return null; }
            }
        }
        $bytes = json_encode($maps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS);
        return is_string($bytes) && hash_equals($digest, hash('sha256', $bytes)) ? $maps : null;
    }

    /** @return list<array<string,mixed>> */
    public static function layout_placements(): array
    {
        self::messages();
        return self::$layout_placements ?? array_values(array_filter(self::placements(), static fn(array $row): bool =>
            ($row['when'] ?? '') === 'always' && in_array($row['slot'] ?? '', array('help', 'filters'), true)));
    }

    public static function plugin_description(): ?array
    {
        $message = self::messages()['plugin.description'] ?? null;
        return is_array($message) ? $message : null;
    }

    /** Language adapters extend presentation only; RU/EN profiles stay stable. */
    public static function locale_profiles(): array
    {
        $defaults = self::BUILTIN_PROFILES;
        $filtered = apply_filters('navira_locale_profiles', $defaults);
        if (!is_array($filtered)) { return $defaults; }
        $profiles = $defaults;
        foreach ($filtered as $locale => $profile) {
            if (isset($defaults[$locale]) || !is_string($locale)
                || preg_match('/^[a-z]{2,3}_[A-Z]{2}(?:_[a-zA-Z0-9]+)?$/D', $locale) !== 1
                || !is_array($profile) || !is_callable($profile['plural_index'] ?? null)) { continue; }
            foreach (array('label', 'decimal', 'group', 'table_date', 'long_date') as $key) {
                if (!is_string($profile[$key] ?? null) || $profile[$key] === ''
                    || preg_match('//u', $profile[$key]) !== 1) { continue 2; }
            }
            if (preg_match('/^[a-z0-9_.]+$/D', $profile['label']) !== 1
                || !is_bool($profile['currency_after'] ?? null) || !is_bool($profile['percent_space'] ?? null)
                || !is_array($profile['plural_categories'] ?? null) || $profile['plural_categories'] === array()
                || count(array_filter($profile['plural_categories'], static fn($category): bool =>
                    is_string($category) && in_array($category, array('zero', 'one', 'two', 'few', 'many', 'other'), true)))
                    !== count($profile['plural_categories'])) { continue; }
            $profiles[$locale] = $profile;
        }
        return $profiles;
    }

    public static function wordpress_default_locale(): string
    {
        $locale = function_exists('determine_locale') ? determine_locale() : get_locale();
        if (is_string($locale) && isset(self::BUILTIN_PROFILES[$locale])) { return $locale; }
        if ($locale === 'en_IN') { return 'en_GB'; }
        return str_starts_with(strtolower((string) $locale), 'en') ? 'en_US' : 'ru_RU';
    }

    public static function supports_locale(string $locale): bool
    {
        return isset(self::locale_profiles()[$locale]);
    }

    /** Stable IDs keep the base catalog; an adapter supplies another language. */
    public static function locale_messages(string $locale): array
    {
        $messages = self::wordpress_messages(self::messages(), $locale);
        if (isset(self::BUILTIN_PROFILES[$locale])) { return $messages; }
        $translated = apply_filters('navira_translation_catalog', array(), $locale);
        if (!is_array($translated)) { return $messages; }
        foreach ($translated as $id => $value) {
            if (isset($messages[$id]) && self::valid_locale_value($value)) {
                $messages[$id][$locale] = $value;
            }
        }
        return $messages;
    }

    public static function tool_locale(): string
    {
        $wordpress = get_user_locale();
        if (Runevel_Locale::content_language($wordpress) && !in_array($wordpress, array('ru_RU', 'en_US', 'en_GB'), true)) { return $wordpress; }
        return self::locale();
    }

    /** Resolve a translated tool label even when the full admin language is still unavailable. */
    public static function localised_label(string $id, ?string $locale = null): string
    {
        $locale ??= self::tool_locale();
        if (self::supports_locale($locale)) { return self::text($id, array(), $locale); }
        $value = self::messages()[$id][$locale] ?? null;
        return is_string($value) && $value !== '' ? $value : self::text($id, array(), 'en_US');
    }

    public static function store_locale(): string
    {
        $saved = get_user_option('runevel_store_locale');
        if (Runevel_Locale::content_language($saved)) { return $saved; }
        $wordpress = get_user_locale();
        if (!in_array($wordpress, array('ru_RU', 'en_US'), true) && Runevel_Locale::content_language($wordpress)) {
            return $wordpress;
        }
        return self::locale();
    }

    /** Store labels use the same native locale boundary without changing the core catalog. */
    public static function store_text(string $group, string $id): string
    {
        if (!in_array($group, array('checkout', 'licence'), true)) { return self::EMERGENCY_RU; }
        if (!isset(self::$store_catalogs[$group])) {
            $prefix = RUNEVEL_DIR . 'assets/store-' . $group . '-copy.';
            $ru = is_readable($prefix . 'ru.json') ? json_decode((string) file_get_contents($prefix . 'ru.json'), true) : null;
            $en = is_readable($prefix . 'en.json') ? json_decode((string) file_get_contents($prefix . 'en.json'), true) : null;
            if (!is_array($ru) || !is_array($en) || array_diff(array_keys($ru), array_keys($en)) || array_diff(array_keys($en), array_keys($ru))) { return self::EMERGENCY_RU; }
            $local_file = RUNEVEL_DIR . 'assets/store-' . $group . '-locales.json';
            $local = is_readable($local_file) ? json_decode((string) file_get_contents($local_file), true) : array();
            $records = array();
            foreach ($ru as $key => $text) {
                if (!is_string($text) || !is_string($en[$key]) || $text === '' || $en[$key] === '') { return self::EMERGENCY_RU; }
                preg_match_all('/\{([A-Za-z0-9_]+)\}/', $text, $tokens);
                $records['store.' . $group . '.' . $key] = array('ru_RU' => $text, 'en_US' => $en[$key], 'params' => array_values(array_unique($tokens[1])));
            }
            foreach (is_array($local) ? $local : array() as $code => $strings) {
                if (!Runevel_Locale::content_language($code) || !is_array($strings) || in_array($code, array('ru_RU', 'en_US'), true)) { continue; }
                foreach ($strings as $key => $value) {
                    $record = 'store.' . $group . '.' . $key;
                    if (isset($records[$record]) && is_string($value) && self::valid_wordpress_value($value, $records[$record])) {
                        $records[$record][$code] = $value;
                    }
                }
            }
            self::$store_catalogs[$group] = $records;
        }
        $selected = self::store_locale();
        $messages = self::wordpress_messages(self::$store_catalogs[$group], $selected, $group);
        $value = $messages['store.' . $group . '.' . $id][$selected] ?? null;
        return is_string($value) && $value !== '' ? $value : self::EMERGENCY_RU;
    }

    /** Native domain changes invalidate only the request-local translation cache. */
    public static function text_domain(): string
    {
        return defined('RUNEVEL_EDITION') && RUNEVEL_EDITION === 'pro' ? 'runevel-pro' : 'runevel';
    }

    public static function reset_wordpress_catalog(string $domain): void
    {
        if ($domain === self::text_domain() && !self::$loading_wordpress_catalog) { self::$wordpress_catalogs = array(); }
    }

    /** Native language packs supplement the authored offline fallback. */
    private static function wordpress_messages(array $messages, string $locale, string $group = 'core'): array
    {
        foreach (self::wordpress_overrides($messages, $locale, $group) as $id => $value) {
            if (isset($messages[$id])) { $messages[$id][$locale] = $value; }
        }
        return $messages;
    }

    private static function wordpress_overrides(array $messages, string $locale, string $group = 'core'): array
    {
        if (!did_action('init') || self::$loading_wordpress_catalog || !class_exists('Runevel_Copy_Gettext', false)) {
            return array();
        }
        $cache_key = $group . '|' . $locale;
        if (!array_key_exists($cache_key, self::$wordpress_catalogs)) {
            $switched = false;
            $resolved = array();
            self::$loading_wordpress_catalog = true;
            try {
                if (determine_locale() !== $locale) {
                    $switched = switch_to_locale($locale);
                    if (!$switched) { return array(); }
                }
                $profile = self::locale_profiles()[$locale] ?? null;
                $form_count = is_array($profile) ? count($profile['plural_categories']) : 0;
                $samples = array();
                foreach (array_merge(range(0, 200), array(1000, 1000000)) as $number) {
                    $index = self::plural_index($number, $locale, $form_count);
                    if (!array_key_exists($index, $samples)) { $samples[$index] = $number; }
                    if (count($samples) === $form_count) { break; }
                }
                ksort($samples);
                $samples = count($samples) === $form_count ? array_values($samples) : array();
                $translations = get_translations_for_domain(self::text_domain());
                $available = array();
                $unusable_plurals = array();
                foreach ($translations->entries ?? array() as $entry) {
                    $id = $entry->context ?? '';
                    $english = $messages[$id]['en_US'] ?? null;
                    $singular = is_array($english) ? ($english[0] ?? '') : $english;
                    if (!is_string($singular) || explode("\0", (string) ($entry->singular ?? ''), 2)[0] !== $singular) { continue; }
                    if (is_array($english)) {
                        $forms = $entry->translations ?? null;
                        // Inspect the stored forms before Core can substitute the first form for a missing one.
                        if (!is_array($forms) || count($forms) !== $form_count || !self::valid_wordpress_value($forms, $messages[$id])) {
                            $unusable_plurals[$id] = true;
                            continue;
                        }
                    }
                    if (is_string($entry->translations[0] ?? null) && $entry->translations[0] !== '') {
                        $available[$id] = true;
                    }
                }
                $native = $group === 'core' ? Runevel_Copy_Gettext::messages($samples) : Runevel_Copy_Gettext::store_messages($group);
                foreach ($native as $id => $value) {
                    $message = $messages[$id] ?? null;
                    if (isset($unusable_plurals[$id]) || !is_array($message) || !self::valid_wordpress_value($value, $message)) { continue; }
                    $english = $message['en_US'];
                    $untranslated = is_array($english)
                        ? array_map(static fn(int $number): string => $english[$number === 1 ? 0 : 1], $samples)
                        : $english;
                    if (isset($available[$id]) || $value !== $untranslated) { $resolved[$id] = $value; }
                }
            } finally {
                if ($switched) { restore_previous_locale(); }
                self::$loading_wordpress_catalog = false;
            }
            self::$wordpress_catalogs[$cache_key] = $resolved;
        }
        return self::$wordpress_catalogs[$cache_key];
    }

    /** Resolve one built-in message without copying the complete translated catalog. */
    private static function message(string $id, string $locale): ?array
    {
        if (!isset(self::BUILTIN_PROFILES[$locale])) {
            $message = self::locale_messages($locale)[$id] ?? null;
            return is_array($message) ? $message : null;
        }
        $group = 'core';
        $messages = null;
        // Consent registration runs on public bootstrap, before the main catalog is needed.
        if (self::$catalog === null && self::$message_catalog === null && str_starts_with($id, 'seo.site_tags.cookie_')) {
            self::$cookie_catalog ??= self::read_message_index('copy-cookie-messages.json')['messages'] ?? array();
            if (isset(self::$cookie_catalog[$id])) {
                $messages = self::$cookie_catalog;
                $group = 'cookies';
            }
        }
        $messages ??= self::messages();
        $message = $messages[$id] ?? null;
        if (!is_array($message)) { return null; }
        $value = self::wordpress_overrides($messages, $locale, $group)[$id] ?? null;
        if ($value !== null) { $message[$locale] = $value; }
        return $message;
    }

    /** Translations keep the existing typed placeholders and literal tokens intact. */
    private static function valid_wordpress_value($value, array $message): bool
    {
        if (!self::valid_locale_value($value) || is_array($value) !== is_array($message['en_US'] ?? null)) { return false; }
        $expected = $message['params'] ?? array();
        sort($expected, SORT_STRING);
        foreach (is_array($value) ? $value : array($value) as $form) {
            if (preg_match('//u', $form) !== 1) { return false; }
            foreach ($message['literal_tokens'] ?? array() as $token) {
                if (!str_contains($form, $token)) { return false; }
                $form = str_replace($token, '', $form);
            }
            preg_match_all('/\{([A-Za-z0-9_]+)\}/', $form, $matches);
            $actual = array_values(array_unique($matches[1]));
            sort($actual, SORT_STRING);
            if ($actual !== $expected) { return false; }
        }
        return true;
    }

    public static function locale(?string $explicit = null): string
    {
        if ($explicit !== null && self::supports_locale($explicit)) {
            return $explicit;
        }

        $settings = get_option(Runevel_Client_Options::name('navira_settings'), array());
        if (is_array($settings) && isset($settings['locale'])) {
            $saved = $settings['locale'];
            if (is_string($saved) && self::supports_locale($saved)) {
                return $saved;
            }
            return 'ru_RU';
        }

        return self::wordpress_default_locale();
    }

    /** @param array<string,int|float|string> $params */
    public static function text(string $id, array $params = array(), ?string $locale = null): string
    {
        $id = self::canonical_id($id);
        $selected = self::locale($locale);
        $message = self::message($id, $selected);
        if ($message === null || !array_key_exists($selected, $message)) {
            return self::EMERGENCY_RU;
        }

        $value = $message[$selected];
        if (is_array($value)) {
            $forms = array_values(array_filter($value, static fn($form): bool => is_string($form) && $form !== ''));
            if ($forms === array()) {
                return self::EMERGENCY_RU;
            }
            $count = isset($params['count']) ? (int) $params['count'] : 1;
            $index = self::plural_index($count, $selected, count($forms));
            $text = (string) ($forms[$index] ?? $forms[array_key_last($forms)]);
        } elseif (is_string($value) && $value !== '') {
            $text = $value;
        } else {
            return self::EMERGENCY_RU;
        }
        foreach ($message['params'] ?? array() as $name) {
            if (is_string($name) && array_key_exists($name, $params)) {
                $text = str_replace('{' . $name . '}', (string) $params[$name], $text);
            }
        }
        return $text;
    }

    /** @return list<string> */
    public static function variants(string $id, ?string $locale = null): array
    {
        $id = self::canonical_id($id);
        $selected = self::locale($locale);
        $message = self::message($id, $selected);
        if ($message === null || !array_key_exists($selected, $message)) {
            return array(self::EMERGENCY_RU);
        }
        $value = $message[$selected];
        if (is_string($value) && $value !== '') {
            return array($value);
        }
        if (!is_array($value)) {
            return array(self::EMERGENCY_RU);
        }
        $forms = array_values(array_filter($value, static fn($form): bool => is_string($form) && $form !== ''));
        return $forms !== array() ? $forms : array(self::EMERGENCY_RU);
    }

    /** @return list<string> */
    public static function message_ids(): array
    {
        $messages = self::messages();
        return is_array($messages) ? array_values(array_map('strval', array_keys($messages))) : array();
    }

    /** @return list<array<string,mixed>> */
    public static function placements(): array
    {
        $placements = self::catalog()['placements'] ?? array();
        return is_array($placements) ? array_values(array_filter($placements, 'is_array')) : array();
    }

    /** @return array<string,mixed> */
    public static function inventory(): array
    {
        $catalog = self::catalog();
        $messages = is_array($catalog['messages'] ?? null) ? $catalog['messages'] : array();
        $placements = is_array($catalog['placements'] ?? null) ? $catalog['placements'] : array();
        $missing_ru = array();
        $missing_en = array();
        foreach ($messages as $id => $message) {
            if (!is_array($message) || !self::valid_locale_value($message['ru_RU'] ?? null)) {
                $missing_ru[] = (string) $id;
            }
            if (!is_array($message) || !self::valid_locale_value($message['en_US'] ?? null)) {
                $missing_en[] = (string) $id;
            }
        }

        $unknown_placement_messages = array();
        foreach ($placements as $index => $placement) {
            $message_id = is_array($placement) ? (string) ($placement['message'] ?? '') : '';
            if ($message_id === '' || !array_key_exists($message_id, $messages)) {
                $unknown_placement_messages[] = array('index' => (int) $index, 'message' => $message_id);
            }
        }

        return array(
            'message_count' => count($messages),
            'placement_count' => count($placements),
            'declared_message_count' => isset($catalog['message_count']) ? (int) $catalog['message_count'] : null,
            'declared_placement_count' => isset($catalog['placement_count']) ? (int) $catalog['placement_count'] : null,
            'missing_ru' => $missing_ru,
            'missing_en' => $missing_en,
            'unknown_placement_messages' => $unknown_placement_messages,
        );
    }

    private static function valid_locale_value(mixed $value): bool
    {
        if (is_string($value)) {
            return $value !== '';
        }
        return is_array($value)
            && $value !== array()
            && count(array_filter($value, static fn($form): bool => is_string($form) && $form !== '')) === count($value);
    }

    private static function plural_index(int $count, string $locale, int $form_count): int
    {
        if ($form_count < 2) {
            return 0;
        }
        $adapter = self::locale_profiles()[$locale]['plural_index'] ?? null;
        if (is_callable($adapter)) {
            $index = $adapter($count, $form_count);
            return is_int($index) && $index >= 0 && $index < $form_count ? $index : $form_count - 1;
        }
        if ($form_count === 2) {
            $singular = abs($count) === 1 || ($count === 0 && in_array($locale, array('fr_FR', 'pt_BR', 'hi_IN'), true));
            return $singular ? 0 : 1;
        }
        $absolute = abs($count);
        $mod10 = $absolute % 10;
        $mod100 = $absolute % 100;
        if ($mod10 === 1 && $mod100 !== 11) {
            return 0;
        }
        if ($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14)) {
            return min(1, $form_count - 1);
        }
        return min(2, $form_count - 1);
    }
}
