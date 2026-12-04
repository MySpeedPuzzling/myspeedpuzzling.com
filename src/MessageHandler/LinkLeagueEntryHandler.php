<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Entity\LeagueEntryLink;
use SpeedPuzzling\Web\Entity\LeagueWeek;
use SpeedPuzzling\Web\Exceptions\LeagueEntrantNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\LinkLeagueEntry;
use SpeedPuzzling\Web\Repository\LeagueEntrantRepository;
use SpeedPuzzling\Web\Repository\LeagueEntryLinkRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRoundRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\Leagues\LeagueEntries;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The override for one entry (docs/features/leagues/README.md "Who is which team"): sets, changes or clears the
 * entry's LeagueEntryLink. The entry is only read. A week is taken only for an entry of a make-up night of the team's
 * division, and only an earlier week than the night's own (plan §3.2.2, J15): a regular night always counts for its
 * own week.
 */
#[AsMessageHandler]
readonly final class LinkLeagueEntryHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueEntrantRepository $leagueEntrantRepository,
        private LeagueEntryLinkRepository $leagueEntryLinkRepository,
        private LeagueWeekRepository $leagueWeekRepository,
        private LeagueWeekRoundRepository $leagueWeekRoundRepository,
        private PlayerRepository $playerRepository,
        private LeagueEntries $leagueEntries,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueEntrantNotFound
     * @throws LeagueInputRefused an unknown entry or week
     * @throws LeagueLinkRefused NOT_IN_LEAGUE, TEAM_REMOVED, NOT_A_MAKE_UP, NOT_AN_EARLIER_WEEK
     */
    public function __invoke(LinkLeagueEntry $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $existing = $this->leagueEntryLinkRepository->findOfEntry($league, $message->entry);

        if ($message->clear) {
            if ($existing !== null) {
                $this->leagueEntryLinkRepository->delete($existing);
            }

            return;
        }

        [$participantRound, $team] = $this->leagueEntries->inLeague($league, $message->entry);
        $entrant = $message->entrantId !== null ? $this->leagueEntrantRepository->getOfLeague($league, $message->entrantId) : null;

        if ($entrant !== null && $entrant->isRemoved()) {
            throw new LeagueLinkRefused(LeagueLinkRefused::TEAM_REMOVED);
        }

        $week = $message->weekId !== null ? $this->week($this->leagueWeekRepository->ofLeague($league), $message->weekId) : null;
        $round = $team !== null ? $team->round : $participantRound?->round;

        if ($week !== null) {
            $makeUpWeek = $round !== null ? $this->makeUpWeek($league, $round, $entrant) : null;

            if ($makeUpWeek === null) {
                throw new LeagueLinkRefused(LeagueLinkRefused::NOT_A_MAKE_UP);
            }

            if ($week->position >= $makeUpWeek->position) {
                throw new LeagueLinkRefused(LeagueLinkRefused::NOT_AN_EARLIER_WEEK);
            }
        }
        $now = $this->clock->now();
        $by = $message->actingPlayerId !== null ? $this->playerRepository->get($message->actingPlayerId) : null;

        if ($existing !== null) {
            $existing->change($entrant, $message->substitute, $week, $now, $by);

            return;
        }

        $this->leagueEntryLinkRepository->save(new LeagueEntryLink(
            id: Uuid::uuid7(),
            league: $league,
            participantRound: $participantRound,
            team: $team,
            entrant: $entrant,
            createdAt: $now,
            substitute: $message->substitute,
            week: $week,
            createdByPlayer: $by,
        ));
    }

    /**
     * The week the round is a make-up night in for the team's division (as the reader decides it - per mapping): a
     * mapping without a division covers every division; without a team (not in this league), any make-up mapping.
     */
    private function makeUpWeek(League $league, CompetitionRound $round, null|LeagueEntrant $entrant): null|LeagueWeek
    {
        foreach ($this->leagueWeekRoundRepository->ofLeague($league) as $weekRound) {
            if ($weekRound->makeUp === false || $weekRound->round->id->equals($round->id) === false) {
                continue;
            }

            $division = $weekRound->leagueDivision;

            if ($division === null || $entrant === null || $entrant->division === null || $division->id->equals($entrant->division->id)) {
                return $weekRound->week;
            }
        }

        return null;
    }

    /**
     * @param list<LeagueWeek> $weeks
     *
     * @throws LeagueInputRefused
     */
    private function week(array $weeks, string $weekId): LeagueWeek
    {
        foreach ($weeks as $week) {
            if ($week->id->toString() === strtolower($weekId)) {
                return $week;
            }
        }

        throw new LeagueInputRefused('weekId', LeagueInputRefused::UNKNOWN);
    }
}
