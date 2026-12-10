<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineCompetitions\Characterisation;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\OnlineTimingAvailability;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;

/**
 * CHARACTERISATION - pins today (2026-12-09, before the join link streams of docs/features/online-competitions/
 * join-link.md) and must stay UNCHANGED through every later stream (contract §5).
 *
 * Which rounds can use online timing. Only solo rounds are pinned: `NotSolo` (pairs and teams refused) is NOT pinned on
 * purpose - stream B removes it (contract §3.3). An in-person event and a pick-K-of-N round stay refused.
 */
final class OnlineTimingAvailabilityCharacterisationTest extends TestCase
{
    public function testAnInPersonEventIsRefused(): void
    {
        self::assertSame(OnlineTimingAvailability::InPersonEvent, OnlineTimingAvailability::of(false, RoundCategory::Solo));
        self::assertSame(OnlineTimingAvailability::InPersonEvent, OnlineTimingAvailability::of(false, RoundCategory::Solo, RoundPuzzleFormat::Pick));
        self::assertFalse(OnlineTimingAvailability::of(false, RoundCategory::Solo)->isAvailable());
    }

    public function testAPickRoundIsRefused(): void
    {
        self::assertSame(OnlineTimingAvailability::PickFormat, OnlineTimingAvailability::of(true, RoundCategory::Solo, RoundPuzzleFormat::Pick));
        self::assertFalse(OnlineTimingAvailability::of(true, RoundCategory::Solo, RoundPuzzleFormat::Pick)->isAvailable());
    }

    public function testASoloRoundOfAnOnlineEventIsAvailable(): void
    {
        self::assertSame(OnlineTimingAvailability::Available, OnlineTimingAvailability::of(true, RoundCategory::Solo));
        self::assertSame(OnlineTimingAvailability::Available, OnlineTimingAvailability::of(true, RoundCategory::Solo, RoundPuzzleFormat::Total));
        self::assertTrue(OnlineTimingAvailability::of(true, RoundCategory::Solo)->isAvailable());
    }
}
