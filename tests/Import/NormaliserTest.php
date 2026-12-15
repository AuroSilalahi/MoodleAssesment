<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Import;

use EnrolmentSync\Import\Normaliser;
use PHPUnit\Framework\TestCase;

final class NormaliserTest extends TestCase
{
    public function testEmailIsTrimmedAndLowercased(): void
    {
        self::assertSame('user15@example.com', Normaliser::email("  USER15@Example.COM \t"));
    }

    public function testEmailsThatLookDifferentButAreTheSamePersonBecomeEqual(): void
    {
        self::assertSame(Normaliser::email('user15@example.com'), Normaliser::email('USER15@EXAMPLE.COM'));
    }

    public function testValidEmails(): void
    {
        foreach (['a@b.co', 'first.last+tag@sub.example.org', "o'brien@example.com", 'zoë@example.nz'] as $email) {
            self::assertTrue(Normaliser::isValidEmail($email), $email);
        }
    }

    public function testInvalidEmails(): void
    {
        $bad = [
            '', 'plain', 'a@b', '@example.com', 'a@', 'john@example.com@example.com', 'a b@example.com',
            'a..b@example.com', '.a@example.com', 'a.@example.com', 'a@-example.com', 'a@example..com',
            'a@example.com.', 'a,b@example.com', '<a@example.com>',
        ];
        foreach ($bad as $email) {
            self::assertFalse(Normaliser::isValidEmail($email), "'$email' should be invalid");
        }
    }

    public function testNamesWithWrongCaseAreFixed(): void
    {
        $cases = [
            "mary-jane   o'brien" => "Mary-Jane O'Brien",
            "  MARY-JANE O'BRIEN " => "Mary-Jane O'Brien",
            'JOHN' => 'John',
            'élodie' => 'Élodie',
            "d'angelo" => "D'Angelo",
        ];
        foreach ($cases as $input => $expected) {
            self::assertSame($expected, Normaliser::name($input), $input);
        }
    }

    public function testNamesThatAlreadyHaveMixedCaseAreLeftAlone(): void
    {
        foreach (['McDonald', 'van der Berg', "O'Brien", 'Zoë', "mary-jane o'BRIEN"] as $name) {
            self::assertSame($name, Normaliser::name($name), $name);
        }
    }

    public function testKnownLimit_AllCapsMcNameLosesItsInnerCapital(): void
    {
        self::assertSame('Mcdonald', Normaliser::name('MCDONALD'));
    }

    public function testNameWhitespaceIsCollapsed(): void
    {
        self::assertSame('Anne Marie', Normaliser::name("  Anne \t  Marie "));
        self::assertSame('John Smith', Normaliser::name("John\u{00A0}Smith"));
    }

    public function testInvisibleCharactersAreRemoved(): void
    {
        self::assertSame('Ann', Normaliser::name("\u{200B}Ann\u{FEFF}"));
    }

    public function testWindows1252TextIsConvertedToUtf8(): void
    {
        self::assertSame('José', Normaliser::name("Jos\xE9")); // \xE9 is "é" in Windows-1252
    }

    public function testCourseCodeAndKeywords(): void
    {
        self::assertSame('CS101', Normaliser::courseCode(' cs101 '));
        self::assertSame('teacher', Normaliser::keyword(' Teacher '));
    }
}
