<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\RecapGoodNewsFacts;
use SpeedPuzzling\Web\Results\RecapPredictionCard;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PredictionWindowFormatter;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionZoneBarFactory;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\RecapGoodNewsPicker;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\RecapPredictionCardBuilder;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\RecapTextPicker;
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
use SpeedPuzzling\Web\Value\DifficultySource;
use SpeedPuzzling\Web\Value\PaceSource;
use SpeedPuzzling\Web\Value\PredictionBasis;
use SpeedPuzzling\Web\Value\PredictionZone;
use SpeedPuzzling\Web\Value\PuzzlingBreak;
use SpeedPuzzling\Web\Value\RecapTextSet;
use SpeedPuzzling\Web\Value\ShownPredictionModel;

final class RecapPredictionCardBuilderTest extends TestCase
{
    private RecapPredictionCardBuilder $builder;

    protected function setUp(): void
    {
        $timeFormatter = new PuzzlingTimeFormatter();
        $windowFormatter = new PredictionWindowFormatter($timeFormatter);
        $this->builder = new RecapPredictionCardBuilder(
            $windowFormatter,
            $timeFormatter,
            new PredictionZoneBarFactory($windowFormatter),
            new RecapTextPicker(),
            new RecapGoodNewsPicker($windowFormatter),
        );
    }

    public function testTheZoneOfTheTimePicksTheTexts(): void
    {
        // 31-36 min likely, 28-40 min the whole range
        $prediction = new TimePredictionResult(2040, 1860, 2160, 1.0, range80LowSeconds: 1680, range80HighSeconds: 2400);

        foreach ([[1500, PredictionZone::Wow], [1700, PredictionZone::Great], [2122, PredictionZone::Pace], [2203, PredictionZone::Within], [3000, PredictionZone::Long]] as [$time, $zone]) {
            $card = $this->card($prediction, $time);
            self::assertSame($zone, $card->zone);
            self::assertSame(RecapTextSet::ofZone($zone), $card->textSet);
            self::assertStringStartsWith(RecapTextPicker::PREFIX . $zone->value . '.headline', (string) $card->headlineKey);
            self::assertStringStartsWith(RecapTextPicker::PREFIX . $zone->value . '.message', (string) $card->messageKey);
            self::assertSame('31–36 min', $card->rangeText);
            self::assertSame($zone === PredictionZone::Within ? '40 min' : null, $card->slowerLimitText);
            self::assertSame($zone->isOnPaceOrFaster(), $card->bar->dotIsOnPaceOrFaster);
        }
    }

    public function testASolveAddedLaterGetsNoVerdict(): void
    {
        $card = $this->card(new TimePredictionResult(2040, 1860, 2160, 1.0), 3000, backDated: true, facts: new RecapGoodNewsFacts(suspicious: false, firstTry: false, previousBest: 3500, nthResult: 100));

        self::assertTrue($card->backDated);
        self::assertSame(RecapTextSet::BackDated, $card->textSet);
        self::assertNull($card->goodNews);
    }

    public function testAPersonalBestTakesTheHeadlineOnlyWhereTheZoneIsSlow(): void
    {
        $prediction = new TimePredictionResult(2040, 1860, 2160, 1.0, isPersonalized: true, personalSolveCount: 2, predictedAttemptNumber: 3, lastTimeSeconds: 2600, range80LowSeconds: 1680, range80HighSeconds: 2400);
        $facts = new RecapGoodNewsFacts(suspicious: false, firstTry: false, previousBest: 2500, previousLast: 2600, previousFirst: 2700);

        $slow = $this->card($prediction, 2450, facts: $facts);
        self::assertSame(RecapTextSet::PersonalBest, $slow->textSet);
        self::assertSame(PredictionZone::Long, $slow->zone);
        self::assertSame('recap_prediction.good_news.previous_best', $slow->goodNews?->key);

        $fast = $this->card($prediction, 1700, facts: $facts);
        self::assertSame(RecapTextSet::Great, $fast->textSet);
        self::assertSame('recap_prediction.good_news.personal_best', $fast->goodNews?->key);
    }

