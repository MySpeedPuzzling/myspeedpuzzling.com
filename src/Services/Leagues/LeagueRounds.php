<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use DateTimeImmutable;
use DateTimeZone;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionDivision;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueDivision;
use SpeedPuzzling\Web\Entity\LeagueWeek;
use SpeedPuzzling\Web\Entity\LeagueWeekRound;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueRoundRefused;
use SpeedPuzzling\Web\Repository\CompetitionDivisionRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\LeagueDivisionRepository;
use SpeedPuzzling\Web\Value\League\LeagueWeekRoundSetting;

/**
 * The rounds of a league's weeks (SetLeagueWeeks, AddRoundsToLeague - docs/features/leagues/README.md "Weeks"). A round
 * new to the league must be of its category, of an event under its home (Q16: a series home takes its editions; an
 * organization home its one-time events and the editions of its series) and of an event the acting player can edit. A
 * round already in the league is kept as it is, even when it moved out of the home since (the organiser page warns).
 * Reads rounds only - nothing of an event is written.
 */
readonly final class LeagueRounds
{
    public function __construct(
        private CompetitionRoundRepository $competitionRoundRepository,
        private CompetitionDivisionRepository $competitionDivisionRepository,
        private LeagueDivisionRepository $leagueDivisionRepository,
        private LeagueHomeAccess $leagueHomeAccess,
    ) {
    }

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
     * The week round to save - checked against the league (category, home, the acting player's rights for a round new to
     * the league, the divisions).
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

            if (self::isInHome($league, $round->competition) === false) {
                throw new LeagueRoundRefused($setting->roundId, LeagueRoundRefused::OUTSIDE_HOME);
            }

            $this->leagueHomeAccess->assertCanEditCompetition($actingPlayerId, $round->competition->id->toString());
        }

        return new LeagueWeekRound(
            id: Uuid::uuid7(),
            week: $week,
            round: $round,
            leagueDivision: $this->leagueDivision($league, $setting->leagueDivisionId),
            competitionDivision: $this->competitionDivision($round, $setting),
            makeUp: $setting->makeUp,
        );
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

    /**
     * @throws LeagueRoundRefused
     */
    private function competitionDivision(CompetitionRound $round, LeagueWeekRoundSetting $setting): null|CompetitionDivision
    {
        if ($setting->competitionDivisionId === null) {
            return null;
        }

        $division = Uuid::isValid($setting->competitionDivisionId) ? $this->competitionDivisionRepository->find($setting->competitionDivisionId) : null;

        if ($division === null || $division->competition->id->equals($round->competition->id) === false) {
            throw new LeagueRoundRefused($setting->roundId, LeagueRoundRefused::COMPETITION_DIVISION);
        }

        return $division;
    }
}
