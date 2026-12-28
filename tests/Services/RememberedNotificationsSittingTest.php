<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\RememberedNotificationsSitting;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\NotificationsSitting;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class RememberedNotificationsSittingTest extends TestCase
{
    private const string PLAYER = PlayerFixture::PLAYER_REGULAR;

    /** The page is opened all the time: the session changes with the rows shown, and with the time only every five minutes */
    public function testALookAMomentLaterChangesNothing(): void
    {
        $now = TestClock::now();
        $sitting = NotificationsSitting::begin(self::PLAYER, $now, $now)->looked($now, $now, 'all', 30);

        self::assertSame($sitting->toArray(), $sitting->looked($now, $now->modify('+4 minutes'), 'all', 30)->toArray());
        self::assertNotSame($sitting->toArray(), $sitting->looked($now, $now->modify('+4 minutes'), 'all', 60)->toArray());
        self::assertNotSame($sitting->toArray(), $sitting->looked($now, $now->modify('+5 minutes'), 'all', 30)->toArray());
    }

    public function testItIsOverAfterHalfAnHourWithoutALookAndAfterTwoHoursOfThem(): void
    {
        $now = TestClock::now();
        $sitting = NotificationsSitting::begin(self::PLAYER, $now, $now)->looked($now, $now, 'all', 30);

        self::assertNotNull(NotificationsSitting::goingOn($sitting->toArray(), self::PLAYER, $now->modify('+30 minutes')));
        self::assertNull(NotificationsSitting::goingOn($sitting->toArray(), self::PLAYER, $now->modify('+31 minutes')));

        $lastLook = $sitting->looked($now, $now->modify('+110 minutes'), 'all', 30)->toArray();
        self::assertNotNull(NotificationsSitting::goingOn($lastLook, self::PLAYER, $now->modify('+120 minutes')));
        self::assertNull(NotificationsSitting::goingOn($lastLook, self::PLAYER, $now->modify('+121 minutes')));
        self::assertNull(NotificationsSitting::goingOn($sitting->toArray(), PlayerFixture::PLAYER_ADMIN, $now), 'Somebody else signed in');
        self::assertNull(NotificationsSitting::goingOn(null, self::PLAYER, $now));
    }

    public function testARequestWithoutASessionStartsNone(): void
    {
        $now = TestClock::now();
        $remembered = new RememberedNotificationsSitting();
        $sitting = NotificationsSitting::begin(self::PLAYER, $now, $now);
        $session = new Session(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($session);

        self::assertNull($remembered->of($request, self::PLAYER, $now));
        $remembered->keep($request, $sitting);
        self::assertFalse($session->isStarted());

        $request->cookies->set($session->getName(), 'known');
        $remembered->keep($request, $sitting);
        self::assertSame($sitting->since, $remembered->of($request, self::PLAYER, $now)?->since);
    }
}
