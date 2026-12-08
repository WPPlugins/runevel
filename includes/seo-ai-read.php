<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Shared public observations. No ranking, AI visibility score or provider call. */
final class Runevel_AI_Read
{
    public const KIND = 'ai_access';
    public const CITATION_KIND = 'ai_citation';
    public const CITATION_COLUMNS = array('source_service', 'observed_at', 'model', 'prompt', 'answer', 'citation_url', 'method');
    public const CITATION_CONTEXT = array('mode', 'locale', 'region', 'mention_term', 'outcome');
    public const CITATION_OUTCOMES = array(
        'linked' => 'seo.ai_answer.linked',
        'mentioned' => 'seo.ai_answer.mentioned',
        'absent' => 'seo.ai_answer.absent',
    );
    public const OPTION = 'navira_llms_public';
    public const MAX_BYTES = 1048576;
    public static function error(string $field, int $status = 400): WP_Error
    {
        $message = match ($field) {
            'php_dom' => 'error.php_dom',
            'http', 'http_limit', 'storage' => 'error.read_unavailable',
            default => 'seo.error.validation',
        };
        return new WP_Error('navira_ai_' . $field, Runevel_Copy::text($message),
            array('field' => $field, 'status' => $status));
    }
    public static function scope(int $blog): bool
    {
        return $blog === get_current_blog_id() && is_user_member_of_blog(get_current_user_id(), $blog)
            && current_user_can('runevel_read');
    }
    public static function plain($v, int $max = 16384): bool
    {
        return is_string($v) && $v !== '' && strlen($v) <= $max && preg_match('//u', $v)
            && !preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $v)
            && wp_strip_all_tags($v) === $v && !self::secret($v);
    }
    public static function secret(string $v): bool
    {
        return (bool)preg_match('/(?:-----BEGIN [A-Z ]*PRIVATE KEY|\bBearer\s+\S+|\b(?:access_token|refresh_token|api[_-]?key|password|client_secret)["\']?\s*[=:]\s*\S+)/i', $v);
    }
    private static function secret_value($value): bool
    {
        if (is_string($value)) { return self::secret($value); }
        if (is_array($value) || $value instanceof stdClass) {
            foreach ($value as $key => $part) {
                if (is_string($key) && preg_match('/^(?:access_token|refresh_token|api[_-]?key|password|client_secret)$/iD', $key)) { return true; }
                if (self::secret_value($part)) { return true; }
            }
        }
        return false;
    }
    /** Exact public WordPress objects only. No guessed paths, redirects or credential URLs. */
    public static function public_url(string $url, bool $require_indexable = true): array|WP_Error
    {
        if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) || self::secret($url)) { return self::error('url'); }
        $u = wp_parse_url($url); $h = wp_parse_url(home_url('/'));
        $port = static fn(array $x): int => $x['port'] ?? (($x['scheme'] ?? '') === 'https' ? 443 : 80);
        if (!is_array($u) || !is_array($h) || isset($u['user'], $u['pass']) || isset($u['user']) || isset($u['fragment'])
            || !in_array($u['scheme'] ?? '', array('http', 'https'), true) || $u['scheme'] !== $h['scheme']
            || strtolower($u['host'] ?? '') !== strtolower($h['host'] ?? '') || $port($u) !== $port($h)
            || ($require_indexable && !(bool)get_option('blog_public'))) { return self::error('url', 403); }
        $path = rawurldecode($u['path'] ?? '/'); $base = trailingslashit($h['path'] ?? '/');
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $path) || array_intersect(explode('/', $path), array('.', '..'))
            || !str_starts_with($path, $base) || preg_match('~/(?:wp-admin|wp-login\.php|wp-json)(?:/|$)~i', $path)) { return self::error('url', 403); }
        $id = url_to_postid($url);
        if ($id === 0 && $path === $base && function_exists('wc_get_product')
            && preg_match('/\Aproduct=([a-zA-Z0-9_%.-]+)\z/D', $u['query'] ?? '', $product_query) === 1) {
            // With plain permalinks WooCommerce uses its product query variable, which url_to_postid() does not resolve.
            $product = get_page_by_path(rawurldecode($product_query[1]), OBJECT, array('product'));
            $id = $product instanceof WP_Post ? $product->ID : 0;
        }
        if ($url === home_url('/')) {
            $front = get_option('show_on_front') === 'page' ? (int)get_option('page_on_front') : 0;
            if ($front > 0) { $id = $front; } else { return array('url' => $url, 'object' => 'home', 'id' => 0); }
        }
        if ($id > 0) {
            $p = get_post($id);
            if (!$p || $p->post_status !== 'publish' || $p->post_password !== '' || !is_post_type_viewable($p->post_type)
                || ($url !== home_url('/') && get_permalink($p) !== $url)) { return self::error('url', 403); }
            return array('url' => $url, 'object' => 'post', 'id' => $id);
        }
        // Registry is a locator only; current native taxonomy visibility is rechecked.
        $entry = class_exists('Runevel_Registry') ? Runevel_Registry::find($url) : null;
        $id = (int)($entry['object_id'] ?? 0);
        if ($id > 0 && !isset($u['query'])) {
            $term = get_term($id); $taxonomy = $term && !is_wp_error($term) ? get_taxonomy($term->taxonomy) : null;
            if ($taxonomy && $taxonomy->public && get_term_link($term) === $url) {
                return array('url' => $url, 'object' => 'term', 'id' => $id);
            }
        }
        return self::error('url', 403);
    }
    /** Anonymous GET, strictly one current own-site object and a bounded response. */
    public static function observe(int $blog, string $url): array|WP_Error
    {
        if (!self::scope($blog)) { return self::error('blog_id', 403); }
        return self::public_observation($url);
    }
    /** Only for public reading or rechecking the already selected export; no authenticated data. */
    public static function public_observation(string $url, ?float $deadline = null): array|WP_Error
    {
        $blog = get_current_blog_id();
        $deadline ??= microtime(true) + 15;
        if ($deadline <= microtime(true)) { return self::error('http_limit', 503); }
        $target = self::public_url($url); if (is_wp_error($target)) { return $target; }
        if (!self::html_parser_available()) { return self::error('php_dom', 503); }
        $r = wp_remote_get($url, array('timeout' => min(8, $deadline - microtime(true)), 'redirection' => 0, 'cookies' => array(),
            'limit_response_size' => self::MAX_BYTES + 1, 'sslverify' => true, 'headers' => array('Cache-Control' => 'no-cache'),
            'user-agent' => 'Runevel public observation'));
        if (is_wp_error($r)) { return self::error('http', 503); }
        $body = wp_remote_retrieve_body($r); $type = wp_remote_retrieve_header($r, 'content-type');
        $status = (int)wp_remote_retrieve_response_code($r);
        if ($status !== 200 || !is_string($body) || strlen($body) > self::MAX_BYTES || !is_string($type)
            || !preg_match('~^text/html(?:;|$)~i', $type) || is_wp_error(self::public_url($url))) { return self::error('http', 503); }
        $observed = self::html($body, $url, wp_remote_retrieve_header($r, 'x-robots-tag'));
        if (is_wp_error($observed)) { return $observed; }
        $h = wp_parse_url(home_url('/'));
        $robots_url = $h['scheme'] . '://' . $h['host'] . (isset($h['port']) ? ':' . $h['port'] : '') . '/robots.txt';
        if ($deadline <= microtime(true)) { return self::error('http_limit', 503); }
        $rr = wp_remote_get($robots_url, array('timeout' => min(5, $deadline - microtime(true)), 'redirection' => 0, 'cookies' => array(),
            'limit_response_size' => 65537, 'sslverify' => true, 'user-agent' => 'Runevel public observation'));
        $rt = is_wp_error($rr) ? '' : wp_remote_retrieve_body($rr);
        $rs = is_wp_error($rr) ? null : (int)wp_remote_retrieve_response_code($rr);
        $observed['robots_txt'] = array('url' => $robots_url, 'http_status' => $rs,
            'text' => $rs === 200 && is_string($rt) && strlen($rt) <= 65536 && preg_match('//u', $rt) && !self::secret($rt) ? $rt : null,
            'access_interpretation' => null);
        return $observed + array('schema' => 'navira.ai-access.v1', 'blog_id' => $blog, 'site' => home_url('/'),
            'url' => $url, 'object' => $target['object'], 'object_id' => $target['id'], 'observed_at' => gmdate('c'),
            'http_status' => $status, 'body_sha256' => hash('sha256', $body), 'source' => 'anonymous_current_http',
            'indexing_confirmed' => null, 'ai_appearance_confirmed' => null, 'mention_frequency' => null);
    }
    private static function html_parser_available(): bool
    {
        return class_exists('DOMDocument', false) && class_exists('DOMXPath', false);
    }

    /** Parse observed markup without executing scripts or calling any referenced URL. */
    public static function html(string $body, string $url, $header): array|WP_Error
    {
        if (strlen($body) > self::MAX_BYTES || !preg_match('//u', $body) || self::secret($body)) { return self::error('content'); }
        if (!self::html_parser_available()) { return self::error('php_dom', 503); }
        $doc = new DOMDocument(); $old = libxml_use_internal_errors(true);
        try { $ok = $doc->loadHTML('<?xml encoding="UTF-8">' . $body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING); }
        finally { libxml_clear_errors(); libxml_use_internal_errors($old); }
        if (!$ok || $doc->getElementsByTagName('*')->length > 20000) { return self::error('content'); }
        $xp = new DOMXPath($doc); $canon = array(); $robots = array(); $authors = array(); $sources = array(); $schemas = array();
        foreach ($xp->query('//link[@href]') as $n) {
            if (in_array('canonical', preg_split('/\s+/', strtolower($n->getAttribute('rel'))), true)) { $canon[] = $n->getAttribute('href'); }
        }
        foreach ($xp->query('//meta[@name]') as $n) {
            $name = strtolower($n->getAttribute('name'));
            if (in_array($name, array('robots', 'googlebot'), true)) { $robots[] = array('agent' => $name, 'value' => $n->getAttribute('content')); }
            if ($name === 'author') { $authors[] = array('origin' => 'meta', 'value' => $n->getAttribute('content')); }
        }
        if (is_string($header) && $header !== '') { $robots[] = array('agent' => 'x-robots-tag', 'value' => $header); }
        elseif (is_array($header)) { foreach ($header as $v) { if (is_string($v)) { $robots[] = array('agent' => 'x-robots-tag', 'value' => $v); } } }
        foreach ($xp->query('//script[@type="application/ld+json"]') as $i => $n) {
            $value = null; $valid = false;
            try {
                // One wrapper level preserves the former depth 32 for every JSON root type.
                $wrapped = Runevel_Strict_Json::decode_object('{"value":' . $n->textContent . '}', 33);
                if (array_keys(get_object_vars($wrapped)) === array('value')) { $value = $wrapped->value; $valid = true; }
            } catch (Throwable $e) { /* An invalid script does not invalidate the other observed HTML facts. */ }
            if ($valid && self::secret_value($value)) { return self::error('content'); }
            $schemas[] = array('locator' => 'script:ld+json:' . $i, 'valid_json' => $valid,
                'value' => $value, 'raw_sha256' => hash('sha256', $n->textContent));
        }
        $main = $xp->query('//main')->item(0) ?: $xp->query('//body')->item(0);
        $contents = $main ? $xp->query('.//*[contains(concat(" ",normalize-space(@class)," ")," wp-block-post-content ") or contains(concat(" ",normalize-space(@class)," ")," entry-content ")]', $main) : null;
        $scope = $contents && $contents->length === 1 ? $contents->item(0) : $main;
        $text_scope = $scope !== $main ? 'native_post_content_container' : 'main_region_not_isolated';
        $text = ''; $page_titles = array();
        if ($main) { foreach ($xp->query('.//h1', $main) as $n) { $page_titles[] = trim($n->textContent); } }
        $head_title = trim($xp->query('//head/title')->item(0)?->textContent ?? '');
        $visit = function (DOMNode $n) use (&$visit, &$text, &$authors, &$sources): void {
            if ($n instanceof DOMText) { $text .= $n->nodeValue . ' '; return; }
            if (!$n instanceof DOMElement) { return; }
            $tag = strtolower($n->tagName); $style = strtolower(preg_replace('/\s+/', '', $n->getAttribute('style')));
            if (in_array($tag, array('script','style','template','noscript','nav','aside','footer'), true) || $n->hasAttribute('hidden')
                || strtolower($n->getAttribute('aria-hidden')) === 'true' || preg_match('/(?:display:none|visibility:hidden)/', $style)) { return; }
            $rel = preg_split('/\s+/', strtolower($n->getAttribute('rel')));
            if (in_array('author', $rel, true)) { $authors[] = array('origin' => 'rel=author', 'value' => trim($n->textContent)); }
            if ($tag === 'a' && $n->getAttribute('href') !== '') { $sources[] = array('url' => $n->getAttribute('href'), 'text' => trim($n->textContent)); }
            foreach ($n->childNodes as $c) { $visit($c); }
        };
        if ($scope) { $visit($scope); } $text = trim(preg_replace('/\s+/u', ' ', $text));
        if (strlen($text) > 262144 || count($sources) > 1000) { return self::error('content'); }
        $claims = array(); $comparison_text = implode(' ', array_merge(array($head_title), $page_titles, array($text)));
        $scan = function ($v, string $path) use (&$scan, &$claims, $comparison_text): void {
            if (!is_array($v) && !$v instanceof stdClass) { return; }
            foreach ($v as $k => $value) {
                $p = $path . '/' . $k;
                if (in_array($k, array('headline','name','description','articleBody'), true) && is_string($value) && trim($value) !== '') {
                    $plain = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags($value)));
                    $claims[] = array('locator' => $p, 'value' => $plain, 'present_in_observed_text' => str_contains($comparison_text, $plain));
                }
                if (is_array($value) || $value instanceof stdClass) { $scan($value, $p); }
            }
        };
        foreach ($schemas as $s) { $scan($s['value'], $s['locator']); }
        $facts = array('main_text' => $text, 'main_text_present' => $text !== '', 'main_text_scope' => $text_scope,
            'main_text_isolation_confirmed' => $text_scope === 'native_post_content_container',
            'page_titles' => $page_titles, 'head_title' => $head_title, 'canonical' => $canon,
            'canonical_matches_requested_url' => count($canon) === 1 ? $canon[0] === $url : null,
            'robots_snippet' => $robots, 'json_ld' => $schemas, 'schema_text_comparisons' => $claims,
            'authorship' => $authors, 'source_links' => $sources,
            'visibility_basis' => 'DOM_attributes_inline_style_only', 'computed_visibility_confirmed' => false,
            'robots_txt_access_confirmed' => null);
        return self::secret_value($facts) ? self::error('content') : $facts;
    }
    private static function text_value($value, int $max = self::MAX_BYTES): bool
    {
        return is_string($value) && strlen($value) <= $max && preg_match('//u', $value) === 1 && !self::secret($value);
    }
    private static function hash_value($value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }
    private static function time_value($value): bool
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $value)) { return false; }
        try { $date = new DateTimeImmutable($value); } catch (Throwable $e) { return false; }
        $errors = DateTimeImmutable::getLastErrors();
        return ($errors === false || (!$errors['warning_count'] && !$errors['error_count'])) && $date->getTimestamp() <= time() + 300;
    }
    /** Stored observations remain historical; this checks URL identity without a new HTTP observation. */
    private static function stored_url($value): bool
    {
        if (!is_string($value) || $value === '' || strlen($value) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $value) || self::secret($value)) { return false; }
        $url = wp_parse_url($value); $home = wp_parse_url(home_url('/'));
        $port = static fn(array $part): int => $part['port'] ?? (($part['scheme'] ?? '') === 'https' ? 443 : 80);
        return is_array($url) && is_array($home) && !isset($url['user']) && !isset($url['pass']) && !isset($url['fragment'])
            && in_array($url['scheme'] ?? '', array('http', 'https'), true) && $url['scheme'] === $home['scheme']
            && strtolower($url['host'] ?? '') === strtolower($home['host'] ?? '') && $port($url) === $port($home)
            && str_starts_with($url['path'] ?? '/', trailingslashit($home['path'] ?? '/'));
    }

    /** Test evidence within the supplied answer, without contacting the answer service. */
    public static function citation_context(array $record): bool
    {
        foreach (array('mode', 'region', 'mention_term') as $key) {
            $value = $record[$key] ?? null;
            if (!self::plain($value, 191) || trim($value) !== $value || preg_match('/[\r\n\t]/', $value)) {
                return false;
            }
        }
        if (!self::plain($record['locale'] ?? null, 191)
            || is_wp_error(Runevel_Languages_Model::locale($record['locale']))
            || !is_string($record['outcome'] ?? null) || !isset(self::CITATION_OUTCOMES[$record['outcome']])
            || !is_string($record['answer'] ?? null) || !array_key_exists('citation_url', $record)) {
            return false;
        }
        preg_match_all('~https?://[^\s<>"\'\[\]{}]+~iu', $record['answer'], $found);
        $urls = array_unique(array_merge($found[0], array_map(static fn(string $url): string => rtrim($url, '.,;!?)'), $found[0])));
        if ($record['outcome'] === 'linked') {
            return self::stored_url($record['citation_url']) && in_array($record['citation_url'], $urls, true);
        }
        if ($record['citation_url'] !== null
            || array_filter($urls, static fn(string $url): bool => self::stored_url(explode('#', $url, 2)[0]))) {
            return false;
        }
        $term = preg_quote($record['mention_term'], '~');
        $domain = str_contains($record['mention_term'], '.') ? '|\.[\p{L}\p{N}]' : '';
        $matches = preg_match('~(?<![\p{L}\p{N}\p{M}_])' . $term . '(?![\p{L}\p{N}\p{M}_]' . $domain . ')~iu', $record['answer']);
        return $matches === ($record['outcome'] === 'mentioned' ? 1 : 0);
    }
    private static function null_fields(array $value, array $keys): bool
    {
        foreach ($keys as $key) { if (!array_key_exists($key, $value) || $value[$key] !== null) { return false; } }
        return true;
    }
    /** Validate the producer's DTO before any typed UI consumer receives it. */
    private static function stored_record(stdClass $object, string $kind): array
    {
        $value = get_object_vars($object);
        if (($value['blog_id'] ?? null) !== get_current_blog_id() || ($value['site'] ?? null) !== home_url('/')) { throw new RuntimeException('ai_scope'); }
        if (self::secret_value($object) || !self::time_value($value['observed_at'] ?? null)
            || !self::null_fields($value, array('mention_frequency'))) { throw new RuntimeException('ai_record'); }
        if ($kind === self::CITATION_KIND) {
            $schema = $value['schema'] ?? null;
            if (!in_array($schema, array('navira.ai-citation.v1', 'navira.ai-citation.v2'), true)
                || ($schema === 'navira.ai-citation.v2' && !self::citation_context($value))
                || ($value['provenance'] ?? null) !== 'owner_supplied_response_not_provider_authenticated'
                || !self::hash_value($value['input_sha256'] ?? null)) { throw new RuntimeException('ai_record'); }
            foreach (array('source_service', 'model', 'prompt', 'answer', 'method') as $key) {
                if (!self::plain($value[$key] ?? null, $key === 'answer' ? 65536 : ($key === 'prompt' ? 8192 : 2048))) { throw new RuntimeException('ai_record'); }
            }
            if (preg_match('/(?:gsc|search\s*console|webmaster|aggregate|heuristic)/i', $value['source_service'] . ' ' . $value['method'])
                || !self::hash_value($value['source_response_sha256'] ?? null)
                || !hash_equals($value['source_response_sha256'], hash('sha256', $value['answer']))
                || !array_key_exists('citation_url', $value)
                || ($value['citation_url'] !== null && (!self::stored_url($value['citation_url']) || !str_contains($value['answer'], $value['citation_url'])))
                || ($value['citation_present_in_supplied_response'] ?? null) !== ($value['citation_url'] !== null)) { throw new RuntimeException('ai_record'); }
            return $value;
        }
        if (($value['schema'] ?? null) !== 'navira.ai-access.v1' || ($value['source'] ?? null) !== 'anonymous_current_http'
            || !self::stored_url($value['url'] ?? null) || !is_int($value['object_id'] ?? null)
            || !in_array($value['object'] ?? null, array('home', 'post', 'term'), true)
            || ($value['object'] === 'home' ? $value['object_id'] !== 0 : $value['object_id'] < 1)
            || ($value['http_status'] ?? null) !== 200 || !self::hash_value($value['body_sha256'] ?? null)
            || !self::null_fields($value, array('indexing_confirmed', 'ai_appearance_confirmed', 'robots_txt_access_confirmed'))
            || ($value['computed_visibility_confirmed'] ?? null) !== false
            || ($value['visibility_basis'] ?? null) !== 'DOM_attributes_inline_style_only'
            || !self::text_value($value['main_text'] ?? null, 262144) || !self::text_value($value['head_title'] ?? null)
            || ($value['main_text_present'] ?? null) !== ($value['main_text'] !== '')
            || !in_array($value['main_text_scope'] ?? null, array('native_post_content_container', 'main_region_not_isolated'), true)
            || ($value['main_text_isolation_confirmed'] ?? null) !== ($value['main_text_scope'] === 'native_post_content_container')) { throw new RuntimeException('ai_record'); }
        foreach (array('page_titles', 'canonical', 'robots_snippet', 'json_ld', 'schema_text_comparisons', 'authorship', 'source_links') as $key) {
            if (!isset($value[$key]) || !is_array($value[$key]) || !array_is_list($value[$key])) { throw new RuntimeException('ai_record'); }
        }
        foreach (array('page_titles', 'canonical') as $key) {
            foreach ($value[$key] as $part) { if (!self::text_value($part)) { throw new RuntimeException('ai_record'); } }
        }
        $canonical_match = count($value['canonical']) === 1 ? $value['canonical'][0] === $value['url'] : null;
        if (!array_key_exists('canonical_matches_requested_url', $value) || $value['canonical_matches_requested_url'] !== $canonical_match
            || count($value['source_links']) > 1000) { throw new RuntimeException('ai_record'); }
        foreach (array('robots_snippet' => array('agent', 'value'), 'authorship' => array('origin', 'value'),
            'source_links' => array('url', 'text'), 'schema_text_comparisons' => array('locator', 'value')) as $key => $fields) {
            foreach ($value[$key] as &$part) {
                if (!$part instanceof stdClass) { throw new RuntimeException('ai_record'); }
                $part = get_object_vars($part);
                foreach ($fields as $field) { if (!self::text_value($part[$field] ?? null)) { throw new RuntimeException('ai_record'); } }
                if ($key === 'schema_text_comparisons' && !is_bool($part['present_in_observed_text'] ?? null)) { throw new RuntimeException('ai_record'); }
            }
            unset($part);
        }
        foreach ($value['json_ld'] as &$part) {
            if (!$part instanceof stdClass) { throw new RuntimeException('ai_record'); }
            $part = get_object_vars($part);
            if (!self::text_value($part['locator'] ?? null) || !is_bool($part['valid_json'] ?? null)
                || !self::hash_value($part['raw_sha256'] ?? null) || !array_key_exists('value', $part)
                || (!$part['valid_json'] && $part['value'] !== null)) { throw new RuntimeException('ai_record'); }
            // The embedded JSON value retains its object/list/scalar identity.
        }
        unset($part);
        if (!($value['robots_txt'] ?? null) instanceof stdClass) { throw new RuntimeException('ai_record'); }
        $robots = get_object_vars($value['robots_txt']);
        $home = wp_parse_url(home_url('/'));
        $robots_url = $home['scheme'] . '://' . $home['host'] . (isset($home['port']) ? ':' . $home['port'] : '') . '/robots.txt';
        if (($robots['url'] ?? null) !== $robots_url || !self::null_fields($robots, array('access_interpretation'))
            || !array_key_exists('http_status', $robots) || !array_key_exists('text', $robots)
            || ($robots['http_status'] !== null && (!is_int($robots['http_status']) || $robots['http_status'] < 0 || $robots['http_status'] > 599))
            || ($robots['text'] !== null && ($robots['http_status'] !== 200 || !self::text_value($robots['text'], 65536)))) { throw new RuntimeException('ai_record'); }
        $value['robots_txt'] = $robots;
        return $value;
    }
    public static function rows(string $kind): array
    {
        if (!self::scope(get_current_blog_id()) || !in_array($kind, array(self::KIND, self::CITATION_KIND), true)) { throw new RuntimeException('ai_scope'); }
        global $wpdb; $t = Runevel_Storage::table_names()['index_observations'];
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded current owned observations/export state are validated as raw schema-scoped data with explicit database errors; this read does not map to WordPress post APIs or an independent stale cache. */ $rows = $wpdb->get_results($wpdb->prepare("SELECT payload FROM %i WHERE kind=%s AND status='observed' ORDER BY id DESC LIMIT 100", $t, $kind), ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error !== '') { throw new RuntimeException('ai_read'); }
        $out = array(); foreach ($rows as $row) {
            // HTML JSON has depth 32; the observation adds its own record/list wrappers.
            $v = Runevel_Strict_Json::decode_object($row['payload'], 64);
            $out[] = self::stored_record($v, $kind);
        } return $out;
    }
    public static function export_state(): array
    {
        global $wpdb;
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded current owned observations/export state are validated as raw schema-scoped data with explicit database errors; this read does not map to WordPress post APIs or an independent stale cache. */ $raw = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, Runevel_Client_Options::name(self::OPTION)));
        if ($wpdb->last_error !== '') { throw new RuntimeException('ai_export_read'); }
        $v = $raw === null ? null : maybe_unserialize($raw);
        if ($v === null) { return array('schema' => 'navira.llms-public.v1', 'blog_id' => get_current_blog_id(), 'site' => home_url('/'), 'version' => 0, 'enabled' => false, 'urls' => array()); }
        if (!is_array($v) || ($v['schema'] ?? '') !== 'navira.llms-public.v1' || ($v['blog_id'] ?? 0) !== get_current_blog_id()
            || ($v['site'] ?? '') !== home_url('/') || !is_int($v['version'] ?? null) || !is_bool($v['enabled'] ?? null)
            || !is_array($v['urls'] ?? null) || !array_is_list($v['urls']) || count($v['urls']) > 100) { throw new RuntimeException('ai_export_scope'); }
        return $v;
    }
}
