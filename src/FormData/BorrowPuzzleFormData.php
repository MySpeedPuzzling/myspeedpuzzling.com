<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use Symfony\Component\Validator\Constraints as Assert;

final class BorrowPuzzleFormData
{
    #[Assert\NotBlank(message: 'form_message.puzzle_owner')]
    #[Assert\Length(min: 2, max: 100, minMessage: 'form_message.puzzle_owner')]
    public null|string $ownerCode = null;

    #[Assert\Length(max: 500)]
    public null|string $notes = null;
}
