<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use Symfony\Component\Validator\Constraints as Assert;

final class MarkAsReservedFormData
{
    #[Assert\Length(max: 255)]
    public null|string $reservedForInput = null;
}
