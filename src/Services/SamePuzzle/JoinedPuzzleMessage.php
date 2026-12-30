<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\SamePuzzle;

use SpeedPuzzling\Web\Query\GetJoinedPuzzleOwnThings;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "It is one puzzle now, with your result." - why the page has another name and picture, and that nothing got lost.
 */
readonly final class JoinedPuzzleMessage
{
    public function __construct(
        private GetJoinedPuzzleOwnThings $getJoinedPuzzleOwnThings,
        private TranslatorInterface $translator,
    ) {
    }

    public function for(string $puzzleId, string $playerId): string
    {
        $own = $this->getJoinedPuzzleOwnThings->of($puzzleId, $playerId);

        return match (true) {
            $own->results > 0 => $this->translator->trans('puzzle_report.same_puzzle.joined_result', ['%count%' => $own->results]),
            $own->inCollection => $this->translator->trans('puzzle_report.same_puzzle.joined_collection'),
            default => $this->translator->trans('puzzle_report.same_puzzle.joined'),
        };
    }
}
