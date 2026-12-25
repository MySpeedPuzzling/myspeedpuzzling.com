<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardDefaults;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * One round of "An online evening" (OnlineEveningFormType): who competes, the start (HH:MM in the evening's zone), the
 * time limit, the team size of a teams round, and its one puzzle - found, picked by its brand, or added as new.
 */
final class OnlineEveningRoundFormData
{
    #[Assert\NotNull]
    public null|RoundCategory $category = RoundCategory::Solo;

    #[Assert\NotBlank(message: 'organizer_form.start_time_required')]
    public null|string $startTime = null;

    #[Assert\NotNull(message: 'organizer_form.minutes_required')]
    #[Assert\Range(min: 1, max: 1440, notInRangeMessage: 'organizer_form.number_range')]
    public null|int $minutesLimit = EventWizardDefaults::MINUTES_LIMIT;

    #[Assert\Range(min: CompetitionRound::TEAM_SIZE_MIN, max: CompetitionRound::TEAM_SIZE_MAX, notInRangeMessage: 'organizer_form.team_size_range')]
    public null|int $teamSize = EventWizardDefaults::TEAM_SIZE;

    #[Assert\Valid]
    public EventWizardPuzzleSlotFormData $puzzle;

    public function __construct()
    {
        $this->puzzle = new EventWizardPuzzleSlotFormData();
    }

    /**
     * A team size only for a teams round - the other kinds have none
     */
    public function teamSizeOfRound(): null|int
    {
        return $this->category === RoundCategory::Team ? $this->teamSize : null;
    }

    #[Assert\Callback]
    public function validate(ExecutionContextInterface $context): void
    {
        // One puzzle per round, always: it is the evening's secret until the stopwatch starts - a puzzle added later on
        // the round's own page would not be
        if ($this->puzzle->hasPuzzle() === false && $this->puzzle->hasBrand() === false) {
            $context->buildViolation('organizer_form.puzzle_required')->atPath('puzzle.puzzle')->addViolation();
        }
    }
}
