<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\LineUpEstimate;
use SpeedPuzzling\Web\Services\PredictionWindowFormatter;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupRowPrediction;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionZoneBarFactory;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\RecapGroupPredictionCardBuilder;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\RecapTextPicker;
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
use SpeedPuzzling\Web\Value\LineUpEstimateBasis;
use SpeedPuzzling\Web\Value\PredictionZone;
use SpeedPuzzling\Web\Value\RecapTextSet;

/**
 * The pair/team recap card (D6): the outcome against the frozen prediction's shown window (a rough one: against
 * the wider range, no bar), what it rested on from what the line-up shares, and the next try for its members only
 */
final class RecapGroupPredictionCardBuilderTest extends TestCase
{
    private RecapGroupPredictionCardBuilder $builder;

    protected function setUp(): void
    {
        $timeFormatter = new PuzzlingTimeFormatter();
        $windowFormatter = new PredictionWindowFormatter($timeFormatter);
        $this->builder = new RecapGroupPredictionCardBuilder($windowFormatter, $timeFormatter, new PredictionZoneBarFactory($windowFormatter), new RecapTextPicker());
    }

    public function testAFirmPredictionReadsTheTimeAgainstItsZones(): void
    {
        $predicted = self::estimate(3600, 3300, 3900, 3000, 4300, together: 6);

        foreach ([[2400, PredictionZone::Wow], [3200, PredictionZone::Great], [3650, PredictionZone::Pace], [4200, PredictionZone::Within], [6000, PredictionZone::Long]] as [$time, $zone]) {
            $card = $this->builder->build($predicted, $time, 2, null, true)?->predicted;
            self::assertNotNull($card);
            self::assertSame($zone, $card->zone);
            self::assertSame(RecapTextSet::ofZone($zone), $card->textSet);
            self::assertFalse($card->rough);
            self::assertSame('55–65 min', str_replace(["\u{2060}", "\u{00A0}"], ['', ' '], $card->rangeText));
            self::assertNotNull($card->bar?->dot);
            self::assertSame(7, $card->nthTogether, 'This one included');
            // Never a text that speaks to one player
            self::assertStringNotContainsString('_you', $card->headlineKey . $card->messageKey);
        }

        self::assertTrue($this->builder->build($predicted, 3650, 2, null, true)?->pair);
        self::assertFalse($this->builder->build($predicted, 3650, 3, null, true)?->pair, 'Three people: a team');
    }

    public function testARoughPredictionIsReadAgainstItsWiderRangeAndAShortGuessIsOurMistake(): void
    {
        // Shown as 50-70 min
        $rough = self::estimate(3600, 3300, 3900, 3000, 4200, rough: true);

        foreach ([[2999, RecapTextSet::Great], [3000, RecapTextSet::Within], [3900, RecapTextSet::Within], [4200, RecapTextSet::Within], [4201, RecapTextSet::RoughGuess]] as [$time, $textSet]) {
            $card = $this->builder->build($rough, $time, 2, null, true)?->predicted;
            self::assertNotNull($card);
            self::assertTrue($card->rough);
            self::assertSame($textSet, $card->textSet, $time . ' s');
            self::assertSame('50–70 min', $card->rangeText, 'the range the puzzle page shows');
            self::assertNull($card->zone);
            self::assertNull($card->bar);
            self::assertNull($card->nthTogether);
        }
    }

    public function testAnybodyOutsideTheLineUpIsNotAddressed(): void
    {
        $other = $this->builder->build(self::estimate(3600, 3300, 3900, 3000, 4300, together: 6), 4200, 2, null, false)?->predicted;

        self::assertNotNull($other);
        self::assertNull($other->textSet);
        self::assertNull($other->headlineKey);
        self::assertNull($other->messageKey);
        self::assertNull($other->nthTogether);
        self::assertNotNull($other->bar);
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

        // Registered players only: a new line-up has few results together
        $registered = $this->builder->build($rough, 3700, 2, null, true);
        self::assertSame('recap_prediction.group.rough_why.together', $registered?->roughNote?->key);
        self::assertFalse($registered->roughNote->isGuest());

        // Firm stays firm with a guest: the stored flag decides, the guest only says why
        self::assertNull($this->builder->build(self::estimate(3600, 3300, 3900, 3000, 4300), 3700, 2, null, true, ['Anna'])?->roughNote);
    }

