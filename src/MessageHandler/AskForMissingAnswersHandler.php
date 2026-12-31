<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\AnswerRemindersNotAvailable;
use SpeedPuzzling\Web\Message\AskForMissingAnswers;
use SpeedPuzzling\Web\Message\SendAnswerReminder;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\EmailSuppressionRepository;
use SpeedPuzzling\Web\Services\AnswerReminders;
use SpeedPuzzling\Web\Value\AnswerReminderState;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Under the event's participants lock, so two organisers never ask the same person twice.
 */
#[AsMessageHandler]
readonly final class AskForMissingAnswersHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private CompetitionParticipantRepository $participantRepository,
        private EmailSuppressionRepository $emailSuppressionRepository,
        private AnswerReminders $answerReminders,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws AnswerRemindersNotAvailable
     */
    public function __invoke(AskForMissingAnswers $message): int
    {
        $competition = $this->competitionRepository->get($message->competitionId);
        $toAsk = $this->answerReminders->atEvent($competition)?->in(AnswerReminderState::Ask) ?? throw new AnswerRemindersNotAvailable();
        $now = $this->clock->now();
        $asked = 0;

        foreach ($this->participantRepository->ofCompetitionForInvitations($competition->id->toString(), $message->participantIds) as $participant) {
            $address = ($toAsk[$participant->id->toString()] ?? null)?->address;

            if ($address === null) {
                continue;
            }

            $participant->recordAnswerReminder($now);
            $asked++;

            // It takes no such mail from us: recorded and counted like everybody else, so the organisers learn nothing about it
            if ($this->emailSuppressionRepository->findByEmail($address)?->holdsBackAnswerReminders($now) === true) {
                continue;
            }

            $this->messageBus->dispatch(new SendAnswerReminder($participant->id->toString(), $address));
        }

        return $asked;
    }
}
