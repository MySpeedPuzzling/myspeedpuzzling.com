<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Services\Leagues\Rules\Count\BestNCountPolicy;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The league wizard's "How do results add up?" (LeagueWizardScoringFormType): the scoring and missed-night rules by
 * their strategy keys (every registered strategy is offered - J20), how many nights count (null = all) and when the
 * others are dropped (the best-N rule's params), and the seconds a missing piece adds to the time limit.
 */
final class LeagueWizardScoringFormData
{
    #[Assert\NotBlank]
    public null|string $scoring = null;

    // Whose place brings the points in a league with divisions (LeagueRulesFormType's answers) - null = not asked
    public null|string $divisionPoints = null;

    #[Assert\Range(min: 1, max: BestNCountPolicy::WEEKS_MAX, notInRangeMessage: 'organizer_form.number_range')]
    public null|int $bestOf = null;

    #[Assert\NotBlank]
    public null|string $dropTiming = BestNCountPolicy::AT_END;

    #[Assert\NotBlank]
    public null|string $missedWeek = null;

    #[Assert\NotNull]
    #[Assert\Range(min: 0, max: 600, notInRangeMessage: 'organizer_form.number_range')]
    public null|int $penaltySecondsPerPiece = 0;
}