    /**
     * One reason, never "this or that", and the count once (Jan 2026-12-16: "too few results together or on this puzzle"
     * above "Puzzle number 212 together!" above "Based on your 211 results together")
     */
    public function testAWellKnownPairHearsThatThePuzzleIsTheReason(): void
    {
        $estimate = static fn (bool $byPuzzle, int $together): LineUpEstimate => new LineUpEstimate('puzzle', 3600, 3300, 3900, 3000, 4300, true, LineUpEstimateBasis::Together, $together, $byPuzzle);

        $card = $this->builder->build($estimate(true, 211), 3700, 2, null, true);
        self::assertSame('recap_prediction.group.rough_why.puzzle', $card?->roughNote?->key);
        self::assertSame(212, $card->predicted?->nthTogether);
        self::assertSame('', $card->basisKey, '"number 212 together" has said it');

        self::assertSame('puzzle', $this->builder->build($estimate(true, 211), 3700, 2, null, true, ['Anna'])?->roughNote?->reason, 'a guest known from 211 results is not the reason');
        self::assertSame('together', $this->builder->build($estimate(false, 3), 3700, 2, null, true)?->roughNote?->reason);
        self::assertSame('other', $this->builder->build($estimate(false, 40), 3700, 3, null, true)?->roughNote?->reason, 'no reason is better than a wrong one');
    }

    #[TestWith(['first|e10+|u0|none|2|firm', true])]
    #[TestWith(['first|e1-2|u0|none|2|firm', true])]
    #[TestWith(['first|e10+|u2|none|4|rough', true])]
    #[TestWith(['first|e0|u1|none|2|rough', false])]
    #[TestWith(['first|e10+|u2|shrunk|3|rough', false])]
    #[TestWith(['own|e10+|u0|none|2|rough', false])]
    #[TestWith([null, false])]
    public function testThePuzzleIsTheReasonOnlyWhereNothingElseIs(null|string $bucket, bool $byPuzzle): void
    {
        self::assertSame($byPuzzle, GroupRowPrediction::bucketIsRoughByPuzzle($bucket));
    }

    public function testTheBasisAndTheNextTryAreForTheLineUpOnly(): void
    {
        $predicted = self::estimate(3600, 3300, 3900, 3000, 4300, basis: LineUpEstimateBasis::Together, together: 4);
        $next = self::estimate(3400, 3100, 3700, 2900, 4000);

        $full = $this->builder->build($predicted, 3650, 2, $next, true);
        self::assertNotNull($full);
        self::assertSame('', $full->basisKey, 'the count stands above it already');
        self::assertSame(5, $full->predicted?->nthTogether);
        self::assertSame('recap_prediction.group.basis.members', $this->builder->build(self::estimate(3600, 3300, 3900, 3000, 4300), 3650, 2, $next, true)?->basisKey);
        self::assertSame($next, $full->nextTry);
        self::assertNotNull($full->nextTryRangeText);

        $other = $this->builder->build($predicted, 3650, 2, $next, false);
        self::assertNotNull($other?->predicted);
        self::assertSame('', $other->basisKey);
        self::assertSame([], $other->basisParams);
        self::assertNull($other->nextTry, 'Never the next try of a line-up the viewer is not in');

        $roughNext = $this->builder->build(null, 3650, 2, self::estimate(3400, 3100, 3700, 2900, 4000, rough: true), true);
        self::assertNotNull($roughNext);
        self::assertNull($roughNext->predicted, 'Nothing was stored for the time: only the next try');
        self::assertNotNull($roughNext->nextTryRangeText, 'A rough next try shows the wider range');
        self::assertNotSame($full->nextTryRangeText, $roughNext->nextTryRangeText);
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
