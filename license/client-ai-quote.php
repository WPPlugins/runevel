<?php

declare(strict_types=1);

/** Client prices are separate from provider expenses and external settlement. */
final class Runevel_Client_AI_Quote
{
    public const SOURCE = 'https://www.cbr.ru/scripts/XML_daily.asp';
    public const MARKUP_BPS = 2000;

    private static function digits(mixed $value, bool $positive = false): string
    {
        if (!(is_string($value) || is_int($value))) { throw new InvalidArgumentException('amount_type'); }
        $text = (string)$value;
        if (strlen($text) > 128 || preg_match('/^(?:0|[1-9][0-9]*)$/D', $text) !== 1
            || ($positive && $text === '0')) { throw new InvalidArgumentException('amount'); }
        return $text;
    }

    /** Exact decimal arithmetic without float, BCMath, or a maximum retail price. */
    private static function multiply(string $value, int $factor): string
    {
        $carry = 0; $out = '';
        for ($i = strlen($value) - 1; $i >= 0; $i--) {
            $n = (int)$value[$i] * $factor + $carry;
            $out = (string)($n % 10) . $out; $carry = intdiv($n, 10);
        }
        while ($carry > 0) { $out = (string)($carry % 10) . $out; $carry = intdiv($carry, 10); }
        return ltrim($out, '0') ?: '0';
    }

    private static function increment(string $value): string
    {
        for ($i = strlen($value) - 1; $i >= 0; $i--) {
            if ($value[$i] !== '9') { $value[$i] = (string)((int)$value[$i] + 1); return $value; }
            $value[$i] = '0';
        }
        return '1' . $value;
    }

    private static function divide_up(string $value, int $divisor): string
    {
        $remainder = 0; $out = '';
        for ($i = 0; $i < strlen($value); $i++) {
            $remainder = $remainder * 10 + (int)$value[$i];
            $out .= (string)intdiv($remainder, $divisor); $remainder %= $divisor;
        }
        $out = ltrim($out, '0') ?: '0';
        return $remainder === 0 ? $out : self::increment($out);
    }

    /** Allocate the purchase's remaining minor units without losing rounding dust. */
    public static function allocate_minor(int $part, int $remaining_credit, int $remaining_minor): int
    {
        if (PHP_INT_SIZE < 8 || $part < 1 || $part > $remaining_credit || $remaining_credit > 1000000000000000
            || $remaining_minor < 0 || $remaining_minor > 120000000000000000) {
            throw new InvalidArgumentException('allocation_amount');
        }
        // The product can exceed PHP_INT_MAX; only the exact quotient is cast.
        return (int)self::divide_up(self::multiply((string)$remaining_minor, $part), $remaining_credit);
    }

    private static function date(string $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Europe/Moscow'));
        if (!$date || $date->format('Y-m-d') !== $value) { throw new InvalidArgumentException('date'); }
        return $date;
    }

    /** Original CBR bytes, including their declared XML encoding, remain hash-bound. */
    public static function cbr_rate(string $xml, string $requested_date): array
    {
        if (!function_exists('simplexml_load_string')) { throw new RuntimeException('php_simplexml'); }
        if (PHP_INT_SIZE < 8 || strlen($xml) > 524288 || $xml === ''
            || preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i', $xml)) { throw new InvalidArgumentException('cbr_xml'); }
        $requested = self::date($requested_date);
        $previous = libxml_use_internal_errors(true);
        try {
            $root = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET);
            if ($root === false || $root->getName() !== 'ValCurs') { throw new InvalidArgumentException('cbr_xml'); }
            $effective = DateTimeImmutable::createFromFormat('!d.m.Y', (string)$root['Date'], new DateTimeZone('Europe/Moscow'));
            if (!$effective || $effective->format('d.m.Y') !== (string)$root['Date']
                || $effective > $requested || $effective < $requested->modify('-10 days')) {
                throw new InvalidArgumentException('cbr_date');
            }
            $rows = $root->xpath('./Valute[CharCode="USD"]');
            if (!is_array($rows) || count($rows) !== 1) { throw new InvalidArgumentException('cbr_usd'); }
            $row = $rows[0];
            if ((string)$row['ID'] !== 'R01235' || count($row->Nominal) !== 1 || count($row->Value) !== 1
                || count($row->CharCode) !== 1) { throw new InvalidArgumentException('cbr_shape'); }
            $nominal = self::digits((string)$row->Nominal, true);
            $value = (string)$row->Value;
            if (strlen($nominal) > 6 || (int)$nominal > 100000
                || preg_match('/^([1-9][0-9]{0,5})(?:,([0-9]{1,6}))?$/D', $value, $parts) !== 1) {
                throw new InvalidArgumentException('cbr_rate');
            }
            $micros = (int)($parts[1] . str_pad($parts[2] ?? '', 6, '0'));
            if ($micros <= 0 || $micros > 999999999999) { throw new InvalidArgumentException('cbr_rate'); }
            return array('schema' => 'navira.cbr-usd-rate.v1', 'requested_date' => $requested_date,
                'effective_date' => $effective->format('Y-m-d'), 'nominal' => (int)$nominal,
                'rub_micros' => $micros, 'source' => self::SOURCE, 'source_sha256' => hash('sha256', $xml));
        } finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
    }

