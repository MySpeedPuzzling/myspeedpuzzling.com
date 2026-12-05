<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * A player is shown by their name, a player without one by "#" + their code in capitals (Jan 2026-12-05)
 */
final class PlayerDisplayNameTest extends TestCase
{
    /**
     * @return iterable<string, array{null|string, string, string}>
     */
    public static function players(): iterable
    {
        yield 'a name' => ['Jane Example', 'lxtxpk', 'Jane Example'];
        yield 'a name is kept as typed' => ['jane <3 puzzles', 'lxtxpk', 'jane <3 puzzles'];
        yield 'no name: the code in capitals' => [null, 'lxtxpk', '#LXTXPK'];
        yield 'a blank name counts as none' => ['  ', 'lxtxpk', '#LXTXPK'];
        yield 'a code typed with its hash is not doubled' => [null, '#lxtxpk', '#LXTXPK'];
    }

    #[DataProvider('players')]
    public function testAPlayerIsShownByTheirNameElseTheirCode(null|string $name, string $code, string $shown): void
    {
        self::assertSame($shown, PlayerDisplayName::of($name, $code));
        self::assertSame($shown, PlayerDisplayName::orNull($name, $code));
    }

    public function testWithoutACodeOnlyTheNameIsLeft(): void
    {
        self::assertSame('Jane Example', PlayerDisplayName::orNull('Jane Example', null));
        self::assertNull(PlayerDisplayName::orNull(null, null));
        self::assertNull(PlayerDisplayName::orNull('', ''));
    }

    public function testTheCodeAlone(): void
    {
        self::assertSame('#LXTXPK', PlayerDisplayName::code('lxtxpk'));
    }
}
