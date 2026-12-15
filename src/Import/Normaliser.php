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
     * Fix the case only when the whole name is lowercase or uppercase.
     * Names that already have mixed case ("McDonald", "van der Berg") are left alone.
     */
    public static function name(string $value): string
    {
        $name = self::clean($value);

        $hasLetters = preg_match('/\p{L}/u', $name) === 1;
        if ($hasLetters && ($name === mb_strtolower($name) || $name === mb_strtoupper($name))) {
            $name = (string) preg_replace_callback(
                '/(^|[\s\-\x27\x{2019}])(\p{L})/u',
                static fn (array $m): string => $m[1] . mb_strtoupper($m[2]),
                mb_strtolower($name),
            );
        }

        return $name;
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
