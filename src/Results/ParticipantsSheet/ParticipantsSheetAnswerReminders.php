<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ParticipantsSheet;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\AnswerReminderEmail;

/**
 * "Ask 6 people by e-mail" (docs/features/competitions-management/registration.md "Asking by e-mail"). Why somebody has to be asked
 * in person is in no field: the organisers would read there who takes no e-mail.
 */
readonly final class ParticipantsSheetAnswerReminders implements \JsonSerializable
{
    public function __construct(
        /** @var array<string, list<string>> participant id => the questions they would be asked about */
        public array $ask,
        /** @var list<string> participant ids */
        public array $askedRecently,
        /** @var list<string> participant ids */
        public array $askYourself,
        /** @var array<string, DateTimeImmutable> participant id => the last e-mail */
        public array $askedAt,
        /** @var array<string, string> question id => how the list says it, where it is not the question's own label */
        public array $labels,
        /** @var array<string, int> language => how many of the e-mails are in it, the most first */
        public array $languages,
        public null|string $lastDay,
        public bool $somebodyLeftSomeEmpty,
        // As the first of them gets it, in the organiser's language
        public null|AnswerReminderEmail $email,
    ) {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'ask' => (object) $this->ask,
            'askedRecently' => $this->askedRecently,
            'askYourself' => $this->askYourself,
            'askedAt' => (object) array_map(static fn (DateTimeImmutable $at): string => $at->format(DateTimeImmutable::ATOM), $this->askedAt),
            'labels' => (object) $this->labels,
            'languages' => (object) $this->languages,
            'lastDay' => $this->lastDay,
            'somebodyLeftSomeEmpty' => $this->somebodyLeftSomeEmpty,
            'email' => $this->email,
        ];
    }
}
