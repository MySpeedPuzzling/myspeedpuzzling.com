<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\GalleryLimits;
use SpeedPuzzling\Web\Value\GalleryVisibility;

final class GalleryLimitsTest extends TestCase
{
    public function testFreePlayersMakeThreeAlbumsMembersAsManyAsTheyLike(): void
    {
        self::assertSame(3, GalleryLimits::forMembership(false));
        self::assertNull(GalleryLimits::forMembership(true));
    }

    public function testOnlyOnlyMeIsNotShared(): void
    {
        self::assertFalse(GalleryVisibility::OnlyMe->isShared());
        self::assertTrue(GalleryVisibility::Chosen->isShared());
        self::assertTrue(GalleryVisibility::Link->isShared());
        self::assertTrue(GalleryVisibility::Profile->isShared());
    }
}
