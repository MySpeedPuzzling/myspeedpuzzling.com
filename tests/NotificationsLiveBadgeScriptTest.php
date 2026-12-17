<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The live bell in the browser (tests/notifications-live-badge-harness.mjs, the real Stimulus; docs/features/
 * notifications.md "Live badge"): the page's own count stays as rendered on connect; a pushed count redraws the badge,
 * its colours and the bell's label, "99+" from 100. The dropdown ("The dropdown"): every opening loads the list, what
 * was seen loses its marks, a push over the open list offers "Show new" and never drops a load, and a missed push is
 * asked for when the page is shown again.
 */
final class NotificationsLiveBadgeScriptTest extends TestCase
{
    /** @var array<string, array<string, mixed>> */
    private static array $result = [];

    public static function setUpBeforeClass(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/notifications-live-badge-harness.mjs']);
        $process->mustRun();

        /** @var array<string, array<string, mixed>> $result */
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::$result = $result;
    }

    public function testAPushedCountRedrawsTheBell(): void
    {
        self::assertSame(['text' => '3', 'badgeHidden' => false, 'countClasses' => [], 'boxHighlighted' => true, 'label' => 'Notifications (3)', 'frameSrc' => null], self::$result['onConnect'], 'The page\'s own count is not redrawn on connect');
        self::assertSame(['text' => '5', 'badgeHidden' => false, 'countClasses' => [], 'boxHighlighted' => true, 'label' => 'Notifications (5)', 'frameSrc' => null], self::$result['pushedFive']);
        self::assertSame(['text' => '0', 'badgeHidden' => true, 'countClasses' => [], 'boxHighlighted' => false, 'label' => 'Notifications (0)', 'frameSrc' => null], self::$result['pushedZero'], 'Everything read: no badge');
        self::assertSame(['text' => '99+', 'badgeHidden' => false, 'countClasses' => ['navbar-tool-label-wide'], 'boxHighlighted' => true, 'label' => 'Notifications (99+)', 'frameSrc' => null], self::$result['pushedMany']);
    }

    public function testEveryOpeningLoadsTheListAndWhatWasSeenIsNoLongerMarked(): void
    {
        $src = '/en/notifications-dropdown';

        self::assertSame(['bell' => '99+', 'marked' => 0, 'showNew' => false, 'requests' => 1, 'src' => $src], self::$result['opening']);
        self::assertSame(['bell' => '0', 'marked' => 2, 'showNew' => false, 'requests' => 1, 'src' => $src], self::$result['opened']);
        self::assertSame(0, self::$result['closed']['marked'], 'Closed = seen');
        self::assertSame(['bell' => '0', 'marked' => 0, 'showNew' => false, 'requests' => 2, 'src' => $src], self::$result['reopening'], 'Asked again with nothing pushed - a push can be missed');
        self::assertSame(3, self::$result['unseen']['marked'], 'Closed before the list arrived: not seen');
        self::assertSame($src . '?since=300', self::$result['unseen']['src']);
        self::assertSame('2', self::$result['closedWhileShowingNew']['bell'], 'Pushed while a closed list loads: not lost');
        self::assertSame($src, self::$result['openedAfterIt']['src'], 'A look that was seen once is over with the closing');
    }

    public function testWhatArrivesOverTheOpenListIsOffered(): void
    {
        self::assertSame(['bell' => '1', 'marked' => 0, 'showNew' => true, 'requests' => 2, 'src' => '/en/notifications-dropdown'], self::$result['arrivedOpen']);
        self::assertSame(['bell' => '1', 'marked' => 0, 'showNew' => false, 'requests' => 3, 'src' => '/en/notifications-dropdown?since=200'], self::$result['showNew'], 'The same look: the server keeps its marks');
        self::assertSame('/en/notifications-dropdown?since=200', self::$result['arrivedLoading']['src'], 'A push never drops a load (a frame without src cancels it)');
        self::assertSame(3, self::$result['arrivedLoading']['requests']);
        self::assertSame(4, self::$result['loadedOnce']['requests'], 'It only asks once more');
        self::assertSame(['bell' => '0', 'marked' => 2, 'showNew' => false, 'requests' => 4, 'src' => '/en/notifications-dropdown?since=200'], self::$result['loadedTwice']);
    }

    public function testAFailedLoadKeepsTheRowsAndIsTriedAgain(): void
    {
        self::assertNull(self::$result['failed']['src']);
        self::assertSame('/en/notifications-dropdown', self::$result['afterFailure']['src']);
        self::assertSame(['spinner' => true, 'tryAgain' => false], self::$result['firstLoading']);
        self::assertSame(['spinner' => false, 'tryAgain' => true], self::$result['firstFailed'], 'No spinner that never ends');
        self::assertTrue(self::$result['missing']['prevented']);
    }

    public function testAMissedPushIsCaughtUp(): void
    {
        self::assertSame(0, self::$result['backAfterAMoment']['asked']);
        self::assertSame(1, self::$result['backAfterAWhile']['asked']);
        self::assertSame('4', self::$result['backAfterAWhile']['bell']);
    }
}
