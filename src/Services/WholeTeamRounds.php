<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionRoundRegistration;
use SpeedPuzzling\Web\Exceptions\InvalidRegistrationSettings;
use SpeedPuzzling\Web\Exceptions\WholeTeamsRegistered;
use SpeedPuzzling\Web\Query\EventIsOnline;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRegistrationRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * "One person registers the whole pair or team" as a setting of a round (docs/features/competitions-management/registration.md):
 * it, and everything that says what a registered pair or team is, changes only while nobody has a place in the round or waits
 * for one. So nobody's registration ever changes its meaning, and no number of places turns from teams into people under it.
 */
readonly final class WholeTeamRounds
{
    public function __construct(
        private CompetitionRoundRepository $roundRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private CompetitionRoundRegistrationRepository $registrationRepository,
    ) {
    }

    /**
     * @throws InvalidRegistrationSettings
     * @throws WholeTeamsRegistered
     */
    public function assertMayChange(CompetitionRound $round, bool $registersWholeTeams): void
    {
        if ($round->registersWholeTeams === $registersWholeTeams) {
            return;
        }

        if ($registersWholeTeams && (EventIsOnline::of($round->competition) || $round->expectedTeamSize() === null)) {
            throw new InvalidRegistrationSettings('Whole pairs or teams need an event in person and a known size');
        }

        $this->assertNobodyIsIn([$round]);
    }

    /**
     * The kind of round or the size of its teams changes - and the round is one whole pairs or teams are registered for
     *
     * @throws WholeTeamsRegistered
     */
    public function assertTeamMayChange(CompetitionRound $round, RoundCategory $category, null|int $teamSize): void
    {
        if ($round->registersWholeTeams && $category->expectedTeamSize($teamSize) !== $round->expectedTeamSize()) {
            $this->assertNobodyIsIn([$round]);
        }
    }

    /**
     * After the kind of round or the size changed: without a size there are no whole teams, and the number of places counted
     * teams - it is asked for again
     */
    public function followTeam(CompetitionRound $round): void
    {
        if ($round->registersWholeTeams && $round->expectedTeamSize() === null) {
            $round->changeWholeTeams(false);
            $round->changeRegistrationPlaces(null, $round->registrationLeftOut);
        }
    }

    /**
     * People do not choose their rounds any more: a team's one payment and its free places would mean nothing
     *
     * @throws WholeTeamsRegistered
     */
    public function assertNobodyIsRegisteredAt(Competition $competition): void
    {
        $this->assertNobodyIsIn($this->roundRepository->registeringWholeTeams($competition));
    }

    /**
     * @param list<CompetitionRound> $rounds
     *
     * @throws WholeTeamsRegistered
     */
    private function assertNobodyIsIn(array $rounds): void
    {
        $names = [];

        foreach ($rounds as $round) {
            if ($this->isSomebodyIn($round)) {
                $names[] = $round->name;
            }
        }

        if ($names !== []) {
            throw new WholeTeamsRegistered($names);
        }
    }

    private function isSomebodyIn(CompetitionRound $round): bool
    {
        return array_any($this->participantRoundRepository->findByRound($round), static fn (CompetitionParticipantRound $entry): bool => $entry->participant->isDeleted() === false)
            || array_any($this->registrationRepository->waitingInRounds([$round]), static fn (CompetitionRoundRegistration $registration): bool => $registration->participant->isDeleted() === false);
    }
}
