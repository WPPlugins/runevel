<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Shared, scoped read surface. Source files are never returned by this reader. */
final class Runevel_External_Read
{
    public const KIND = 'external_data';
    public const INPUT_KIND = 'external_input';
    public const MAX_BYTES = 1048576;
    public const BING_BACKLINKS_PRESET = 'bing_backlinks';
    public const BING_BACKLINKS_METHOD = 'bing_backlinks_csv';
    public const BING_BACKLINKS_SERVICE = 'Bing Webmaster Tools';
    public const FAMILIES = array('positions','volumes','backlinks','content_gaps','ai_citations','performance','rendered_html','har','css_extracts', Runevel_Wordstat_File::FAMILY);
    public const PRESET_VERSION = 'known-columns-2026-10-04.v1';
    public const SCHEMAS = array(
        'positions'=>array('source_service','observed_at','engine','region','device','locale','query','url','position','method'),
        'volumes'=>array('source_service','period_start','period_end','engine','region','query','volume','method'),
        'backlinks'=>array('source_service','observed_at','source_url','target_url','anchor','rel','status'),
        'content_gaps'=>array('source_service','observed_at','query','own_url','reference_url','metric','value','unit','method'),
        'ai_citations'=>Runevel_AI_Read::CITATION_COLUMNS,
        'performance'=>array('source_service','observed_at','url','device','method','period_start','period_end','metric','value','unit'),
        Runevel_Wordstat_File::FAMILY => Runevel_Wordstat_File::DATA,
    );
    public static function scope(int $blog): bool { return Runevel_AI_Read::scope($blog); }
    public static function error(string $field, int $status = 422, string $message = 'seo.error.validation'): WP_Error
    {
        return new WP_Error('navira_external_' . $field, Runevel_Copy::text($message), array('field'=>$field,'status'=>$status,'message_key'=>$message));
    }
    private static function map($value, bool $empty = false): array
    {
        if ($value instanceof stdClass) { return get_object_vars($value); }
        if ($empty && $value === array()) { return array(); }
        throw new RuntimeException('row_shape');
    }
    private static function text($value, int $max = self::MAX_BYTES, bool $empty = true): bool
    {
        return is_string($value) && strlen($value) <= $max && ($empty || trim($value) !== '') && preg_match('//u', $value) === 1
            && !preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value);
    }
    private static function hash_value($value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }
    private static function safe_value($value): void
    {
        if (is_string($value)) {
            if (!self::text($value) || Runevel_AI_Read::secret(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'))) { throw new RuntimeException('row_content'); }
        } elseif (is_array($value) || $value instanceof stdClass) {
            foreach ($value as $key => $part) {
                if (is_string($key) && preg_match('/^(?:authorization|cookie|set-cookie|password|api[_-]?key|access[_-]?token|refresh[_-]?token|secret)$/iD', $key)
                    && $part !== null && $part !== '' && $part !== array()) { throw new RuntimeException('row_content'); }
                self::safe_value($part);
            }
        }
    }
    private static function timestamp($value): bool
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $value)) { return false; }
        try { $date = new DateTimeImmutable($value); } catch (Throwable $e) { return false; }
        $errors = DateTimeImmutable::getLastErrors();
        return ($errors === false || (!$errors['warning_count'] && !$errors['error_count'])) && $date->getTimestamp() <= time() + 300;
    }
    private static function period(array $value, bool $nullable = false): void
    {
        if (!array_key_exists('period_start', $value) || !array_key_exists('period_end', $value)) { throw new RuntimeException('row_period'); }
        if ($nullable && $value['period_start'] === null && $value['period_end'] === null) { return; }
        foreach (array('period_start', 'period_end') as $key) {
            if (!is_string($value[$key]) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value[$key], $parts)
                || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) { throw new RuntimeException('row_period'); }
        }
        if ($value['period_start'] > $value['period_end']) { throw new RuntimeException('row_period'); }
    }
    public static function value_origin(string $format, bool $official_api): string
    {
        if ($official_api) { return 'official_api_response'; }
        return $format === Runevel_Wordstat_File::PASTE_FORMAT ? 'owner_pasted_table' : 'owner_supplied_file';
    }

    /** The observation DTO is shared with Community; private source bytes are not exposed. */
    public static function decode_record(string $raw): array
    {
        $object = Runevel_Strict_Json::decode_object($raw);
        self::safe_value($object); $v = self::map($object);
        if (count($v) !== 8 || array_diff(array('schema','blog_id','site','family','data','metric','unmapped','provenance'), array_keys($v))
            || $v['schema'] !== 'navira.external-record.v1' || $v['blog_id'] !== get_current_blog_id() || $v['site'] !== home_url('/')
            || !in_array($v['family'], self::FAMILIES, true)) { throw new RuntimeException('row_scope'); }
        $d = self::map($v['data']); $m = self::map($v['metric'], true); $p = self::map($v['provenance']);
        $unmapped = self::map($v['unmapped'], true);
        $official_api = $v['family'] === Runevel_Wordstat_File::FAMILY
            && ($p['preset'] ?? null) === Runevel_Wordstat_File::API_PRESET;
        foreach (array_keys($unmapped) as $key) { if (!is_string($key)) { throw new RuntimeException('row_shape'); } }
        if ($official_api && (array_diff(array_keys($unmapped), array('share'))
            || (array_key_exists('share', $unmapped) && !Runevel_Wordstat_File::valid_share($unmapped['share'])))) {
            throw new RuntimeException('row_data');
        }
        if (count($p) !== 10 || array_diff(array('value_origin','provider_authenticated','source_input_sha256','input_format','preset','preset_version','actual_header','header_sha256','column_mapping','declared_context'), array_keys($p))
            || !is_string($p['input_format'] ?? null)
            || ($p['value_origin'] ?? null) !== self::value_origin($p['input_format'], $official_api)
            || ($p['provider_authenticated'] ?? null) !== $official_api
            || !self::hash_value($p['source_input_sha256'] ?? null) || !self::hash_value($p['header_sha256'] ?? null)
            || !self::text($p['preset'] ?? null, 191, false) || ($p['preset_version'] ?? null) !== self::PRESET_VERSION
            || !is_array($p['actual_header'] ?? null) || !array_is_list($p['actual_header']) || count($p['actual_header']) > 80) { throw new RuntimeException('row_provenance'); }
        foreach ($p['actual_header'] as $column) { if (!self::text($column, self::MAX_BYTES, false)) { throw new RuntimeException('row_provenance'); } }
        if (count(array_unique($p['actual_header'], SORT_STRING)) !== count($p['actual_header'])
            || !hash_equals($p['header_sha256'], hash('sha256', wp_json_encode($p['actual_header'])))) { throw new RuntimeException('row_provenance'); }
        $p['column_mapping'] = self::map($p['column_mapping'] ?? null, true);
        $p['declared_context'] = self::map($p['declared_context'] ?? null);
        $c = $p['declared_context'];
        $wordstat = $v['family'] === Runevel_Wordstat_File::FAMILY;
        $allowed_context = $wordstat ? Runevel_Wordstat_File::CONTEXT
            : array('preset','source_service','method','engine','region','device','locale','observed_at','period_start','period_end','url','selectors','column_bindings');
        if (($c['preset'] ?? null) !== $p['preset'] || array_diff(array_keys($c), $allowed_context)) { throw new RuntimeException('row_provenance'); }
        foreach ($c as $key => $part) {
            if ($key === 'selectors') {
                if (!is_array($part) || !array_is_list($part) || count($part) > 20) { throw new RuntimeException('row_provenance'); }
                foreach ($part as $selector) { if (!self::text($selector, 256, false)) { throw new RuntimeException('row_provenance'); } }
            } elseif ($key === 'column_bindings') {
                $p['declared_context'][$key] = self::map($part, true);
                foreach ($p['declared_context'][$key] as $target => $column) {
                    if (!is_string($target) || !self::text($column, self::MAX_BYTES, false)) { throw new RuntimeException('row_provenance'); }
                }
            } elseif (!self::text($part)) { throw new RuntimeException('row_provenance'); }
        }
        $c = $p['declared_context'];
        $family = $v['family']; $expected = array();
        if (isset(self::SCHEMAS[$family])) {
            $columns = self::SCHEMAS[$family];
            if ($family === 'ai_citations' && array_key_exists('outcome', $d)) {
                $columns = array_merge($columns, Runevel_AI_Read::CITATION_CONTEXT);
                if (!Runevel_AI_Read::citation_context($d)) { throw new RuntimeException('row_data'); }
            }
            if (count($d) !== count($columns) || array_diff($columns, array_keys($d)) || (!$wordstat && !in_array($p['input_format'], array('json','csv_comma','csv_semicolon'), true))) { throw new RuntimeException('row_data'); }
            foreach ($d as $key => $part) {
                if (in_array($key, array('position','volume','value'), true)) {
                    $integer = $key === 'volume' || ($key === 'position' && ($d['method'] ?? '') !== 'gsc_average_position');
                    if ($part !== null && (($integer ? !is_int($part) : (!is_int($part) && !is_float($part))) || $part < ($key === 'position' ? 1 : 0))) { throw new RuntimeException('row_data'); }
                } elseif (($key === 'citation_url' || ($family === 'performance' && in_array($key, array('period_start','period_end'), true))) && $part === null) { continue; }
                elseif (!self::text($part, $key === 'answer' ? 65536 : ($key === 'prompt' ? 8192 : 16384), in_array($key, array('anchor','rel'), true))) { throw new RuntimeException('row_data'); }
            }
            if (isset($d['observed_at']) && !self::timestamp($d['observed_at'])) { throw new RuntimeException('row_data'); }
            foreach (array('engine','region','device','locale') as $key) { if (isset($c[$key]) && $c[$key] !== '') { $expected[$key] = $c[$key]; } }
            if ($family === 'positions') {
                $average = $d['method'] === 'gsc_average_position';
                $expected['metric_type'] = $average ? 'average_position' : 'exact_position'; $expected['unit'] = $average ? 'average_position' : 'rank';
                if ($average) { self::period($c); $expected['period_start'] = $c['period_start']; $expected['period_end'] = $c['period_end']; }
            } elseif ($wordstat) {
                $expected = Runevel_Wordstat_File::metric($d, $c);
                $formats = $official_api ? array('json') : array('csv_comma','csv_semicolon');
                if ($p['input_format'] === Runevel_Wordstat_File::PASTE_FORMAT
                    && Runevel_Wordstat_File::valid_paste_context($c)) {
                    $header = Runevel_Wordstat_File::paste_header($c['method']);
                    $extra = array_slice($header, count($c['column_bindings']));
                    if ($p['actual_header'] === $header && array_keys($unmapped) === $extra) {
                        $formats[] = Runevel_Wordstat_File::PASTE_FORMAT;
                    }
                }
                if ($expected === null || !in_array($p['input_format'], $formats, true)) {
                    throw new RuntimeException('row_provenance');
                }
                $bindings = array_flip($c['column_bindings']);
                $actual = $p['column_mapping'];
                ksort($bindings);
                ksort($actual);
                if ($bindings !== $actual) { throw new RuntimeException('row_provenance'); }
            } elseif ($family === 'volumes') { self::period($d); $expected['metric_type'] = 'search_volume'; }
            elseif ($family === 'backlinks') {
                if (!self::text($c['method'] ?? null, 191, false)) { throw new RuntimeException('row_data'); } $expected['method'] = $c['method'];
                if ($p['preset'] === self::BING_BACKLINKS_PRESET && ($p['input_format'] !== 'csv_comma'
                    || $c['method'] !== self::BING_BACKLINKS_METHOD || ($c['source_service'] ?? '') !== self::BING_BACKLINKS_SERVICE
                    || $d['source_service'] !== self::BING_BACKLINKS_SERVICE || $d['rel'] !== '' || $d['status'] !== 'unknown')) {
                    throw new RuntimeException('row_provenance');
                }
            } elseif ($family === 'content_gaps') {
                foreach (array('engine','region','device','locale') as $key) { if (!self::text($c[$key] ?? null, 191, false)) { throw new RuntimeException('row_data'); } $expected[$key] = $c[$key]; }
            } elseif ($family === 'ai_citations') {
                if ($d['citation_url'] !== null && !str_contains($d['answer'], $d['citation_url'])) { throw new RuntimeException('row_data'); }
                $expected += array('response_sha256'=>hash('sha256', $d['answer']), 'citation_present_in_supplied_response'=>$d['citation_url'] !== null,
                    'provenance'=>'owner_supplied_response_not_provider_authenticated', 'mention_frequency'=>null);
            } elseif ($family === 'performance') {
                if ($d['method'] === 'crux_field_28d') {
                    self::period($d); if ((int)(new DateTimeImmutable($d['period_start']))->diff(new DateTimeImmutable($d['period_end']))->format('%a') !== 27) { throw new RuntimeException('row_period'); }
                    $expected['metric_origin'] = 'field_28d';
                } elseif (in_array($d['method'], array('lighthouse_lab','pagespeed_lighthouse_lab'), true)) {
                    self::period($d, true);
                    if ($d['period_start'] !== null && ($d['period_start'] !== $d['period_end'] || $d['period_start'] !== substr($d['observed_at'], 0, 10))) { throw new RuntimeException('row_period'); }
                    $expected['metric_origin'] = 'lab_single_run';
                } else { throw new RuntimeException('row_data'); }
            }
            foreach ($p['column_mapping'] as $column => $target) {
                if (!is_string($column) || !is_string($target) || !in_array($target, $columns, true)
                    || (!in_array($column, $p['actual_header'], true) && $column !== 'context:' . $target)) { throw new RuntimeException('row_provenance'); }
            }
        } else {
            $formats = array('rendered_html'=>'html','har'=>'har','css_extracts'=>'css_json');
            $methods = array('rendered_html'=>'ready_rendered_html','har'=>'ready_har','css_extracts'=>'ready_css_extracts');
            if (($p['input_format'] ?? null) !== $formats[$family] || ($d['method'] ?? null) !== $methods[$family]
                || !self::timestamp($d['observed_at'] ?? null) || !self::text($d['source_service'] ?? null, 2048, false)
                || !self::text($d['url'] ?? null, 2048, false)) { throw new RuntimeException('row_data'); }
            $list = $family === 'har' ? 'entries' : 'extractions';
            if (count($d) !== 5 || array_diff(array('url','observed_at','source_service','method',$list), array_keys($d)) || !is_array($d[$list] ?? null) || !array_is_list($d[$list]) || count($d[$list]) > 100) { throw new RuntimeException('row_data'); }
            foreach ($d[$list] as &$part) {
                $part = self::map($part);
                if ($family === 'har') {
                    if (!self::text($part['url'] ?? null, 2048, false) || !self::timestamp($part['observed_at'] ?? null)
                        || !is_int($part['http_status'] ?? null) || $part['http_status'] < 100 || $part['http_status'] > 599
                        || (!is_int($part['duration_ms'] ?? null) && !is_float($part['duration_ms'] ?? null)) || $part['duration_ms'] < 0
                        || !self::text($part['mime_type'] ?? null)) { throw new RuntimeException('row_data'); }
                } else {
                    if (!self::text($part['selector'] ?? null, 256, false) || !array_key_exists('text', $part)) { throw new RuntimeException('row_data'); }
                    if ($family === 'css_extracts') { if (!self::text($part['text'], 65536)) { throw new RuntimeException('row_data'); } }
                    else {
                        if (!is_array($part['text']) || !array_is_list($part['text']) || count($part['text']) > 100) { throw new RuntimeException('row_data'); }
                        foreach ($part['text'] as $text) { if (!self::text($text)) { throw new RuntimeException('row_data'); } }
                    }
                }
            }
            unset($part); $expected = array('value_origin'=>'supplied_ready_file','browser_execution_verified'=>false);
        }
        ksort($expected, SORT_STRING); $metric_ordered = $m; ksort($metric_ordered, SORT_STRING);
        if ($expected !== $metric_ordered) { throw new RuntimeException('row_metric'); }
        $v['data'] = $d; $v['metric'] = $m; $v['unmapped'] = $unmapped; $v['provenance'] = $p;
        return $v;
    }
    public static function rows(int $limit = 100, int $offset = 0): array
    {
        if (!self::scope(get_current_blog_id()) || $limit < 1 || $limit > 100 || $offset < 0 || $offset > 100000) { throw new RuntimeException('scope'); }
        global $wpdb; $t = Runevel_Storage::table_names()['index_observations'];
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only bounded owned observation rows/count must reflect current imports and reader scope; core entity APIs do not model this custom observation table. */ $rows = $wpdb->get_results($wpdb->prepare("SELECT id,payload FROM %i WHERE kind=%s AND status='observed' ORDER BY id DESC LIMIT %d OFFSET %d",$t,self::KIND,$limit,$offset),ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error !== '') { throw new RuntimeException('storage'); }
        $out = array();
        foreach ($rows as $row) {
            $out[] = self::visible_row($row);
        }
        return $out;
    }
    /** Read one visible observation for a bound downstream task. */
    public static function find(int $id, string $family): ?array
    {
        if ($id < 1 || !in_array($family, self::FAMILIES, true) || !self::scope(get_current_blog_id())) {
            throw new RuntimeException('scope');
        }
        global $wpdb;
        $table = Runevel_Storage::table_names()['index_observations'];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bind the original current observation bytes to a specific downstream record.
        $row = $wpdb->get_row($wpdb->prepare("SELECT id,payload FROM %i WHERE kind=%s AND id=%d AND status='observed'", $table, self::KIND, $id), ARRAY_A);
        if ($wpdb->last_error !== '') { throw new RuntimeException('storage'); }
        if (!is_array($row)) { return null; }
        $value = self::visible_row($row);
        return $value['family'] === $family ? $value + array('payload_sha256' => hash('sha256', $row['payload'])) : null;
    }

    public static function backlink_target_visible(string $url, bool $bing): bool
    {
        if (!is_wp_error(Runevel_AI_Read::public_url($url))) { return true; }
        if (!$bing || str_contains($url, '?') || str_ends_with($url, '//')) { return false; }
        // Bing sometimes omits the slash from the home URL and from page permalinks.
        $canonical = str_ends_with($url, '/') ? substr($url, 0, -1) : $url . '/';
        return !is_wp_error(Runevel_AI_Read::public_url($canonical));
    }

    private static function visible_row(array $row): array
    {
        $value = self::decode_record($row['payload']);
        foreach (array('url', 'own_url', 'target_url', 'citation_url') as $field) {
            $url = $value['data'][$field] ?? null;
            if ($url === null) { continue; }
            $visible = is_string($url) && ($field === 'target_url'
                ? self::backlink_target_visible($url, $value['provenance']['preset'] === self::BING_BACKLINKS_PRESET)
                : !is_wp_error(Runevel_AI_Read::public_url($url)));
            if (!$visible) { throw new RuntimeException('current_visibility'); }
        }
        return $value + array('row_id' => (int) $row['id']);
    }

    public static function total(): int
    {
        if (!self::scope(get_current_blog_id())) { throw new RuntimeException('scope'); }
        global $wpdb; $t = Runevel_Storage::table_names()['index_observations'];
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only bounded owned observation rows/count must reflect current imports and reader scope; core entity APIs do not model this custom observation table. */ $n=$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE kind=%s AND status='observed'",$t,self::KIND));
        if ($n===null || $wpdb->last_error!=='') { throw new RuntimeException('storage'); }
        return (int)$n;
    }
    public static function export(): array
    {
        $total=self::total();if ($total>10000) { throw new RuntimeException('export_limit'); }
        $rows=array();for ($offset=0;$offset<$total;$offset+=100) { $rows=array_merge($rows,self::rows(100,$offset)); }
        if (count($rows)!==$total || self::total()!==$total) { throw new RuntimeException('export_changed'); }
        return array('schema'=>'navira.external-export.v1','blog_id'=>get_current_blog_id(),'site'=>home_url('/'),'records'=>$rows);
    }
}
