<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRunNotFound;
use SpeedPuzzling\Web\Message\AddOnlineResultToProfile;
use SpeedPuzzling\Web\Message\AnswerAdvanceFirstTry;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRunRepository;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRunOnProfile;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceSolving;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Kept with the recording until it is official (AdvanceRunRelease takes it to the round's entry); from then on it is the
 * answer of the entry, until the result is on the profile: then it is changed on the result itself, and an answer from a page
 * that does not know yet changes nothing (AdvanceRunOnProfile - the page says what the result says).
 */
#[AsMessageHandler]
readonly final class AnswerAdvanceFirstTryHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private AdvanceSolving $advanceSolving,
        private OnlineAdvanceRunRepository $runRepository,
        private AdvanceRunOnProfile $advanceRunOnProfile,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws OnlineAdvanceRunNotFound
     * @throws OnlineAdvanceRefused
     */
    public function __invoke(AnswerAdvanceFirstTry $message): void
    {
        $participant = $this->participantRepository->getActiveOfCompetition($message->competitionId, $message->participantId);
        $run = array_find(
            $this->advanceSolving->runsOf($message->roundId, $participant),
            static fn (OnlineAdvanceRun $one): bool => $one->id->toString() === strtolower($message->runId),
        ) ?? throw new OnlineAdvanceRunNotFound();
        $run = $this->runRepository->getToChange($message->roundId, $run->id->toString());

        if (in_array($run->status, [OnlineAdvanceRunStatus::Sent, OnlineAdvanceRunStatus::Accepted], true) === false) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::NOT_RUNNING);
        }

        if ($this->advanceRunOnProfile->of($run, $participant) !== null) {
            return;
        }

        $run->answerFirstTry($message->firstTry);

        if ($run->releasedAt === null) {
            return;
        }

        $run->onlineEntry->answerFirstTry($message->firstTry);
        $this->messageBus->dispatch(
            new AddOnlineResultToProfile($message->roundId, $participant->id->toString()),
            [new DispatchAfterCurrentBusStamp()],
        );
    }
}
