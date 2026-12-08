<?php

declare(strict_types=1);

if (!defined('ABSPATH')) { exit; }

/** Identity and provenance of observations supplied from the Wordstat web interface. */
final class Runevel_Wordstat_File
{
    public const FAMILY = 'wordstat';
    public const PASTE_FORMAT = 'wordstat_tsv';
    private const QUERY_COLUMNS = array('query' => 'Запросы со словами', 'volume' => 'Число запросов');
    private const REGION_COLUMNS = array('region' => 'Регион', 'volume' => 'Число запросов');
    public const API_PRESET = 'wordstat_api';
    public const API_LAST_DATE = '2026-10-07';
    public const SERVICE = 'Yandex Wordstat';
    public const WEB_SHARE_COLUMN = 'Доля от всех запросов, %';
    public const WEB_AFFINITY_COLUMN = 'Индекс интереса, %';
    public const REGION_METRIC_LABELS = array(
        self::WEB_SHARE_COLUMN => 'seo.demand.wordstat_share',
        self::WEB_AFFINITY_COLUMN => 'seo.demand.wordstat_affinity',
    );
    public const MAX_ROWS = 2000;
    public const METHODS = array('popular', 'similar', 'daily', 'weekly', 'monthly', 'regions');
    public const DEVICES = array('all', 'desktop', 'phone', 'tablet');
    public const DATA = array('source_service', 'observed_at', 'engine', 'region', 'device', 'query', 'volume',
        'period_start', 'period_end', 'method');
    public const CONTEXT = array('preset', 'source_service', 'observed_at', 'engine', 'region', 'region_label',
        'device', 'seed_query', 'period_start', 'period_end', 'method', 'column_bindings');

