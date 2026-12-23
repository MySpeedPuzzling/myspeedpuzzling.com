<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Results\PuzzleListInsights;
use SpeedPuzzling\Web\Services\ResolvePuzzleListInsights;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `puzzle_row_insights(puzzle_id)` - the difficulty, usual time, solves and the viewer's own time of a single library
 * card a stream puts on the page again (lending, the wishlist, moving…): a dozen streams render one, and the page's own
 * list is not at hand there. A page passes them for all its puzzles at once (ResolvePuzzleListInsights::forRows()).
 */
final class PuzzleRowTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private ResolvePuzzleListInsights $resolvePuzzleListInsights,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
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
        ];
    }
}
