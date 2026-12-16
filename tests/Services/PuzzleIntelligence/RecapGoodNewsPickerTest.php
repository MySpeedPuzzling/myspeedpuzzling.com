<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\RecapGoodNewsFacts;
use SpeedPuzzling\Web\Services\PredictionWindowFormatter;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\RecapGoodNewsPicker;
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
use SpeedPuzzling\Web\Value\PredictionZone;

final class RecapGoodNewsPickerTest extends TestCase
{
    /**
     * A solve of 3600 s, 500 pieces
     *
     * @return iterable<string, array{RecapGoodNewsFacts, PredictionZone, null|float, null|string, array<string, int|string>}>
     */
    public static function cases(): iterable
    {
        yield 'a personal best on pace' => [new RecapGoodNewsFacts(false, false, previousBest: 3700, finishersBefore: 50, nthResult: 33), PredictionZone::Pace, null, 'personal_best', ['%time%' => '01:01:40']];
        yield 'a personal best in a slow zone: the headline has it, the line the number' => [new RecapGoodNewsFacts(false, false, previousBest: 3700, finishersBefore: 50, nthResult: 33), PredictionZone::Long, null, 'previous_best', ['%time%' => '01:01:40']];
        yield 'faster than last time' => [new RecapGoodNewsFacts(false, false, previousBest: 3000, previousLast: 3900, previousFirst: 3900, finishersBefore: 50, nthResult: 33), PredictionZone::Within, null, 'faster_than_last', ['%margin%' => '5 min']];
        yield 'faster than last time and than the first time' => [new RecapGoodNewsFacts(false, false, previousBest: 3000, previousLast: 3900, previousFirst: 4200, finishersBefore: 50, nthResult: 33), PredictionZone::Within, null, 'faster_than_last_and_first', ['%margin%' => '5 min', '%first%' => '10 min']];
        yield 'the last one was unboxed, like this one' => [new RecapGoodNewsFacts(false, false, previousBest: 3000, previousLast: 3900, previousFirst: 4200, previousLastUnboxed: true, finishersBefore: 50, nthResult: 33), PredictionZone::Within, null, 'faster_than_last_unboxed_and_first', ['%margin%' => '5 min', '%first%' => '10 min']];
        yield 'unboxed, slower than the first time' => [new RecapGoodNewsFacts(false, false, previousBest: 3000, previousLast: 3900, previousFirst: 3500, previousLastUnboxed: true, finishersBefore: 50, nthResult: 33), PredictionZone::Within, null, 'faster_than_last_unboxed', ['%margin%' => '5 min']];
        yield 'faster than the first time' => [new RecapGoodNewsFacts(false, false, previousBest: 3000, previousLast: 3500, previousFirst: 4200, finishersBefore: 50, nthResult: 33), PredictionZone::Within, null, 'faster_than_first', ['%margin%' => '10 min']];
        yield 'the best of the size' => [new RecapGoodNewsFacts(false, true, previousBestAtSize: 3700, resultsAtSize: 3, finishersBefore: 50, nthResult: 33), PredictionZone::Pace, null, 'best_at_size', ['%pieces%' => 500]];
        yield 'two results are no history' => [new RecapGoodNewsFacts(false, true, previousBestAtSize: 3700, resultsAtSize: 2, finishersBefore: 50, nthResult: 33), PredictionZone::Pace, null, null, []];
        yield 'faster than usual' => [new RecapGoodNewsFacts(false, true, previousBestAtSize: 3000, resultsAtSize: 9, usualAtSize: 3800, finishersBefore: 50, nthResult: 33), PredictionZone::Pace, null, 'faster_than_usual', ['%pieces%' => 500, '%time%' => '1h 3min']];
        yield 'the same minute as usual is not faster' => [new RecapGoodNewsFacts(false, true, previousBestAtSize: 3000, resultsAtSize: 9, usualAtSize: 3610, finishersBefore: 50, nthResult: 33), PredictionZone::Pace, null, null, []];
        yield 'getting faster over the year' => [new RecapGoodNewsFacts(false, true, previousBestAtSize: 3000, resultsAtSize: 20, usualAtSize: 3500, usualAtSizeYearEarlier: 4200, finishersBefore: 50, nthResult: 33), PredictionZone::Within, null, 'getting_faster', ['%pieces%' => 500, '%time%' => '1h 10min']];
        yield 'faster than most first tries' => [new RecapGoodNewsFacts(false, true, othersFirstTries: 20, othersSlower: 11, finishersBefore: 50, nthResult: 33), PredictionZone::Pace, null, 'faster_than_most', []];
        yield 'half is not most' => [new RecapGoodNewsFacts(false, true, othersFirstTries: 20, othersSlower: 10, finishersBefore: 50, nthResult: 33), PredictionZone::Pace, null, null, []];
        yield 'among the first five' => [new RecapGoodNewsFacts(false, true, finishersBefore: 4, nthResult: 33), PredictionZone::Pace, null, 'among_first', []];
        yield 'a milestone' => [new RecapGoodNewsFacts(false, true, finishersBefore: 50, nthResult: 100), PredictionZone::Pace, null, 'milestone', ['%count%' => 100]];
        yield 'nothing special on the fast side: nothing' => [new RecapGoodNewsFacts(false, true, finishersBefore: 50, nthResult: 33, nthThisMonth: 9), PredictionZone::Wow, 1.2, null, []];
        yield 'slow: a harder puzzle' => [new RecapGoodNewsFacts(false, true, finishersBefore: 50, nthResult: 33), PredictionZone::Long, 1.12, 'harder', ['%percent%' => 12, '%pieces%' => 500]];
        yield 'slow: the count of the month' => [new RecapGoodNewsFacts(false, true, finishersBefore: 50, nthResult: 33, nthThisMonth: 2), PredictionZone::Long, 1.0, 'this_month', ['%count%' => 2]];
        yield 'slow: always something' => [new RecapGoodNewsFacts(false, true, finishersBefore: 50, nthResult: 33), PredictionZone::Within, null, 'one_more', []];
        yield 'a time waiting for verification says nothing about speed' => [new RecapGoodNewsFacts(true, false, previousBest: 9000, previousLast: 9000, finishersBefore: 50, nthResult: 33), PredictionZone::Wow, null, null, []];
    }

    /**
     * @param array<string, int|string> $params
     */
    #[DataProvider('cases')]
    public function testTheFirstTrueFactIsSaid(RecapGoodNewsFacts $facts, PredictionZone $zone, null|float $difficulty, null|string $key, array $params): void
    {
        $news = new RecapGoodNewsPicker(new PredictionWindowFormatter(new PuzzlingTimeFormatter()))->pick($facts, $zone, 3600, 500, $difficulty);

        self::assertSame($key !== null ? 'recap_prediction.good_news.' . $key : null, $news?->key);
        self::assertSame($params, $news !== null ? $news->params : []);
    }
}
