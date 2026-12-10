<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\ClaimOnlineTeamCaptain;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Value\OnlineEntryHolder;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The member becomes their team's online captain when the team has none (ClaimOnlineTeamCaptain,
 * docs/features/online-competitions/join-link.md §3.3) - read under the event's participants lock, so whoever came
 * second finds the captain set and changes nothing. Not a member of a pair/team in that round (a solo round, taken out of
 * the team, not entered, another event's round): nothing happens.
 *
 * The captain left the team (or the event) while the team competed: the team's online entry is handed over to the new
 * captain's row with everything recorded on it (OnlineEntry::handOverTo()) - the evidence stays the team's, the person who
 * left never opens it again. A new captain whose row already holds an online entry (moved over from another team where it
 * was the captain) keeps that one - a row holds one online entry.
 */
#[AsMessageHandler]
readonly final class ClaimOnlineTeamCaptainHandler
{
    public function __construct(
        private CompetitionParticipantRoundRepository $competitionParticipantRoundRepository,
        private OnlineEntryRepository $onlineEntryRepository,
    ) {
    }

    /**
     * @return bool the member is the team's captain now and was not before (the team's links' cached lookups are stale)
     */
    public function __invoke(ClaimOnlineTeamCaptain $message): bool
    {
        $memberRound = $this->competitionParticipantRoundRepository->findOfParticipantInRound($message->participantId, $message->roundId);

        if ($memberRound === null || $memberRound->round->competition->id->toString() !== strtolower($message->competitionId)) {
            return false;
        }

        $team = OnlineEntryHolder::teamOf($memberRound);

        if ($team === null || $team->onlineCaptain() !== null) {
            return false;
        }

        $previousCaptain = $team->onlineCaptainRound;
        $team->claimOnlineCaptain($memberRound);

        if ($previousCaptain !== null && $previousCaptain !== $memberRound) {
            $teamsEntry = $this->onlineEntryRepository->ofEntry($previousCaptain->id->toString());

            if ($teamsEntry !== null && $this->onlineEntryRepository->ofEntry($memberRound->id->toString()) === null) {
                $teamsEntry->handOverTo($memberRound);
            }
        }

        return true;
    }
}
