<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueDivision;
use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Entity\LeagueGroup;
use SpeedPuzzling\Web\Exceptions\LeagueExternalIdTaken;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Repository\LeagueDivisionRepository;
use SpeedPuzzling\Web\Repository\LeagueEntrantRepository;
use SpeedPuzzling\Web\Repository\LeagueGroupRepository;

/**
 * A league team's division, side and ticket as the team writes check them: the division is required once the league has
 * divisions (and refused while it has none), the ticket is unique per league with case and outer spaces ignored.
 */
readonly final class LeagueEntrantPlacement
{
    public function __construct(
        private LeagueDivisionRepository $leagueDivisionRepository,
        private LeagueGroupRepository $leagueGroupRepository,
        private LeagueEntrantRepository $leagueEntrantRepository,
    ) {
    }

    /**
     * @throws LeagueInputRefused
     */
    public function division(League $league, null|string $divisionId): null|LeagueDivision
    {
        $divisions = $this->leagueDivisionRepository->ofLeague($league);

        if ($divisions === []) {
            return $divisionId === null ? null : throw new LeagueInputRefused('divisionId', LeagueInputRefused::DIVISION_NOT_ALLOWED);
        }

        if ($divisionId === null) {
            throw new LeagueInputRefused('divisionId', LeagueInputRefused::DIVISION_REQUIRED);
        }

        foreach ($divisions as $division) {
            if ($division->id->toString() === strtolower($divisionId)) {
                return $division;
            }
        }

        throw new LeagueInputRefused('divisionId', LeagueInputRefused::UNKNOWN);
    }

    /**
     * @throws LeagueInputRefused
     */
    public function group(League $league, null|string $groupId): null|LeagueGroup
    {
        if ($groupId === null) {
            return null;
        }

        return $this->leagueGroupRepository->findOfLeague($league, $groupId)
            ?? throw new LeagueInputRefused('groupId', LeagueInputRefused::UNKNOWN);
    }

    /**
     * The clean ticket (null = none), free in the league - the team's own counts as free.
     *
     * @throws LeagueInputRefused
     * @throws LeagueExternalIdTaken
     */
    public function externalId(League $league, null|string $externalId, null|LeagueEntrant $own): null|string
    {
        $externalId = LeagueEntrant::cleanExternalId($externalId);

        if ($externalId === null) {
            return null;
        }

        if (mb_strlen($externalId) > LeagueEntrant::EXTERNAL_ID_MAX_LENGTH) {
            throw new LeagueInputRefused('externalId', LeagueInputRefused::TOO_LONG);
        }

        $holder = $this->leagueEntrantRepository->findByExternalId($league, $externalId);

        if ($holder !== null && ($own === null || $holder->id->equals($own->id) === false)) {
            throw new LeagueExternalIdTaken($externalId);
        }

        return $externalId;
    }
}
