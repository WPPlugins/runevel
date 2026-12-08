<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Own, bounded, read-only observations. No stemmer, text rewrite or ranking score. */
final class Runevel_SEO_Content_Model
{
    public const MAX_BYTES = 1048576;
    public const MAX_NODES = 20000;
    private const MAX_PHRASES_JSON_BYTES = 131072;
    private const MAX_MATCH_EXAMPLES = 32;
    private const MATCH_FRAGMENT_BYTES = 512;
    private const WORD_PATTERN = '/[\p{L}\p{M}\p{N}]+(?:[\x{2019}\x{0027}-][\p{L}\p{M}\p{N}]+)*/u';
    /** Explicit inflections only; unrelated words never match by shared prefixes. */
    private const RU_FORMS = array(
        array('ёлка', 'елка', 'ёлки', 'елки', 'ёлке', 'елке', 'ёлку', 'елку', 'ёлкой', 'елкой', 'ёлок', 'елок', 'ёлкам', 'елкам', 'ёлками', 'елками', 'ёлках', 'елках'),
        array('красный', 'красная', 'красное', 'красные', 'красного', 'красной', 'красных', 'красному', 'красным', 'красную', 'красными'),
        array('курс', 'курса', 'курсу', 'курсом', 'курсе', 'курсы', 'курсов', 'курсам', 'курсами', 'курсах'),
        array('текст', 'текста', 'тексту', 'текстом', 'тексте', 'тексты', 'текстов', 'текстам', 'текстами', 'текстах'),
        array('страница', 'страницы', 'странице', 'страницу', 'страницей', 'страниц', 'страницам', 'страницами', 'страницах'),
        array('товар', 'товара', 'товару', 'товаром', 'товаре', 'товары', 'товаров', 'товарам', 'товарами', 'товарах'),
        array('кот', 'кота', 'коту', 'котом', 'коте', 'коты', 'котов', 'котам', 'котами', 'котах'),
        array('книга', 'книги', 'книге', 'книгу', 'книгой', 'книг', 'книгам', 'книгами', 'книгах'),
        array('новый', 'новая', 'новое', 'новые', 'нового', 'новой', 'новых', 'новому', 'новым', 'новую', 'новыми'),
    );

    private static function error(string $field): WP_Error
    {
        $id = $field === 'phrases_limit' ? 'seo.content.too_many_phrases' : 'seo.reason.field';
        return new WP_Error('navira_seo_content_' . $field, Runevel_Copy::text($id,
            array('field' => Runevel_Copy::text('seo.field.focus_phrase'))), array('status' => 400, 'message_id' => $id));
    }

    private static function fold(string $value): string
    {
        if (class_exists('Normalizer')) {
            $value = Normalizer::normalize($value, Normalizer::FORM_C) ?: $value;
        } elseif (str_contains($value, "\u{3099}") || str_contains($value, "\u{309a}")) {
            require_once __DIR__ . '/seo-content-cjk.php';
            $value = Runevel_SEO_CJK_Words::compose_kana($value);
        }
        // Bounded Cyrillic NFC fallback; no global replacement of Russian endings.
        $value = str_replace(array("е\u{0308}", "Е\u{0308}", "и\u{0306}", "И\u{0306}"), array('ё', 'Ё', 'й', 'Й'), $value);
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8')
            : strtolower(strtr($value, array_combine(preg_split('//u', 'АБВГДЕЁЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯ', -1, PREG_SPLIT_NO_EMPTY),
                preg_split('//u', 'абвгдеёжзийклмнопрстуфхцчшщъыьэюя', -1, PREG_SPLIT_NO_EMPTY))));
    }

    private static function dictionary_breaks(string $locale): bool
    {
        return $locale === 'zh_CN' || $locale === 'ja';
    }

    /** PHP can expose IntlBreakIterator while its ICU data omits the CJK dictionary. */
    private static function cjk_backend(string $locale): string
    {
        static $backends = array();
        if (isset($backends[$locale])) { return $backends[$locale]; }
        if (class_exists('IntlBreakIterator')) {
            $sample = $locale === 'ja' ? '寿司を食べる' : '我在北京学习中文';
            if (iterator_count(self::icu_word_spans($sample, $locale)) > 1) {
                return $backends[$locale] = 'icu';
            }
        }
        require_once __DIR__ . '/seo-content-cjk.php';
        return $backends[$locale] = Runevel_SEO_CJK_Words::bundled() !== null ? 'bundled' : 'literal';
    }

    private static function icu_word_spans(string $text, string $locale): Generator
    {
        $split = static function (string $value) use ($locale): Generator {
            $iterator = IntlBreakIterator::createWordInstance($locale);
            if ($iterator === null || !$iterator->setText($value)) { return; }
            $start = $iterator->first();
            while (($end = $iterator->next()) !== IntlBreakIterator::DONE) {
                if ($iterator->getRuleStatus() >= IntlBreakIterator::WORD_NONE_LIMIT) {
                    yield $start => substr($value, $start, $end - $start);
                }
                $start = $end;
            }
        };
        if (str_contains($text, "\u{3099}") || str_contains($text, "\u{309a}")) {
            require_once __DIR__ . '/seo-content-cjk.php';
            yield from Runevel_SEO_CJK_Words::canonical_spans($text, 0, $split);
        } else {
            yield from $split($text);
        }
    }