    public function testATimeWaitingForVerificationGetsNoJokesAboutItsSpeed(): void
    {
        $prediction = new TimePredictionResult(2040, 1860, 2160, 1.0, range80LowSeconds: 1680, range80HighSeconds: 2400);

        self::assertSame(RecapTextSet::Great, $this->card($prediction, 600, facts: new RecapGoodNewsFacts(suspicious: true, firstTry: true))->textSet);
        self::assertSame(RecapTextSet::Wow, $this->card($prediction, 600, facts: new RecapGoodNewsFacts(suspicious: false, firstTry: true))->textSet);
    }

    public function testAPlayerWithAnUnboxedTimeIsNotOnTheirFirstTry(): void
    {
        $prediction = new TimePredictionResult(2040, 1860, 2160, 1.0, range80LowSeconds: 1680, range80HighSeconds: 2400);

        self::assertTrue($this->card($prediction, 2000, facts: new RecapGoodNewsFacts(suspicious: false, firstTry: true))->firstTry);
        self::assertFalse($this->card($prediction, 2000, facts: new RecapGoodNewsFacts(suspicious: false, firstTry: false, previousBest: 5400))->firstTry);
    }

    public function testAnotherMemberGetsNumbersOnly(): void
    {
        $prediction = new TimePredictionResult(2040, 1860, 2160, 1.0, isPersonalized: true, personalSolveCount: 2, predictedAttemptNumber: 3, lastTimeSeconds: 2600);
        $card = $this->builder->build($prediction, 2450, 500, false, PredictionBasis::none(), new RecapGoodNewsFacts(suspicious: false, firstTry: false, previousBest: 2500), nextTry: $prediction, full: false);

        self::assertNull($card->textSet);
        self::assertNull($card->headlineKey);
        self::assertNull($card->messageKey);
        self::assertNull($card->goodNews);
        self::assertSame([], $card->facts);
        self::assertNull($card->nextTry);
        self::assertNull($card->nextTryText);
    }

    public function testBasisFollowsWhatThePredictionRestedOn(): void
    {
        $firstTry = new TimePredictionResult(2040, 1860, 2160, 1.0);

        self::assertSame(
            ['recap_prediction.basis.solves', ['%pieces%' => 500, '%count%' => 9]],
            RecapPredictionCardBuilder::basis($firstTry, new PredictionBasis(3, DifficultySource::Solves, 9, PaceSource::Own, 1.0), 500),
        );
        self::assertSame(
            ['recap_prediction.basis.shrunk_other_sizes', []],
            RecapPredictionCardBuilder::basis($firstTry, new PredictionBasis(3, DifficultySource::Shrunk, 2, PaceSource::Interpolated, 1.0), 500),
        );
        self::assertSame(
            ['recap_prediction.basis.general', []],
            RecapPredictionCardBuilder::basis($firstTry, PredictionBasis::none(), 500),
        );
        self::assertSame(
            ['recap_prediction.basis.personal', ['%count%' => 3]],
            RecapPredictionCardBuilder::basis(new TimePredictionResult(2040, 1860, 2160, 1.0, isPersonalized: true, personalSolveCount: 3, predictedAttemptNumber: 4), PredictionBasis::none(), 500),
        );
    }

    public function testOnlyTheCandidatesFirstTriesAreTuned(): void
    {
        $candidate = new PredictionBasis(ShownPredictionModel::CANDIDATE_VERSION, DifficultySource::Solves, 9, PaceSource::Own, 1.0);

        self::assertTrue($this->card(new TimePredictionResult(2040, 1860, 2160, 1.0), 2000, basis: $candidate)->tuned);
        self::assertFalse($this->card(new TimePredictionResult(2040, 1860, 2160, 1.0, isPersonalized: true, personalSolveCount: 1, predictedAttemptNumber: 2), 2000, basis: $candidate)->tuned);
        self::assertFalse($this->card(new TimePredictionResult(2040, 1860, 2160, 1.0), 2000, basis: new PredictionBasis(3, DifficultySource::Solves, 9, PaceSource::Own, 1.0))->tuned);
    }

