<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\OnlineProfileResult;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineParticipantNotEntered;
use SpeedPuzzling\Web\Exceptions\OnlineResultRefused;
use SpeedPuzzling\Web\Message\AddOnlineResultToProfile;
use SpeedPuzzling\Web\Message\AnswerOnlineResultWindow;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Repository\OnlineProfileResultRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineProfileMembers;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineResultConfirmation;
use SpeedPuzzling\Web\Value\OnlineEntryHolder;
use SpeedPuzzling\Web\Value\OnlineProfileResultStatus;
use SpeedPuzzling\Web\Value\OnlineResultPhotoChoice;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Stores the window's answers on the round's online entry (a pair's/team's one entry - OnlineEntryHolder) and lets the
 * result follow after the commit (AddOnlineResultToProfile: while the player has not edited it on its own page).
 * "Remove" takes the photo off; keeping it again brings back the still found after Done.
 *
 * Nobody changes what is on somebody else's profile: once the result is on a teammate's, an answer (of a page opened before)
 * changes nothing - the page is answered what is so (OnlineProfileWindow). Until then the first try is the pair's or team's,
 * any of them may answer it; the photo is decided by the one whose profile it goes to.
 */
#[AsMessageHandler]
readonly final class AnswerOnlineResultWindowHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private OnlineEntryRepository $onlineEntryRepository,
        private OnlineProfileResultRepository $profileResultRepository,
        private OnlineProfileMembers $profileMembers,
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

        $link = $this->linkOf($memberRound);

        if ($link?->isTeammatesOf($participant->player) === true) {
            return;
        }

        $decidesAboutPhoto = ($link !== null && $link->status !== OnlineProfileResultStatus::Removed) || $this->profileMembers->goesTo($participant, $memberRound);

        if ($message->firstTry !== null) {
            $onlineEntry->answerFirstTry($message->firstTry);
        }

        if ($message->keepPhoto !== null && $decidesAboutPhoto) {
            $onlineEntry->chooseResultPhoto(
                $onlineEntry->resultPhotoMedia,
                $message->keepPhoto ? OnlineResultPhotoChoice::Auto : OnlineResultPhotoChoice::None,
            );
        }

        if ($message->photoPublic !== null && $decidesAboutPhoto) {
            $onlineEntry->showResultPhotoToOthers($message->photoPublic);
        }

        $this->messageBus->dispatch(
            new AddOnlineResultToProfile($message->roundId, $participant->id->toString()),
            [new DispatchAfterCurrentBusStamp()],
        );
    }

    private function linkOf(CompetitionParticipantRound $memberRound): null|OnlineProfileResult
    {
        try {
            $entryRef = OnlineResultConfirmation::entryRef($memberRound)->toString();
        } catch (OnlineResultRefused) {
            return null;
        }

        return $this->profileResultRepository->ofEntry($memberRound->round->id->toString(), $entryRef);
    }
}
