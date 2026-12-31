<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Value\AnswerReminderState;

readonly final class PersonWithMissingAnswers
{
    public function __construct(
        public string $participantId,
        public string $name,
        // Of their account, or confirmed by a registration without one - never the one the organisers wrote down
        public null|string $address,
        public string $locale,
        /** @var non-empty-list<RegistrationQuestionAsked> */
        public array $questions,
        public bool $mayStillSayNotKnownYet,
        // Counted over their rows before this one too: removed and added again they are the same person
        private null|DateTimeImmutable $askedAt,
        private int $timesAsked,
        private bool $wantsNone,
    ) {
    }

    public function stateAt(DateTimeImmutable $now): AnswerReminderState
    {
        return match (true) {
            $this->askedAt !== null && $this->askedAt > $now->modify('-' . CompetitionParticipant::ANSWER_REMINDER_EVERY) => AnswerReminderState::AskedRecently,
            $this->mayBeWrittenTo() === false, $this->timesAsked >= CompetitionParticipant::MAX_ANSWER_REMINDERS => AnswerReminderState::AskYourself,
            default => AnswerReminderState::Ask,
        };
    }

    /** Also when the e-mail's turn comes in the queue, where they count as asked already */
    public function mayBeWrittenTo(): bool
    {
        return $this->address !== null && $this->wantsNone === false;
    }
}
