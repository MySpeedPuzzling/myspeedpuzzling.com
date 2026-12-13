<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\LineUpEstimate;
use SpeedPuzzling\Web\Services\PredictionWindowFormatter;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\RecapGroupPredictionCardBuilder;
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
use SpeedPuzzling\Web\Value\LineUpEstimateBasis;
use SpeedPuzzling\Web\Value\RecapPredictionOutcome;

/**
 * The pair/team recap card (D6): the outcome against the frozen prediction's shown window (a rough one: against the
 * estimate, no window, no bar), what it rested on from what the line-up shares, and the next try for its members only
 */
final class RecapGroupPredictionCardBuilderTest extends TestCase
{
    private RecapGroupPredictionCardBuilder $builder;

    protected function setUp(): void
    {
        $timeFormatter = new PuzzlingTimeFormatter();
        $this->builder = new RecapGroupPredictionCardBuilder(new PredictionWindowFormatter($timeFormatter), $timeFormatter);
    }

    public function testAFirmPredictionReadsTheTimeAgainstItsWindow(): void
    {
        $predicted = self::estimate(3600, 3300, 3900, 3000, 4300);

        $inside = $this->builder->build($predicted, 3650, 2, null, true);
        self::assertNotNull($inside);
        self::assertTrue($inside->pair);
        self::assertNotNull($inside->predicted);
        self::assertSame(RecapPredictionOutcome::Inside, $inside->predicted->outcome);
        self::assertFalse($inside->predicted->rough);
        self::assertNotNull($inside->predicted->rangeText);
        self::assertNotNull($inside->predicted->band50Width);
        self::assertNotNull($inside->predicted->dot);

        $ahead = $this->builder->build($predicted, 2400, 3, null, true);
        self::assertNotNull($ahead?->predicted);
        self::assertFalse($ahead->pair, 'Three people: a team');
        self::assertSame(RecapPredictionOutcome::Ahead, $ahead->predicted->outcome);

        $past = $this->builder->build($predicted, 4200, 2, null, true);
        self::assertSame(RecapPredictionOutcome::Past, $past?->predicted?->outcome);
        self::assertFalse($past->predicted->farPast);

        $farPast = $this->builder->build($predicted, 6000, 2, null, true);
        self::assertTrue($farPast?->predicted?->farPast);
    }

    public function testARoughPredictionHasNoWindowAndCountsAMinuteAsRightOn(): void
    {
        $rough = self::estimate(3600, 3300, 3900, 3000, 4300, rough: true);

        $on = $this->builder->build($rough, 3600 + RecapGroupPredictionCardBuilder::ROUGH_INSIDE_SECONDS - 1, 2, null, true);
        self::assertNotNull($on?->predicted);
        self::assertTrue($on->predicted->rough);
        self::assertSame(RecapPredictionOutcome::Inside, $on->predicted->outcome);
        self::assertNull($on->predicted->rangeText, 'No "likely" window for a rough estimate');
        self::assertNull($on->predicted->band50Width);
        self::assertNull($on->predicted->dot);

        self::assertSame(RecapPredictionOutcome::Ahead, $this->builder->build($rough, 3000, 2, null, true)?->predicted?->outcome);
        self::assertSame(RecapPredictionOutcome::Past, $this->builder->build($rough, 4200, 2, null, true)?->predicted?->outcome);
    }

