<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Message\AddOnlineResultToProfile;
use SpeedPuzzling\Web\Message\ChangeOnlineResultToProfile;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * The person's "Add my result to my profile" (CompetitionParticipant::$onlineResultToProfile). A change - also the
 * first answer - makes every round they are entered in follow it after the commit (AddOnlineResultToProfile reads the
 * official result and the link itself: nothing happens where there is no result).
 */
#[AsMessageHandler]
readonly final class ChangeOnlineResultToProfileHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws CompetitionParticipantNotFound
     */
    public function __invoke(ChangeOnlineResultToProfile $message): bool
    {
        $participant = $this->participantRepository->getOfCompetition($message->competitionId, $message->participantId);

        if ($participant->onlineResultToProfile === $message->on) {
            return $message->on;
        }

        $participant->changeOnlineResultToProfile($message->on);

        foreach ($this->participantRoundRepository->ofParticipant($participant->id->toString()) as $entry) {
            $this->messageBus->dispatch(
                new AddOnlineResultToProfile($entry->round->id->toString(), $participant->id->toString()),
                [new DispatchAfterCurrentBusStamp()],
            );
        }

        return $message->on;
    }
}
