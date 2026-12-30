<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A question of the organiser's own that comes ready-made: its words are in the reader's language as long as the organiser
 * wrote none
 */
enum RegistrationQuestionPreset: string
{
    case ShirtSize = 'shirt_size';

    public function kind(): RegistrationQuestionKind
    {
        return match ($this) {
            self::ShirtSize => RegistrationQuestionKind::OneOfList,
        };
    }

    /**
     * What the list starts with - the organiser may change it
     *
     * @return list<string>
     */
    public function options(): array
    {
        return match ($this) {
            self::ShirtSize => ['XS', 'S', 'M', 'L', 'XL', '2XL', '3XL'],
        };
    }
}
