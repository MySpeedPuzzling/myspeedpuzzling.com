<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The live bell in the browser (tests/notifications-live-badge-harness.mjs, the real Stimulus; docs/features/
 * notifications.md "Live badge"): the page's own count stays as rendered on connect; what is pushed redraws the badge
 * (news about the reader = a number, "99+" from 100; only new finishes = a dot) and the bell's label. The dropdown ("The dropdown"): every opening loads the list, what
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
        $bell = static fn (string $text, bool $lit, string $label, array $classes = []): array => ['text' => $text, 'badgeHidden' => !$lit, 'countClasses' => $classes, 'boxHighlighted' => $lit, 'label' => $label, 'frameSrc' => null];
        $dot = ['navbar-tool-label-dot'];

        self::assertSame($bell('3', true, 'Notifications, new for you: 3'), self::$result['onConnect'], 'The page\'s own count is not redrawn on connect');
        self::assertSame($bell('5', true, 'Notifications, new for you: 5'), self::$result['pushedFive']);
        self::assertSame($bell('', false, 'Notifications', $dot), self::$result['pushedZero'], 'Nothing new: no badge');
        self::assertSame($bell('99+', true, 'Notifications, new for you: 99+', ['navbar-tool-label-wide']), self::$result['pushedMany']);
        self::assertSame($bell('', true, 'Notifications, new finishes', $dot), self::$result['pushedFinishes'], 'Only new finishes: a dot without a number');
    }

    public function testEveryOpeningLoadsTheListAndWhatWasSeenIsNoLongerMarked(): void
    {
        $src = '/en/notifications-dropdown';

        self::assertSame(['bell' => '99+', 'marked' => 0, 'showNew' => false, 'requests' => 1, 'src' => $src], self::$result['opening']);
        self::assertSame(['bell' => '', 'marked' => 2, 'showNew' => false, 'requests' => 1, 'src' => $src], self::$result['opened']);
        self::assertSame(0, self::$result['closed']['marked'], 'Closed = seen');
        self::assertSame(['bell' => '', 'marked' => 0, 'showNew' => false, 'requests' => 2, 'src' => $src], self::$result['reopening'], 'Asked again with nothing pushed - a push can be missed');
        self::assertSame(3, self::$result['unseen']['marked'], 'Closed before the list arrived: not seen');
        self::assertSame($src . '?since=300', self::$result['unseen']['src']);
        self::assertSame('2', self::$result['closedWhileShowingNew']['bell'], 'Pushed while a closed list loads: not lost');
        self::assertSame($src, self::$result['openedAfterIt']['src'], 'A look that was seen once is over with the closing');
    }

    public function testTheHeadingsAndShowAllFollowTheLook(): void
    {
        self::assertSame(['headings' => ['New for you *', 'New times *', 'Today'], 'times' => ['New: 7 new timesFrom people you follow', true], 'all' => ['Show all, 14 more new', '/en/notifications?since=100']], self::$result['openedAround']);
        self::assertSame(['headings' => ['For you', 'Today'], 'times' => ['Times from people you follow', false], 'all' => ['Show all', '/en/notifications']], self::$result['closedAround'], 'Closed = seen: nothing is called new');
    }

    public function testWhatArrivesOverTheOpenListIsOffered(): void
    {
        self::assertTrue(self::$result['finishArrivedOpen']['showNew'], 'New finishes are offered like news about the reader');
        self::assertSame(['bell' => '1', 'marked' => 0, 'showNew' => true, 'requests' => 2, 'src' => '/en/notifications-dropdown'], self::$result['arrivedOpen']);
        self::assertSame(['bell' => '1', 'marked' => 0, 'showNew' => false, 'requests' => 3, 'src' => '/en/notifications-dropdown?since=200'], self::$result['showNew'], 'The same look: the server keeps its marks');
        self::assertSame('/en/notifications-dropdown?since=200', self::$result['arrivedLoading']['src'], 'A push never drops a load (a frame without src cancels it)');
        self::assertSame(3, self::$result['arrivedLoading']['requests']);
        self::assertSame(4, self::$result['loadedOnce']['requests'], 'It only asks once more');
        self::assertSame(['bell' => '', 'marked' => 2, 'showNew' => false, 'requests' => 4, 'src' => '/en/notifications-dropdown?since=200'], self::$result['loadedTwice']);
    }

    public function testAFailedLoadKeepsTheRowsAndIsTriedAgain(): void
    {
        self::assertNull(self::$result['failed']['src']);
        self::assertSame('/en/notifications-dropdown', self::$result['afterFailure']['src']);
        // Before the first list: the shapes, then "Try again" in their place and never a "Show new" beside it
        self::assertSame(1, self::$result['firstLoading']['shapes']);
        self::assertFalse(self::$result['firstFailed']['showNew']);
        self::assertNull(self::$result['firstFailed']['src'], 'A failed address would load on the next page from the cache');
        self::assertSame('/en/notifications-dropdown', self::$result['firstAgain']['src']);
        self::assertTrue(self::$result['missing']['prevented']);
    }

    public function testAMissedPushIsCaughtUp(): void
    {
        self::assertSame(0, self::$result['backAfterAMoment']['asked']);
        self::assertSame(1, self::$result['backAfterAWhile']['asked']);
        self::assertSame(['navbar-tool-label-dot'], self::$result['backAfterAWhile']['countClasses']);
        self::assertFalse(self::$result['backAfterAWhile']['badgeHidden']);
    }
}
