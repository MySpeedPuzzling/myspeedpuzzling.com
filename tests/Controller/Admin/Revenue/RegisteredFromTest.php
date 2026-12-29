<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin\Revenue;

use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * "joined June 2025 · web" beside a subscription or a payment (docs/features/revenue.md "The list"): always when, and never
 * "unknown" for an account from before the apps were public. The pages: RevenueDashboardTest, StoreSubscriptionsControllerTest.
 */
final class RegisteredFromTest extends KernelTestCase
{
    public function testWhenAndWhereAPlayerSignedUp(): void
    {
        $twig = self::getContainer()->get(Environment::class);
        self::assertSame('2026-10', TestClock::now()->format('Y-m'), 'The month the rows below are read in.');

        $rows = [
            'old, without a device' => ['2025-06-20 10:00:00', null, 'joined June 2025 · web', 'web'],
            'old, with a device' => ['2026-09-30 10:00:00', 'web_ios', 'joined September 2026 · web on iPhone', 'web_ios'],
            'this month, with a device' => ['2026-10-02 10:00:00', 'ios_app', 'joined 2 Oct · iOS app', 'ios_app'],
            'this month in Prague, still the last one in UTC' => ['2026-09-30 22:30:00', 'android_app', 'joined 1 Oct · Android app', 'android_app'],
            'the last day before the apps, without a device' => ['2026-12-13 22:59:59', null, 'joined December 2026 · web', 'web'],
            'since the apps, without a device' => ['2026-12-13 23:00:00', null, 'joined December 2026 · unknown', 'unknown'],
        ];

        foreach ($rows as $case => [$registeredAt, $device, $words, $said]) {
            $shown = new Crawler($twig->render('admin/_registered_from.html.twig', ['registered_at' => $registeredAt, 'registered_from' => $device]));
            self::assertSame($words, $shown->text(), $case);
            self::assertSame($said, $shown->filter('[data-registered-from]')->attr('data-registered-from'), $case);
            self::assertCount($said === 'unknown' ? 0 : 1, $shown->filter('i.bi'), $case);
        }
    }
}
