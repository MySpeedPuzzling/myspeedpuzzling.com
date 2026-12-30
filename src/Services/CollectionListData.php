<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Results\CollectionListEntry;
use SpeedPuzzling\Web\Results\CollectionRowFacts;
use SpeedPuzzling\Web\Results\PuzzleBoxView;
use SpeedPuzzling\Web\Results\PuzzleListInsights;
use SpeedPuzzling\Web\Results\WhoAddedPuzzle;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PuzzleArtists;
use SpeedPuzzling\Web\Value\SearchText;

/**
 * A whole collection as data, for a page that holds only some of its rows: what the search, the filters and the orders read of
 * every row (docs/design-system/long-lists.md "A list that is not all in the page"). A second telling of the data attributes of
 * _puzzle_library_item.html.twig, value for value, to the same viewer - assets/list_rows_data.js unpacks it, and
 * CollectionListAnswersTest compares the two for every kind of viewer. A value the row does not have is not in here either.
 *
 * A column per value, brands and artists once: names and numbers of thousands of puzzles in a small answer.
 */
readonly final class CollectionListData
{
    // Goes up when a column changes its meaning: a page that was open since before says that it is out of date
    public const int VERSION = 1;

    /**
     * @param list<CollectionListEntry> $entries In the order of the page
     * @param array<string, WhoAddedPuzzle> $whoAdded keyed by the item's id, only for a viewer who may know
     * @return array<string, mixed>
     */
    public static function of(array $entries, CollectionRowFacts $facts, PuzzleListInsights $insights, array $whoAdded = []): array
    {
        $ids = array_column($entries, 'puzzleId');
        $brands = [];
        $artists = [];
        $names = [];
        $search = [];
        $brandOf = [];
        $artistsOf = [];
        $eans = [];

        foreach ($entries as $entry) {
            $name = SearchText::fold($entry->name);
            // The name is the first of the names to search in, as a rule
            $names[] = str_starts_with($entry->searchNames, $name . "\n") ? null : $name;
            $search[] = $entry->searchNames . $entry->searchCodes;
            $eans[] = $entry->ean === null || $entry->ean === '' ? '' : (EanList::fromStored($entry->ean)->display()[0] ?? '');

            if ($entry->brandName !== null) {
                $brands[$entry->brandName] ??= ['at' => count($brands), 'said' => [$entry->brandName, SearchText::fold($entry->brandName)]];
            }

            $brandOf[] = $entry->brandName === null ? null : $brands[$entry->brandName]['at'];
            $theirs = [];

            foreach (($insights->byPuzzle[$entry->puzzleId] ?? null)->artists->artists ?? [] as $artist) {
                $artists[$artist['id']] ??= ['at' => count($artists), 'said' => [$artist['id'], $artist['name'], new PuzzleArtists([$artist])->searchLines()]];
                $theirs[] = $artists[$artist['id']]['at'];
            }

            $artistsOf[] = $theirs === [] ? 0 : $theirs;
        }

        $solved = $facts->solvedStatuses();
        $lent = $facts->lent();
        $wishes = $facts->wishlistAvailability;
        $position = array_flip($ids);

        return array_filter([
            'v' => self::VERSION,
            'ids' => $ids,
            'names' => $names,
            'search' => $search,
            'pieces' => array_column($entries, 'piecesCount'),
            'brands' => array_column($brands, 'said'),
            'brand' => $brandOf,
            'eans' => $eans,
            'artists' => array_column($artists, 'said'),
            'by' => $artistsOf,
            'solved' => $solved === null ? null : self::flags($ids, $solved->isSolved(...)),
            'lent' => $lent === null ? null : self::flags($ids, static fn (string $id): bool => isset($lent[$id])),
            'ownerSolved' => $facts->ownerSolved === null ? null : self::flags($ids, static fn (string $id): bool => isset($facts->ownerSolved[$id])),
            'tiers' => $insights->withDifficulty === false ? null : implode('', array_map(
                static fn (string $id): string => (string) (($insights->byPuzzle[$id] ?? null)->difficultyTier->value ?? 0),
                $ids,
            )),
            'scores' => $insights->withDifficulty === false ? null : array_map(static function (string $id) use ($insights): string {
                $score = ($insights->byPuzzle[$id] ?? null)?->difficultyScore;

                return $score === null ? '' : number_format($score, 4, '.', '');
            }, $ids),
            'wishes' => $wishes === null ? null : array_map(static function (string $id) use ($wishes): array {
                $offers = $wishes->offersFor($id);

                return [
                    $offers->offers ?? 0,
                    $offers->shipsToViewer ?? 0,
                    $wishes->lendableOwnersCount($id),
                    // Left out for anybody but the owner, not a 0: nobody else is told that there is such a thing
                    ...($wishes->isOwnList ? [$wishes->lendableOrganizationsCount($id)] : []),
                ];
            }, $ids),
            // Of a collection: what its rows show to everybody who may see them, only of the rows that have one, by the row's place
            'comments' => self::lines($entries, static fn (CollectionListEntry $entry): array => [$entry->comment]),
            // Only for somebody whose rows name people: the owner, whoever lends for the club, the chosen people, whoever reads a name on a loan
            'people' => $facts->namesPeople ? self::lines($entries, static fn (CollectionListEntry $entry): array => $facts->peopleOf($entry->puzzleId, $whoAdded[$entry->addedItemId ?? ''] ?? null)) : null,
            // Only of the rows that are not called by their puzzle: by the row's place
            'rowKeys' => array_filter(array_column($entries, 'rowKey')) === [] ? null : array_filter(array_map(static fn (CollectionListEntry $entry): null|string => $entry->rowKey, $entries)),
            'boxes' => array_map(static fn (PuzzleBoxView $box): array => [
                $box->boxId,
                SearchText::fold($box->name),
                $box->searchNames(),
                array_map(static fn (string $id): int => $position[$id], $box->puzzleIds()),
            ], $facts->fullBoxes),
        ], static fn (mixed $column): bool => $column !== null);
    }

    /**
     * @param list<CollectionListEntry> $entries
     * @param callable(CollectionListEntry): array<null|string> $textsOf
     * @return array<int, string>
     */
    private static function lines(array $entries, callable $textsOf): array
    {
        return array_filter(array_map(static fn (CollectionListEntry $entry): string => SearchText::lines($textsOf($entry)), $entries), static fn (string $lines): bool => $lines !== '');
    }

    /**
     * "0110…", one character a puzzle
     *
     * @param list<string> $ids
     * @param callable(string): bool $is
     */
    private static function flags(array $ids, callable $is): string
    {
        return implode('', array_map(static fn (string $id): string => $is($id) ? '1' : '0', $ids));
    }
}
