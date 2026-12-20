<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\OnlineEntry;
use SpeedPuzzling\Web\Exceptions\OnlineParticipantNotEntered;
use SpeedPuzzling\Web\Exceptions\OnlineRoundNotOnline;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceSolving;
use SpeedPuzzling\Web\Value\OnlineEntryHolder;

/**
 * The online entry a participant's phone writes to (RecordOnlineEntryEvents, RegisterOnlineMedia): the participant's
 * entry in the round the phone named - any round of their competition that uses online timing, not only the current
 * one, so what a phone reports late (a time-up count, an end photo) still lands on the round it belongs to after the
 * next round became the current one. Created on the phone's first contact with the round (only persisted - the
 * handler's transaction writes it).
 *
 * A pair/team round (docs/features/online-competitions/join-link.md §3.3, OnlineEntryHolder): the team's one online
 * entry, on the row set as its captain (whatever became of that row - the evidence stays the team's), whichever member's
 * phone it is. A team that needs a captain is not entered here yet - the participant API claims the captaincy first for
 * every round a request names (ClaimOnlineTeamCaptain, under the event's participants lock), this never writes a team.
 */
readonly final class OnlineEntryResolver
{
    public function __construct(
        private OnlineRoundRepository $onlineRoundRepository,
        private CompetitionParticipantRoundRepository $competitionParticipantRoundRepository,
        private OnlineEntryRepository $onlineEntryRepository,
        private ClockInterface $clock,
        private AdvanceSolving $advanceSolving,
    ) {
    }

    /**
     * @throws OnlineRoundNotOnline the round does not use online timing, or it is another competition's
     * @throws OnlineParticipantNotEntered also who solved the round in advance: their live page is closed
     *         (venue-parts.md §7) - `$forAdvance` is the recording itself
     */
    public function resolve(CompetitionParticipant $participant, string $roundId, bool $forAdvance = false): OnlineEntry
    {
        $onlineRound = $this->onlineRoundRepository->ofRound($roundId);

        if ($onlineRound === null || $onlineRound->round->competition->id->equals($participant->competition->id) === false) {
            throw new OnlineRoundNotOnline();
        }

        $memberRound = $this->competitionParticipantRoundRepository->findOfParticipantInRound(
            $participant->id->toString(),
            $onlineRound->round->id->toString(),
        ) ?? throw new OnlineParticipantNotEntered();

        $entry = OnlineEntryHolder::rowOf($memberRound) ?? throw new OnlineParticipantNotEntered();

        $onlineEntry = $this->onlineEntryRepository->ofEntry($entry->id->toString());

        if ($onlineEntry === null) {
            // A captain who left the team with nothing recorded is no anchor any more: a new one is claimed first
            // (CompetitionTeam::needsOnlineCaptain()) - never a new online entry on a row that is not the team's
            if ($entry !== $memberRound && $memberRound->team?->hasValidOnlineCaptain() === false) {
                throw new OnlineParticipantNotEntered();
            }

            $onlineEntry = new OnlineEntry(
                id: Uuid::uuid7(),
                entry: $entry,
                firstSeenAt: $this->clock->now(),
            );
            $this->onlineEntryRepository->save($onlineEntry);
        } elseif ($forAdvance === false && $onlineRound->advanceEverAllowed && $this->advanceSolving->keepsOutOfTheLiveRound($entry->id->toString())) {
            throw new OnlineParticipantNotEntered();
        }

        return $onlineEntry;
    }
}
