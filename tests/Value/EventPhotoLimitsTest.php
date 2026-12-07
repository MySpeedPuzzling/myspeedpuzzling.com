<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\EventPhotoLimits;

final class EventPhotoLimitsTest extends TestCase
{
    private const string EVENT = '018d0003-0000-0000-0000-00000000000a';

    public function testBothKindsLiveUnderTheEventWithNoPlayerInThePath(): void
    {
        $official = EventPhotoLimits::pathForOfficial(strtoupper(self::EVENT));
        $community = EventPhotoLimits::pathForCommunity(self::EVENT);

        self::assertMatchesRegularExpression('~^competitions/' . self::EVENT . '/photos/[0-9a-f-]{36}\.jpg$~', $official);
        self::assertMatchesRegularExpression('~^competitions/' . self::EVENT . '/community/[0-9a-f-]{36}\.jpg$~', $community);
        self::assertTrue(EventPhotoLimits::isEventPhotoPath($official));
        self::assertTrue(EventPhotoLimits::isEventPhotoPath($community));
        self::assertNotSame($community, EventPhotoLimits::pathForCommunity(self::EVENT), 'A fresh name every time');
    }

    public function testAnEventPhotoBelongsToAnEvent(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        EventPhotoLimits::pathForCommunity('../players');
    }

    #[DataProvider('provideOtherObjects')]
    public function testNothingElseCountsAsAnEventPhoto(string $path): void
    {
        self::assertFalse(EventPhotoLimits::isEventPhotoPath($path));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideOtherObjects(): iterable
    {
        yield 'an event logo' => ['competitions/' . self::EVENT . '-1700000000.png'];
        yield 'a display picture' => ['competition-displays/' . self::EVENT . '/018d0003-0000-0000-0000-00000000000b.jpg'];
        yield 'a result photo' => ['players/018d0000-0000-0000-0000-000000000001/018d0003-0000-0000-0000-00000000000b.jpg'];
        yield 'another directory of the event' => ['competitions/' . self::EVENT . '/sections/018d0003-0000-0000-0000-00000000000b.jpg'];
        yield 'a path climbing out' => ['competitions/' . self::EVENT . '/photos/../../players/x.jpg'];
        yield 'not a jpeg' => ['competitions/' . self::EVENT . '/photos/018d0003-0000-0000-0000-00000000000b.png'];
        yield 'a trailing newline' => ['competitions/' . self::EVENT . "/photos/018d0003-0000-0000-0000-00000000000b.jpg\n"];
    }
}
