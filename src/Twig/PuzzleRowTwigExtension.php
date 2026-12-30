<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Query\GetSellSwapListItems;
use SpeedPuzzling\Web\Results\PeopleOnRow;
use SpeedPuzzling\Web\Results\PuzzleOffers;
use SpeedPuzzling\Web\Results\UnsolvedPuzzleItem;
use SpeedPuzzling\Web\Services\PuzzleRowMenus;
use SpeedPuzzling\Web\Services\RemovalWords;
use SpeedPuzzling\Web\Services\ResolveReplacedRow;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\UnsolvedRows;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `replaced_row(page_context, item, collection_id)` - what a single row of a list says beside its puzzle when a stream puts it on the
 * page again (lending, the wishlist, moving…): a dozen streams render one, and the page's own list is not at hand there
 * (ResolveReplacedRow). A page passes it for all its puzzles at once.
 * `puzzle_offers(puzzle_id)` - the same for the "Offers (2)" line of its list behind ⋯ (_dropdown_actions_stream.html.twig).
 * `people_on_row(puzzle_id, owner_statuses, wishlist_availability, club_loan, who_added)` - the people it names, for the search (PeopleOnRow).
 * `puzzle_row_menus()` - the lists behind ⋯ of one page of rows, every different line once (PuzzleRowMenus).
 * `removal_question(statuses, puzzle_id, collection_id, puzzle_name)` - what its "Remove from X" asks (RemovalWords).
 * `unsolved_rows(puzzle_id)` - what the signed-in player's "Unsolved puzzles" holds of it now, and how many rows there are (UnsolvedRows).
 * `return_question(puzzle_name)` - what the return of a loan with a note asks; `delete_result_question(time, puzzle_name)`.
 */
final class PuzzleRowTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private ResolveReplacedRow $resolveReplacedRow,
        readonly private GetSellSwapListItems $getSellSwapListItems,
        readonly private RemovalWords $removalWords,
        readonly private UnsolvedRows $unsolvedRows,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('replaced_row', $this->resolveReplacedRow->templateParameters(...)),
            new TwigFunction('puzzle_offers', fn (string $puzzleId): null|PuzzleOffers => $this->getSellSwapListItems->offersOfPuzzle($puzzleId)),
            new TwigFunction('puzzle_row_menus', static fn (Environment $twig): PuzzleRowMenus => new PuzzleRowMenus($twig), ['needs_environment' => true]),
            new TwigFunction('people_on_row', PeopleOnRow::of(...)),
            new TwigFunction('unsolved_rows', $this->unsolvedRows(...)),
            new TwigFunction('removal_question', $this->removalWords->question(...)),
            new TwigFunction('return_question', $this->removalWords->returnQuestion(...)),
            new TwigFunction('return_together_question', $this->removalWords->returnedTogether(...)),
            new TwigFunction('delete_result_question', $this->removalWords->deleteResultQuestion(...)),
        ];
    }

    /**
     * @return array{rows: list<UnsolvedPuzzleItem>, count: int}
     */
    private function unsolvedRows(string $puzzleId): array
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        return $viewer === null
            ? ['rows' => [], 'count' => 0]
            : ['rows' => $this->unsolvedRows->ofPuzzle($viewer->playerId, $puzzleId), 'count' => $this->unsolvedRows->count($viewer->playerId)];
    }
}
