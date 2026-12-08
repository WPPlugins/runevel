<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Read the bundled ICU word costs when the server does not have the CJK break dictionary. */
final class Runevel_SEO_CJK_Words
{
    private const SLOT_BYTES = 12;
    private const MAX_BUCKET_BYTES = 262144;
    private const CACHED_BUCKETS = 48;
    private const MAX_WORD_BYTES = 64;
    private const UNKNOWN_COST = 255;
    private const KATAKANA_COSTS = array(2 => 408, 3 => 240, 4 => 204, 5 => 252, 6 => 300, 7 => 372, 8 => 480);
    public const CJK_RANGE = '\p{Han}\p{Hiragana}\p{Katakana}\x{30FC}\x{FF70}\x{FF9E}\x{FF9F}';

    /** @var resource */
    private $file;
    private int $data_start;
    private int $size;
    private int $groups;
    private string $index;
    private array $buckets = array();

    public static function bundled(): ?self
    {
        static $dictionary = false;
        if ($dictionary === false) {
            try {
                $dictionary = new self(dirname(__DIR__) . '/assets/cjk-words.dat');
            } catch (RuntimeException $error) {
                $dictionary = null;
            }
        }
        return $dictionary;
    }

    private function __construct(string $path)
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Read the immutable bundled dictionary by group without loading the complete file into PHP memory.
        $file = is_readable($path) ? fopen($path, 'rb') : false;
        if ($file === false) { throw new RuntimeException('cjk_dictionary_open'); }
        $this->file = $file;
        $this->size = (int) fstat($file)['size'];
        if ($this->size < 8) { throw new RuntimeException('cjk_dictionary_header'); }
        $header = $this->read(0, 8);
        $this->groups = unpack('V', substr($header, 4))[1];
        $this->data_start = 8 + $this->groups * self::SLOT_BYTES;
        if (substr($header, 0, 4) !== 'CJK1' || $this->groups < 1 || $this->groups > 65536 || $this->data_start >= $this->size) {
            throw new RuntimeException('cjk_dictionary_header');
        }
        $this->index = $this->read(8, $this->data_start - 8);
        $tail = unpack('Voffset/Vbytes', substr($this->index, -8));
        if ($this->data_start + $tail['offset'] + $tail['bytes'] !== $this->size) {
            throw new RuntimeException('cjk_dictionary_length');
        }
    }

    private function read(int $offset, int $length): string
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Read a bounded byte range from the fixed local dictionary.
        $raw = fseek($this->file, $offset) === 0 ? fread($this->file, $length) : false;
        if ($raw === false || strlen($raw) !== $length) { throw new RuntimeException('cjk_dictionary_read'); }
        return $raw;
    }

    private function load_bucket(string $glyph): array
    {
        $key = str_pad($glyph, 4, "\0");
        $from = 0;
        $to = $this->groups - 1;
        while ($from <= $to) {
            $middle = intdiv($from + $to, 2);
            $index = $middle * self::SLOT_BYTES;
            $comparison = strcmp(substr($this->index, $index, 4), $key);
            if ($comparison < 0) { $from = $middle + 1; continue; }
            if ($comparison > 0) { $to = $middle - 1; continue; }

            $range = unpack('Voffset/Vbytes', substr($this->index, $index + 4, 8));
            $start = $this->data_start + $range['offset'];
            if ($range['bytes'] < 1 || $range['bytes'] > self::MAX_BUCKET_BYTES || $start + $range['bytes'] > $this->size) {
                throw new RuntimeException('cjk_dictionary_bucket');
            }
            $rows = explode("\n", $this->read($start, $range['bytes']), -1);
            $costs = array();
            $lengths = array();
            foreach ($rows as $row) {
                [$word, $cost] = explode("\t", $row, 2);
                $costs[$word] = (int) $cost;
                $lengths[strlen($word)] = true;
            }
            $bytes = array_keys($lengths);
            sort($bytes, SORT_NUMERIC);
            return array($costs, $bytes);
        }
        return array(array(), array());
    }

    private function bucket(string $glyph): array
    {
        if (!isset($this->buckets[$glyph])) {
            if (count($this->buckets) >= self::CACHED_BUCKETS) {
                unset($this->buckets[array_key_first($this->buckets)]);
            }
            $this->buckets[$glyph] = $this->load_bucket($glyph);
        }
        return $this->buckets[$glyph];
    }

    private static function previous_offset(string $value, int $offset): int
    {
        --$offset;
        while ((ord($value[$offset]) & 0xC0) === 0x80) { --$offset; }
        return $offset;
    }

    private static function katakana(string $glyph): bool
    {
        return preg_match('/\A[\x{30A1}-\x{30FA}\x{30FC}-\x{30FE}\x{FF66}-\x{FF9F}]\z/uD', $glyph) === 1;
    }

    private static function kana_pairs(): array
    {
        static $pairs = null;
        if ($pairs === null) {
            $pairs = array();
            $sequences = array(
                array("\u{3099}", 'かきくけこさしすせそたちつてとはひふへほうゝ', 'がぎぐげござじずぜぞだぢづでどばびぶべぼゔゞ'),
                array("\u{3099}", 'カキクケコサシスセソタチツテトハヒフヘホウワヰヱヲヽ', 'ガギグゲゴザジズゼゾダヂヅデドバビブベボヴヷヸヹヺヾ'),
                array("\u{309a}", 'はひふへほハヒフヘホ', 'ぱぴぷぺぽパピプペポ'),
            );
            foreach ($sequences as [$mark, $plain, $composed]) {
                $base = preg_split('//u', $plain, -1, PREG_SPLIT_NO_EMPTY);
                $variants = preg_split('//u', $composed, -1, PREG_SPLIT_NO_EMPTY);
                foreach ($base as $i => $glyph) { $pairs[$glyph . $mark] = $variants[$i]; }
            }
        }
        return $pairs;
    }

    public static function compose_kana(string $value): string
    {
        return strtr($value, self::kana_pairs());
    }

    private static function starts_katakana(string $text, int $offset): bool
    {
        if ($offset === 0) { return true; }
        $previous = self::previous_offset($text, $offset);
        return !self::katakana(substr($text, $previous, $offset - $previous));
    }

    public function spans(string $text, int $base): Generator
    {
        if (str_contains($text, "\u{3099}") || str_contains($text, "\u{309a}")) {
            yield from self::canonical_spans($text, $base, fn(string $run): Generator => $this->weighted_spans($run, 0));
        } else {
            yield from $this->weighted_spans($text, $base);
        }
    }

    /** Normalize kana for matching and restore the original UTF-8 byte positions. */
    public static function canonical_spans(string $text, int $base, callable $split): Generator
    {
        $normalized = self::compose_kana($text);
        $pairs = $normalized !== $text ? self::kana_pairs() : array();
        $original = 0;
        $cursor = 0;
        foreach ($split($normalized) as $offset => $word) {
            if ($pairs === array()) {
                yield $base + $offset => $word;
                continue;
            }
            $start = self::advance_original($text, $pairs, $original, $offset - $cursor);
            $original = self::advance_original($text, $pairs, $start, strlen($word));
            $cursor = $offset + strlen($word);
            yield $base + $start => substr($text, $start, $original - $start);
        }
    }

    private static function advance_original(string $text, array $pairs, int $offset, int $bytes): int
    {
        while ($bytes > 0) {
            $lead = ord($text[$offset]);
            $width = $lead < 0x80 ? 1 : ($lead < 0xE0 ? 2 : ($lead < 0xF0 ? 3 : 4));
            // Plain and voiced kana both occupy three UTF-8 bytes.
            $offset += $width + (isset($pairs[substr($text, $offset, $width + 3)]) ? 3 : 0);
            $bytes -= $width;
        }
        return $offset;
    }

    /**
     * Find the lowest-cost path through a contiguous CJK run.
     * Each cost depends on at most the next 64 bytes. Keep only the chosen lengths for reconstruction.
     */
    private function weighted_spans(string $text, int $base): Generator
    {
        $end = strlen($text);
        $window = self::MAX_WORD_BYTES + 1;
        $scores = array_fill(0, $window, 0);
        $steps = str_repeat("\0", $end);
        $offset = $end;
        $kana_end = $end;
        $kana_length = 0;
        while ($offset > 0) {
            $start = self::previous_offset($text, $offset);
            $length = $offset - $start;
            $glyph = substr($text, $start, $length);
            [$weights, $lengths] = $this->bucket($glyph);
            $best_length = $length;
            $best_cost = ($weights[$glyph] ?? self::UNKNOWN_COST) + $scores[$offset % $window];
            foreach ($lengths as $bytes) {
                if ($bytes <= $length) { continue; }
                if ($start + $bytes > $end) { break; }
                $weight = $weights[substr($text, $start, $bytes)] ?? null;
                if ($weight === null) { continue; }
                $cost = $weight + $scores[($start + $bytes) % $window];
                if ($cost <= $best_cost) {
                    $best_cost = $cost;
                    $best_length = $bytes;
                }
            }

            if (self::katakana($glyph)) {
                ++$kana_length;
                if (isset(self::KATAKANA_COSTS[$kana_length]) && self::starts_katakana($text, $start)) {
                    $cost = self::KATAKANA_COSTS[$kana_length] + $scores[$kana_end % $window];
                    if ($cost < $best_cost) {
                        $best_cost = $cost;
                        $best_length = $kana_end - $start;
                    }
                }
            } else {
                $kana_length = 0;
                $kana_end = $start;
            }

            $steps[$start] = chr($best_length);
            $scores[$start % $window] = $best_cost;
            $offset = $start;
        }

        for ($offset = 0; $offset < $end; $offset += $length) {
            $length = ord($steps[$offset]);
            yield $base + $offset => substr($text, $offset, $length);
        }
    }
}
