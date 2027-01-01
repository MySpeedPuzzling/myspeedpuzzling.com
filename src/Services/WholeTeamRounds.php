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

        $this->assertNobodyIsIn([$round], WholeTeamsRegistered::ROUND);
    }

    /**
     * The kind of round or the size of its teams changes - and the round is one whole pairs or teams are registered for
     *
     * @throws WholeTeamsRegistered
     */
    public function assertTeamMayChange(CompetitionRound $round, RoundCategory $category, null|int $teamSize): void
    {
        if ($round->registersWholeTeams && $category->expectedTeamSize($teamSize) !== $round->expectedTeamSize()) {
            $this->assertNobodyIsIn([$round], WholeTeamsRegistered::ROUND);
        }
    }

    /**
     * After the kind of round or the size changed: without a size there are no whole teams
     *
     * @param null|int $sizeBefore how many people a team had
     */
    public function followTeam(CompetitionRound $round, null|int $sizeBefore): void
    {
        if ($sizeBefore !== null && $round->expectedTeamSize() === null) {
            $round->stopRegisteringWholeTeams($sizeBefore);
        }
    }

    /**
     * Before events become online ones, where nobody registers a whole team
     *
     * @param array<Competition> $competitions
     *
     * @throws WholeTeamsRegistered
     */
    public function endAt(array $competitions): void
    {
        $rounds = array_merge(...array_map($this->roundRepository->registeringWholeTeams(...), array_values($competitions)));
        $this->assertNobodyIsIn($rounds, WholeTeamsRegistered::EVENT_ONLINE);

        foreach ($rounds as $round) {
            $this->end($round);
        }
    }

    public function end(CompetitionRound $round): void
    {
        $teamSize = $round->expectedTeamSize();

        if ($teamSize !== null) {
            $round->stopRegisteringWholeTeams($teamSize);
        }
    }

    /**
     * People do not choose their rounds any more: a team's one payment and its free places would mean nothing
     *
     * @throws WholeTeamsRegistered
     */
    public function assertNobodyIsRegisteredAt(Competition $competition): void
    {
        $this->assertNobodyIsIn($this->roundRepository->registeringWholeTeams($competition), WholeTeamsRegistered::NOT_BY_ROUND);
    }

    /**
     * @return array<string, true> ids of the event's rounds with a pair or team registered as a whole: their size stays
     */
    public function lockedAt(string $competitionId): array
    {
        $locked = array_filter($this->roundRepository->registeringWholeTeams($competitionId), $this->isSomebodyIn(...));

        return array_fill_keys(array_map(static fn (CompetitionRound $round): string => $round->id->toString(), $locked), true);
    }

    /**
     * @param list<CompetitionRound> $rounds
     * @param WholeTeamsRegistered::* $reason
     *
     * @throws WholeTeamsRegistered
     */
    private function assertNobodyIsIn(array $rounds, string $reason): void
    {
        $names = [];

        foreach ($rounds as $round) {
            if ($this->isSomebodyIn($round)) {
                $names[] = $round->name;
            }
        }

        if ($names !== []) {
            throw new WholeTeamsRegistered($reason, $names);
        }
    }

    private function isSomebodyIn(CompetitionRound $round): bool
    {
        return array_any($this->participantRoundRepository->findByRound($round), static fn (CompetitionParticipantRound $entry): bool => $entry->participant->isDeleted() === false)
            || array_any($this->registrationRepository->waitingInRounds([$round]), static fn (CompetitionRoundRegistration $registration): bool => $registration->participant->isDeleted() === false);
    }
}