    private static function rate(array $rate): void
    {
        $keys = array('schema','requested_date','effective_date','nominal','rub_micros','source','source_sha256');
        if (count($rate) !== count($keys) || array_diff(array_keys($rate), $keys)
            || ($rate['schema'] ?? '') !== 'navira.cbr-usd-rate.v1' || ($rate['source'] ?? '') !== self::SOURCE
            || !is_int($rate['nominal'] ?? null) || $rate['nominal'] < 1 || $rate['nominal'] > 100000
            || !is_int($rate['rub_micros'] ?? null) || $rate['rub_micros'] < 1 || $rate['rub_micros'] > 999999999999
            || !is_string($rate['source_sha256'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $rate['source_sha256']) !== 1) {
            throw new InvalidArgumentException('rate_snapshot');
        }
        $requested = self::date($rate['requested_date']); $effective = self::date($rate['effective_date']);
        if ($effective > $requested || $effective < $requested->modify('-10 days')) { throw new InvalidArgumentException('rate_date'); }
    }

    public static function currency(string $locale): string
    {
        if (preg_match('/^[a-z]{2,3}(?:[_-][a-zA-Z0-9]{2,8})*$/D', $locale) !== 1) { throw new InvalidArgumentException('locale'); }
        return preg_match('/^ru(?:[_-]|$)/D', $locale) === 1 ? 'RUB' : 'USD';
    }

    public static function quote(mixed $usd_micros, string $locale, array $rate, DateTimeImmutable $now): array
    {
        $base = self::digits($usd_micros, true); self::rate($rate);
        $moscow = $now->setTimezone(new DateTimeZone('Europe/Moscow'));
        if ($rate['requested_date'] !== $moscow->format('Y-m-d')) { throw new InvalidArgumentException('rate_refresh_required'); }
        $currency = self::currency($locale);
        $minor = self::minor($base, $currency, $rate);
        return array('schema' => 'navira.client-ai-quote.v1', 'base_usd_micros' => $base,
            'currency' => $currency, 'amount_minor' => $minor, 'markup_bps' => self::MARKUP_BPS,
            'rate' => $rate, 'quoted_at' => $now->format(DateTimeInterface::ATOM),
            'valid_until' => $moscow->modify('tomorrow')->setTime(0, 0)->format(DateTimeInterface::ATOM),
            'rounding' => 'ceiling_minor_unit');
    }

    private static function minor(string $base, string $currency, array $rate): string
    {
        if ($currency === 'USD') { return self::divide_up($base, 10000); }
        // USD micros × RUB micros/nominal × 6/5 → RUB kopecks.
        return self::divide_up(self::multiply(self::multiply($base, $rate['rub_micros']), 6),
            $rate['nominal'] * 50000000000);
    }

    /** Prepaid usage and remaining credit use the purchase's dated rate. */
    public static function usage_view(mixed $usd_micros, string $locale, array $purchase_rate): array
    {
        $base = self::digits($usd_micros); self::rate($purchase_rate);
        $currency = self::currency($locale);
        return array('currency' => $currency, 'amount_minor' => self::minor($base, $currency, $purchase_rate),
            'rate_effective_date' => $purchase_rate['effective_date'], 'markup_bps' => self::MARKUP_BPS);
    }

    /** A history view uses the purchase's snapshot; it never consults today's rate. */
    public static function view(array $quote, string $locale): array
    {
        $keys = array('schema','base_usd_micros','currency','amount_minor','markup_bps','rate','quoted_at','valid_until','rounding');
        if (count($quote) !== count($keys) || array_diff(array_keys($quote), $keys)
            || ($quote['schema'] ?? '') !== 'navira.client-ai-quote.v1' || $quote['markup_bps'] !== self::MARKUP_BPS
            || $quote['rounding'] !== 'ceiling_minor_unit' || !in_array($quote['currency'], array('RUB','USD'), true)) {
            throw new InvalidArgumentException('quote');
        }
        $base = self::digits($quote['base_usd_micros'], true); self::rate($quote['rate']);
        if (self::digits($quote['amount_minor'], true) !== self::minor($base, $quote['currency'], $quote['rate'])) {
            throw new InvalidArgumentException('quote_amount');
        }
        $quoted = new DateTimeImmutable($quote['quoted_at']); $until = new DateTimeImmutable($quote['valid_until']);
        if ($quoted->setTimezone(new DateTimeZone('Europe/Moscow'))->format('Y-m-d') !== $quote['rate']['requested_date']
            || $until != $quoted->setTimezone(new DateTimeZone('Europe/Moscow'))->modify('tomorrow')->setTime(0, 0)) {
            throw new InvalidArgumentException('quote_period');
        }
        $currency = self::currency($locale);
        return array('currency' => $currency, 'amount_minor' => self::minor($base, $currency, $quote['rate']),
            'rate_effective_date' => $quote['rate']['effective_date'], 'markup_bps' => self::MARKUP_BPS);
    }

    /** Server-confirmed payment must match the locked purchase, including currency. */
    public static function payment_matches(array $quote, mixed $amount_minor, string $currency): bool
    {
        try {
            self::view($quote, $quote['currency'] === 'RUB' ? 'ru_RU' : 'en_US');
            return self::digits($amount_minor, true) === $quote['amount_minor'] && $currency === $quote['currency'];
        } catch (Throwable $e) { return false; }
    }
}
