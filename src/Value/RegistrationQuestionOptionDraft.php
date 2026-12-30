<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * An option as the organiser's form sends it
 */
readonly final class RegistrationQuestionOptionDraft
{
    public function __construct(
        public string $label,
        // Of an option the question has already; any other id is a new option, and the server makes the id
        public null|string $id = null,
        // The new name of an option people chose that the organiser said means the same thing. Another one is asked about again
        public null|string $confirmedLabel = null,
    ) {
    }
}
