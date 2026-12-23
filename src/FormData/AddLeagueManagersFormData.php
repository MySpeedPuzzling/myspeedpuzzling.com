<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use Symfony\Component\Validator\Constraints as Assert;

final class AddLeagueManagersFormData
{
    /**
     * @var array<string>
     */
    #[Assert\Count(min: 1, max: 10)]
    #[Assert\All([new Assert\Uuid(strict: false)])]
    public array $players = [];
}
