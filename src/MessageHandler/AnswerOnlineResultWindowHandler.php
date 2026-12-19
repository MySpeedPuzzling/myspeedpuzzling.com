<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineParticipantNotEntered;
use SpeedPuzzling\Web\Message\AddOnlineResultToProfile;
use SpeedPuzzling\Web\Message\AnswerOnlineResultWindow;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Value\OnlineEntryHolder;
use SpeedPuzzling\Web\Value\OnlineResultPhotoChoice;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Stores the window's answers on the round's online entry (a pair's/team's one entry - OnlineEntryHolder) and lets the
 * result follow after the commit (AddOnlineResultToProfile: while the player has not edited it on its own page).
 * "Remove" takes the photo off; keeping it again brings back the still found after Done.
 */
#[AsMessageHandler]
readonly final class AnswerOnlineResultWindowHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private OnlineEntryRepository $onlineEntryRepository,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws CompetitionParticipantNotFound
     * @throws OnlineParticipantNotEntered
     */
    public function __invoke(AnswerOnlineResultWindow $message): void
    {
        $participant = $this->participantRepository->getOfCompetition($message->competitionId, $message->participantId);
        $memberRound = $this->participantRoundRepository->findOfParticipantInRound($participant->id->toString(), $message->roundId)
            ?? throw new OnlineParticipantNotEntered();
        $holder = OnlineEntryHolder::rowOf($memberRound) ?? throw new OnlineParticipantNotEntered();
        $onlineEntry = $this->onlineEntryRepository->ofEntry($holder->id->toString()) ?? throw new OnlineParticipantNotEntered();

        if ($message->firstTry !== null) {
            $onlineEntry->answerFirstTry($message->firstTry);
        }

        if ($message->keepPhoto !== null) {
            $onlineEntry->chooseResultPhoto(
                $onlineEntry->resultPhotoMedia,
                $message->keepPhoto ? OnlineResultPhotoChoice::Auto : OnlineResultPhotoChoice::None,
            );
        }

        if ($message->photoPublic !== null) {
            $onlineEntry->showResultPhotoToOthers($message->photoPublic);
        }

        $this->messageBus->dispatch(
            new AddOnlineResultToProfile($message->roundId, $participant->id->toString()),
            [new DispatchAfterCurrentBusStamp()],
        );
    }
}
