<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Results;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\PopularEvent;
use SpeedPuzzling\Web\Results\PopularMove;
use SpeedPuzzling\Web\Results\PopularStripPuzzle;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Value\PopularChipKind;
use SpeedPuzzling\Web\Value\PopularEventKind;
use SpeedPuzzling\Web\Value\PopularWindow;
use SpeedPuzzling\Web\Value\PuzzleNames;

/**
 * The starting view's small numbers (docs/features/puzzle-overview/popular-puzzles.md): Trending's "usually M a week",
 * a row's movement, an event card's initials
 */
final class PopularCardsTest extends TestCase
{
    /**
     * @return iterable<string, array{int, int}>
     */
    public static function usualWeeks(): iterable
    {
        yield 'nobody before' => [0, 0];
        yield '1 in 4 weeks = under one a week' => [1, 0];
        yield '2 in 4 weeks' => [2, 0];
        yield '3 in 4 weeks' => [3, 0];
        yield '4 in 4 weeks = one a week' => [4, 1];
        yield '6 in 4 weeks = 1.5, rounded up' => [6, 2];
        yield '13 in 4 weeks' => [13, 3];
    }

    #[DataProvider('usualWeeks')]
    public function testTheUsualWeekIsUnderOneBelowFourInTheFourWeeks(int $before, int $usual): void
    {
        $card = new PopularStripPuzzle(self::puzzle(), 12, PopularChipKind::Trending, $before);

        self::assertSame($usual, $card->usualWeek());
    }

    public function testTheMovementComparesWithThePreviousPlace(): void
    {
        $up = PopularMove::between(2, 7, PopularWindow::Week);
        self::assertFalse($up->isNew);
        self::assertSame(5, $up->placesGained);

        $down = PopularMove::between(9, 4, PopularWindow::Month);
        self::assertSame(-5, $down->placesGained);
        self::assertSame(PopularWindow::Month, $down->window);

        self::assertSame(0, PopularMove::between(3, 3, PopularWindow::Week)->placesGained);
        self::assertTrue(PopularMove::between(3, null, PopularWindow::Week)->isNew);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function initials(): iterable
    {
        yield 'first and last word' => ['Lodge of Lazarus Crowe', 'LC'];
        yield 'small words left out' => ['World Jigsaw Puzzle Championship', 'WC'];
        yield 'one word' => ['Puzzlefest', 'P'];
        yield 'lower case only' => ['puzzle night', 'PN'];
        yield 'diacritics' => ['Česká Puzzle Liga', 'ČL'];
        yield 'nothing usable' => ['…', '?'];
    }

    #[DataProvider('initials')]
    public function testAnEventWithoutALogoShowsItsInitials(string $name, string $initials): void
    {
        $event = new PopularEvent(PopularEventKind::Competition, '018d0001-0000-0000-0000-000000000001', $name, null, null);

        self::assertSame($initials, $event->initials());
    }

    private static function puzzle(): PuzzleOverview
    {
        return new PuzzleOverview(
            puzzleId: '018d0003-0000-0000-0000-000000000001',
            puzzleName: 'Puzzle',
            puzzleAlternativeNames: new PuzzleNames(),
            puzzleApproved: true,
            manufacturerId: '018d0002-0000-0000-0000-000000000001',
            manufacturerName: 'Brand',
            piecesCount: 1000,
            averageTimeSolo: 0,
            fastestTimeSolo: 0,
            averageTimeDuo: 0,
            fastestTimeDuo: 0,
            averageTimeTeam: 0,
            fastestTimeTeam: 0,
            solvedTimes: 0,
            puzzleImage: null,
            puzzleImageRatio: null,
            isAvailable: true,
            puzzleEan: null,
            puzzleIdentificationNumber: null,
            manufacturerSlug: null,
        );
    }
}
