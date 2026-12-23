<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Query\GetCompetitionPermissions;
use SpeedPuzzling\Web\Query\GetLeagueCandidateRounds;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueCandidateRound;

/**
 * The rounds the organiser pages offer for a league's weeks (plan v2 ORG, J16): the rounds of the league's category of
 * the events under its home, and of every other event the organiser may edit (an admin: only the home's - and the event
 * asked for). The handlers check the rights again (LeagueRounds::weekRound()).
 */
readonly final class LeagueCandidateRounds
{
    public function __construct(
        private GetLeagueCandidateRounds $getLeagueCandidateRounds,
        private GetCompetitionPermissions $getCompetitionPermissions,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Of events the player may edit alone: a league's manager is on no event's team, so the home's rounds - drafts and
     * their puzzles included - are not told (docs/features/leagues/managers.md).
     *
     * @return list<LeagueCandidateRound>
     */
    public function of(League $league, string $playerId, bool $isAdmin, null|string $onlyCompetitionId = null): array
    {
        $competitionIds = $isAdmin ? [] : $this->getCompetitionPermissions->forPlayer($playerId)->editableCompetitionIds();

        if ($onlyCompetitionId !== null && ($isAdmin || in_array(strtolower($onlyCompetitionId), $competitionIds, true))) {
            $competitionIds[] = strtolower($onlyCompetitionId);
        }

        $candidates = $this->getLeagueCandidateRounds->forLeague(
            $league->id->toString(),
            $league->category,
            $league->series?->id->toString(),
            $league->organization?->id->toString(),
            $competitionIds,
            $onlyCompetitionId,
            // One event's nights (add nights) all; the weeks page only those near the league's own
            $onlyCompetitionId === null ? $league->id->toString() : null,
            $this->clock->now(),
        );

        return $isAdmin ? $candidates : $this->editable($candidates, $playerId);
    }

    /**
     * The nights that could fill a league's empty weeks: those of its season, when every week says when it starts, and
     * of its home's events first - another event of the organiser only when the home has none. A night in another
     * league's week has its place.
     *
     * @param list<null|DateTimeImmutable> $weekStarts
     *
     * @return list<LeagueCandidateRound>
     */
    public function forEmptyWeeks(League $league, string $playerId, bool $isAdmin, array $weekStarts): array
    {
        // An admin's list is the home's only
        $ofTheHome = $this->of($league, $playerId, true);

        return self::inSeason($isAdmin ? $ofTheHome : $this->editable($ofTheHome, $playerId), $weekStarts)
            ?: ($isAdmin ? [] : self::inSeason($this->of($league, $playerId, false), $weekStarts));
    }

    /**
     * @param list<LeagueCandidateRound> $candidates
     *
     * @return list<LeagueCandidateRound>
     */
    private function editable(array $candidates, string $playerId): array
    {
        $permissions = $this->getCompetitionPermissions->forPlayer($playerId);

        return array_values(array_filter($candidates, static fn (LeagueCandidateRound $night): bool => $permissions->canEditCompetition($night->competitionId)));
    }

    /**
     * @param list<LeagueCandidateRound> $candidates
     * @param list<null|DateTimeImmutable> $weekStarts
     *
     * @return list<LeagueCandidateRound>
     */
    private static function inSeason(array $candidates, array $weekStarts): array
    {
        $candidates = array_values(array_filter($candidates, static fn (LeagueCandidateRound $night): bool => $night->inAnotherLeague === false));

        if ($weekStarts === [] || in_array(null, $weekStarts, true)) {
            return $candidates;
        }

        // A day of grace before (a night is stored in UTC), and the last week whole
        $from = min($weekStarts)->modify('-1 day');
        $to = max($weekStarts)->modify('+8 days');

        return array_values(array_filter($candidates, static fn (LeagueCandidateRound $night): bool => $night->startsAt >= $from && $night->startsAt < $to));
    }
}
