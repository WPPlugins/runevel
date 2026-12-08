<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

require_once dirname(__DIR__) . '/license/currency-amount.php';

/** Site-scoped presentation formatting without changing stored values or global locale. */
final class Runevel_Format
{
    private const NBSP = "\u{00A0}";

    private const MONTH_NAMES = array(
        'pt' => array('janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'),
        'fr' => array('janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'),
        'de' => array('Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'),
        'hi' => array('जनवरी', 'फ़रवरी', 'मार्च', 'अप्रैल', 'मई', 'जून', 'जुलाई', 'अगस्त', 'सितंबर', 'अक्टूबर', 'नवंबर', 'दिसंबर'),
        'es' => array('enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'),
    );

    /** Display preferences do not change WordPress or provider timestamps. */
    public static function display_timezone(): string
    {
        $settings = get_option(Runevel_Client_Options::name('navira_settings'), array());
        $selected = is_array($settings) ? ($settings['timezone'] ?? null) : null;
        foreach (array($selected, wp_timezone_string(), 'UTC') as $timezone) {
            if (!is_string($timezone) || trim($timezone) === '') { continue; }
            try {
                new DateTimeZone($timezone);
                return $timezone;
            } catch (Exception $exception) {
                continue;
            }
        }
        return 'UTC';
    }

    public static function plural(string $message_id, int $count, ?string $locale = null): string
    {
        return Runevel_Copy::text($message_id, array('count' => $count), $locale);
    }

    public static function number(mixed $value, ?string $locale = null, ?int $decimals = null): string
    {
        $selected = Runevel_Copy::locale($locale);
        $integer_text = is_int($value) ? (string) $value : (is_string($value) ? trim($value) : null);
        if ($integer_text !== null && preg_match('/^[+-]?[0-9]+$/D', $integer_text) === 1) {
            $digits = ltrim(ltrim($integer_text, '+-'), '0');
            $digits = $digits === '' ? '0' : $digits;
            $negative = str_starts_with($integer_text, '-') && $digits !== '0';
            $places = max(0, min(8, $decimals ?? 0));
            $profile = Runevel_Copy::locale_profiles()[$selected];
            $separator = $selected === 'es_ES' && strlen($digits) < 5 ? '' : $profile['group'];
            $grouped = Runevel_Currency_Amount::group_whole_number($digits, $separator, $selected === 'hi_IN');
            return ($negative ? '-' : '') . $grouped
                . ($places === 0 ? '' : $profile['decimal'] . str_repeat('0', $places));
        }
        $numeric = self::numeric($value);
        if ($numeric === null) {
            return self::unknown($selected);
        }
        $places = $decimals ?? ($numeric === floor($numeric) ? 0 : 2);
        $places = max(0, min(8, $places));
        $profile = Runevel_Copy::locale_profiles()[$selected];
        if ($selected === 'hi_IN') {
            $parts = explode($profile['decimal'], number_format($numeric, $places, $profile['decimal'], ''), 2);
            $parts[0] = Runevel_Currency_Amount::group_whole_number($parts[0], $profile['group'], true);
            return implode($profile['decimal'], $parts);
        }
        return number_format(
            $numeric,
            $places,
            $profile['decimal'],
            $selected === 'es_ES' && abs(round($numeric, $places)) < 10000 ? '' : $profile['group']
        );
    }

    public static function money(mixed $value, string $currency = 'RUB', ?string $locale = null): string
    {
        $selected = Runevel_Copy::locale($locale);
        return self::amount(Runevel_Currency_Amount::from_major($value, $currency), $selected);
    }

    public static function money_minor(mixed $value, string $currency = 'RUB', ?string $locale = null): string
    {
        $selected = Runevel_Copy::locale($locale);
        return self::amount(Runevel_Currency_Amount::from_minor($value, $currency), $selected);
    }

    private static function amount(?Runevel_Currency_Amount $value, string $locale): string
    {
        if ($value === null) {
            return self::unknown($locale);
        }
        $profile = Runevel_Copy::locale_profiles()[$locale];
        return $value->format(
            $profile['decimal'],
            $locale === 'es_ES' && strlen(explode('.', ltrim($value->major_units(), '-'), 2)[0]) < 5 ? '' : $profile['group'],
            $profile['currency_after'],
            match ($locale . ':' . $value->currency()) { 'ru_RU:RUB' => '₽', 'hi_IN:INR' => '₹', default => '' },
            $locale === 'hi_IN'
        );
    }

