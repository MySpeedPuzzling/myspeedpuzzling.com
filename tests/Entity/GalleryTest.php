<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Entity;

use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Gallery;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\GallerySource;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use SpeedPuzzling\Web\Value\OnlineToken;

/**
 * docs/features/galleries.md §2.2, D15: the token changes only on the way into "Anyone with the link" (or a reset), and
 * the old one comes back only right after a stop.
 */
final class GalleryTest extends TestCase
{
    public function testEnteringTheLinkTakesANewTokenProfileToLinkNeverKeepsTheOldOne(): void
    {
        $gallery = $this->album(GalleryVisibility::Profile);
        $shownOnTheProfile = $gallery->shareToken;
        $new = OnlineToken::generate();

        $gallery->changeVisibility(GalleryVisibility::Link, false, $new, TestClock::now());

        self::assertSame($new, $gallery->shareToken);
        self::assertNotSame($shownOnTheProfile, $gallery->shareToken);
        self::assertNull($gallery->linkStoppedAt);
    }

    public function testTheOldLinkComesBackOnlyRightAfterAStop(): void
    {
        $gallery = $this->album(GalleryVisibility::Link);
        $link = $gallery->shareToken;

        $gallery->changeVisibility(GalleryVisibility::OnlyMe, false, null, TestClock::now());
        self::assertNotNull($gallery->linkStoppedAt);

        $gallery->changeVisibility(GalleryVisibility::Link, false, null, TestClock::now());
        self::assertSame($link, $gallery->shareToken, 'Use the old link again');
        self::assertNull($gallery->linkStoppedAt);

        $gallery->changeVisibility(GalleryVisibility::Profile, false, null, TestClock::now());
        self::assertNull($gallery->linkStoppedAt, 'Any other change forgets the stop');

        $this->expectException(\LogicException::class);
        $gallery->changeVisibility(GalleryVisibility::Link, false, null, TestClock::now());
    }

    public function testStayingStoppedKeepsTheOldLink(): void
    {
        $gallery = $this->album(GalleryVisibility::Link);
        $link = $gallery->shareToken;
        $gallery->changeVisibility(GalleryVisibility::OnlyMe, false, null, TestClock::now());
        $stoppedAt = $gallery->linkStoppedAt;

        // A second "Stop sharing" (or the same form sent twice) changes nothing
        $gallery->changeVisibility(GalleryVisibility::OnlyMe, false, null, TestClock::now()->modify('+1 hour'));
        self::assertSame($stoppedAt, $gallery->linkStoppedAt);

        $gallery->changeVisibility(GalleryVisibility::Link, false, null, TestClock::now());
        self::assertSame($link, $gallery->shareToken, 'Use the old link again');
    }

    public function testAResetForgetsTheStopAndTheOldToken(): void
    {
        $gallery = $this->album(GalleryVisibility::Link);
        $gallery->changeVisibility(GalleryVisibility::OnlyMe, false, null, TestClock::now());
        $new = OnlineToken::generate();

        $gallery->resetLink($new, TestClock::now());

        self::assertSame($new, $gallery->shareToken);
        self::assertNull($gallery->linkStoppedAt);
    }

    public function testThePrivateOwnersConfirmationHoldsOnlyWhileTheLinkDoes(): void
    {
        $gallery = $this->album(GalleryVisibility::OnlyMe);
        $gallery->changeVisibility(GalleryVisibility::Link, true, OnlineToken::generate(), TestClock::now());
        self::assertTrue($gallery->linkSharedWhilePrivate);

        $gallery->changeVisibility(GalleryVisibility::Link, false, null, TestClock::now());
        self::assertTrue($gallery->linkSharedWhilePrivate, 'Staying on the link keeps it');

        $gallery->changeVisibility(GalleryVisibility::Profile, false, null, TestClock::now());
        self::assertFalse($gallery->linkSharedWhilePrivate);
    }

    public function testThePhotoWallIsSharedByLinkOrNotAtAll(): void
    {
        $wall = new Gallery(Uuid::uuid7(), $this->owner(), GallerySource::PhotoWall, null, null, GalleryVisibility::Link, OnlineToken::generate(), false, TestClock::now());
        $wall->changeVisibility(GalleryVisibility::OnlyMe, false, null, TestClock::now());

        $this->expectException(\LogicException::class);
        $wall->changeVisibility(GalleryVisibility::Profile, false, null, TestClock::now());
    }

    public function testAMalformedTokenIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->album(GalleryVisibility::Link)->resetLink('short', TestClock::now());
    }

    private function album(GalleryVisibility $visibility): Gallery
    {
        return new Gallery(Uuid::uuid7(), $this->owner(), GallerySource::Album, 'Wasgij', null, $visibility, OnlineToken::generate(), false, TestClock::now());
    }

    private function owner(): Player
    {
        return new Player(Uuid::uuid7(), 'OWNER1', null, 'Owner', TestClock::now());
    }
}
