<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The live bell in the browser (tests/notifications-live-badge-harness.mjs, the real Stimulus; docs/features/
 * notifications.md "Live badge"): the page's own count stays as rendered on connect; a pushed count redraws the badge,
 * its colours and the bell's label; above 0 a loaded list becomes stale (its src dropped), a 0 keeps it; "99+" from 100.
 */
final class NotificationsLiveBadgeScriptTest extends TestCase
{
    public function testAPushedCountRedrawsTheBell(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/notifications-live-badge-harness.mjs']);
        $process->mustRun();

        /** @var array<string, array{text: string, badgeHidden: bool, countClasses: list<string>, boxHighlighted: bool, label: string, frameSrc: null|string}> $result */
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(['text' => '3', 'badgeHidden' => false, 'countClasses' => [], 'boxHighlighted' => true, 'label' => 'Notifications (3)', 'frameSrc' => null], $result['onConnect'], 'The page\'s own count is not redrawn on connect');

        self::assertSame(['text' => '5', 'badgeHidden' => false, 'countClasses' => [], 'boxHighlighted' => true, 'label' => 'Notifications (5)', 'frameSrc' => null], $result['pushedFive'], 'Something new: drawn, and the loaded list is stale');

        self::assertSame(['text' => '0', 'badgeHidden' => true, 'countClasses' => [], 'boxHighlighted' => false, 'label' => 'Notifications (0)', 'frameSrc' => '/en/notifications-dropdown'], $result['pushedZero'], 'Everything read: no badge, the list kept');

        self::assertSame('99+', $result['pushedMany']['text']);
        self::assertFalse($result['pushedMany']['badgeHidden']);
        self::assertSame(['navbar-tool-label-wide'], $result['pushedMany']['countClasses']);
        self::assertSame('Notifications (99+)', $result['pushedMany']['label']);
    }
}
