<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantAlreadyConnectedToDifferentPlayer;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\ParticipantRegisteredWithoutAccount;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ConnectCompetitionParticipant;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Query\GetCompetitionParticipants;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\GuestRegistrationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\ParticipantLinking\ParticipantLinks;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Value\ParticipantLinkAction;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

#[AsMessageHandler]
readonly final class ConnectCompetitionParticipantHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private PlayerRepository $playerRepository,
        private GuestRegistrationRepository $guestRegistrationRepository,
        private LoggerInterface $logger,
        private ClockInterface $clock,
        private GetCompetitionParticipants $getCompetitionParticipants,
        private ParticipantLinks $participantLinks,
        private RoundRegistrations $roundRegistrations,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * Its only dispatcher is compete_connect - the player opened the online personal link signed in (`online_link`).
     *
     * @throws CompetitionParticipantNotFound
     * @throws PlayerNotFound
     * @throws CompetitionParticipantAlreadyConnectedToDifferentPlayer
     * @throws ParticipantRegisteredWithoutAccount
     */
    public function __invoke(ConnectCompetitionParticipant $message): void
    {
        $player = $this->playerRepository->get($message->playerId);

        // Everything checked before anything changes: a rolled-back handler leaves its changed entities in the entity
        // manager, and the next flush of the same request would still write them
        $participant = $message->participantId !== null
            ? $this->participantRepository->getActiveOfCompetition($message->competitionId, $message->participantId)
            : null;

        if ($participant?->player !== null && $participant->player->id->equals($player->id) === false) {
            $this->logger->warning('Competition participant connection to multiple players', [
                'participant_id' => $participant->id->toString(),
                'existing_connected_player_id' => $participant->player->id->toString(),
                'new_player_id' => $player->id->toString(),
            ]);

            throw new CompetitionParticipantAlreadyConnectedToDifferentPlayer();
        }

        // The personal link of an online round is handed out by name at the venue's door - it proves nothing about their
        // registration (OnlineConnectRules says it before; here for whoever dispatches this next)
        if ($participant !== null && $this->guestRegistrationRepository->holdsForAGuest($participant)) {
            throw new ParticipantRegisteredWithoutAccount();
        }

        $now = $this->clock->now();

        // 1. Disconnect existing connection(s)
        $connections = $this->getCompetitionParticipants->getPlayerConnections(
            $message->competitionId,
            $player->id->toString(),
        );

        foreach ($connections as $participantId) {
            // Re-picking your own participant keeps the link and its moment (TimeProposalOwnership)
            if ($participant !== null && $participant->id->toString() === $participantId && $participant->isConnectedTo($player)) {
                continue;
            }

            $connectedParticipant = $this->participantRepository->get($participantId);

            if ($participant !== null && $participant->competition->takesRegistrationsByRound()) {
                // Nobody asked them to give up a round: what they chose goes on with the row they go on with
                $this->roundRegistrations->moveOwnChoices($connectedParticipant, $participant);
            } else {
                $this->roundRegistrations->releaseOwnChoicesOf([$connectedParticipant]);
            }

            $this->participantLinks->unlink($connectedParticipant, ParticipantLinkAction::Unlinked, $player, $now);
        }

        if ($participant === null) {
            return;
        }

        // 2. Make new connection - already theirs keeps its moment (ParticipantLinks::link())
        $this->participantLinks->link($participant, $player, ParticipantLinkMethod::OnlineLink, $player, $now);
        // Their name may be another now, and their account one of a pair with a solve recorded in advance (AdvanceCameraOff)
        $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($participant->competition->id->toString()), [new DispatchAfterCurrentBusStamp()]);
    }
}
