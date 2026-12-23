<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use DateTimeImmutable;
use DateTimeZone;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueDivision;
use SpeedPuzzling\Web\Entity\LeagueGroup;
use SpeedPuzzling\Web\Entity\LeagueWeek;
use SpeedPuzzling\Web\Entity\LeagueWeekRound;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueRoundRefused;
use SpeedPuzzling\Web\Repository\CompetitionRoundPuzzleRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\LeagueDivisionRepository;
use SpeedPuzzling\Web\Repository\LeagueGroupRepository;
use SpeedPuzzling\Web\Value\League\LeaguePlaceName;
use SpeedPuzzling\Web\Value\League\LeagueWeekRoundSetting;

/**
 * The rounds of a league's weeks (SetLeagueWeeks, AddRoundsToLeague - docs/features/leagues/README.md "Weeks"). A round
 * new to the league must be of its category and of an event the acting player can edit (J16, Q16: also an event outside
 * the home - isInHome() only labels it). A round already in the league is kept as it is. Reads rounds and their puzzles
 * only - nothing of an event is written.
 */
readonly final class LeagueRounds
{
    public function __construct(
        private CompetitionRoundRepository $competitionRoundRepository,
        private CompetitionRoundPuzzleRepository $competitionRoundPuzzleRepository,
        private LeagueDivisionRepository $leagueDivisionRepository,
        private LeagueGroupRepository $leagueGroupRepository,
        private LeagueHomeAccess $leagueHomeAccess,
        private LeagueRoundRights $leagueRoundRights,
    ) {
    }

    /**
     * Before a change takes nights out of the league: a league's manager does not take out what they cannot put back (its
     * event is not theirs - docs/features/leagues/managers.md). A night that keeps another place in the league stays in it.
     *
     * @param list<LeagueWeekRound> $before every place of a night the league has
     * @param array<string, mixed> $kept round id => anything, the nights still in the league afterwards
     *
     * @throws LeagueInputRefused NIGHTS_NOT_YOURS
     */
    public function assertMayLeave(League $league, array $before, array $kept, null|string $actingPlayerId): void
    {
        foreach ($before as $weekRound) {
            if (!isset($kept[$weekRound->round->id->toString()]) && $this->leagueRoundRights->isOnlyManagerFor($actingPlayerId, $league, $weekRound->round->competition->id->toString())) {
                throw new LeagueInputRefused('nights', LeagueInputRefused::NIGHTS_NOT_YOURS);
            }
        }
    }

    /**
     * Whether the round's event is under the league's home (a series home: its editions; an organization home: its
     * one-time events and the editions of its series) - a label on the organiser page, never a refusal.
     */
    public static function isInHome(League $league, Competition $competition): bool
    {
        if ($league->series !== null) {
            return $competition->series !== null && $competition->series->id->equals($league->series->id);
        }

        $organization = $league->organization;

        if ($organization === null) {
            return false;
        }

        return ($competition->organization !== null && $competition->organization->id->equals($organization->id))
            || ($competition->series?->organization !== null && $competition->series->organization->id->equals($organization->id));
    }

    /**
     * The round's day where it is played - weeks are matched by it (the week whose starts_on ≤ the day < starts_on + 7).
     */
    public static function localDay(CompetitionRound $round): DateTimeImmutable
    {
        $local = $round->startsAt->setTimezone(new DateTimeZone($round->displayTimezone()));

        return new DateTimeImmutable($local->format('Y-m-d'), new DateTimeZone('UTC'));
    }

    public static function weekCovers(LeagueWeek $week, DateTimeImmutable $day): bool
    {
        if ($week->startsOn === null) {
            return false;
        }

        $start = new DateTimeImmutable($week->startsOn->format('Y-m-d'), new DateTimeZone('UTC'));

        return $start <= $day && $day < $start->modify('+7 days');
    }

    /**
     * The week round to save - checked against the league (category and the acting player's rights for a round new to
     * the league, the division).
     *
     * @param array<string, true> $roundIdsInLeague rounds the league holds already (lower case ids) - not checked again
     *
     * @throws LeagueRoundRefused
     * @throws LeagueAccessDenied
     * @throws LeagueInputRefused
     */
    public function weekRound(League $league, LeagueWeek $week, LeagueWeekRoundSetting $setting, array $roundIdsInLeague, null|string $actingPlayerId): LeagueWeekRound
    {
        $round = $this->round($setting->roundId);

        if (!isset($roundIdsInLeague[$round->id->toString()])) {
            if ($round->category !== $league->category) {
                throw new LeagueRoundRefused($setting->roundId, LeagueRoundRefused::CATEGORY);
            }

            $this->leagueHomeAccess->assertCanEditCompetition($actingPlayerId, $round->competition->id->toString());
        }

        return new LeagueWeekRound(
            id: Uuid::uuid7(),
            week: $week,
            round: $round,
            leagueDivision: $this->leagueDivision($league, $setting->leagueDivisionId),
            makeUp: $setting->makeUp,
            place: $this->place($setting),
            leagueGroup: $this->side($league, $setting->sideId),
        );
    }

    /**
     * @throws LeagueInputRefused
     */
    private function place(LeagueWeekRoundSetting $setting): null|string
    {
        $place = $setting->placeName();

        if ($place !== null && mb_strlen($place) > LeagueWeekRound::PLACE_MAX_LENGTH) {
            throw new LeagueInputRefused('place', LeagueInputRefused::TOO_LONG);
        }

        // Checked on what was sent: a newline would be collapsed into a space otherwise
        if ($setting->place !== null && LeaguePlaceName::isAllowed($setting->place) === false) {
            throw new LeagueInputRefused('place', LeagueInputRefused::INVALID_CHARACTERS);
        }

        return $place;
    }

    /**
     * The side playing the night - one of the league's
     *
     * @throws LeagueInputRefused
     */
    private function side(League $league, null|string $sideId): null|LeagueGroup
    {
        if ($sideId === null || $sideId === '') {
            return null;
        }

        return $this->leagueGroupRepository->findOfLeague($league, $sideId) ?? throw new LeagueInputRefused('sideId', LeagueInputRefused::UNKNOWN);
    }

    /**
     * @throws LeagueRoundRefused
     */
    public function round(string $roundId): CompetitionRound
    {
        try {
            return $this->competitionRoundRepository->get($roundId);
        } catch (CompetitionRoundNotFound) {
            throw new LeagueRoundRefused($roundId, LeagueRoundRefused::UNKNOWN);
        }
    }

    /**
     * The puzzles of the round (one for a classic round, the pool of a pick round), lower-case ids sorted - the
     * make-up proposal of AddRoundsToLeague compares weeks by them.
     *
     * @return list<string>
     */
    public function puzzleIds(CompetitionRound $round): array
    {
        $ids = array_values(array_unique($this->competitionRoundPuzzleRepository->puzzleIdsOfRound($round)));
        sort($ids);

        return $ids;
    }

    /**
     * @throws LeagueInputRefused
     */
    private function leagueDivision(League $league, null|string $divisionId): null|LeagueDivision
    {
        $divisions = $this->leagueDivisionRepository->ofLeague($league);

        if ($divisions === []) {
            return $divisionId === null ? null : throw new LeagueInputRefused('leagueDivisionId', LeagueInputRefused::DIVISION_NOT_ALLOWED);
        }

        if ($divisionId === null) {
            throw new LeagueInputRefused('leagueDivisionId', LeagueInputRefused::DIVISION_REQUIRED);
        }

        foreach ($divisions as $division) {
            if ($division->id->toString() === strtolower($divisionId)) {
                return $division;
            }
        }

        throw new LeagueInputRefused('leagueDivisionId', LeagueInputRefused::UNKNOWN);
    }
}
