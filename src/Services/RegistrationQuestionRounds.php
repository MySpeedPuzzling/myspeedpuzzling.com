<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Value\RegistrationQuestionDraft;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * The event's rounds an organiser's own question may be about
 */
readonly final class RegistrationQuestionRounds
{
    public function __construct(
        private CompetitionRoundRepository $roundRepository,
    ) {
    }

    /**
     * @return array<string, CompetitionRound> by id
     */
    public function ofCompetition(Competition $competition): array
    {
        $rounds = [];

        foreach ($this->roundRepository->ofCompetition($competition) as $round) {
            $rounds[$round->id->toString()] = $round;
        }

        return $rounds;
    }

    /**
     * For RegistrationQuestionDraft::problems()
     *
     * @param array<string, CompetitionRound> $rounds
     *
     * @return array<string, bool>
     */
    public function forPairsAndTeams(array $rounds): array
    {
        return array_map(static fn (CompetitionRound $round): bool => $round->category !== RoundCategory::Solo && $round->registersWholeTeams === false, $rounds);
    }

    /**
     * @param array<string, CompetitionRound> $rounds
     *
     * @return list<CompetitionRound>
     */
    public function chosen(array $rounds, RegistrationQuestionDraft $draft): array
    {
        return array_values(array_intersect_key($rounds, array_flip($draft->roundIds)));
    }
}