    public function testARoughPredictionSaysWhyWhenTheLineUpHasAGuest(): void
    {
        $rough = self::estimate(3600, 3300, 3900, 3000, 4300, rough: true);

        // A guest: by name - "… you add together" for the line-up, neutral for anybody else
        $guest = $this->builder->build($rough, 3700, 2, null, true, ['Anna']);
        self::assertNotNull($guest?->roughNote);
        self::assertTrue($guest->roughNote->isGuest());
        self::assertSame('recap_prediction.group.rough_guest.one', $guest->roughNote->key);
        self::assertSame(['%name%' => 'Anna'], $guest->roughNote->params);
        self::assertSame('recap_prediction.group.rough_guest_other.one', $this->builder->build($rough, 3700, 2, null, false, ['Anna'])?->roughNote?->key);

        // Several guests: their count; a blank name does not count
        $team = $this->builder->build($rough, 3700, 4, null, true, ['Anna', 'Petr', ' ']);
        self::assertSame('recap_prediction.group.rough_guest.many', $team?->roughNote?->key);
        self::assertSame(['%count%' => 2], $team->roughNote->params);

        // Registered players only (a new line-up, a puzzle without a difficulty): the generic sentence
        $registered = $this->builder->build($rough, 3700, 2, null, true);
        self::assertSame('recap_prediction.group.rough_label', $registered?->roughNote?->key);
        self::assertFalse($registered->roughNote->isGuest());

        // Firm stays firm with a guest: the stored flag decides, the guest only says why
        self::assertNull($this->builder->build(self::estimate(3600, 3300, 3900, 3000, 4300), 3700, 2, null, true, ['Anna'])?->roughNote);
    }

    public function testTheBasisAndTheNextTryAreForTheLineUpOnly(): void
    {
        $predicted = self::estimate(3600, 3300, 3900, 3000, 4300, basis: LineUpEstimateBasis::Together, together: 4);
        $next = self::estimate(3400, 3100, 3700, 2900, 4000);

        $full = $this->builder->build($predicted, 3650, 2, $next, true);
        self::assertNotNull($full);
        self::assertSame('recap_prediction.group.basis.together', $full->basisKey);
        self::assertSame(['%count%' => 4], $full->basisParams);
        self::assertSame($next, $full->nextTry);
        self::assertNotNull($full->nextTryText);
        self::assertNotNull($full->nextTryRangeText);

        $other = $this->builder->build($predicted, 3650, 2, $next, false);
        self::assertNotNull($other?->predicted);
        self::assertSame('', $other->basisKey);
        self::assertSame([], $other->basisParams);
        self::assertNull($other->nextTry, 'Never the next try of a line-up the viewer is not in');

        $roughNext = $this->builder->build(null, 3650, 2, self::estimate(3400, 3100, 3700, 2900, 4000, rough: true), true);
        self::assertNotNull($roughNext);
        self::assertNull($roughNext->predicted, 'Nothing was stored for the time: only the next try');
        self::assertNotNull($roughNext->nextTryText);
        self::assertNull($roughNext->nextTryRangeText, 'A rough next try has no "likely" range');
    }

    public function testNothingToShowIsNoCard(): void
    {
        self::assertNull($this->builder->build(null, 3650, 2, null, true));
        self::assertNull($this->builder->build(self::estimate(3600, 3300, 3900, 3000, 4300), null, 2, null, true), 'A result without a time has no verdict');
        self::assertNull($this->builder->build(null, 3650, 2, self::estimate(3400, 3100, 3700, 2900, 4000), false));
    }

    public function testTheBasisNamesWhatTheLineUpShares(): void
    {
        self::assertSame(['recap_prediction.group.basis.own_time', []], RecapGroupPredictionCardBuilder::basis(self::estimate(1, 1, 1, 1, 1, basis: LineUpEstimateBasis::OwnTime)));
        self::assertSame(['recap_prediction.group.basis.members', []], RecapGroupPredictionCardBuilder::basis(self::estimate(1, 1, 1, 1, 1)));
        self::assertSame(['recap_prediction.group.basis.together', ['%count%' => 1]], RecapGroupPredictionCardBuilder::basis(self::estimate(1, 1, 1, 1, 1, basis: LineUpEstimateBasis::Together)));
    }

    private static function estimate(int $centre, int $low50, int $high50, int $low80, int $high80, bool $rough = false, LineUpEstimateBasis $basis = LineUpEstimateBasis::Members, int $together = 0): LineUpEstimate
    {
        return new LineUpEstimate('puzzle', $centre, $low50, $high50, $low80, $high80, $rough, $basis, $together);
    }
}
