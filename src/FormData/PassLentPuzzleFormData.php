<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use Symfony\Component\Validator\Constraints as Assert;

final class PassLentPuzzleFormData
{
    #[Assert\NotBlank(message: 'form_message.new_holder')]
    #[Assert\Length(min: 2, max: 100, minMessage: 'form_message.new_holder')]
    public null|string $newHolderCode = null;
}
