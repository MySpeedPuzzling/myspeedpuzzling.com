<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineVenue;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryEventRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Results\VenueTeamPlan;
use SpeedPuzzling\Web\Results\VenueTogetherQuestion;
use SpeedPuzzling\Web\Value\OnlineFinishRule;
use SpeedPuzzling\Web\Value\OnlineJoinMember;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * A host confirms a pair or team while its round runs (docs/features/online-competitions/venue-parts.md §9): when its entry
 * plays already, or has finished, whoever joins gets that time. That is right when they solve it together - the fourth of a
 * team may have sat there from the start - and wrong otherwise, so the host reads it and says so (VenueTogetherNotConfirmed).
 * The same for a pair made of somebody who plays alone: their own entry becomes the pair's. Reads only.
 */
readonly final class VenueTeamsInPlay
{
    public function __construct(
        private OnlineEntryRepository $onlineEntryRepository,
        private OnlineEntryEventRepository $onlineEntryEventRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
    ) {
    }

    /**
     * @param string $ownName who came, as they are called at the event
     */
    public function questionOf(VenueTeamPlan $plan, string $ownName, DateTimeImmutable $now): null|VenueTogetherQuestion
    {
        $clock = RoundClock::fromRound($plan->round, $now);

        if ($plan->alreadyIn || $clock->status !== RoundClock::RUNNING || $clock->startedAtMs === null) {
            return null;
        }

        // Whose phone the pair's/team's entry hangs on - a new one has its maker's
        $row = $plan->team === null ? $plan->ownRow : $plan->team->onlineEntryRow();

        if ($row === null || $this->onlineEntryRepository->hasOnlineEntry($row->id->toString()) === false) {
            return null;
        }

        $entry = $this->onlineEntryRepository->ofEntry($row->id->toString());
        $finish = $entry === null ? null : OnlineFinishRule::of(
            OnlineFinishRule::tapsFromEvents($this->onlineEntryEventRepository->finishEventsOfRun($entry->id->toString(), $clock->startedAtMs)),
            keepPuzzlingTakesBack: true,
        )->finish;
        $ownIsIn = $plan->team === null || $plan->ownRow?->team === $plan->team;
        $joining = array_map(static fn (OnlineJoinMember $member): string => $member->name, $plan->members);
        $seconds = $finish === null ? null : max(0, intdiv($finish->momentMs - $clock->startedAtMs, 1000));
        $who = [...($ownIsIn ? [] : [$plan->ownRow === null ? $ownName : $plan->ownRow->participant->id->toString()]), ...array_map(static fn (OnlineJoinMember $member): string => $member->participantId ?? $member->name, $plan->members)];
        sort($who);

        return new VenueTogetherQuestion(
            // What the host read: this time (or this start) and these people - anything else is read again
            key: implode(':', [$row->id->toString(), $seconds === null ? 'playing' : 'finished', $seconds ?? $clock->startedAtMs, hash('xxh128', implode("\n", $who))]),
            round: $plan->round->name,
            startedAt: new DateTimeImmutable('@' . intdiv($clock->startedAtMs, 1000)),
            timezone: $plan->round->displayTimezone(),
            seconds: $seconds,
            playing: $plan->team === null ? [$ownName] : array_map(
                static fn (CompetitionParticipantRound $member): string => $member->participant->name,
                array_values(array_filter($this->participantRoundRepository->findByTeam($plan->team), static fn (CompetitionParticipantRound $member): bool => $member->participant->isDeleted() === false)),
            ),
            joining: $ownIsIn ? $joining : [$ownName, ...$joining],
        );
    }
}
