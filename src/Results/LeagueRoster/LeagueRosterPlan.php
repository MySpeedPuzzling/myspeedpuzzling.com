<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueRoster;

use SpeedPuzzling\Web\Value\League\LeagueEntrantUpsert;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * A league roster's preview (LeagueRosterPlanner): every team with its choices and status, the participant import of
 * each venue event, and the teams the league upserts by ticket. `fingerprint` covers all of it - the confirm writes
 * nothing when it changed.
 */
readonly final class LeagueRosterPlan
{
    /**
     * @param list<LeagueRosterTeamPlan> $teams
     * @param list<LeagueRosterEventPlan> $events
     * @param list<LeagueEntrantUpsert> $upserts
     * @param array<int, list<TranslatableMessage>> $teamMessages roster row => what its venue's plan says about the team
     *        (row numbers given as its ticket)
     */
    public function __construct(
        public array $teams,
        public array $events,
        public array $upserts,
        public string $stateHash,
        public string $fingerprint,
        public array $teamMessages = [],
    ) {
    }

    /**
     * @return list<TranslatableMessage>
     */
    public function messagesOf(LeagueRosterTeamPlan $team): array
    {
        return $this->teamMessages[$team->team->row] ?? [];
    }

    /**
     * @return list<string> order numbers whose teams the organiser confirms (a known ticket of the order changed its name)
     */
    public function ordersToConfirm(): array
    {
        $orders = [];

        foreach ($this->teams as $team) {
            if ($team->orderToConfirm) {
                $orders[$team->team->orderNumber] = true;
            }
        }

        return array_map(strval(...), array_keys($orders));
    }

    public function count(string $status): int
    {
        return count(array_filter($this->teams, static fn (LeagueRosterTeamPlan $team): bool => $team->status === $status));
    }

    /**
     * Teams whose partner is not known yet, among those imported.
     */
    public function captainOnly(): int
    {
        return count(array_filter($this->teams, static fn (LeagueRosterTeamPlan $team): bool => $team->isImported() && $team->team->partner === ''));
    }

    /**
     * @return list<string> the first ticket of each removed team's row - what UpsertLeagueEntrants skips
     */
    public function skippedRemoved(): array
    {
        return array_values(array_map(
            static fn (LeagueRosterTeamPlan $team): string => $team->team->externalId,
            array_filter($this->teams, static fn (LeagueRosterTeamPlan $team): bool => $team->status === LeagueRosterTeamPlan::REMOVED),
        ));
    }

    public function canBeApplied(): bool
    {
        if ($this->upserts === []) {
            return false;
        }

        foreach ($this->events as $event) {
            if (!$event->plan->canBeApplied()) {
                return false;
            }
        }

        return true;
    }
}