    public static function rate(mixed $value, ?string $locale = null, int $decimals = 2): string
    {
        $selected = Runevel_Copy::locale($locale);
        $numeric = self::numeric($value);
        if ($numeric === null) {
            return self::unknown($selected);
        }
        return self::number($numeric, $selected, $decimals)
            . (Runevel_Copy::locale_profiles()[$selected]['percent_space'] ? self::NBSP : '') . '%';
    }

    /** @return array{table_date:string,long_date:string,time:string,timezone:string} */
    public static function date_time(string $iso_utc, string $timezone, ?string $locale = null): array
    {
        $selected = Runevel_Copy::locale($locale);
        $profile = Runevel_Copy::locale_profiles()[$selected];
        $date = self::date($iso_utc, $timezone);
        if (!$date instanceof DateTimeImmutable) {
            $unknown = self::unknown($selected);
            return array('table_date' => $unknown, 'long_date' => $unknown, 'time' => $unknown, 'timezone' => $timezone);
        }
        $long_date = null;
        if (class_exists(IntlDateFormatter::class)) {
            $formatter = new IntlDateFormatter($selected, IntlDateFormatter::LONG, IntlDateFormatter::NONE, $date->getTimezone());
            // A stripped ICU installation can silently choose an English locale.
            if ($formatter->getLocale(Locale::VALID_LOCALE) === $selected) {
                $formatted = $formatter->format($date);
                if (is_string($formatted) && $formatted !== '') {
                    $long_date = str_replace(array("\u{00A0}", "\u{202F}"), ' ', $formatted);
                }
            }
        }
        if ($long_date === null && $selected === 'ru_RU') {
            // The bundled Russian interface keeps calendar dates local without a Core language pack.
            $months = array(1 => 'января', 2 => 'февраля', 3 => 'марта', 4 => 'апреля',
                5 => 'мая', 6 => 'июня', 7 => 'июля', 8 => 'августа',
                9 => 'сентября', 10 => 'октября', 11 => 'ноября', 12 => 'декабря');
            $long_date = $date->format('j') . ' ' . $months[(int) $date->format('n')] . ' ' . $date->format('Y') . ' г.';
        }
        $months = self::MONTH_NAMES[explode('_', $selected)[0]] ?? null;
        if ($long_date === null && $months !== null && str_contains($profile['long_date'], 'F')) {
            [$before, $after] = explode('F', $profile['long_date'], 2);
            $long_date = $date->format($before) . $months[(int) $date->format('n') - 1] . $date->format($after);
        }
        if ($long_date === null) {
            $switched = function_exists('switch_to_locale') && switch_to_locale($selected);
            try {
                $long_date = wp_date($profile['long_date'], $date->getTimestamp(), $date->getTimezone());
            } finally {
                if ($switched) {
                    restore_previous_locale();
                }
            }
        }
        return array(
            'table_date' => $date->format($profile['table_date']),
            'long_date' => $long_date,
            'time' => $date->format('H:i'),
            'timezone' => $timezone,
        );
    }

    public static function confidence(string $value, ?string $locale = null): string
    {
        $ids = array('high' => 'option.confidence_high', 'medium' => 'option.confidence_medium', 'low' => 'option.confidence_low');
        return Runevel_Copy::text($ids[$value] ?? 'common.unknown', array(), $locale);
    }

    public static function priority_or_risk(string $value, ?string $locale = null): string
    {
        $ids = array('high' => 'option.high', 'medium' => 'option.medium', 'low' => 'option.low');
        return Runevel_Copy::text($ids[$value] ?? 'common.unknown', array(), $locale);
    }

    public static function unknown(?string $locale = null): string
    {
        return Runevel_Copy::text('common.unknown', array(), $locale);
    }

    private static function date(string $iso_utc, string $timezone): ?DateTimeImmutable
    {
        try {
            $date = new DateTimeImmutable($iso_utc, new DateTimeZone('UTC'));
            return $date->setTimezone(new DateTimeZone($timezone));
        } catch (Throwable) {
            return null;
        }
    }

    private static function numeric(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value) ? (float) $value : null;
        }
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        return $trimmed !== '' && is_numeric($trimmed) && is_finite((float) $trimmed) ? (float) $trimmed : null;
    }
}