    public function testTheFactsSayWhatItRestedOnAndBothRanges(): void
    {
        $keys = static fn (RecapPredictionCard $card): array => array_map(static fn ($fact): string => str_replace('recap_prediction.fact.', '', $fact->labelKey), $card->facts);
        $basis = new PredictionBasis(3, DifficultySource::Solves, 9, PaceSource::Own, 1.2);

        $firstTry = $this->card(new TimePredictionResult(2040, 1860, 2160, 1.2, range80LowSeconds: 1680, range80HighSeconds: 2400), 2000, basis: $basis);
        self::assertSame(['difficulty', 'pace_range', 'whole_range'], $keys($firstTry));
        self::assertSame('recap_prediction.fact.harder_value', $firstTry->facts[0]->value);
        self::assertSame(20, $firstTry->facts[0]->params['%percent%'] ?? null);
        self::assertSame('28–40 min', $firstTry->facts[2]->value);

        // A model without the whole range (before v3) says the likely one only
        self::assertSame(['difficulty', 'pace_range'], $keys($this->card(new TimePredictionResult(2040, 1860, 2160, 1.2), 2000, basis: $basis)));

        $repeat = $this->card(new TimePredictionResult(2040, 1860, 2160, 1.0, isPersonalized: true, personalSolveCount: 1, predictedAttemptNumber: 2, lastTimeSeconds: 2400), 2000);
        self::assertSame(['first_time', 'expected_gain', 'pace_range'], $keys($repeat));
    }

    public function testALongBreakIsSaidAndGreeted(): void
    {
        $repeat = new TimePredictionResult(2989, 2820, 3120, 1.0, isPersonalized: true, personalSolveCount: 3, predictedAttemptNumber: 4, lastTimeSeconds: 2969, range80LowSeconds: 2640, range80HighSeconds: 3300);
        $card = fn (int $time, string $last, null|int $version = ShownPredictionModel::CORRECTED_REPEAT_VERSION, bool $full = true, null|RecapGoodNewsFacts $facts = null): RecapPredictionCard => $this->builder->build(
            $repeat,
            $time,
            500,
            false,
            new PredictionBasis($version, null, null, null, null),
            $facts,
            new DateTimeImmutable($last),
            full: $full,
            solvedAt: new DateTimeImmutable('2026-12-14 20:00'),
        );

        // Past the likely range after four months: glad to see the player back, and the break was counted in
        $back = $card(3281, '2026-08-03 18:00');
        self::assertSame(RecapTextSet::AfterBreak, $back->textSet);
        self::assertSame(4, $back->break?->months);
        self::assertSame('recap_prediction.break.months', $back->break->translationKey());

        // On pace the zone speaks, the break is still said; a personal best is the better news
        self::assertSame(RecapTextSet::Pace, $card(2900, '2026-08-03 18:00')->textSet);
        self::assertSame(4, $card(2900, '2026-08-03 18:00')->break?->months);
        self::assertSame(RecapTextSet::PersonalBest, $card(3281, '2026-08-03 18:00', facts: new RecapGoodNewsFacts(suspicious: false, firstTry: false, previousBest: 3500, nthResult: 100))->textSet);

        // Months up to 12, then the whole years it is more than
        $year = $card(3281, '2025-12-10 18:00')->break;
        self::assertSame(['recap_prediction.break.months', 12], [$year?->translationKey(), $year?->count()]);
        $years = $card(3281, '2024-11-01 18:00')->break;
        self::assertSame(['recap_prediction.break.years', 2], [$years?->translationKey(), $years?->count()]);
        self::assertSame(1, $card(3281, '2024-12-10 18:00')->break?->count(), '24 months: more than a year, not more than 2');

        // Under two months an ordinary repeat
        self::assertSame([RecapTextSet::Within, null], [$card(3281, '2026-10-20 18:00')->textSet, $card(3281, '2026-10-20 18:00')->break]);

        // Every model that counts the break says it (v8 - v11)
        foreach (ShownPredictionModel::BREAK_COUNTING_VERSIONS as $version) {
            self::assertNotNull($card(3281, '2026-08-03 18:00', $version)->break);
        }

        self::assertNotNull($card(3281, '2026-08-03 18:00', ShownPredictionModel::REFINED_REPEAT_VERSION)->break);
        self::assertNotNull($card(3281, '2026-08-03 18:00', ShownPredictionModel::OWN_RECORD_VERSION)->break);

        // A model that did not count the break never says it did; another member learns nothing of it
        foreach ([null, ShownPredictionModel::CANDIDATE_VERSION, 3] as $version) {
            self::assertNull($card(3281, '2026-08-03 18:00', $version)->break);
        }

        self::assertNull($card(3281, '2026-08-03 18:00', full: false)->break);
    }

