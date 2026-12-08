<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class Runevel_Presentation
{
    private const WORD_HASHES = array(
        '053ea4804ef1bb33d4a3d6fb024a614b6d257cebc2bc7cd915da9c9522f37ffc',
        '57de4cf40144bdf7d00010f2f5557a7d642c2b9705309bfade167dd313e2ca93',
        '4ba69735ca53765ed6a709edb56c6ea236b7193a3b29a6b390c346f0f4340e4e',
        '60965168ce762e949600281ba6d01fee136e5b6e8257b1f216f9025ed324474c',
        '7d3194f79e645c42e4396dda38be04766810ec6a00d00aced3ffc2a0a1f1a9ef',
    );

    private const PHRASE_HASHES = array(
        'dcdf13bd8bd89c432b247a381b439fce2ad850575ff5fdf48bd3421b19af739c',
        '8298a5b2b0741b7da0dbe9f7e308edc140aeba2c6ac110b881c75e89fbc22599',
    );

    public static function hides(string $value): bool
    {
        $decoded = html_entity_decode(rawurldecode($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $collapsed = preg_replace('/\s+/u', ' ', trim($decoded));
        $normalized = strtolower(is_string($collapsed) ? $collapsed : trim($decoded));
        $tokens = preg_split('/[^\p{L}\p{N}]+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: array();
        foreach ($tokens as $token) {
            if (in_array(hash('sha256', $token), self::WORD_HASHES, true) || self::is_internal_code($token)) {
                return true;
            }
        }
        for ($index = 0; $index + 1 < count($tokens); ++$index) {
            if (in_array(hash('sha256', $tokens[$index] . ' ' . $tokens[$index + 1]), self::PHRASE_HASHES, true)) {
                return true;
            }
        }
        return false;
    }

    public static function text(string $value): string
    {
        return self::hides($value) ? Runevel_Copy::text('common.not_available') : $value;
    }

    public static function url(string $value): string
    {
        return self::hides($value) ? '' : $value;
    }

    /** @return mixed */
    public static function data($value)
    {
        if (is_string($value)) {
            return self::text($value);
        }
        if (!is_array($value)) {
            return $value;
        }
        $safe = array();
        foreach ($value as $key => $item) {
            $safe[$key] = self::data($item);
        }
        return $safe;
    }

    private static function is_internal_code(string $token): bool
    {
        $length = strlen($token);
        if ($length >= 3 && ctype_digit(substr($token, 2))) {
            $first = ord($token[0]);
            $second = ord($token[1]);
            if (($first === 112 && $second === 116) || ($first === 110 && $second === 116) || ($first === 98 && $second === 99) || ($first === 119 && $second === 105)) {
                return true;
            }
        }
        foreach (array(array(103, 112, 116), array(99, 111, 100, 101, 120), array(115, 116, 97, 116, 101)) as $prefix) {
            if ($length <= count($prefix)) {
                continue;
            }
            $matched = true;
            foreach ($prefix as $index => $codepoint) {
                if (ord($token[$index]) !== $codepoint) {
                    $matched = false;
                    break;
                }
            }
            if ($matched && ctype_digit(substr($token, count($prefix)))) {
                return true;
            }
        }
        return false;
    }
}
