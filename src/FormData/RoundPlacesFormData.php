<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Results\RegistrationRound;
use SpeedPuzzling\Web\Value\RoundPlaces;
use SpeedPuzzling\Web\Value\WholeTeamPlaces;

/**
 * One round on the registration settings: as it is saved, or as it was typed (event_manage/_registration_rounds.html.twig)
 */
readonly final class RoundPlacesFormData
{
    private function __construct(
        private RegistrationRound $round,
        public string $capacity,
        public bool $offered,
        // "One person registers the whole pair or team" - as ticked
        public bool $wholeTeams,
        // What the typed number counts: the page works it out with the tick, without JavaScript it still counts what it did
        public bool $countsTeams,
        // The form asked about it. Not while somebody is registered, without a team size or at an online event
        private bool $asksAboutTeams,
    ) {
    }

    public static function saved(RegistrationRound $round): self
    {
        return new self($round, (string) $round->capacity, $round->leftOut === false, $round->registersWholeTeams(), $round->registersWholeTeams(), false);
    }

    /**
     * @param null|string $unit 'teams' or 'people', null = the form did not ask
     */
    public static function typed(RegistrationRound $round, string $capacity, bool $offered, bool $wholeTeams, null|string $unit): self
    {
        $asks = $unit !== null && $round->teamSize !== null;

        return new self(
            $round,
            trim($capacity),
            $offered,
            $asks ? $wholeTeams : $round->registersWholeTeams(),
            $asks ? $unit === 'teams' : $round->registersWholeTeams(),
            $asks,
        );
    }

    public function isCapacityWrong(): bool
    {
        return $this->capacity !== '' && $this->capacityNumber() === null;
    }

    public function places(): RoundPlaces
    {
        $capacity = $this->capacityNumber();

        if ($this->asksAboutTeams && $this->round->teamSize !== null && $this->wholeTeams !== $this->countsTeams) {
            $capacity = $this->wholeTeams
                ? WholeTeamPlaces::inTeams($capacity, $this->round->teamSize)
                : WholeTeamPlaces::inPeople($capacity, $this->round->teamSize);
        }

        return new RoundPlaces($this->round->id, $capacity, $this->offered === false, $this->asksAboutTeams ? $this->wholeTeams : null);
    }

    private function capacityNumber(): null|int
    {
        $capacity = filter_var($this->capacity, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => ChangeCompetitionRegistrationSettings::CAPACITY_MAX]]);

        return $capacity === false ? null : $capacity;
    }
}
