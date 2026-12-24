<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\BroadcastOverlays;
use SpeedPuzzling\Web\Value\StageSource;

/**
 * What the Broadcast's director chose beside the scene (venue-parts.md §3 "As built: B"): the overlays with their
 * defaults, and whom of the Stage the director hid - kept in the row, never in what a page gets.
 */
final class BroadcastOverlaysTest extends TestCase
{
    public function testDefaultsAndStoredValues(): void
    {
        self::assertSame(BroadcastOverlays::DEFAULTS, BroadcastOverlays::fromStored([])->answer());
        // Anything unknown or of another type is skipped, never an error
        $show = BroadcastOverlays::fromStored(['clock' => true, 'name' => 'yes', 'ticker' => true, 'hidden' => 'nobody']);
        self::assertSame([...BroadcastOverlays::DEFAULTS, 'clock' => true], $show->answer());
        self::assertTrue($show->isOn('clock'));
        self::assertFalse($show->isOn('ticker'));
        self::assertSame($show, $show->with('ticker', true));
    }

    public function testTheHiddenStayInTheRowAndNeverInTheAnswer(): void
    {
        $host = StageSource::host('018d0000-0000-0000-0000-000000000003');
        $guest = StageSource::participant('018d0050-0000-0000-0000-000000000011');
        $show = BroadcastOverlays::fromStored([])->hiding($host, true)->hiding($guest, true)->hiding($host, true)->with('soon', true);

        self::assertTrue($show->isHidden($host));
        self::assertTrue($show->isHidden($guest));
        self::assertCount(2, $show->hidden, 'hidden once');

        // Stored and read back: the same choice
        $again = BroadcastOverlays::fromStored($show->toStored());
        self::assertTrue($again->isHidden($host));
        self::assertTrue($again->isOn('soon'));

        // The answer: the overlays alone, no id of ours
        self::assertSame(BroadcastOverlays::NAMES, array_keys($again->answer()));
        self::assertStringNotContainsString('018d', json_encode($again->answer(), JSON_THROW_ON_ERROR));

        $shownAgain = $again->hiding($host, false);
        self::assertFalse($shownAgain->isHidden($host));
        self::assertTrue($shownAgain->isHidden($guest));
    }
}
