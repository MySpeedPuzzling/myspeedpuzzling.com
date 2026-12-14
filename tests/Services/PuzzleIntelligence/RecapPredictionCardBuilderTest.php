<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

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

    private function card(TimePredictionResult $prediction, int $time, bool $backDated = false, null|PredictionBasis $basis = null, null|RecapGoodNewsFacts $facts = null): RecapPredictionCard
    {
        return $this->builder->build($prediction, $time, 500, $backDated, $basis ?? PredictionBasis::none(), $facts);
    }
}
