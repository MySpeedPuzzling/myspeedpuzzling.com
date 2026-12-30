<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Where an organiser's own question stands with somebody it is about. Whoever it is not about has no state at all.
 */
enum RegistrationAnswerState: string
{
    case Answered = 'answered';
    // They said "I don't know yet"
    case NotKnownYet = 'not_known_yet';
    case NotAnswered = 'not_answered';

    public static function of(RegistrationOwnAnswer $answer): self
    {
        return match (true) {
            $answer->isOpen() === false => self::Answered,
            $answer->isNotKnownYet => self::NotKnownYet,
            default => self::NotAnswered,
        };
    }
}
