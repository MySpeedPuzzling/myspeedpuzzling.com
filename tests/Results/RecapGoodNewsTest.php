<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Results;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\RecapGoodNews;

/** Every fact once on the result page (docs/features/result-page.md) */
final class RecapGoodNewsTest extends TestCase
{
    /** @param array{bool, bool, bool} $told with the tries on the page, with the board, with neither */
    #[DataProvider('provideFacts')]
    public function testAFactAnotherSectionTellsIsLeftToIt(string $fact, array $told): void
    {
        $news = new RecapGoodNews('recap_prediction.good_news.' . $fact);

        self::assertSame($told, [$news->isToldBelow(true, false), $news->isToldBelow(false, true), $news->isToldBelow(false, false)]);
    }

    /** @return iterable<string, array{string, array{bool, bool, bool}}> */
    public static function provideFacts(): iterable
    {
        foreach (['personal_best', 'previous_best', 'faster_than_last', 'faster_than_last_unboxed', 'faster_than_last_and_first', 'faster_than_last_unboxed_and_first', 'faster_than_first'] as $fact) {
            yield $fact => [$fact, [true, false, false]];
        }

        foreach (['among_first', 'faster_than_most'] as $fact) {
            yield $fact => [$fact, [false, true, false]];
        }

        foreach (['this_month', 'one_more'] as $fact) {
            yield $fact => [$fact, [true, true, true]];
        }

        foreach (['best_at_size', 'faster_than_usual', 'getting_faster', 'milestone', 'harder'] as $fact) {
            yield $fact => [$fact, [false, false, false]];
        }
    }
}