    private static function date(string $value): ?string
    {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $value, $parts) === 1
            && (int) $parts[1] >= 2018 && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return $value;
        }
        if (preg_match('/\A(\d{2})\.(\d{2})\.(\d{4})\z/D', $value, $parts) === 1) {
            return self::date($parts[3] . '-' . $parts[2] . '-' . $parts[1]);
        }
        return null;
    }

    private static function phrase($value): bool
    {
        return is_string($value) && $value !== '' && strlen($value) <= 1600 && preg_match('//u', $value) === 1
            && trim($value) === $value && preg_match('/[\x00-\x1f\x7f<>]/', $value) !== 1
            && mb_strlen($value, 'UTF-8') <= 400;
    }

    private static function primary_field(string $method): string
    {
        return match ($method) {
            'daily', 'weekly', 'monthly' => 'period_start',
            'regions' => 'region',
            default => 'query',
        };
    }

    public static function valid_context(array $c): bool
    {
        if (count($c) !== count(self::CONTEXT) || array_diff(self::CONTEXT, array_keys($c))) { return false; }
        foreach (array_diff(self::CONTEXT, array('column_bindings')) as $field) {
            if (!is_string($c[$field])) { return false; }
        }
        $api = $c['preset'] === self::API_PRESET;
        if ((!$api && $c['preset'] !== self::FAMILY) || $c['source_service'] !== self::SERVICE || $c['engine'] !== 'yandex'
            || preg_match('/\A[1-9][0-9]{0,18}\z/D', $c['region']) !== 1 || !self::phrase($c['region_label'])
            || !in_array($c['device'], self::DEVICES, true) || !in_array($c['method'], self::METHODS, true)
            || !self::phrase($c['seed_query']) || self::date($c['period_start']) !== $c['period_start']
            || self::date($c['period_end']) !== $c['period_end'] || $c['period_start'] > $c['period_end']) {
            return false;
        }
        $observed = substr($c['observed_at'], 0, 10);
        $time_ok = $api ? preg_match('/\A\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\dZ\z/D', $c['observed_at']) === 1
            : $c['observed_at'] === $observed . 'T00:00:00Z';
        if (!$time_ok || self::date($observed) !== $observed || $observed < $c['period_end'] || $observed > gmdate('Y-m-d')
            || ($api && !self::api_period($c['period_start'], $c['period_end'], $c['method']))) {
            return false;
        }
        $columns = $c['column_bindings'];
        if ($api && (!is_array($columns) || ($columns['period_start'] ?? null) !== 'date' || ($columns['volume'] ?? null) !== 'count')) {
            return false;
        }
        $primary = self::primary_field($c['method']);
        return is_array($columns) && count($columns) === 2 && self::phrase($columns[$primary] ?? null)
            && self::phrase($columns['volume'] ?? null) && $columns[$primary] !== $columns['volume'];
    }

    private static function bucket(string $value, string $method): ?array
    {
        $expected_end = null;
        if ($method === 'weekly' && preg_match('/\A(.+?)\s+[–—-]\s+(.+)\z/uD', $value, $parts) === 1) {
            $value = trim($parts[1]);
            $expected_end = self::date(trim($parts[2]));
            if ($expected_end === null) { return null; }
        }
        if ($method === 'monthly') {
            if (preg_match('/\A\d{4}-\d{2}\z/D', $value) === 1) {
                $value .= '-01';
            } elseif (preg_match('/\A([а-яё]+)\s+(\d{4})\z/uD', mb_strtolower($value, 'UTF-8'), $parts) === 1) {
                $months = array('январь', 'февраль', 'март', 'апрель', 'май', 'июнь', 'июль', 'август',
                    'сентябрь', 'октябрь', 'ноябрь', 'декабрь');
                $month = array_search($parts[1], $months, true);
                if ($month === false) { return null; }
                $value = sprintf('%s-%02d-01', $parts[2], $month + 1);
            }
        }
        $date = self::date($value);
        if ($date === null) { return null; }
        $day = new DateTimeImmutable($date, new DateTimeZone('UTC'));
        if (($method === 'weekly' && $day->format('N') !== '1')
            || ($method === 'monthly' && $day->format('d') !== '01')) { return null; }
        $end = match ($method) {
            'weekly' => $day->modify('+6 days')->format('Y-m-d'),
            'monthly' => $day->format('Y-m-t'),
            default => $date,
        };
        return $expected_end === null || $expected_end === $end ? array($date, $end) : null;
    }


    public static function api_period(string $start, string $end, string $method): bool
    {
        if (!in_array($method, array('daily', 'weekly', 'monthly'), true) || $end > self::API_LAST_DATE
            || self::bucket($start, $method) === null) { return false; }
        if ($method === 'daily') { return true; }
        $last = new DateTimeImmutable($end, new DateTimeZone('UTC'));
        return $method === 'weekly' ? $last->format('N') === '7' : $last->format('d') === $last->format('t');
    }

    public static function valid_share($share): bool
    {
        return (is_string($share) || is_int($share) || is_float($share)) && is_numeric($share)
            && is_finite((float) $share) && (float) $share >= 0 && (float) $share <= 1;
    }

    /** Web reports already express the share as a percentage. Keep the report's decimal precision. */
    public static function web_share_percent(mixed $raw): ?array
    {
        if (!is_string($raw) || preg_match('/\A(?:0|[1-9][0-9]{0,2})(?:[,.]([0-9]{1,8}))?\z/D', $raw, $parts) !== 1) {
            return null;
        }
        $percent = (float) str_replace(',', '.', $raw);
        return $percent <= 100 ? array('value' => $percent, 'decimals' => strlen($parts[1] ?? '')) : null;
    }

    private static function web_percent(string $column, mixed $raw): ?array
    {
        if ($column === self::WEB_SHARE_COLUMN) { return self::web_share_percent($raw); }
        if ($column !== self::WEB_AFFINITY_COLUMN || !is_string($raw)
            || preg_match('/\A(?:0|[1-9][0-9]{0,8}|[1-9][0-9]{0,2}(?:[ \x{00a0}\x{202f}][0-9]{3}){1,2})(?:[,.]([0-9]{1,6}))?\z/uD',
                $raw, $parts) !== 1) {
            return null;
        }
        $number = str_replace(',', '.', preg_replace('/[ \x{00a0}\x{202f}]/u', '', $raw));
        return array('value' => (float) $number, 'decimals' => strlen($parts[1] ?? ''));
    }

    /** Keep the original cells and their decimal precision in a confirmed topic. */
    public static function region_percentages(array $cells): array
    {
        $result = array();
        foreach (array_keys(self::REGION_METRIC_LABELS) as $column) {
            $raw = $cells[$column] ?? null;
            if ($raw === '' || self::web_percent($column, $raw) !== null) { $result[$column] = $raw; }
        }
        return $result;
    }

    public static function web_percent_label(string $column, mixed $raw): ?string
    {
        $parsed = self::web_percent($column, $raw);
        return $parsed === null ? null : Runevel_Format::rate($parsed['value'], null, $parsed['decimals']);
    }

    public static function api_input(stdClass $payload, string $bytes, array $c): array|WP_Error
    {
        if (($c['preset'] ?? '') !== self::API_PRESET || !self::valid_context($c)
            || array_diff(array_keys(get_object_vars($payload)), array('results'))
            || (property_exists($payload, 'results') && !is_array($payload->results))) {
            return Runevel_External_Read::error('wordstat_response', 502, 'seo.demand.wordstat_api_error');
        }
        $rows = $payload->results ?? array();
        if (!array_is_list($rows) || count($rows) > self::MAX_ROWS) {
            return Runevel_External_Read::error('wordstat_response', 502, 'seo.demand.wordstat_api_error');
        }
        $rows_for_import = array();
        $header = array();
        foreach ($rows as $row) {
            if (!$row instanceof stdClass || !is_string($row->date ?? null)
                || preg_match('/\A(\d{4}-\d{2}-\d{2})T00:00:00(?:\.0{1,9})?(?:Z|\+00:00)\z/D', $row->date, $date) !== 1
                || (!is_int($row->count ?? null) && !is_string($row->count ?? null))
                || array_diff(array_keys(get_object_vars($row)), array('date', 'count', 'share'))) {
                return Runevel_External_Read::error('wordstat_response', 502, 'seo.demand.wordstat_api_error');
            }
            $normalized = array('date' => $date[1], 'count' => (string) $row->count);
            if (isset($row->share)) {
                if (!self::valid_share($row->share)) {
                    return Runevel_External_Read::error('wordstat_response', 502, 'seo.demand.wordstat_api_error');
                }
                $normalized['share'] = $row->share;
            }
            $header = array_values(array_unique(array_merge($header, array_keys($normalized))));
            $rows_for_import[] = $normalized;
        }
        $records = $rows_for_import === array() ? array() : self::records($rows_for_import, $c);
        if (is_wp_error($records)) { return $records; }
        return array('schema' => 'navira.external-import.v1', 'family' => self::FAMILY, 'source_input_sha256' => hash('sha256', $bytes),
            'private_source_bytes' => $bytes, 'preset' => self::API_PRESET, 'preset_version' => Runevel_External_Read::PRESET_VERSION,
            'actual_header' => $header, 'header_sha256' => hash('sha256', wp_json_encode($header)), 'context' => $c, 'records' => $records);
    }

    private static function count(string $value): int|null|false
    {
        if ($value === '') { return null; }
        if (preg_match('/\A[1-9][0-9]{0,2}(?:[ \x{00a0}\x{202f}][0-9]{3})+\z/uD', $value) === 1) {
            $value = preg_replace('/[ \x{00a0}\x{202f}]/u', '', $value);
        }
        if (preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $value) !== 1 || strlen($value) > strlen((string) PHP_INT_MAX)
            || (strlen($value) === strlen((string) PHP_INT_MAX) && strcmp($value, (string) PHP_INT_MAX) > 0)) {
            return false;
        }
        return (int) $value;
    }

    public static function paste_columns(string $method): array
    {
        return match ($method) {
            'popular', 'similar' => self::QUERY_COLUMNS,
            'regions' => self::REGION_COLUMNS,
            default => array(),
        };
    }

    public static function paste_header(string $method): array
    {
        $columns = array_values(self::paste_columns($method));
        return $method === 'regions' ? array_merge($columns, array_keys(self::REGION_METRIC_LABELS)) : $columns;
    }

    public static function valid_paste_context(array $context): bool
    {
        $columns = self::paste_columns(is_string($context['method'] ?? null) ? $context['method'] : '');
        return ($context['preset'] ?? null) === self::FAMILY && $columns !== array()
            && ($context['column_bindings'] ?? null) == $columns;
    }

    public static function origin_caption(bool $authenticated, bool $pasted): string
    {
        if ($authenticated) { return 'seo.demand.wordstat_api_source'; }
        return $pasted ? 'seo.demand.wordstat_paste_origin' : 'seo.demand.wordstat_origin';
    }

    /** Browser text selection may wrap the column headings onto separate lines. */
    public static function paste_rows(string $text, array $context): array|WP_Error
    {
        if (!self::valid_paste_context($context)) {
            return Runevel_External_Read::error('wordstat_paste', 422, 'seo.demand.wordstat_paste_help');
        }
        $columns = self::paste_header($context['method']);
        $words = explode(' ', implode(' ', $columns));
        $headings = implode('\s+', array_map(static fn(string $word): string => preg_quote($word, '/'), $words));
        if (preg_match('/\A' . $headings . '[ \t]*(?:\r\n|\n|\r)/u', $text, $header) !== 1) {
            return Runevel_External_Read::error('wordstat_paste', 422, 'seo.demand.wordstat_paste_help');
        }
        $lines = preg_split('/\r\n|\n|\r/', rtrim(substr($text, strlen($header[0])), "\r\n"), self::MAX_ROWS + 1);
        if (count($lines) > self::MAX_ROWS) {
            return Runevel_External_Read::error('rows', 422, 'seo.demand.wordstat_rows');
        }
        $rows = array();
        foreach ($lines as $line) {
            $cells = explode("\t", $line);
            if (count($cells) !== count($columns)) {
                return Runevel_External_Read::error('rows', 422, 'seo.demand.wordstat_rows');
            }
            $rows[] = array_combine($columns, $cells);
        }
        return $rows;
    }

    /** Keep the mapped header and the original source bytes in the common observation store. */
    public static function records(array $rows, array $c): array|WP_Error
    {
        if (!self::valid_context($c)) { return Runevel_External_Read::error('context', 422, 'seo.demand.wordstat_context'); }
        $primary = self::primary_field($c['method']);
        $key_column = $c['column_bindings'][$primary];
        $count_column = $c['column_bindings']['volume'];
        $seen = array();
        $records = array();
        foreach ($rows as $raw) {
            if (!is_string($raw[$key_column] ?? null) || !is_string($raw[$count_column] ?? null)) {
                return Runevel_External_Read::error('column_bindings', 422, 'seo.demand.wordstat_headers');
            }
            $key = trim($raw[$key_column]);
            if ($primary === 'region' && $key !== $c['region']
                && mb_strtolower($key, 'UTF-8') !== mb_strtolower($c['region_label'], 'UTF-8')) { continue; }

            $query = $primary === 'query' ? $key : $c['seed_query'];
            $volume = self::count(trim($raw[$count_column]));
            $period = $primary === 'period_start' ? self::bucket($key, $c['method']) : array($c['period_start'], $c['period_end']);
            if (!self::phrase($query) || $volume === false || $period === null
                || $period[0] < $c['period_start'] || $period[1] > $c['period_end']) {
                return Runevel_External_Read::error('rows', 422, 'seo.demand.wordstat_rows');
            }
            $identity = wp_json_encode(array($query, $period[0], $period[1]));
            if (isset($seen[$identity])) { return Runevel_External_Read::error('rows', 422, 'seo.demand.wordstat_rows'); }
            $seen[$identity] = true;

            $data = array('source_service' => self::SERVICE, 'observed_at' => $c['observed_at'], 'engine' => 'yandex',
                'region' => $c['region'], 'device' => $c['device'], 'query' => $query, 'volume' => $volume,
                'period_start' => $period[0], 'period_end' => $period[1], 'method' => $c['method']);
            $mapping = array($key_column => $primary, $count_column => 'volume');
            $metric = self::metric($data, $c);
            if ($metric === null) { return Runevel_External_Read::error('rows', 422, 'seo.demand.wordstat_rows'); }
            $records[] = array('data' => $data, 'metric' => $metric,
                'unmapped' => array_diff_key($raw, $mapping), 'mapping' => $mapping);
        }
        return $records ?: Runevel_External_Read::error('region', 422, 'seo.demand.wordstat_no_region');
    }

    public static function metric(array $data, array $c): ?array
    {
        if (!self::valid_context($c) || count($data) !== count(self::DATA) || array_diff(self::DATA, array_keys($data))) {
            return null;
        }
        foreach (array('source_service', 'observed_at', 'engine', 'region', 'device', 'method') as $field) {
            if ($data[$field] !== $c[$field]) { return null; }
        }
        if (!self::phrase($data['query']) || ($data['volume'] !== null && (!is_int($data['volume']) || $data['volume'] < 0))
            || !is_string($data['period_start']) || !is_string($data['period_end'])) { return null; }
        $primary = self::primary_field($c['method']);
        $period = $primary === 'period_start' ? self::bucket($data['period_start'], $c['method'])
            : array($c['period_start'], $c['period_end']);
        if ($period !== array($data['period_start'], $data['period_end']) || $data['period_start'] < $c['period_start']
            || $data['period_end'] > $c['period_end'] || ($primary !== 'query' && $data['query'] !== $c['seed_query'])) {
            return null;
        }
        return array('metric_type' => 'wordstat_queries', 'engine' => 'yandex', 'region' => $c['region'],
            'region_label' => $c['region_label'], 'device' => $c['device'], 'seed_query' => $c['seed_query'], 'report' => $c['method'])
            + ($c['preset'] === self::API_PRESET ? array('transport' => 'api') : array());
    }
}