    /**
     * Away from puzzling altogether, said from 30 days on and only for a version that counts it - on first tries too.
     */
    public function testABreakFromPuzzlingIsSaidOnlyWhenTheModelCountsIt(): void
    {
        $away = fn (null|int $days, null|int $version = ShownPredictionModel::OWN_RECORD_VERSION, bool $full = true, bool $repeat = false): null|PuzzlingBreak => $this->builder->build(
            new TimePredictionResult(3000, 2700, 3300, 1.0, isPersonalized: $repeat, range80LowSeconds: 2500, range80HighSeconds: 3600),
            3000,
            500,
            false,
            new PredictionBasis(modelVersion: $version, difficultySource: null, kIndices: null, paceSource: null, difficulty: null),
            full: $full,
            awayDays: $days,
        )->away;

        self::assertNull($away(null));
        self::assertNull($away(29));
        self::assertNull($away(90, ShownPredictionModel::REFINED_REPEAT_VERSION));
        self::assertNull($away(90, ShownPredictionModel::CANDIDATE_VERSION));
        self::assertNull($away(90, null));
        self::assertNull($away(90, full: false), "Another member's card keeps the player's history to itself");

        foreach ([[30, 'months', 1], [92, 'months', 3], [365, 'months', 12], [366, 'years', 1], [729, 'years', 1], [730, 'years', 2]] as [$days, $unit, $count]) {
            $break = $away($days, repeat: $days > 100);
            self::assertSame(['recap_prediction.away.' . $unit, $count], [$break?->translationKey(), $break?->count()]);
        }
    }

    public function testANextTryNoFasterThanTheBestTimeNamesTheBestTime(): void
    {
        $prediction = new TimePredictionResult(3200, 3000, 3400, 1.0);
        $next = new TimePredictionResult(2995, 2860, 3118, 1.0, isPersonalized: true, personalSolveCount: 1, predictedAttemptNumber: 2, lastTimeSeconds: 2955);
        $text = fn (null|RecapGoodNewsFacts $facts, null|TimePredictionResult $next = null): null|string => $this->builder->build($prediction, 2955, 500, false, PredictionBasis::none(), $facts, nextTry: $next)->nextTryBestText;
        $firstTry = new RecapGoodNewsFacts(suspicious: false, firstTry: true);

        self::assertSame('49:15', $text($firstTry, $next));
        // An earlier time was faster still
        self::assertSame('48:00', $text(new RecapGoodNewsFacts(suspicious: false, firstTry: false, previousBest: 2880), $next));
        // Expected faster than the best time, waiting for verification, or no longer the last solve of the puzzle
        self::assertNull($text(new RecapGoodNewsFacts(suspicious: false, firstTry: true), new TimePredictionResult(2700, 2600, 2800, 1.0, isPersonalized: true, lastTimeSeconds: 2955)));
        self::assertNull($text(new RecapGoodNewsFacts(suspicious: true, firstTry: true), $next));
        self::assertNull($text($firstTry, new TimePredictionResult(2995, 2860, 3118, 1.0, isPersonalized: true, lastTimeSeconds: 2800)));
        self::assertNull($text(null, $next));
    }

    private function card(TimePredictionResult $prediction, int $time, bool $backDated = false, null|PredictionBasis $basis = null, null|RecapGoodNewsFacts $facts = null): RecapPredictionCard
    {
        return $this->builder->build($prediction, $time, 500, $backDated, $basis ?? PredictionBasis::none(), $facts);
    }
}
