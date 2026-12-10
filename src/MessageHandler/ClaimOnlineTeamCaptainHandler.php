<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Message\ClaimOnlineTeamCaptain;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionTeamRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Value\CanonicalUuid;
use SpeedPuzzling\Web\Value\OnlineEntryHolder;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A team that needs a captain gets one when a member's phone writes (ClaimOnlineTeamCaptain,
 * docs/features/online-competitions/join-link.md §3.3) - read under the event's participants lock, so whoever came
 * second finds the captain set and changes nothing. Not a member of a pair/team in that round (a solo round, taken out of
 * the team, not entered, another event's round): nothing happens.
 *
 * **The team's evidence is never stranded.** A team needs a captain only while it has none, or its captain left it with
 * nothing recorded on their row (CompetitionTeam::needsOnlineCaptain()) - a captain whose row holds the team's online
 * entry stays the anchor whatever happened to them. And a row becomes the captain only while it holds no online entry
 * and anchors no other team (a row holds one online entry): a member moved over from a team where they were the captain
 * keeps anchoring that team's evidence, so the next going member (by name) becomes this team's captain instead - a
 * warning says so. Nobody eligible: no captain, a warning; the member's phone is told `not_entered`.
 */
#[AsMessageHandler]
readonly final class ClaimOnlineTeamCaptainHandler
{
    public function __construct(
        private CompetitionParticipantRoundRepository $competitionParticipantRoundRepository,
        private CompetitionTeamRepository $competitionTeamRepository,
        private OnlineEntryRepository $onlineEntryRepository,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return bool the team has a new captain (the team's links' cached lookups are stale)
     */
    public function __invoke(ClaimOnlineTeamCaptain $message): bool
    {
        // Ids from a phone: only the canonical form reaches Postgres (`urn:uuid:…` passes Uuid::isValid())
        if (CanonicalUuid::isValid($message->roundId) === false || CanonicalUuid::isValid($message->participantId) === false) {
            return false;
        }

        $memberRound = $this->competitionParticipantRoundRepository->findOfParticipantInRound($message->participantId, $message->roundId);

        if ($memberRound === null || $memberRound->round->competition->id->toString() !== strtolower($message->competitionId)) {
            return false;
        }

        $team = OnlineEntryHolder::teamOf($memberRound);

        if ($team === null) {
            return false;
        }

        $captain = $team->onlineEntryRow();
        $captainHoldsAnEntry = $captain !== null && $this->onlineEntryRepository->ofEntry($captain->id->toString()) !== null;

        if ($team->needsOnlineCaptain($captainHoldsAnEntry) === false) {
            return false;
        }

        foreach ($this->candidates($team, $memberRound) as $candidate) {
            if ($this->mayAnchor($candidate, $team) === false) {
                $this->logger->warning('An online team member cannot become its captain - their row holds another online entry; the next member is tried.', [
                    'team_id' => $team->id->toString(),
                    'participant_round_id' => $candidate->id->toString(),
                ]);

                continue;
            }

            return $team->claimOnlineCaptain($candidate);
        }

        $this->logger->warning('No member of an online team can become its captain - every row holds another online entry.', [
            'team_id' => $team->id->toString(),
        ]);

        return false;
    }

    /**
     * The member whose phone wrote first, then every other going member in the organiser's order (by name)
     *
     * @return list<CompetitionParticipantRound>
     */
    private function candidates(CompetitionTeam $team, CompetitionParticipantRound $memberRound): array
    {
        $others = array_values(array_filter(
            $this->competitionParticipantRoundRepository->findByTeam($team),
            static fn (CompetitionParticipantRound $row): bool => $row !== $memberRound && $row->participant->isGoing(),
        ));
        usort($others, static fn (CompetitionParticipantRound $a, CompetitionParticipantRound $b): int => [$a->participant->name, $a->participant->id->toString()] <=> [$b->participant->name, $b->participant->id->toString()]);

        return [$memberRound, ...$others];
    }

    /**
     * The row holds no online entry and anchors no other team
     */
    private function mayAnchor(CompetitionParticipantRound $row, CompetitionTeam $team): bool
    {
        if ($this->onlineEntryRepository->ofEntry($row->id->toString()) !== null) {
            return false;
        }

        foreach ($this->competitionTeamRepository->anchoredBy($row) as $anchored) {
            if ($anchored !== $team) {
                return false;
            }
        }

        return true;
    }
}
