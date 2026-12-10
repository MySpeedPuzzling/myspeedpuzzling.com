<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionJoinInviteNotAvailable;
use SpeedPuzzling\Web\Exceptions\CompetitionJoinInviteNotFound;
use SpeedPuzzling\Web\Message\AnswerCompetitionJoinInvite;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\CompetitionJoinInviteRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\CompetitionSelfJoin;
use SpeedPuzzling\Web\Services\ParticipantLinking\ParticipantLinks;
use SpeedPuzzling\Web\Value\JoinInviteAnswer;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The picked player answers a co-puzzler pick (docs/features/online-competitions/join-link.md D5, §3.4 "Accepting a
 * pick"). Only the picked player, only while the invite waits, only while its member row is on the event's list - and
 * never across a block either way (the neutral CompetitionJoinInviteNotAvailable: nobody can tell a block apart).
 * Accept links the player to the member row (`join_invite`); the player's other rows at the event are let go of by
 * CompetitionSelfJoin's rules (an own row goes away unless it holds official results, an organiser's row stays on their
 * list, unlinked) - one person, one row per event. Decline keeps the name. Everything checked before the first change.
 */
#[AsMessageHandler]
readonly final class AnswerCompetitionJoinInviteHandler
{
    public function __construct(
        private CompetitionJoinInviteRepository $joinInviteRepository,
        private PlayerRepository $playerRepository,
        private GetUserBlocks $getUserBlocks,
        private CompetitionSelfJoin $competitionSelfJoin,
        private ParticipantLinks $participantLinks,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CompetitionJoinInviteNotFound not the player's invite, or not of this event
     * @throws CompetitionJoinInviteNotAvailable
     */
    public function __invoke(AnswerCompetitionJoinInvite $message): void
    {
        $invite = $this->joinInviteRepository->get($message->inviteId);
        $memberRound = $invite->participantRound;
        $member = $memberRound->participant;
        $competition = $member->competition;

        if ($invite->invitedPlayer->id->toString() !== $message->playerId || $competition->id->toString() !== $message->competitionId) {
            throw new CompetitionJoinInviteNotFound();
        }

        if ($invite->isAnswered() || $member->isDeleted()) {
            throw new CompetitionJoinInviteNotAvailable();
        }

        $now = $this->clock->now();

        if ($message->accept === false) {
            $invite->answer(JoinInviteAnswer::Declined, $now);

            return;
        }

        $player = $this->playerRepository->get($message->playerId);
        $inviter = $invite->invitedByPlayer;

        if ($inviter !== null && $this->getUserBlocks->blockedEitherWay($message->playerId, [$inviter->id->toString()]) !== []) {
            throw new CompetitionJoinInviteNotAvailable();
        }

        // Somebody else holds the row meanwhile (the organiser linked another person, a claim link was used)
        if ($member->player !== null && $member->isConnectedTo($player) === false) {
            throw new CompetitionJoinInviteNotAvailable();
        }

        $invite->answer(JoinInviteAnswer::Accepted, $now);
        $this->competitionSelfJoin->releaseOtherParticipants($competition->id->toString(), $player, keep: $member);
        $this->participantLinks->link($member, $player, ParticipantLinkMethod::JoinInvite, $player, $now);
    }
}
