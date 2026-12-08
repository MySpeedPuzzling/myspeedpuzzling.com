<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Value\ParticipantNameOrder;
use SpeedPuzzling\Web\Value\ParticipantNamesShown;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The "Names in public results" page (docs/features/competitions-management/participant-names-privacy.md): full names
 * (null stored), shortened after the event or always, and which word of the organiser's names is the last name.
 */
final class ParticipantNamesFormData
{
    public const string FULL = 'full';

    #[Assert\NotBlank]
    #[Assert\Choice(choices: [self::FULL, 'after_event', 'always'])]
    public null|string $shown = self::FULL;

    #[Assert\NotBlank]
    #[Assert\Choice(choices: ['first_last', 'last_first'])]
    public null|string $order = 'first_last';

    public static function fromStored(null|ParticipantNamesShown $shown, null|ParticipantNameOrder $order): self
    {
        $data = new self();
        $data->shown = $shown !== null ? $shown->value : self::FULL;
        $data->order = ($order ?? ParticipantNameOrder::FirstLast)->value;

        return $data;
    }

    public function toShown(): null|ParticipantNamesShown
    {
        return $this->shown === null || $this->shown === self::FULL ? null : ParticipantNamesShown::tryFrom($this->shown);
    }

    public function toOrder(): ParticipantNameOrder
    {
        return ParticipantNameOrder::tryFrom($this->order ?? '') ?? ParticipantNameOrder::FirstLast;
    }
}
