<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Import;

use EnrolmentSync\Import\Normaliser;
use PHPUnit\Framework\TestCase;

/** Names with a hyphen or apostrophe: each part is fixed on its own. */
final class NormaliserNamePartsTest extends TestCase
{
    public function testPartsAfterAHyphenOrApostropheGetACapital(): void
    {
        $cases = [
            "mary-jane o'BRIEN" => "Mary-Jane O'Brien",
            'jean-luc Picard' => 'Jean-Luc Picard',
            'Smith-jones' => 'Smith-Jones',
            "d'Angelo" => "D'Angelo",
            "o'brien-smith" => "O'Brien-Smith",
        ];
        foreach ($cases as $input => $expected) {
            self::assertSame($expected, Normaliser::name($input), $input);
        }
    }

    public function testPartsThatAlreadyHaveMixedCaseAreNotTouched(): void
    {
        self::assertSame('McDonald-Smith', Normaliser::name('McDonald-smith'));
        self::assertSame('Anne-Marie McDonald', Normaliser::name('Anne-Marie McDonald'));
    }

    public function testPlainMixedCaseWordsWithoutHyphenOrApostropheAreStillLeftAlone(): void
    {
        self::assertSame('van der Berg', Normaliser::name('van der Berg'));
        self::assertSame('Mary-Jane van der Berg', Normaliser::name('mary-jane van der Berg'));
    }
}
