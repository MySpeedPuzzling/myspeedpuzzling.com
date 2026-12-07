<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Card;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\Card\CardVersion;

final class CardVersionTest extends TestCase
{
    private const array PATHS = ['players/a/1.jpg', 'players/a/2.jpg', 'players/b/3.jpg', 'players/c/4.jpg'];

    public function testTheSameCardHasTheSameVersion(): void
    {
        $version = CardVersion::of('2ConnectedTestCupToken', 'Summer', 'Jane', 'en', self::PATHS, [12, 4, 3000]);

        self::assertSame($version, CardVersion::of('2ConnectedTestCupToken', 'Summer', 'Jane', 'en', self::PATHS, [12, 4, 3000]));
        self::assertTrue(CardVersion::looksValid($version));
        self::assertSame(CardVersion::LENGTH, strlen($version));
    }

    public function testAnythingDrawnChangesTheVersion(): void
    {
        $version = CardVersion::of('2ConnectedTestCupToken', 'Summer', 'Jane', 'en', self::PATHS, [12, 4, 3000]);

        $changed = [
            'a reset link' => CardVersion::of('AnonymousTestCupToken2', 'Summer', 'Jane', 'en', self::PATHS, [12, 4, 3000]),
            'a rename' => CardVersion::of('2ConnectedTestCupToken', 'Winter', 'Jane', 'en', self::PATHS, [12, 4, 3000]),
            'no title' => CardVersion::of('2ConnectedTestCupToken', null, 'Jane', 'en', self::PATHS, [12, 4, 3000]),
            'the owner renamed' => CardVersion::of('2ConnectedTestCupToken', 'Summer', 'Janet', 'en', self::PATHS, [12, 4, 3000]),
            'another language' => CardVersion::of('2ConnectedTestCupToken', 'Summer', 'Jane', 'cs', self::PATHS, [12, 4, 3000]),
            'another cover' => CardVersion::of('2ConnectedTestCupToken', 'Summer', 'Jane', 'en', array_reverse(self::PATHS), [12, 4, 3000]),
            'other counts' => CardVersion::of('2ConnectedTestCupToken', 'Summer', 'Jane', 'en', self::PATHS, [13, 4, 3000]),
        ];

        foreach ($changed as $case => $other) {
            self::assertNotSame($version, $other, $case);
        }

        self::assertCount(count($changed), array_unique($changed));
    }

    public function testOnlyTheDrawnPhotosCount(): void
    {
        self::assertSame(
            CardVersion::of('2ConnectedTestCupToken', 'Summer', 'Jane', 'en', self::PATHS, [12]),
            CardVersion::of('2ConnectedTestCupToken', 'Summer', 'Jane', 'en', [...self::PATHS, 'players/d/5.jpg'], [12]),
        );
    }

    public function testOnlyItsShapeLooksValid(): void
    {
        self::assertTrue(CardVersion::looksValid('0123456789abcdef'));

        foreach (['', '0123456789ABCDEF', '0123456789abcde', '0123456789abcdef0', '../../etc/passwd', "0123456789abcdef\n"] as $version) {
            self::assertFalse(CardVersion::looksValid($version), $version);
        }
    }
}
