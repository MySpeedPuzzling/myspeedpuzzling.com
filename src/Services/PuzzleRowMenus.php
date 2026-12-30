<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Results\LoansTogether;
use SpeedPuzzling\Web\Results\UserPuzzleStatuses;
use SpeedPuzzling\Web\Value\PuzzleRowMenu;
use Twig\Environment;

/**
 * The lists behind ⋯ of one page of puzzle rows (docs/design-system/action-lists.md "In a long list"): every different line stands
 * once on the page, with placeholders for ids and names, and a row says which ones it has. assets/row_menu.js puts them together.
 *
 * Which lines a row has is decided by the templates alone (puzzle/_row_menu_lines.html.twig). They are rendered once per different
 * state, and get nothing but that state: a puzzle's own statuses, with placeholders. So a line can depend on nothing that does not
 * also tell two states apart.
 *
 * One per page, made by the Twig function `puzzle_row_menus()`; no service, it holds the page's lines.
 */
final class PuzzleRowMenus
{
    // Real ids look like these, so the addresses are made as ever. The same ones in assets/row_menu.js
    public const string PUZZLE = '00000000-0000-7000-8000-0000000000a1';
    public const string ITEM = '00000000-0000-7000-8000-0000000000a2';
    public const string OFFER = '00000000-0000-7000-8000-0000000000a3';
    public const string LOAN = '00000000-0000-7000-8000-0000000000a4';
    public const string PERSON = '00000000-0000-7000-8000-0000000000a5';
    // Nothing in them is written differently in an address or in HTML
    public const string NAME = '~puzzle-name~';
    public const string RESERVED_FOR = '~reserved-for~';
    public const string LOAN_WITH = '~loan-with~';

    /** @var array<string, int> */
    private array $numbers = [];

    /** @var array<string, array{lines: string, html: string}> */
    private array $states = [];

    private null|UserPuzzleStatuses $statuses = null;

    /** @var array<string, array<string, true>> */
    private array $on = [];

    public function __construct(
        readonly private Environment $twig,
    ) {
    }

    /**
     * @param array{
     *     puzzle_id: string, puzzle_name: string, puzzle_statuses: UserPuzzleStatuses, currentCollectionId: null|string,
     *     item_id: null|string, offer_id: null|string, person_id: null|string, reserved_for: null|string,
     *     offer_counts: array<string, int>, ...
     * } $row The inputs of puzzle/_row_menu_lines.html.twig
     */
    public function of(array $row): PuzzleRowMenu
    {
        $puzzleId = $row['puzzle_id'];
        $statuses = $row['puzzle_statuses'];
        $offerId = $row['offer_id'] ?? $statuses->sellSwapItemIds[$puzzleId] ?? null;
        $loanId = $statuses->lentPuzzleIds[$puzzleId] ?? $statuses->borrowedPuzzleIds[$puzzleId] ?? null;
        $reservedFor = $row['reserved_for'] ?? $statuses->sellSwapReservedNames[$puzzleId] ?? null;

        $state = [
            ...$row,
            'puzzle_id' => self::PUZZLE,
            'puzzle_name' => self::NAME,
            'puzzle_statuses' => $this->statusesOf($statuses, $puzzleId, $row['currentCollectionId']),
            'item_id' => $row['item_id'] === null ? null : self::ITEM,
            'offer_id' => $row['offer_id'] === null ? null : self::OFFER,
            'person_id' => $row['person_id'] === null ? null : self::PERSON,
            'reserved_for' => $row['reserved_for'] === null ? null : self::RESERVED_FOR,
            'offer_counts' => isset($row['offer_counts'][$puzzleId]) ? [self::PUZZLE => $row['offer_counts'][$puzzleId]] : [],
        ];

        ['lines' => $lines, 'html' => $html] = $this->states[serialize($state)] ??= $this->render($state);
        $shortName = RemovalWords::cut($row['puzzle_name']);
        $where = static fn (string $placeholder, null|string $value): null|string => str_contains($html, $placeholder) ? $value : null;

        return new PuzzleRowMenu(
            lines: $lines,
            itemId: $where(self::ITEM, $row['item_id']),
            offerId: $where(self::OFFER, $offerId),
            loanId: $where(self::LOAN, $loanId),
            personId: $where(self::PERSON, $row['person_id']),
            reservedFor: $where(self::RESERVED_FOR, $reservedFor),
            loanWith: $where(self::LOAN_WITH, $loanId === null ? null : ($statuses->loansTogether[$loanId] ?? null)?->person),
            shortName: $shortName === $row['puzzle_name'] ? null : $where(self::NAME, $shortName),
        );
    }

