<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * The league wizard's "Which puzzle each night?" - one group per division (one for a league without divisions).
 */
final class LeagueWizardPuzzlesFormData
{
    /**
     * @var list<LeagueWizardPuzzleGroupFormData>
     */
    #[Assert\Valid]
    public array $groups = [];
}
