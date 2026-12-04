<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * One round mapped into a league week (SetLeagueWeeks, AddRoundsToLeague): for a league division (null = the league has
 * no divisions), a regular night or a make-up. A shared round (both divisions in one room) is mapped once per league
 * division; the team's division decides which table an entry counts in. `place` / `sideId`: where the night is played and
 * the side playing there (J16, one event holding several places) - null when the event is the place.
 */
final readonly class LeagueWeekRoundSetting
{
    public function __construct(
        public string $roundId,
        public null|string $leagueDivisionId = null,
        public bool $makeUp = false,
        public null|string $place = null,
        public null|string $sideId = null,
    ) {
    }

    /**
     * The place as stored - trimmed, an empty one is none
     */
    public function placeName(): null|string
    {
        $place = trim((string) $this->place);

        return $place === '' ? null : $place;
    }

    /**
     * Place and side only when set - the version of weeks without them stays what it was
     *
     * @return array{roundId: string, leagueDivisionId: null|string, makeUp: bool, place?: string, sideId?: string}
     */
    public function toArray(): array
    {
        $data = [
            'roundId' => strtolower($this->roundId),
            'leagueDivisionId' => $this->leagueDivisionId === null ? null : strtolower($this->leagueDivisionId),
            'makeUp' => $this->makeUp,
        ];

        if ($this->placeName() !== null) {
            $data['place'] = $this->placeName();
        }

        if ($this->sideId !== null) {
            $data['sideId'] = strtolower($this->sideId);
        }

        return $data;
    }
}
