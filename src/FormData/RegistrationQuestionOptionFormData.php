<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Value\RegistrationQuestionOption;
use SpeedPuzzling\Web\Value\RegistrationQuestionOptionDraft;

/**
 * One line of the list people choose from
 */
final class RegistrationQuestionOptionFormData
{
    public const string SAME = 'same';
    public const string ANOTHER = 'another';

    /** Null = a new one */
    public null|string $id = null;

    public null|string $label = null;

    /** People chose it and it has another name now: SAME or ANOTHER thing? Null = not said */
    public null|string $rename = null;

    /** ... said of this name: typed over once more, it is asked again */
    public null|string $renameOf = null;

    public static function of(null|string $id, string $label): self
    {
        $data = new self();
        $data->id = $id;
        $data->label = $label;

        return $data;
    }

    public function draft(): RegistrationQuestionOptionDraft
    {
        $answer = $this->answer();

        return new RegistrationQuestionOptionDraft(
            (string) $this->label,
            // Another thing is an option of its own; the one people chose is left out and stays theirs
            $answer === self::ANOTHER ? null : $this->id,
            $answer === self::SAME ? (string) $this->label : null,
        );
    }

    /** What was said of the name that stands there now */
    public function answer(): null|string
    {
        return $this->renameOf !== null && RegistrationQuestionOption::isSame($this->renameOf, (string) $this->label) ? $this->rename : null;
    }
}