    /** Original UTF-8 offsets, including when case folding changes the byte length. */
    private static function word_spans(string $text, string $locale): Generator
    {
        $pattern = self::WORD_PATTERN;
        $dictionary = null;
        if (self::dictionary_breaks($locale)) {
            $backend = self::cjk_backend($locale);
            if ($backend === 'icu') {
                yield from self::icu_word_spans($text, $locale);
                return;
            }
            $dictionary = Runevel_SEO_CJK_Words::bundled();
            $range = Runevel_SEO_CJK_Words::CJK_RANGE;
            $glyph = '[' . $range . ']';
            $asian = $dictionary === null ? $glyph . '\p{M}*' : $glyph . '[' . $range . '\p{M}]*+';
            $other = '(?:(?!' . $glyph . ')[\p{L}\p{M}\p{N}])';
            $pattern = '/(?<asian>' . $asian . ')|' . $other . '++(?:[\x{2019}\x{0027}-]' . $other . '++)*+/u';
        }
        $next = 0;
        while (preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE, $next) === 1) {
            [$word, $start] = $match[0];
            if (isset($match['asian']) && $match['asian'][1] >= 0) {
                // Script_Extensions can classify CJK punctuation with the adjacent script.
                $pieces = preg_split('/[^\p{L}\p{M}\p{N}]+/u', $word, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_OFFSET_CAPTURE);
                foreach ($pieces ?: array() as [$piece, $offset]) {
                    if ($dictionary !== null) {
                        yield from $dictionary->spans($piece, $start + $offset);
                    } else {
                        yield $start + $offset => $piece;
                    }
                }
            } else {
                yield $start => $word;
            }
            $next = $start + strlen($word);
        }
    }

    public static function words(string $value, string $locale = ''): array
    {
        if (self::dictionary_breaks($locale)) {
            $words = array();
            foreach (self::word_spans($value, $locale) as $word) { $words[] = self::fold($word); }
            return $words;
        }
        preg_match_all(self::WORD_PATTERN, self::fold($value), $m);
        return $m[0];
    }

    private static function lemma(string $word, string $locale): string
    {
        // WordPress typography changes apostrophe glyphs; normalize comparison tokens only.
        $word = str_replace("\u{2019}", "'", $word);
        if ($locale !== 'ru_RU') { return $word; }
        foreach (self::RU_FORMS as $forms) { if (in_array($word, $forms, true)) { return $forms[0]; } }
        return $word;
    }

    private static function sentences(string $text, string $locale): array
    {
        if (class_exists('IntlBreakIterator')) {
            $it = IntlBreakIterator::createSentenceInstance($locale); $it->setText($text); $out = array(); $start = $it->first();
            while (($end = $it->next()) !== IntlBreakIterator::DONE) {
                $part = substr($text, $start, $end - $start); if (self::words($part)) { $out[] = trim($part); } $start = $end;
            }
            return $out;
        }
        // Language-specific abbreviation protection; offset/word observations remain deterministic.
        $abbr = $locale === 'ru_RU' ? array('т.д.', 'т.п.', 'т.е.', 'г.', 'ул.') : array('Mr.', 'Mrs.', 'Dr.', 'e.g.', 'i.e.');
        foreach ($abbr as $a) { $text = str_replace($a, str_replace('.', "\u{2024}", $a), $text); }
        $out = preg_split('/(?<=[。！？।॥])\s*|(?<=[.!?…])\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        return array_values(array_filter(array_map(static fn($s) => str_replace("\u{2024}", '.', $s), $out), static fn($s) => count(self::words($s)) > 0));
    }

    /** HTML5 tree construction must match the preview's browser parsing rules. */
    private static function parse_html(string $html): DOMDocument|WP_Error
    {
        require_once dirname(__DIR__) . '/vendor/html5/autoload.php';
        try { return \Runevel\Vendor\Html5\MensBeam\HTML\Parser::parse($html, 'UTF-8')->document; }
        catch (Throwable $error) { return self::error('content'); }
    }

    /** A single language explicitly covering all body text, including Runevel-generated articles. */
    public static function declared_language(string $html): ?string
    {
        if (strlen($html) > self::MAX_BYTES || stripos($html, 'lang') === false) { return null; }
        $doc = self::parse_html($html);
        if (is_wp_error($doc)) { return null; }
        $xpath = new DOMXPath($doc);
        $nodes = $xpath->query('//body//text()[normalize-space() and not(ancestor::style or ancestor::script)]');
        if (!$nodes || $nodes->length > self::MAX_NODES) { return null; }
        $language = null;
        foreach ($nodes as $node) {
            $parent = $node->parentNode;
            while ($parent instanceof DOMElement && !$parent->hasAttribute('lang')) { $parent = $parent->parentNode; }
            $tag = $parent instanceof DOMElement ? strtolower(trim($parent->getAttribute('lang'))) : '';
            if ($tag === '' || ($language !== null && $tag !== $language)) { return null; }
            $language = $tag;
        }
        return $language;
    }

    /** Collect eligible leaf blocks once. Language and exclusions are inherited. */
    private static function document(string $html, string $locale, string $origin, ?array $visibility = null)
    {
        if (strlen($html) > self::MAX_BYTES || !preg_match('//u', $html)) { return self::error('content'); }
        $doc = self::parse_html($html);
        if (is_wp_error($doc)) { return $doc; }
        $xpath = new DOMXPath($doc); $scope = $xpath->query('//main')->item(0) ?: $xpath->query('//body')->item(0);
        $nodes = 0; $blocks = array(); $images = array(); $anchors = array(); $excluded = array();
        $prefix = explode('_', $locale)[0];
        $reason_for = static function (DOMElement $node) use ($visibility): string {
            $tag = strtolower($node->tagName);
            $style = strtolower(preg_replace('/\s+/', '', $node->getAttribute('style')));
            $classes = preg_split('/\s+/', strtolower($node->getAttribute('class')));
            $reason = in_array($tag, array('nav', 'header', 'footer', 'aside', 'blockquote', 'q', 'script', 'style', 'template', 'noscript'), true) ? $tag : '';
            if (in_array($node->getAttribute('role'), array('navigation', 'menu'), true)) { $reason = 'navigation'; }
            if ($node->hasAttribute('hidden') || strtolower($node->getAttribute('aria-hidden')) === 'true'
                || preg_match('/(?:^|;)(?:display:none|visibility:(?:hidden|collapse))(?:!important)?(?:;|$)/', $style)
                || array_intersect($classes, array('hidden', 'screen-reader-text', 'wp-block-navigation'))) { $reason = 'hidden'; }
            if ($visibility !== null && ($visibility[$node->getAttribute('data-runevel-content-observe')] ?? false) === true) { $reason = 'computed_hidden'; }
            return $reason;
        };
        $inherited_lang = ''; $language_found = false;
        for ($ancestor = $scope ? $scope->parentNode : null; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) {
            if (!$language_found && $ancestor->hasAttribute('lang')) { $inherited_lang = $ancestor->getAttribute('lang'); $language_found = true; }
            $reason = $reason_for($ancestor);
            if ($reason !== '') {
                return array('blocks' => array(), 'images' => array(), 'anchors' => array(), 'excluded' => array(array(
                    'locator' => $origin . ':' . $ancestor->getNodePath(), 'reason' => $reason, 'text' => trim($scope->textContent))));
            }
        }
        $block_tags = array('address', 'article', 'aside', 'blockquote', 'body', 'center', 'dd', 'details', 'dialog',
            'div', 'dl', 'dt', 'fieldset', 'figcaption', 'figure', 'footer', 'form', 'header', 'hgroup', 'hr', 'li',
            'main', 'nav', 'ol', 'p', 'pre', 'section', 'summary', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'ul');
        $break_run = static function (?int $block) use (&$blocks): void {
            if ($block !== null && end($blocks[$block]['phrase_runs']) !== '') { $blocks[$block]['phrase_runs'][] = ''; }
        };
        $visit = function (DOMNode $node, string $path, string $lang, ?int $block, string $flow_path) use (&$visit, &$nodes, &$blocks, &$images, &$anchors, &$excluded, $prefix, $origin, $reason_for, $block_tags, $break_run, $visibility): ?int {
            if (++$nodes > self::MAX_NODES) { throw new LengthException('nodes'); }
            if ($node instanceof DOMText) {
                $value = $node->nodeValue;
                if (trim($value) === '') {
                    if ($block !== null) { $last = count($blocks[$block]['phrase_runs']) - 1; $blocks[$block]['phrase_runs'][$last] .= $value; }
                    return $block;
                }
                if ($lang !== '' && explode('-', str_replace('_', '-', strtolower($lang)))[0] !== $prefix) {
                    $excluded[] = array('locator' => $origin . ':' . $path, 'reason' => 'language', 'text' => trim($value));
                    $break_run($block); return $block;
                }
                if ($block === null) {
                    $blocks[] = array('locator' => $origin . ':' . $flow_path, 'tag' => 'text', 'text' => '', 'phrase_runs' => array(''));
                    $block = count($blocks) - 1;
                }
                $last = count($blocks[$block]['phrase_runs']) - 1;
                $blocks[$block]['phrase_runs'][$last] .= $value;
                return $block;
            }
            if (!$node instanceof DOMElement) { return $block; }
            $tag = strtolower($node->tagName); $lang = $node->hasAttribute('lang') ? $node->getAttribute('lang') : $lang;
            $is_block = preg_match('/^h[1-6]$/', $tag) || in_array($tag, $block_tags, true);
            $reason = $reason_for($node);
            if ($reason !== '') {
                $excluded[] = array('locator' => $origin . ':' . $path, 'reason' => $reason, 'text' => trim($node->textContent));
                $style = strtolower(preg_replace('/\s+/', '', $node->getAttribute('style')));
                $classes = preg_split('/\s+/', strtolower($node->getAttribute('class')));
                $invisible = $reason === 'computed_hidden' || $node->hasAttribute('hidden')
                    || preg_match('/(?:^|;)(?:display:none|visibility:(?:hidden|collapse))(?:!important)?(?:;|$)/', $style)
                    || array_intersect($classes, array('hidden', 'screen-reader-text'));
                if ($invisible) { return $block; }
                $break_run($block); return $is_block ? null : $block;
            }
            if ($is_block) {
                $block = null; $flow_path = $path;
                if (preg_match('/^h[1-6]$/', $tag) || in_array($tag, array('p', 'li', 'figcaption', 'td', 'pre'), true)) {
                    $blocks[] = array('locator' => $origin . ':' . $path, 'tag' => $tag, 'text' => '', 'phrase_runs' => array(''));
                    $block = count($blocks) - 1;
                }
            }
            $language_allowed = $lang === '' || explode('-', str_replace('_', '-', strtolower($lang)))[0] === $prefix;
            if ($tag === 'br' && $block !== null) {
                $last = count($blocks[$block]['phrase_runs']) - 1; $blocks[$block]['phrase_runs'][$last] .= "\n";
            }
            if ($language_allowed && $tag === 'img') { $images[] = array('locator' => $origin . ':' . $path, 'src' => $node->getAttribute('src'), 'alt_present' => $node->hasAttribute('alt'), 'alt' => $node->getAttribute('alt')); }
            if ($language_allowed && $tag === 'a') {
                $name = trim($node->getAttribute('aria-label')) ?: trim($node->textContent);
                foreach ($node->getElementsByTagName('img') as $image) { if ($name === '') { $name = trim($image->getAttribute('alt')); } }
                $anchors[] = array('locator' => $origin . ':' . $path, 'href' => $node->getAttribute('href'), 'text' => trim($node->textContent), 'accessible_name' => $name);
            }
            $counts = array(); foreach ($node->childNodes as $child) {
                $name = $child instanceof DOMElement ? strtolower($child->tagName) : 'text()'; $counts[$name] = ($counts[$name] ?? 0) + 1;
                $block = $visit($child, $path . '/' . $name . '[' . $counts[$name] . ']', $lang, $block, $flow_path);
            }
            return $is_block ? null : $block;
        };
        try { if ($scope) { $path = '/' . $scope->nodeName . '[1]'; $visit($scope, $path, $inherited_lang, null, $path); } }
        catch (LengthException $e) { return self::error('content'); }
        foreach ($blocks as &$b) {
            $b['phrase_runs'] = array_values(array_filter(array_map(static fn($text) => trim(preg_replace('/\s+/u', ' ', $text)), $b['phrase_runs']), static fn($text) => $text !== ''));
            $b['text'] = implode(' ', $b['phrase_runs']);
        } unset($b);
        return array('blocks' => array_values(array_filter($blocks, static fn($b) => $b['text'] !== '')), 'images' => $images, 'anchors' => $anchors, 'excluded' => $excluded);
    }

    /** Build the accepted words at each position of the focus phrase and confirmed variants. */
    private static function phrase_alternatives(array $phrase, string $locale, ?Runevel_SEO_Content_Lexicon $lexicon = null): array
    {
        $alternatives = array();
        foreach (array_merge(array($phrase['phrase']), $phrase['variants'] ?? array()) as $variant) {
            $terms = array();
            foreach (self::words($variant, $locale) as $word) {
                $word = self::lemma($word, $locale);
                $accepted = array($word => true);
                if ($lexicon !== null) {
                    [, $forms] = $lexicon->family($word);
                    foreach ($forms as $form) { $accepted[self::lemma($form, $locale)] = true; }
                }
                $terms[] = $accepted;
            }
            if ($terms) { $alternatives[] = $terms; }
        }
        return $alternatives;
    }

    /** Japanese word forms may contain a different number of dictionary segments. */
    private static function japanese_tokens(string $text): array
    {
        $tokens = array();
        $adjacent = array();
        $end = -1;
        foreach (self::word_spans($text, 'ja') as $start => $word) {
            $tokens[] = self::fold($word);
            $adjacent[] = $start === $end;
            $end = $start + strlen($word);
        }
        return array($tokens, $adjacent);
    }

    private static function japanese_patterns(array $phrase, Runevel_SEO_Content_Lexicon $dictionary): array
    {
        $patterns = array();
        foreach (array_merge(array($phrase['phrase']), $phrase['variants'] ?? array()) as $variant) {
            [$words, $adjacent] = self::japanese_tokens($variant);
            $words = array_map(static fn($word) => self::lemma($word, 'ja'), $words);
            $slots = array();
            $has_forms = false;
            for ($start = 0; isset($words[$start]); $start = $last + 1) {
                $last = $start;
                $surface = $words[$start];
                $head = $surface;
                $forms = array();
                $candidate = '';
                for ($i = $start; isset($words[$i]) && ($i === $start || $adjacent[$i]); ++$i) {
                    $candidate .= $words[$i];
                    if (strlen($candidate) > 96) { break; }
                    [$lemma, $family] = $dictionary->family($candidate);
                    if ($family || $dictionary->is_ambiguous($candidate)) {
                        $last = $i;
                        $surface = $candidate;
                        $head = $lemma;
                        $forms = $family;
                    }
                }
                if (!$forms) {
                    for ($i = $start; $i <= $last; ++$i) { $slots[] = $words[$i]; }
                    continue;
                }
                $has_forms = true;
                $forms[] = $surface;
                $accepted = array_fill_keys($forms, true);
                $spellings = $accepted + array_fill_keys($dictionary->japanese_exclusions($head), false);
                $prefixes = array();
                $max_length = 0;
                foreach ($spellings as $form => $allowed) {
                    if ($allowed) { $prefixes[substr($form, 0, 3)] = true; }
                    $max_length = max($max_length, strlen($form));
                }
                $slots[] = array($spellings, $prefixes, $max_length);
            }
            if ($has_forms) { $patterns[] = $slots; }
        }
        return $patterns;
    }

    private static function japanese_match(array $patterns, array $tokens, array $adjacent, int $start): bool
    {
        foreach ($patterns as $slots) {
            // Different forms can consume different numbers of tokens at the same slot.
            $positions = array($start => true);
            foreach ($slots as $slot) {
                $next = array();
                foreach ($positions as $position => $_) {
                    $word = $tokens[$position] ?? '';
                    if (is_string($slot)) {
                        if ($word === $slot) { $next[$position + 1] = true; }
                        continue;
                    }
                    [$spellings, $prefixes, $max_length] = $slot;
                    if (!isset($prefixes[substr($word, 0, 3)])) { continue; }
                    $candidate = '';
                    $ends = array();
                    for ($i = $position; isset($tokens[$i]) && ($i === $position || $adjacent[$i]); ++$i) {
                        $candidate .= $tokens[$i];
                        if (strlen($candidate) > $max_length) { break; }
                        if (!isset($spellings[$candidate])) { continue; }
                        if ($spellings[$candidate]) {
                            $ends[$i + 1] = true;
                        } else {
                            $ends = array();
                        }
                    }
                    $next += $ends;
                }
                if (!$next) { continue 2; }
                $positions = $next;
            }
            return true;
        }
        return false;
    }

    private static function matches_alternatives(array $alternatives, array $lemmas, int $start): bool
    {
        foreach ($alternatives as $terms) {
            if (!isset($lemmas[$start + count($terms) - 1])) { continue; }
            foreach ($terms as $position => $accepted) {
                if (!isset($accepted[$lemmas[$start + $position]])) { continue 2; }
            }
            return true;
        }
        return false;
    }

    private static function phrase_counts(array $blocks, array $p, string $locale, bool $available,
        ?array $alternatives = null, array $japanese = array()): array
    {
        $phrase = self::words($p['phrase'], $locale);
        $counts = array('phrase' => $p['phrase'], 'exact_matches' => $available ? 0 : null,
            'normalized_matches' => $available ? 0 : null, 'matches' => array());
        if (!$available) { return $counts; }
        $alternatives = $alternatives ?? self::phrase_alternatives($p, $locale);
        foreach ($blocks as $b) {
            $examples = array(); $word_base = 0;
            $runs = $b['phrase_runs'] ?? array($b['text']);
            if (self::dictionary_breaks($locale)) {
                $runs = array_merge(...array_map(static fn($run) => preg_split('/[。！？!?]+/u', $run, -1, PREG_SPLIT_NO_EMPTY) ?: array(), $runs));
            }
            foreach ($runs as $run) {
                if ($japanese) {
                    [$tokens, $adjacent] = self::japanese_tokens($run);
                } else {
                    $tokens = self::words($run, $locale);
                }
                $lemmas = array_map(static fn($w) => self::lemma($w, $locale), $tokens);
                for ($i = 0; $i < count($tokens); ++$i) {
                    $exact = $phrase !== array() && array_slice($tokens, $i, count($phrase)) === $phrase;
                    if ($exact) { ++$counts['exact_matches']; }
                    if (self::matches_alternatives($alternatives, $lemmas, $i)
                        || ($japanese && self::japanese_match($japanese, $lemmas, $adjacent, $i))) {
                        ++$counts['normalized_matches'];
                        if (count($counts['matches']) + count($examples) < self::MAX_MATCH_EXAMPLES) { $examples[$word_base + $i] = $exact; }
                    }
                }
                $word_base += count($tokens);
            }
            if (!$examples) { continue; }
            foreach (self::match_fragments($b['text'], $examples, $locale) as $offset => $fragment) {
                $counts['matches'][] = array('locator' => $b['locator'], 'word_offset' => $offset,
                    'fragment' => $fragment, 'exact' => $examples[$offset]);
            }
        }
        return $counts;
    }

    /** Keep the original text around each sampled word, with byte cuts on UTF-8 boundaries. */
    private static function match_fragments(string $text, array $examples, string $locale): array
    {
        $length = strlen($text);
        if ($length <= self::MATCH_FRAGMENT_BYTES) { return array_fill_keys(array_keys($examples), $text); }
        $fragments = array();
        $index = 0;
        $last = array_key_last($examples);
        foreach (self::word_spans($text, $locale) as $offset => $word) {
            $position = $index++;
            if (!isset($examples[$position])) { continue; }
            $start = max(0, $offset - 96);
            while ((ord($text[$start]) & 0xc0) === 0x80) { ++$start; }
            $end = min($start + self::MATCH_FRAGMENT_BYTES, $length);
            while ($end < $length && (ord($text[$end]) & 0xc0) === 0x80) { --$end; }
            $fragments[$position] = ($start > 0 ? '…' : '') . substr($text, $start, $end - $start) . ($end < $length ? '…' : '');
            if ($position === $last) { break; }
        }
        return $fragments;
    }

    /** Decode a bounded JSON list, then validate every value before any consumer. */
    public static function parse_phrases(string $json): array|WP_Error
    {
        if (strlen($json) > self::MAX_PHRASES_JSON_BYTES) { return self::error('phrases'); }
        $top = ltrim($json, " \t\r\n");
        if ($top === '' || $top[0] !== '[') { return self::error('phrases'); }
        try {
            $decoded = Runevel_Strict_Json::decode_object('{"phrases":' . $json . '}', 9);
        } catch (JsonException|InvalidArgumentException $error) {
            return self::error('phrases');
        }
        $phrases = $decoded->phrases ?? null;
        if (!is_array($phrases)) { return self::error('phrases'); }
        foreach ($phrases as $index => $entry) {
            if (!$entry instanceof stdClass) { return self::error('phrases'); }
            $phrases[$index] = get_object_vars($entry);
        }
        return self::validate_phrases($phrases);
    }

    /** Use a plain-text phrase without silently changing the words that will be counted. */
    private static function plain_phrase($value): ?string
    {
        if (!is_string($value) || strlen($value) > 300 || preg_match('//u', $value) !== 1
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)) {
            return null;
        }
        $plain = sanitize_text_field($value);
        $literal = trim(preg_replace('/[\r\n\t ]+/', ' ', $value));
        return $plain === $literal && self::words($plain) ? $plain : null;
    }

    public static function validate_phrases(array $phrases): array|WP_Error
    {
        if (!array_is_list($phrases) || count($phrases) > 5) { return self::error('phrases_limit'); }
        foreach ($phrases as $index => $p) {
            if (!is_array($p) || array_diff(array_keys($p), array('phrase', 'variants', 'confirmed'))
                || (array_key_exists('confirmed', $p) && !is_bool($p['confirmed']))
                || (array_key_exists('variants', $p) && !is_array($p['variants']))
                || !array_is_list($p['variants'] ?? array()) || count($p['variants'] ?? array()) > 10
                || (!empty($p['variants']) && ($p['confirmed'] ?? false) !== true)) { return self::error('phrases'); }
            $phrase = self::plain_phrase($p['phrase'] ?? null);
            if ($phrase === null) {
                return self::error('phrases');
            }
            $phrases[$index]['phrase'] = $phrase;
            foreach ($p['variants'] ?? array() as $variant_index => $variant) {
                $variant = self::plain_phrase($variant);
                if ($variant === null) {
                    return self::error('variants');
                }
                $phrases[$index]['variants'][$variant_index] = $variant;
            }
        }
        return $phrases;
    }

    /** Validate cached or caller-supplied observations before any typed metadata consumer. */
    public static function valid_metadata(array $metadata): bool
    {
        $fields = array('title', 'description', 'source_order', 'title_scan', 'duplicate_titles',
            'duplicate_description_candidates', 'link_targets', 'links_complete', 'preview_style_origin');
        if (array_diff(array_keys($metadata), $fields) !== array()) { return false; }
        foreach (array('title', 'description') as $field) {
            if (array_key_exists($field, $metadata) && (!is_string($metadata[$field])
                || preg_match('//u', $metadata[$field]) !== 1)) { return false; }
        }
        if (array_key_exists('source_order', $metadata)) {
            $order = $metadata['source_order'];
            if (!is_array($order) || !array_is_list($order) || count($order) > 3) { return false; }
            foreach ($order as $key) {
                if (!is_string($key) || strlen($key) > 1024 || preg_match('//u', $key) !== 1) { return false; }
            }
        }
        $scan = $metadata['title_scan'] ?? null;
        if (array_key_exists('title_scan', $metadata)) {
            if (!is_array($scan) || count($scan) !== 5
                || array_diff(array_keys($scan), array('origin', 'blog_id', 'limit', 'complete', 'observed'))
                || $scan['origin'] !== 'resolved_wordpress_metadata'
                || $scan['blog_id'] !== get_current_blog_id() || $scan['limit'] !== 500
                || !is_bool($scan['complete']) || !is_int($scan['observed'])
                || $scan['observed'] < 0 || $scan['observed'] > 500) { return false; }
        }
        if (array_key_exists('duplicate_titles', $metadata)) {
            $duplicates = $metadata['duplicate_titles'];
            if (!is_array($duplicates) || !array_is_list($duplicates) || count($duplicates) > 500
                || ($scan !== null && count($duplicates) > $scan['observed'])) { return false; }
            foreach ($duplicates as $duplicate) {
                if (!is_array($duplicate) || count($duplicate) !== 2
                    || array_diff(array_keys($duplicate), array('post_id', 'title'))
                    || !is_int($duplicate['post_id']) || $duplicate['post_id'] < 1
                    || !is_string($duplicate['title']) || preg_match('//u', $duplicate['title']) !== 1) { return false; }
            }
        }
        if (array_key_exists('duplicate_description_candidates', $metadata)) {
            $candidates = $metadata['duplicate_description_candidates'];
            if (!is_array($candidates) || !array_is_list($candidates) || $scan === null
                || count($candidates) > $scan['observed']) { return false; }
            $seen = array();
            foreach ($candidates as $id) {
                if (!is_int($id) || $id < 1 || isset($seen[$id])) { return false; }
                $seen[$id] = true;
            }
        }
        if (array_key_exists('link_targets', $metadata)) {
            if (!is_array($metadata['link_targets']) || count($metadata['link_targets']) > 200) { return false; }
            foreach ($metadata['link_targets'] as $target) {
                if (!is_array($target) || !is_string($target['state'] ?? null)
                    || !in_array($target['state'], array('unknown', 'missing_wordpress_post', 'not_public',
                        'core_noindex', 'navira_noindex_policy', 'public_wordpress_post'), true)
                    || array_diff(array_keys($target), array('state', 'origin', 'post_id', 'blog_id', 'http_status'))) { return false; }
                if (array_key_exists('post_id', $target) && (!is_int($target['post_id']) || $target['post_id'] < 1)) { return false; }
                if (array_key_exists('blog_id', $target) && $target['blog_id'] !== get_current_blog_id()) { return false; }
                if (array_key_exists('origin', $target) && !in_array($target['origin'],
                    array('wordpress_post_state', 'no_external_request', 'unresolved_local_route'), true)) { return false; }
                if (array_key_exists('http_status', $target) && $target['http_status'] !== null) { return false; }
                if ($target['state'] !== 'unknown' && (!isset($target['post_id'], $target['blog_id'])
                    || ($target['origin'] ?? null) !== 'wordpress_post_state')) { return false; }
            }
        }
        if (array_key_exists('links_complete', $metadata) && !is_bool($metadata['links_complete'])) { return false; }
        if (array_key_exists('preview_style_origin', $metadata)
            && $metadata['preview_style_origin'] !== 'wordpress_theme_stylesheet_global_styles_custom_css') { return false; }
        return true;
    }

    /** Editorial observations on prose runs. Headings and non-prose blocks never count as sentences. */
    private static function editorial_flow(array $blocks, string $locale, callable $finding): void
    {
        $section_words = 0;
        $first_in_section = null;
        $report_section = static function () use (&$section_words, &$first_in_section, $finding): void {
            if ($section_words > 300 && $first_in_section !== null) {
                $finding('editorial_advice', 'seo.content.long_section', $first_in_section['locator'],
                    wp_html_excerpt($first_in_section['text'], 180, '…'), 'prose_words_between_headings=' . $section_words . '>300', 300);
            }
            $section_words = 0;
            $first_in_section = null;
        };

        $opening = null;
        $run = 0;
        $example = array();
        $location = '';
        foreach ($blocks as $block) {
            $inside_nonprose = preg_match('~/(?:li|td|th|pre|figcaption|form|address|summary)\[\d+\](?:/|$)~', $block['locator']) === 1;
            if ($inside_nonprose || !in_array($block['tag'], array('p', 'text'), true)) {
                if (!$inside_nonprose && preg_match('/^h[1-6]$/D', $block['tag']) === 1) {
                    $report_section();
                }
                $opening = null;
                $run = 0;
                continue;
            }

            foreach ($block['phrase_runs'] as $index => $part) {
                // Inherited language and hidden nodes may split the paragraph's eligible text.
                if ($index > 0) {
                    $opening = null;
                    $run = 0;
                }
                $words = self::words($part, $locale);
                if ($words === array()) {
                    continue;
                }
                $first_in_section ??= $block;
                $section_words += count($words);
                foreach (self::sentences($part, $locale) as $sentence) {
                    $first = self::words($sentence, $locale)[0] ?? '';
                    $first = preg_match('/^\p{L}/u', $first) === 1 ? str_replace('’', "'", $first) : null;
                    if ($first !== $opening || $first === null) {
                        $opening = $first;
                        $run = 0;
                    }
                    if ($opening === null || ++$run > 3) {
                        continue;
                    }
                    if ($run === 1) {
                        $location = $block['locator'];
                        $example = array();
                    }
                    $example[] = $sentence;
                    if ($run === 3) {
                        $finding('editorial_advice', 'seo.content.repeated_start', $location, implode(' ', $example),
                            'consecutive_sentences_with_same_opening>=3', 3);
                    }
                }
            }
        }
        $report_section();
    }

    /** Validated phrase records carry only variants explicitly declared by the caller. */
    public static function analyze(string $source, string $rendered, string $locale, array $phrases, array $metadata = array(), bool $builder_supported = true, ?array $visibility = null)
    {
        $phrases = self::validate_phrases($phrases);
        if (is_wp_error($phrases)) { return $phrases; }
        if (!preg_match('/^[a-z]{2,3}(?:_[A-Z]{2})?$/D', $locale)) { return self::error('locale'); }
        if (!self::valid_metadata($metadata)) {
            return new WP_Error('navira_seo_content_metadata', Runevel_Copy::text('error.read_unavailable'),
                array('status' => 409, 'message_id' => 'error.read_unavailable'));
        }
        $original = self::document($source, $locale, 'source'); $main = self::document($rendered, $locale, 'rendered', $visibility);
        if (is_wp_error($original) || is_wp_error($main)) { return is_wp_error($original) ? $original : $main; }
        // Attribute-only server parsing cannot certify visibility controlled by stylesheets.
        $visible_verified = $visibility !== null || !preg_match('/<style\b|<link\b|\bclass\s*=/i', $rendered);
        $word_break = self::dictionary_breaks($locale) ? self::cjk_backend($locale) : 'unicode';
        $word_count_available = $word_break !== 'literal';
        $metrics = array('word_count' => $word_count_available ? 0 : null, 'sentence_count' => 0,
            'long_sentences' => $word_count_available ? 0 : null, 'paragraph_length' => $word_count_available ? 0 : null);
        $out = array('schema' => 'navira.content-observation.v1', 'locale' => $locale,
            'language_supported' => Runevel_Locale::content_language($locale), 'word_count_available' => $word_count_available,
            'visibility_verified' => $visible_verified, 'visibility_origin' => $visibility !== null ? 'rendered_browser_computed_style' : 'DOM_attributes_and_inline_style',
            'builder_supported' => $builder_supported, 'source_sha256' => hash('sha256', $source), 'rendered_sha256' => hash('sha256', $rendered),
            'source' => $original, 'rendered' => $main, 'metrics' => $metrics,
            'phrases' => array(), 'findings' => array(), 'ranking_prediction' => null);
        $finding = static function ($type, $rule, $locator, $fragment, $formula, $threshold = null, ?int $related_post = null) use (&$out): void {
            $row = array('type' => $type, 'rule' => $rule, 'locator' => $locator, 'fragment' => $fragment, 'formula' => $formula, 'threshold' => $threshold);
            if ($related_post !== null) { $row['related_post_id'] = $related_post; }
            $out['findings'][] = $row;
        };
        $out['source_metrics'] = $metrics;
        $out['source_findings'] = array(); $out['headings_hierarchy'] = array('source' => array(), 'rendered' => array());
        foreach (array('source' => $original, 'rendered' => $main) as $origin => $document) {
        $metrics = $origin === 'source' ? $out['source_metrics'] : $out['metrics'];
        $prior_findings = count($out['findings']); $previous = 0; $h1 = 0;
        foreach ($document['blocks'] as $b) {
            $sentences = self::sentences($b['text'], $locale); $metrics['sentence_count'] += count($sentences);
            if ($word_count_available) {
                $words = count(self::words($b['text'], $locale)); $metrics['word_count'] += $words;
                foreach ($sentences as $sentence) {
                    if (count(self::words($sentence, $locale)) > 25) {
                        ++$metrics['long_sentences']; $finding('editorial_advice', 'seo.metric.long_sentences', $b['locator'], $sentence, 'words(sentence)>25', 25);
                    }
                }
                if ($b['tag'] === 'p') {
                    $metrics['paragraph_length'] = max($metrics['paragraph_length'], $words);
                    if ($words > 100) { $finding('editorial_advice', 'seo.content.paragraph_length', $b['locator'], $b['text'], 'words(paragraph)>100', 100); }
                }
            }
            if (preg_match('/^h([1-6])$/', $b['tag'], $m)) { $level = (int) $m[1]; if ($previous && $level > $previous + 1) { $finding('editorial_advice', 'seo.content.heading_level', $b['locator'], $b['text'], 'heading_level>previous_level+1'); } if ($level === 1 && ++$h1 > 1) { $finding('editorial_advice', 'seo.content.heading_level', $b['locator'], $b['text'], 'count(h1)>1', 1); } $previous = $level; }
            if (isset($level) && preg_match('/^h[1-6]$/', $b['tag'])) { $out['headings_hierarchy'][$origin][] = array('level' => $level, 'locator' => $b['locator'], 'text' => $b['text']); }
        }
        if (defined('RUNEVEL_EDITION') && RUNEVEL_EDITION === 'pro' && $builder_supported && $word_count_available
            && $out['language_supported'] && ($origin === 'source' || $visible_verified)) {
            self::editorial_flow($document['blocks'], $locale, $finding);
        }
        foreach ($document['images'] as $image) { if (!$image['alt_present']) { $finding('html_defect', 'seo.field.alt', $image['locator'], $image['src'], 'hasAttribute(alt)=false'); } }
        foreach ($document['anchors'] as $anchor) { if ($anchor['href'] === '' || preg_match('/^\s*(?:javascript|data):/i', $anchor['href']) || $anchor['accessible_name'] === '') { $finding('html_defect', 'seo.content.fragment', $anchor['locator'], $anchor['href'], 'href_valid && accessible_name_present'); } }
        if ($origin === 'source') { $out['source_metrics'] = $metrics; $out['source_findings'] = array_splice($out['findings'], $prior_findings); }
        else { $out['metrics'] = $metrics; }
        }
        foreach (array('title' => 'seo.metadata.final_title', 'description' => 'seo.metadata.final_description') as $key => $rule) {
            $value = $metadata[$key] ?? ''; if (!is_string($value) || trim($value) === '') { $finding($key === 'title' ? 'html_defect' : 'editorial_advice', $rule, 'metadata:' . $key, is_string($value) ? $value : '', 'length(trim(value))=0', 0); }
        }
        $description_matches = self::confirmed_description_matches($metadata);
        if ($description_matches !== null) {
            $out['metrics']['duplicate_description'] = $metadata['title_scan']['complete'] ? count($description_matches) : null;
            foreach ($description_matches as $id => $description) {
                $finding('editorial_advice', 'seo.content.duplicate_description', 'wordpress:post:' . $id, $description,
                    'folded_description_other=folded_description_current', related_post: $id);
            }
        }
        $out['metadata_observations'] = $metadata;
        $out['metrics']['duplicate_title'] = isset($metadata['duplicate_titles']) && ($metadata['title_scan']['complete'] ?? false)
            ? count($metadata['duplicate_titles']) : null;
        $out['metrics']['missing_description'] = !is_string($metadata['description'] ?? null) || trim($metadata['description']) === '';
        $out['metrics']['missing_alt'] = count(array_filter($main['images'], static fn($image) => !$image['alt_present']));
        foreach ($metadata['duplicate_titles'] ?? array() as $other) { $finding('editorial_advice', 'seo.metadata.final_title', 'wordpress:post:' . $other['post_id'],
            $other['title'], 'NFC_casefold(title_other)==NFC_casefold(title_current)'); }
        $out['links_to_missing_or_noindex_urls'] = array();
        foreach ($main['anchors'] as $anchor) {
            $state = $metadata['link_targets'][$anchor['href']] ?? null;
            if (is_array($state) && in_array($state['state'], array('missing_wordpress_post', 'core_noindex', 'navira_noindex_policy'), true)) {
                $out['links_to_missing_or_noindex_urls'][] = array('locator' => $anchor['locator'], 'href' => $anchor['href'], 'observation' => $state);
                $finding('editorial_advice', 'seo.content.fragment', $anchor['locator'], $anchor['href'], 'target_state=' . $state['state']);
            }
        }
        $out['metrics']['links_to_missing_or_noindex_urls'] = ($metadata['links_complete'] ?? true)
            ? count($out['links_to_missing_or_noindex_urls']) : null;
        $out['source_phrases'] = array();
        $profiles = array();
        if ($phrases && class_exists('Runevel_SEO_Content_Lexicon', false) && Runevel_SEO_Content_Lexicon::supports($locale)) {
            try {
                $dictionary = new Runevel_SEO_Content_Lexicon($locale);
                foreach ($phrases as $index => $phrase) {
                    $confirmed = array_map(
                        static fn(string $variant): string => str_replace('’', "'", implode(' ', self::words($variant))),
                        $phrase['variants'] ?? array()
                    );
                    $words = array_map(static fn(string $word): string => str_replace('’', "'", $word), self::words($phrase['phrase']));
                    $profiles[$index] = array(
                        'alternatives' => self::phrase_alternatives($phrase, $locale, $locale === 'ja' ? null : $dictionary),
                        'japanese' => $locale === 'ja' ? self::japanese_patterns($phrase, $dictionary) : array(),
                        'suggestions' => $dictionary->suggestions($words, $confirmed),
                    );
                }
                $out['dictionary_available'] = true;
            } catch (RuntimeException | JsonException | ValueError $error) {
                $profiles = array();
                $out['dictionary_available'] = false;
            }
        }
        foreach ($phrases as $index => $p) {
            $available = $out['language_supported'] && $visible_verified;
            $profile = $profiles[$index] ?? null;
            $counts = self::phrase_counts($main['blocks'], $p, $locale, $available,
                $profile['alternatives'] ?? null, $profile['japanese'] ?? array());
            if ($profile !== null) { $counts['synonym_suggestions'] = $profile['suggestions']; }
            $out['source_phrases'][] = self::phrase_counts($original['blocks'], $p, $locale,
                $out['language_supported'] && !preg_match('/<style\b|<link\b|\bclass\s*=/i', $source),
                $profile['alternatives'] ?? null, $profile['japanese'] ?? array());
            if ($available) {
                if ($counts['normalized_matches'] === 0) { $finding('editorial_advice', 'seo.field.focus_phrase',
                    $main['blocks'][0]['locator'] ?? 'rendered:/body[1]', $main['blocks'][0]['text'] ?? '',
                    'normalized_phrase_matches=0; phrase=' . $p['phrase'], 0); }
                elseif ($out['metrics']['word_count'] >= 100 && $counts['normalized_matches'] * 100 / $out['metrics']['word_count'] > 3) {
                    $finding('editorial_advice', 'seo.content.normalized_matches', $counts['matches'][0]['locator'],
                        $counts['matches'][0]['fragment'], 'word_count>=100 && 100*matches/word_count>3; phrase=' . $p['phrase'], 3);
                }
            }
            $out['phrases'][] = $counts;
        }
        $out['formulas'] = array('word_count' => match ($word_break) {
            'icu' => 'word_count=|ICU_word_segments|',
            'bundled' => 'word_count=|CJK_dictionary_segments|',
            'literal' => 'word_count=unknown',
            default => 'word_count=|UnicodeTokens|',
        }, 'sentence_count' => 'sentence_count=|locale_sentence_segments|',
            'long_sentences' => 'long_sentences=Σ(words(sentence)>25)', 'paragraph_length' => 'paragraph_length=max(words(paragraph))',
            'exact_matches' => 'exact_matches=Σ(NFC_casefold_tokens==phrase_tokens)', 'normalized_matches' => $profiles
                ? 'normalized_matches=Σ(tokens match focus or confirmed variant exactly or by dictionary word forms)'
                : 'normalized_matches=Σ(normalized_tokens match focus or confirmed variant)');
        if ($description_matches !== null) {
            $out['formulas']['duplicate_description'] = 'duplicate_description=distinct_matching_public_pages_if_scan_is_complete';
        }
        return $out;
    }

    public static function builder_supported(WP_Post $post, string $source): bool
    {
        if (get_post_meta($post->ID, '_elementor_edit_mode', true) === 'builder' || get_post_meta($post->ID, '_et_pb_use_builder', true) === 'on' || preg_match('/\[(?:vc_|et_pb_|elementor)/i', $source)) { return false; }
        foreach (parse_blocks($source) as $block) { if (!self::supported_block($block)) { return false; } }
        return true;
    }

    private static function supported_block(array $block): bool
    {
        if ($block['blockName'] !== null && !str_starts_with($block['blockName'], 'core/')) { return false; }
        foreach ($block['innerBlocks'] ?? array() as $child) { if (!self::supported_block($child)) { return false; } } return true;
    }

    /** Local WordPress state only. Unknown routes/foreign hosts never become a guessed 404. */
    private static function link_target(string $href, WP_Post $post): array
    {
        global $wpdb;
        $unavailable = array('state' => 'unknown', 'origin' => 'wordpress_post_state');
        $home = wp_parse_url(home_url('/')); $base = get_permalink($post);
        if (!is_array($home) || !is_string($base) || trim($href) === '') { return array('state' => 'unknown'); }
        $origin = $home['scheme'] . '://' . $home['host'] . (isset($home['port']) ? ':' . $home['port'] : '');
        if (str_starts_with($href, '//')) { $url = $home['scheme'] . ':' . $href; }
        elseif (str_starts_with($href, '/')) { $url = $origin . $href; }
        elseif (str_starts_with($href, '#')) { $url = preg_replace('/#.*$/', '', $base) . $href; }
        elseif (str_starts_with($href, '?')) { $url = preg_replace('/[?#].*$/', '', $base) . $href; }
        elseif (preg_match('~^https?://~i', $href)) { $url = $href; }
        elseif (preg_match('~^[a-z][a-z0-9+.-]*:~i', $href)) { return array('state' => 'unknown'); }
        else { $url = substr($base, 0, strrpos($base, '/') + 1) . $href; }
        $parts = wp_parse_url($url);
        $port = static fn($p) => (int) ($p['port'] ?? (($p['scheme'] ?? '') === 'https' ? 443 : 80));
        if (!is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), array('http', 'https'), true)
            || strtolower($parts['host'] ?? '') !== strtolower($home['host']) || $port($parts) !== $port($home)
            || strtolower($parts['scheme']) !== strtolower($home['scheme']) || isset($parts['user']) || isset($parts['pass'])) {
            return array('state' => 'unknown', 'origin' => 'no_external_request');
        }
        $query = array(); parse_str($parts['query'] ?? '', $query);
        $wpdb->last_error = '';
        $id = (int) url_to_postid($url);
        if ($wpdb->last_error !== '') { wp_cache_set_posts_last_changed(); return $unavailable; }
        if (!$id) { foreach (array('p', 'page_id', 'attachment_id') as $key) {
            if (isset($query[$key]) && is_string($query[$key]) && preg_match('/^[1-9][0-9]{0,9}$/D', $query[$key])) { $id = (int) $query[$key]; break; }
        } }
        if (!$id) { return array('state' => 'unknown', 'origin' => 'unresolved_local_route'); }
        $observed = array('post_id' => $id, 'blog_id' => get_current_blog_id(), 'origin' => 'wordpress_post_state');
        $wpdb->last_error = '';
        $target = get_post($id);
        if ($wpdb->last_error !== '') { wp_cache_set_posts_last_changed(); return $unavailable + $observed; }
        if (!$target instanceof WP_Post || in_array($target->post_status, array('trash', 'auto-draft'), true)) { return $observed + array('state' => 'missing_wordpress_post'); }
        if ($target->post_status !== 'publish' || $target->post_password !== '') { return $observed + array('state' => 'not_public'); }
        $wpdb->last_error = '';
        $blog_public = get_option('blog_public');
        if ($wpdb->last_error !== '') { return $unavailable + $observed; }
        if (!(bool) $blog_public) { return $observed + array('state' => 'core_noindex'); }
        if (Runevel_SEO_Indexing::owner_active('robots') && Runevel_SEO_Indexing::policy_for('post', (string) $id)['index'] === 'noindex') {
            return $observed + array('state' => 'navira_noindex_policy');
        }
        return $observed + array('state' => 'public_wordpress_post', 'http_status' => null);
    }

    private static function description_checks_enabled(): bool
    {
        return defined('RUNEVEL_EDITION') && RUNEVEL_EDITION === 'pro' && (int) get_option('blog_public') === 1
            && Runevel_SEO_Indexing::owner_active('description');
    }

    private static function normalized_description(string $value): string
    {
        return self::fold(trim(preg_replace('/[\p{Z}\s]+/u', ' ', $value) ?? ''));
    }

    private static function matching_description(int $id, string $normalized): ?string
    {
        if ($normalized === '' || !current_user_can('read_post', $id)) { return null; }
        $post = get_post($id);
        if (!$post instanceof WP_Post) { return null; }
        $candidate = Runevel_SEO_Indexing::sitemap_post_data($post);
        $description = $candidate['metadata']['description'] ?? '';
        return self::normalized_description($description) === $normalized ? $description : null;
    }

    /** Recheck a preview's matches against the current site and permissions before exposing them. */
    private static function confirmed_description_matches(array &$metadata): ?array
    {
        if (!isset($metadata['duplicate_description_candidates'])) { return null; }
        $candidates = $metadata['duplicate_description_candidates'];
        unset($metadata['duplicate_description_candidates']);

        if (!self::description_checks_enabled()
            || preg_match('/^post:([1-9]\d*)$/D', $metadata['source_order'][0] ?? '', $subject) !== 1
            || !current_user_can('read_post', (int) $subject[1])) { return null; }

        $current = Runevel_SEO_Metadata::text_presence('post', $subject[1]);
        if (is_wp_error($current) || $current['description'] !== ($metadata['description'] ?? '')) { return null; }
        $normalized = self::normalized_description($current['description']);
        $matches = array();
        foreach ($candidates as $id) {
            if ($id === (int) $subject[1]) { continue; }
            $description = self::matching_description($id, $normalized);
            if ($description !== null) { $matches[$id] = $description; }
        }
        $metadata['duplicate_description_candidates'] = array_keys($matches);
        return $matches;
    }

    private static function text_observations(WP_Post $post, array $metadata, DOMDocument $rendered): array
    {
        global $wpdb;
        $ids = get_posts(array('post_type' => array_values(get_post_types(array('public' => true), 'names')), 'post_status' => 'publish',
            'numberposts' => 502, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC'));
        $scan_failed = $wpdb->last_error !== '' || !is_array($ids);
        // A failed Core query may cache an empty list; the next read must observe the database again.
        if ($scan_failed) { wp_cache_set_posts_last_changed(); }
        // The normal shared query stays cacheable; 502 retains the 500-item overflow signal after skipping self.
        $ids = $scan_failed ? array() : array_values(array_filter($ids, static fn($id): bool => (int) $id !== (int) $post->ID));
        $metadata['title_scan'] = array('origin' => 'resolved_wordpress_metadata', 'blog_id' => get_current_blog_id(),
            'limit' => 500, 'complete' => !$scan_failed && count($ids) <= 500, 'observed' => 0);
        $metadata['duplicate_titles'] = array();
        $normalized_description = '';
        if (self::description_checks_enabled()) {
            $metadata['duplicate_description_candidates'] = array();
            $normalized_description = self::normalized_description($metadata['description']);
        }
        foreach (array_slice($ids, 0, 500) as $id) {
            if (!current_user_can('read_post', $id)) { continue; }
            $other = Runevel_SEO_Metadata::text_presence('post', (string) $id);
            if (is_wp_error($other)) { $metadata['title_scan']['complete'] = false; continue; }
            ++$metadata['title_scan']['observed'];
            if (trim($metadata['title']) !== '' && self::fold(trim($other['title'])) === self::fold(trim($metadata['title']))) {
                $metadata['duplicate_titles'][] = array('post_id' => (int) $id, 'title' => $other['title']);
            }
            if ($normalized_description !== '' && self::normalized_description($other['description']) === $normalized_description
                && self::matching_description((int) $id, $normalized_description) !== null) {
                $metadata['duplicate_description_candidates'][] = (int) $id;
            }
        }
        $metadata['link_targets'] = array();
        foreach ($rendered->getElementsByTagName('a') as $anchor) {
            $href = $anchor->getAttribute('href'); if (array_key_exists($href, $metadata['link_targets'])) { continue; }
            if (count($metadata['link_targets']) >= 200) { $metadata['links_complete'] = false; break; }
            $target = self::link_target($href, $post);
            $metadata['link_targets'][$href] = $target;
            if ($target['state'] === 'unknown' && ($target['origin'] ?? '') === 'wordpress_post_state') {
                $metadata['links_complete'] = false;
            }
        }
        $metadata['links_complete'] = $metadata['links_complete'] ?? true;
        return $metadata;
    }

    public static function sanitize_preview_source(string $source): string|WP_Error
    {
        if (strlen($source) > self::MAX_BYTES || preg_match('//u', $source) !== 1
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $source)) {
            return self::error('content');
        }
        // The post KSES context also filters HTML in serialized block attributes.
        $safe = wp_kses_post($source);
        return strlen($safe) <= self::MAX_BYTES ? $safe : self::error('content');
    }

    /** Render the cleaned editor source for a script-disabled browser preview. */
    public static function prepare_post(int $id, ?string $source)
    {
        $post = get_post($id); if (!$post instanceof WP_Post || !current_user_can('read_post', $id)) { return new WP_Error('navira_seo_content_forbidden', Runevel_Copy::text('error.forbidden'), array('status' => 403)); }
        $original = $source ?? $post->post_content;
        $source = self::sanitize_preview_source($original);
        if (is_wp_error($source)) { return $source; }
        $supported = self::builder_supported($post, $source); $old = $GLOBALS['post'] ?? null;
        $suppress_shortcodes = static fn(): string => '';
        $suppress_oembed = static fn(): bool => false;
        // Unsaved text may be analyzed by the core block renderer. Shortcodes
        // may invoke arbitrary installed application handlers and are omitted.
        if ($original !== $post->post_content) {
            add_filter('pre_do_shortcode_tag', $suppress_shortcodes, PHP_INT_MAX);
            // Core otherwise attempts to fetch providers for pasted URLs during the preview.
            add_filter('pre_oembed_result', $suppress_oembed, PHP_INT_MAX);
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core the_content filter is required to reproduce the native renderer; it is not a plugin-owned hook.
        try { $GLOBALS['post'] = $post; setup_postdata($post); $rendered = $supported ? apply_filters('the_content', $source) : $source; }
        finally {
            remove_filter('pre_do_shortcode_tag', $suppress_shortcodes, PHP_INT_MAX);
            remove_filter('pre_oembed_result', $suppress_oembed, PHP_INT_MAX);
            $GLOBALS['post'] = $old;
            if ($old instanceof WP_Post) { setup_postdata($old); } else { wp_reset_postdata(); }
        }
        $metadata = Runevel_SEO_Metadata::text_presence('post', (string) $id); if (is_wp_error($metadata)) { return $metadata; }
        if (!is_string($rendered) || strlen($rendered) > self::MAX_BYTES || !preg_match('//u', $rendered)) { return self::error('content'); }
        $doc = self::parse_html(wp_kses_post($rendered));
        if (is_wp_error($doc)) { return $doc; }
        $metadata = self::text_observations($post, $metadata, $doc);
        // Only this site's assets; scripts, forms and foreign resources remain blocked.
        $head = $doc->getElementsByTagName('head')->item(0);
        if (!$head) { $head = $doc->createElement('head'); $doc->documentElement->insertBefore($head, $doc->documentElement->firstChild); }
        // In about:srcdoc, browsers can resolve 'self' differently from the embedding site.
        $origin = Runevel_Redirect_Model::origin();
        $site_source = "'self'";
        if (preg_match('~^https?://[a-z0-9-]+(?:\.[a-z0-9-]+)*\.?(?::[1-9][0-9]{0,4})?$~D', $origin) === 1) {
            $site_source .= ' ' . $origin;
        }
        $csp = $doc->createElement('meta');
        $csp->setAttribute('http-equiv', 'Content-Security-Policy');
        $csp->setAttribute('content', "default-src 'none'; style-src 'unsafe-inline' " . $site_source
            . '; img-src data: ' . $site_source . '; font-src ' . $site_source . "; form-action 'none'; base-uri 'none'");
        $head->insertBefore($csp, $head->firstChild);
        // The content preview also uses the actual local theme and WordPress style data.
        $style_urls = array_unique(array(get_stylesheet_uri(), get_template_directory_uri() . '/style.css'));
        $home_parts = wp_parse_url(home_url('/'));
        foreach ($style_urls as $url) {
            $parts = wp_parse_url($url);
            if (!is_array($parts) || ($parts['scheme'] ?? '') !== ($home_parts['scheme'] ?? '')
                || ($parts['host'] ?? '') !== ($home_parts['host'] ?? '') || ($parts['port'] ?? null) !== ($home_parts['port'] ?? null)) { continue; }
            $link = $doc->createElement('link'); $link->setAttribute('rel', 'stylesheet'); $link->setAttribute('href', $url); $head->appendChild($link);
        }
        $style_text = (function_exists('wp_get_global_stylesheet') ? wp_get_global_stylesheet() : '') . "\n" . wp_get_custom_css();
        if (strlen($style_text) > 262144) { return self::error('content'); }
        $style = $doc->createElement('style'); $style->appendChild($doc->createTextNode($style_text)); $head->appendChild($style);
        $metadata['preview_style_origin'] = 'wordpress_theme_stylesheet_global_styles_custom_css';
        $ids = array(); $count = 0;
        foreach ($doc->getElementsByTagName('*') as $node) {
            if (++$count > self::MAX_NODES) { return self::error('content'); }
            $node->setAttribute('data-runevel-content-observe', (string) $count); $ids[] = (string) $count;
        }
        $preview_html = \Runevel\Vendor\Html5\MensBeam\HTML\Parser::serialize($doc);
        if (strlen($preview_html) > self::MAX_BYTES) { return self::error('content'); }
        return array('post_id' => $id, 'source' => $source, 'rendered_raw' => $rendered, 'preview_html' => $preview_html,
            'visibility_ids' => $ids, 'builder_supported' => $supported, 'target_source_sha256' => hash('sha256', $post->post_content),
            'metadata' => $metadata);
    }

    public static function for_post(int $id, ?string $source, string $locale, array $phrases)
    {
        $p = self::prepare_post($id, $source); if (is_wp_error($p)) { return $p; }
        return self::analyze($p['source'], $p['rendered_raw'], $locale, $phrases, $p['metadata'], $p['builder_supported']);
    }
}
