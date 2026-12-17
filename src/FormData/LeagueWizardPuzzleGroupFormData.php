<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * The puzzles of one division (or of the whole league without divisions) in the league wizard's "Which puzzle each
 * night?" (J15): later, a puzzle for each week (every place plays it that week), or a pool the teams rotate through all
 * season (every night holds the pool, each team solves one puzzle of it). An empty picker changes nothing - the step
 * sets what is filled, so going back never adds a puzzle twice, and what the nights hold is only taken out where the
 * page showed it: unticked in the pool, or replaced by a week's new puzzle.
 */
final class LeagueWizardPuzzleGroupFormData
{
    public const string LATER = 'later';
    public const string WEEKLY = 'weekly';
    public const string POOL = 'pool';
    /** The nights have different puzzles and stay as they are - offered only then */
    public const string KEEP = 'keep';
    public const int POOL_SLOTS = 8;

    #[Assert\Choice(choices: [self::LATER, self::WEEKLY, self::POOL, self::KEEP])]
    public string $mode = self::LATER;

    /**
     * @var list<EventWizardPuzzleSlotFormData>
     */
    #[Assert\Valid]
    public array $pool = [];

    /**
     * @var array<null|string> the puzzles the nights held when the page was made, which it listed under the pool - only
     *     one that was shown can be taken out
     */
    public array $poolShown = [];

    /**
     * @var array<null|string> those of them left ticked
     */
    public array $poolKept = [];

    /**
     * @var list<EventWizardPuzzleSlotFormData> one per week, in order
     */
    #[Assert\Valid]
    public array $weekly = [];

    /**
     * @var list<null|string> the id a new puzzle typed in the pool slot of the same index is created under
     */
    public array $poolIds = [];

    /**
     * @var list<null|string> the same for the weekly slots
     */
    public array $weeklyIds = [];

    /**
     * @return list<string> listed under the pool and unticked
     */
    public function poolTakenOut(): array
    {
        return array_values(array_filter(array_diff($this->poolShown, $this->poolKept)));
    }
}
