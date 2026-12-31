<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ParticipantsSheet;

/**
 * Which answers people have changed since this organiser last looked (GetChangedRegistrationAnswers)
 */
readonly final class ParticipantsSheetChangedAnswers
{
    /**
     * @param list<ParticipantsSheetChangedAnswer> $list the newest first
     */
    public function __construct(
        // They have never looked: there is nothing to compare with, the sheet sets the start
        public bool $hasStart,
        public array $list = [],
    ) {
    }
}
