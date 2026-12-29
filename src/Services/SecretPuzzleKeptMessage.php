<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Results\PuzzleKeptByRound;
use SpeedPuzzling\Web\Services\Leagues\LeagueHomeAccess;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Why a puzzle cannot go on this night yet, in the page's language: which puzzle, which night keeps it secret, until when,
 * and what to do. Only for somebody who may edit that night's event - anybody else reads that one of the puzzles is still
 * secret and nothing of another night: it may belong to somebody's draft.
 */
readonly final class SecretPuzzleKeptMessage
{
    public function __construct(
        private LeagueHomeAccess $leagueHomeAccess,
        private TranslatorInterface $translator,
        private ZonedDateTimeFormatter $zonedDateTimeFormatter,
    ) {
    }

    /**
     * @param null|string $label what the page calls the puzzle (the puzzle plan: a secret one's letter), null = its name
     */
    public function forViewer(PuzzleKeptByRound $kept, null|string $viewerId, null|string $label = null): string
    {
        // Null means the trusted internal API to LeagueHomeAccess, on a page it is nobody
        if ($viewerId === null || $this->leagueHomeAccess->canEditCompetition($viewerId, $kept->competitionId) === false) {
            return $this->translator->trans('secret_puzzle.kept_by_night.not_yours');
        }

        $parameters = [
            '%puzzle%' => $label ?? $kept->puzzleName,
            '%night%' => sprintf('%s (%s)', $kept->roundName, $kept->competitionName),
        ];

        return match (true) {
            $kept->waitsForResults => $this->translator->trans('secret_puzzle.kept_by_night.results', $parameters),
            $kept->until === null => $this->translator->trans('secret_puzzle.kept_by_night.reveal', $parameters),
            default => $this->translator->trans('secret_puzzle.kept_by_night.until', [
                ...$parameters,
                '%time%' => $this->zonedDateTimeFormatter->format($kept->until, $kept->timezone, $kept->timezoneAssumed),
            ]),
        };
    }
}
