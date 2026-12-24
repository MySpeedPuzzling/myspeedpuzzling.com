<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\CollectionItemOverview;
use SpeedPuzzling\Web\Results\PuzzleListInsight;
use SpeedPuzzling\Web\Value\DifficultyTier;
use SpeedPuzzling\Web\Value\ListChoices;
use SpeedPuzzling\Web\Value\PuzzleArtists;
use SpeedPuzzling\Web\Value\PuzzleNames;

final class ListChoicesTest extends TestCase
{
    private const string CLARA = '018d0000-0000-0000-0000-00000000c1a4';
    private const string MILO = '018d0000-0000-0000-0000-000000000317';

    /**
     * @return iterable<string, array{list<array{int, null|string, null|DifficultyTier, list<string>}>, list<string>}> puzzles
     *     (pieces, brand, difficulty, artists) and what they can be filtered by
     */
    public static function lists(): iterable
    {
        yield 'an empty list' => [[], []];
        yield 'one puzzle' => [[[1000, 'Trefl', DifficultyTier::Easy, [self::CLARA]]], []];
        yield 'all the same, one artist on each' => [[[1000, 'Trefl', DifficultyTier::Easy, [self::CLARA]], [1000, 'Trefl', DifficultyTier::Easy, [self::CLARA]]], []];
        yield 'two sizes' => [[[1000, 'Trefl', null, []], [500, 'Trefl', null, []]], ['pieces']];
        yield 'two brands' => [[[1000, 'Trefl', null, []], [1000, 'Ravensburger', null, []]], ['brand']];
        yield 'one brand and no brand' => [[[1000, 'Trefl', null, []], [1000, null, null, []]], []];
        yield 'one with an artist, one without' => [[[1000, 'Trefl', null, [self::CLARA]], [1000, 'Trefl', null, []]], ['artist']];
        yield 'two by one artist, one of them with somebody else' => [[[1000, 'Trefl', null, [self::CLARA, self::MILO]], [1000, 'Trefl', null, [self::CLARA]]], ['artist']];
        yield 'rated and not rated yet' => [[[1000, 'Trefl', DifficultyTier::Hard, []], [1000, 'Trefl', null, []]], ['difficulty']];
    }

    /**
     * @param list<array{int, null|string, null|DifficultyTier, list<string>}> $puzzles
     * @param list<string> $expected
     */
    #[DataProvider('lists')]
    public function testOnlyWhatChangesTheListIsOffered(array $puzzles, array $expected): void
    {
        $items = $insights = [];

        foreach ($puzzles as $number => [$pieces, $brand, $tier, $artists]) {
            $id = 'puzzle-' . $number;
            $items[] = new CollectionItemOverview('item-' . $number, $id, 'Meadow', PuzzleNames::fromArray([]), null, null, $pieces, $brand, null, null, null, new DateTimeImmutable('2026-01-01'));
            $insights[$id] = new PuzzleListInsight(0, $tier, artists: new PuzzleArtists(array_map(static fn (string $artist): array => PuzzleArtists::entry($artist, 'Artist'), $artists)));
        }

        self::assertSame($expected, self::offered(ListChoices::of($items, $insights, true)));

        // The difficulty is for members: without it the list has no such filter, whatever the puzzles are
        self::assertSame(array_values(array_diff($expected, ['difficulty'])), self::offered(ListChoices::of($items, $insights, false)));

        // A list drawn without its insights
        self::assertSame(array_values(array_diff($expected, ['difficulty', 'artist'])), self::offered(ListChoices::of($items, [], true)));
    }

    /**
     * @return list<string>
     */
    private static function offered(ListChoices $choices): array
    {
        return array_keys(array_filter(['pieces' => $choices->pieces, 'brand' => $choices->brand, 'artist' => $choices->artist, 'difficulty' => $choices->difficulty]));
    }
}
