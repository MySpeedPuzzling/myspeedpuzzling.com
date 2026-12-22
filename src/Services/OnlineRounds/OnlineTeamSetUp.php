<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionJoinInvite;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Message\SendCompetitionJoinInviteEmail;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\CompetitionJoinInviteRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionTeamRepository;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\OnlineJoinMember;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RegistrationStatus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * The one place that makes a pair/team of an online round out of people who named each other (docs/features/
 * online-competitions/join-link.md §3.4 step 5, venue-parts.md §9): the join link (JoinOnlineRoundHandler) and the online
 * venue's check-in (VenueTeamWriter). Called inside a handler under the event's participants lock, after every check - it
 * checks nothing itself.
 */
readonly final class OnlineTeamSetUp
{
    public function __construct(
        private CompetitionTeamRepository $teamRepository,
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private CompetitionJoinInviteRepository $joinInviteRepository,
        private NotificationRepository $notificationRepository,
        private PlayerRepository $playerRepository,
        private GetUserBlocks $getUserBlocks,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private RoundRegistrations $roundRegistrations,
    ) {
    }

    /**
     * A new pair/team: whoever makes it is its captain from the start (join-link.md "As built: Stream B") - the team's
     * online entry lives on their row
     */
    public function create(CompetitionRound $round, CompetitionParticipantRound $captainRow, null|string $teamName): CompetitionTeam
    {
        $team = new CompetitionTeam(Uuid::uuid7(), $round, $teamName);
        $this->teamRepository->save($team);
        $captainRow->assignToTeam($team);
        $team->claimOnlineCaptain($captainRow);

        return $team;
    }

    /**
     * The partners: somebody of the event's list with their own row ($participantId), a typed partner as a new participant
     * with a claim link to share, a pick as the name $askedBy saw plus a request to the picked player - silently none when
     * the picked player blocks $askedBy (nobody can tell).
     *
     * @param list<OnlineJoinMember> $members
     *
     * @return list<array{participant: CompetitionParticipant, created: bool, entered: bool}> what this made
     */
    public function addMembers(
        CompetitionTeam $team,
        array $members,
        null|string $country,
        null|RegistrationStatus $registration,
        null|Player $askedBy,
    ): array {
        $now = $this->clock->now();
        $round = $team->round;
        $pickedIds = array_values(array_filter(array_map(static fn (OnlineJoinMember $member): null|string => $member->pickedPlayerId, $members)));
        $blockers = $askedBy !== null && $pickedIds !== [] ? $this->getUserBlocks->blockersOf([$askedBy->id->toString()]) : [];
        $added = [];

        foreach ($members as $member) {
            if ($member->participantId !== null) {
                $participant = $this->participantRepository->get($member->participantId);
                $row = $this->participantRoundRepository->findOfParticipantInRound($member->participantId, $round->id->toString());

                if ($row === null) {
                    $memberRound = new CompetitionParticipantRound(Uuid::uuid7(), $participant, $round, $team);
                    $this->participantRoundRepository->save($memberRound);
                    $this->roundRegistrations->entriesMade($memberRound);
                } else {
                    $row->assignToTeam($team);
                }

                $added[] = ['participant' => $participant, 'created' => false, 'entered' => $row === null];

                continue;
            }

            $participant = new CompetitionParticipant(
                id: Uuid::uuid7(),
                name: $member->name,
                country: $country,
                competition: $round->competition,
                source: ParticipantSource::JoinLink,
            );
            $this->participantRepository->save($participant);

            if ($registration !== null) {
                $participant->register($registration, $now);
            }

            $memberRound = new CompetitionParticipantRound(Uuid::uuid7(), $participant, $round, $team);
            $this->participantRoundRepository->save($memberRound);
            $this->roundRegistrations->entriesMade($memberRound);
            $added[] = ['participant' => $participant, 'created' => true, 'entered' => true];

            if ($member->pickedPlayerId === null) {
                $participant->assignClaimToken(OnlineToken::generate());

                continue;
            }

            // A picked player who blocks the joiner is never asked - the member stays the name, nobody can tell
            if (in_array($member->pickedPlayerId, $blockers, true)) {
                continue;
            }

            $picked = $this->playerRepository->get($member->pickedPlayerId);
            $invite = new CompetitionJoinInvite(Uuid::uuid7(), $memberRound, $picked, $askedBy, $now);
            $this->joinInviteRepository->save($invite);

            $this->notificationRepository->save(new Notification(
                Uuid::uuid7(),
                $picked,
                NotificationType::CompetitionJoinInvited,
                $now,
                actorPlayer: $askedBy,
                targetCompetitionParticipant: $participant,
            ));

            $this->messageBus->dispatch(new SendCompetitionJoinInviteEmail($invite->id->toString()), [new DispatchAfterCurrentBusStamp()]);
        }

        return $added;
    }
}
