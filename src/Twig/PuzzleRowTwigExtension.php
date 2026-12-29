<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Query\GetSellSwapListItems;
use SpeedPuzzling\Web\Results\PuzzleListInsights;
use SpeedPuzzling\Web\Results\PuzzleOffers;
use SpeedPuzzling\Web\Services\PuzzleRowMenus;
use SpeedPuzzling\Web\Services\RemovalWords;
use SpeedPuzzling\Web\Services\ResolvePuzzleListInsights;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `puzzle_row_insights(puzzle_id)` - the difficulty, usual time, solves and the viewer's own time of a single library
 * card a stream puts on the page again (lending, the wishlist, moving…): a dozen streams render one, and the page's own
 * list is not at hand there. A page passes them for all its puzzles at once (ResolvePuzzleListInsights::forRows()).
 * `puzzle_offers(puzzle_id)` - the same for the "Offers (2)" line of its list behind ⋯ (_dropdown_actions_stream.html.twig).
 * `puzzle_row_menus()` - the lists behind ⋯ of one page of rows, every different line once (PuzzleRowMenus).
 * `removal_question(statuses, puzzle_id, collection_id, puzzle_name)` - what its "Remove from X" asks (RemovalWords).
 * `return_question(puzzle_name)` - what the return of a loan with a note asks; `delete_result_question(time, puzzle_name)`.
 */
final class PuzzleRowTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private ResolvePuzzleListInsights $resolvePuzzleListInsights,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetSellSwapListItems $getSellSwapListItems,
        readonly private RemovalWords $removalWords,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('puzzle_row_insights', fn (string $puzzleId): PuzzleListInsights => $this->resolvePuzzleListInsights->forRows(
                $this->retrieveLoggedUserProfile->getProfile(),
                [$puzzleId],
            )),
            new TwigFunction('puzzle_offers', fn (string $puzzleId): null|PuzzleOffers => $this->getSellSwapListItems->offersOfPuzzle($puzzleId)),
            new TwigFunction('puzzle_row_menus', static fn (Environment $twig): PuzzleRowMenus => new PuzzleRowMenus($twig), ['needs_environment' => true]),
            new TwigFunction('removal_question', $this->removalWords->question(...)),
            new TwigFunction('return_question', $this->removalWords->returnQuestion(...)),
            new TwigFunction('return_together_question', $this->removalWords->returnedTogether(...)),
            new TwigFunction('delete_result_question', $this->removalWords->deleteResultQuestion(...)),
        ];
    }
}
