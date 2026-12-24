<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use Symfony\Component\Validator\Constraints as Assert;

final class LendPuzzleFormData
{
    #[Assert\NotBlank(message: 'form_message.borrower')]
    #[Assert\Length(min: 2, max: 100, minMessage: 'form_message.borrower')]
    public null|string $borrowerCode = null;

    #[Assert\Length(max: 500)]
    public null|string $notes = null;
}
