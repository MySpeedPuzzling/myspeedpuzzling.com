<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Results\CollectionOverview;
use SpeedPuzzling\Web\Results\CollectionRowFacts;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\SolvedPuzzleOverview;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Everything the rows of "Solved puzzles" need (templates/solved_puzzles/_rows.html.twig), for the page and for some of its rows
 * asked for later: a row says the same whichever of the two brings it. The other answers are the owner's alone.
 */
readonly final class ResolveSolvedRows
{
    public function __construct(
        private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        private ResolvePuzzleListInsights $resolvePuzzleListInsights,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * What the list as data says beside the puzzles, to its owner. The rows know of no boxes
     */
    public function ownersFacts(PlayerProfile $owner): CollectionRowFacts
    {
        return new CollectionRowFacts(
            isOwn: true,
            isTeam: false,
            looksAfter: false,
            asksClub: false,
            fullBoxes: [],
            ownerStatuses: $this->getUserPuzzleStatuses->byPlayerId($owner->playerId),
            viewerStatuses: null,
            ownerSolved: null,
            practiceTimes: null,
            wishlistAvailability: null,
            clubLoans: [],
            clubLent: [],
            clubTimes: [],
        );
    }

    /**
     * @param array<SolvedPuzzleOverview> $items The rows to draw
     * @return array<string, mixed>
     */
    public function templateParameters(PlayerProfile $owner, null|PlayerProfile $viewer, array $items): array
    {
        $isOwn = $viewer?->playerId === $owner->playerId;

        return [
            'collection' => new CollectionOverview(
                playerId: $owner->playerId,
                collectionId: null,
                name: $this->translator->trans('solved_puzzles.name'),
                // It says "you": the owner's page only
                description: $isOwn ? $this->translator->trans('solved_puzzles.description') : null,
                visibility: $owner->solvedPuzzlesVisibility,
            ),
            'items' => $items,
            'player' => $owner,
            'isOwnProfile' => $isOwn,
            'puzzle_statuses' => $this->getUserPuzzleStatuses->byPlayerId($owner->playerId),
            ...$this->resolvePuzzleListInsights->forRows($viewer, array_column($items, 'puzzleId'))->templateParameters(),
        ];
    }
}
