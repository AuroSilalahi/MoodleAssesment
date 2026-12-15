<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Import;

use EnrolmentSync\Import\Normaliser;
use PHPUnit\Framework\TestCase;

final class NameFormatterTest extends TestCase
{
    public function testMcPrefixGetsItsSecondCapitalWhateverTheInputCase(): void
    {
        foreach (['mcdonald', 'MCDONALD', 'mCdonald', 'MCDonald', 'McDonald'] as $input) {
            self::assertSame('McDonald', Normaliser::name($input), $input);
        }
        self::assertSame('Anne McDonald', Normaliser::name('Anne MCDONALD'));
        self::assertSame('McDonald-Smith', Normaliser::name('mcdonald-smith'));
    }

    public function testAValidSpellingThatStartsWithMcIsNotChanged(): void
    {
        self::assertSame('Mcintosh', Normaliser::name('Mcintosh'));
    }

    public function testMacIsNotARule(): void
    {
        self::assertSame('Machado', Normaliser::name('MACHADO'));
        self::assertSame('Macdonald', Normaliser::name('macdonald'));
        self::assertSame('MacDonald', Normaliser::name('MacDonald'));
    }

    public function testEveryWordGetsACapitalWhenTheWholeNameIsOneCase(): void
    {
        self::assertSame('Van Berg', Normaliser::name('van berg'));
        self::assertSame('Van Der Berg', Normaliser::name('VAN DER BERG'));
    }

    public function testAMixedCaseNameWithParticlesIsTrusted(): void
    {
        self::assertSame('van der Berg', Normaliser::name('van der Berg'));
        self::assertSame('de la Cruz', Normaliser::name('de la Cruz'));
    }

    public function testFormattingTwiceGivesTheSameResultAsOnce(): void
    {
        $names = [
            'mcdonald', 'MCDONALD', "mary-jane o'BRIEN", 'van der Berg', 'VAN BERG', 'McDonald-smith',
            'Mcintosh', 'élodie', "d'angelo", '  anne   marie ', 'ZOË', 'MCA', 'Mc',
        ];
        foreach ($names as $name) {
            $once = Normaliser::name($name);
            self::assertSame($once, Normaliser::name($once), $name);
        }
    }
}
