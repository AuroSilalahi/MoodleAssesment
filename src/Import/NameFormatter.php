<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * Fixes the capital letters of a person's name without damaging names that are already right.
 *
 * Rules, in the order they apply to each part of a name:
 *  1. A part starting with a capital prefix (see CAPITAL_PREFIXES) gets it in the right case:
 *     "mcdonald", "MCDONALD" and "mCdonald" all become "McDonald".
 *  2. If the WHOLE name is lowercase or uppercase, every part gets a capital: "van berg" -> "Van Berg".
 *  3. In a mixed-case name, ordinary words are left alone ("van der Berg"), but words with a hyphen
 *     or apostrophe are fixed part by part: "mary-jane o'BRIEN" -> "Mary-Jane O'Brien".
 * A part is only changed when it is entirely lowercase or uppercase, so "McDonald" is never damaged.
 */
final class NameFormatter
{
    /**
     * Prefixes whose next letter is always a capital. Add a prefix here to teach the formatter a new one.
     * "Mac" is deliberately not listed: it would turn "Machado" into "MacHado".
     */
    private const CAPITAL_PREFIXES = ['Mc'];

    private const JOINERS = '/([\-\x27\x{2019}])/u'; // hyphen, apostrophe, curly apostrophe

    public static function format(string $cleanName): string
    {
        $fixEveryWord = self::isSingleCase($cleanName);

        $words = explode(' ', $cleanName);
        foreach ($words as $i => $word) {
            $hasJoiner = preg_match(self::JOINERS, $word) === 1;
            $words[$i] = self::formatWord($word, $fixEveryWord || $hasJoiner);
        }

        return implode(' ', $words);
    }

    private static function formatWord(string $word, bool $capitalise): string
    {
        $parts = preg_split(self::JOINERS, $word, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $i => $part) {
            $parts[$i] = self::formatPart($part, $capitalise);
        }

        return implode('', $parts);
    }

    private static function formatPart(string $part, bool $capitalise): string
    {
        foreach (self::CAPITAL_PREFIXES as $prefix) {
            $length = mb_strlen($prefix);
            $start = mb_substr($part, 0, $length);

            if (
                mb_strlen($part) >= $length + 2                       // something real follows the prefix
                && preg_match('/^\p{L}+$/u', $part) === 1             // letters only
                && mb_strtolower($start) === mb_strtolower($prefix)
                && $start !== $prefix                                 // "Mcintosh" is already a valid spelling
            ) {
                return $prefix . self::capitalise(mb_substr($part, $length));
            }
        }

        if ($capitalise && self::isSingleCase($part)) {
            return self::capitalise($part);
        }

        return $part;
    }

    /** First letter up; the rest down, unless the rest already has its own mixed case. */
    private static function capitalise(string $text): string
    {
        $rest = mb_substr($text, 1);

        return mb_strtoupper(mb_substr($text, 0, 1)) . (self::isSingleCase($rest) ? mb_strtolower($rest) : $rest);
    }

    /** True when the text has letters and they are all lowercase or all uppercase. */
    private static function isSingleCase(string $text): bool
    {
        return preg_match('/\p{L}/u', $text) === 1
            && ($text === mb_strtolower($text) || $text === mb_strtoupper($text));
    }
}