    /**
     * Every line the rows so far have, by its number - the page prints them after its rows
     *
     * @return list<string>
     */
    public function lines(): array
    {
        return array_keys($this->numbers);
    }

    /**
     * @param array<string, mixed> $state
     * @return array{lines: string, html: string}
     */
    private function render(array $state): array
    {
        $html = $this->twig->render('puzzle/_row_menu_lines.html.twig', $state);
        // The part an answer replaces is the last one, in a wrapper of its own
        $parts = explode('<div class="puzzle-dropdown-actions-' . self::PUZZLE, $html, 2);

        return [
            'lines' => implode('|', array_map($this->numbersOf(...), $parts)),
            'html' => $html,
        ];
    }

    private function numbersOf(string $html): string
    {
        // A line holds no other line
        preg_match_all('~<li>.*?</li>~s', $html, $found);

        return implode(' ', array_map(function (string $line): int {
            $line = (string) preg_replace('~>\s+~', '> ', $line);

            return $this->numbers[$line] ??= count($this->numbers);
        }, $found[0]));
    }

    /**
     * The statuses of this one puzzle, as those of the placeholder
     */
    private function statusesOf(UserPuzzleStatuses $all, string $puzzleId, null|string $currentCollectionId): UserPuzzleStatuses
    {
        if ($this->statuses !== $all) {
            $this->statuses = $all;
            $this->on = array_map(static fn (array $puzzleIds): array => array_fill_keys($puzzleIds, true), [
                'wishlist' => $all->wishlist,
                'collection' => $all->collection,
                'borrowed' => $all->borrowed,
                'lent' => $all->lent,
                'sellSwap' => $all->sellSwap,
                'reserved' => $all->sellSwapReserved,
            ]);
        }

        $on = fn (string $list): array => isset($this->on[$list][$puzzleId]) ? [self::PUZZLE] : [];
        $collections = $all->puzzleCollections[$puzzleId] ?? [];
        $theirs = $currentCollectionId === null ? $collections : [...$collections, $currentCollectionId => true];
        $loanId = $all->lentPuzzleIds[$puzzleId] ?? $all->borrowedPuzzleIds[$puzzleId] ?? null;
        $together = $loanId === null ? null : $all->loansTogether[$loanId] ?? null;
        $contents = $all->itemContents[$puzzleId] ?? null;

        return new UserPuzzleStatuses(
            solved: [],
            wishlist: $on('wishlist'),
            unsolved: [],
            collection: $on('collection'),
            borrowed: $on('borrowed'),
            lent: $on('lent'),
            sellSwap: $on('sellSwap'),
            lentPuzzleIds: isset($all->lentPuzzleIds[$puzzleId]) ? [self::PUZZLE => self::LOAN] : [],
            borrowedPuzzleIds: isset($all->borrowedPuzzleIds[$puzzleId]) ? [self::PUZZLE => self::LOAN] : [],
            puzzleCollections: $collections === [] ? [] : [self::PUZZLE => $collections],
            sellSwapItemIds: isset($all->sellSwapItemIds[$puzzleId]) ? [self::PUZZLE => self::OFFER] : [],
            sellSwapReserved: $on('reserved'),
            sellSwapReservedNames: isset($all->sellSwapReservedNames[$puzzleId]) ? [self::PUZZLE => self::RESERVED_FOR] : [],
            collectionTypes: array_intersect_key($all->collectionTypes, $theirs),
            organizationCollections: array_intersect_key($all->organizationCollections, $theirs),
            itemContents: $all->itemContents === null ? null : ($contents === null ? [] : [self::PUZZLE => $contents]),
            loansWithNote: $loanId !== null && isset($all->loansWithNote[$loanId]) ? [self::LOAN => true] : [],
            loansTogether: $together === null ? [] : [self::LOAN => new LoansTogether(array_fill(0, $together->count(), self::LOAN), $together->withNote, $together->person === null ? null : self::LOAN_WITH)],
        );
    }
}
