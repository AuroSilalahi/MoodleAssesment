<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/** Pure cleaning functions: same input, same output, nothing stored anywhere. */
final class Normaliser
{
    // Email: letters, digits and the usual symbols, dots only between parts (\x27 = ', \x60 = `).
    private const LOCAL_ATOM = '[\p{L}\p{N}!#$%&\x27*+\/=?^_\x60{|}~-]+';
    private const LOCAL_PATTERN = '/^' . self::LOCAL_ATOM . '(?:\.' . self::LOCAL_ATOM . ')*$/Du';
    private const DOMAIN_LABEL = '[\p{L}\p{N}](?:[\p{L}\p{N}-]{0,61}[\p{L}\p{N}])?';
    private const DOMAIN_PATTERN = '/^' . self::DOMAIN_LABEL . '(?:\.' . self::DOMAIN_LABEL . ')+$/Du';

    // Normal spaces, tabs, line breaks, non-breaking and other unusual spaces.
    private const SPACES = '/[\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]+/u';

    /** Files from older systems are sometimes Windows-1252, not UTF-8. */
    public static function toUtf8(string $value): string
    {
        if (mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        return mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
    }

    /** Trim, turn every run of whitespace into one space, drop invisible characters. */
    public static function clean(string $value): string
    {
        $value = (string) preg_replace(self::SPACES, ' ', self::toUtf8($value));
        $value = (string) preg_replace('/[\p{Cc}\x{200B}\x{FEFF}]/u', '', $value);

        return trim($value);
    }

    /** Free text (notes): keep line breaks, only trim. */
    public static function text(string $value): string
    {
        return trim(self::toUtf8($value));
    }

    public static function email(string $value): string
    {
        return mb_strtolower(self::clean($value));
    }

    public static function isValidEmail(string $email): bool
    {
        if ($email === '' || strlen($email) > 254 || substr_count($email, '@') !== 1) {
            return false;
        }

        [$local, $domain] = explode('@', $email);

        return $local !== ''
            && strlen($local) <= 64
            && preg_match(self::LOCAL_PATTERN, $local) === 1
            && preg_match(self::DOMAIN_PATTERN, $domain) === 1;
    }

    /**
     * Fixes the capital letters of a name without damaging names that are already right.
     *
     * 1. Whole name lowercase or uppercase: capitalise every part ("mary-jane o'brien" -> "Mary-Jane O'Brien").
     * 2. Mixed case: ordinary words are left alone ("McDonald", "van der Berg"), but in words with a
     *    hyphen or apostrophe each part is fixed if it is entirely lowercase or uppercase
     *    ("mary-jane o'BRIEN" -> "Mary-Jane O'Brien", while "McDonald-smith" -> "McDonald-Smith").
     */
    public static function name(string $value): string
    {
        $name = self::clean($value);

        if (self::isSingleCase($name)) {
            return (string) preg_replace_callback(
                '/(^|[\s\-\x27\x{2019}])(\p{L})/u',
                static fn (array $m): string => $m[1] . mb_strtoupper($m[2]),
                mb_strtolower($name),
            );
        }

        $words = explode(' ', $name);
        foreach ($words as $i => $word) {
            if (preg_match('/[\-\x27\x{2019}]/u', $word) === 1) {
                $words[$i] = self::fixParts($word);
            }
        }

        return implode(' ', $words);
    }

    /** True when the text has letters and they are all lowercase or all uppercase. */
    private static function isSingleCase(string $text): bool
    {
        return preg_match('/\p{L}/u', $text) === 1
            && ($text === mb_strtolower($text) || $text === mb_strtoupper($text));
    }

    /** Splits "mary-jane" or "o'BRIEN" at the - or ' and capitalises each single-case part. */
    private static function fixParts(string $word): string
    {
        $parts = preg_split('/([\-\x27\x{2019}])/u', $word, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $i => $part) {
            if (self::isSingleCase($part)) {
                $parts[$i] = mb_strtoupper(mb_substr($part, 0, 1)) . mb_strtolower(mb_substr($part, 1));
            }
        }

        return implode('', $parts);
    }

    public static function courseCode(string $value): string
    {
        return mb_strtoupper(self::clean($value));
    }

    /** Used for role and status. */
    public static function keyword(string $value): string
    {
        return mb_strtolower(self::clean($value));
    }
}
