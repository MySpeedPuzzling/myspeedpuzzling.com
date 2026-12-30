<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Results\CollectionOverview;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\UnsolvedPuzzleItem;
use SpeedPuzzling\Web\Services\Insights\ResolveListEstimates;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Everything the rows of "Unsolved puzzles" need (templates/unsolved_puzzles/_rows.html.twig), for the page and for some of its rows
 * asked for later: a row says the same whichever of the two brings it
 */
readonly final class ResolveUnsolvedRows
{
    public function __construct(
        private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        private ResolvePuzzleListInsights $resolvePuzzleListInsights,
        private ResolveListEstimates $resolveListEstimates,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param array<UnsolvedPuzzleItem> $items The rows to draw
     * @return array<string, mixed>
     */
    public function templateParameters(PlayerProfile $owner, null|PlayerProfile $viewer, array $items): array
    {
        $isOwn = $viewer?->playerId === $owner->playerId;
        $puzzleIds = array_values(array_unique(array_column($items, 'puzzleId')));

        return [
            'collection' => new CollectionOverview(
                playerId: $owner->playerId,
                collectionId: null,
                name: $this->translator->trans('unsolved_puzzles.name'),
                // It says "you": the owner's page only
                description: $isOwn ? $this->translator->trans('unsolved_puzzles.description') : null,
                visibility: $owner->unsolvedPuzzlesVisibility,
            ),
            'items' => $items,
            'player' => $owner,
            'isOwnProfile' => $isOwn,
            // Members tick rows on their own page
            'can_select' => $isOwn && $viewer->activeMembership,
            'puzzle_statuses' => $this->getUserPuzzleStatuses->ofOwnerFor($owner, $viewer?->playerId),
            ...$this->resolvePuzzleListInsights->forRows($viewer, $puzzleIds)->templateParameters(),
            // The viewer's own time on each puzzle - null while Insights are hidden from them (docs/features/insights/estimates.md)
            'estimates' => $this->resolveListEstimates->forViewer($viewer, $puzzleIds),
        ];
    }
}
