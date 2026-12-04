<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * The puzzles of one division (or of the whole league without divisions) in the league wizard's "Which puzzle each
 * night?" (J15): later, a puzzle for each week (every place plays it that week), or a pool the teams rotate through all
 * season (every night holds the pool, each team solves one puzzle of it). An empty picker changes nothing - the step
 * sets what is filled, so going back never adds a puzzle twice.
 */
final class LeagueWizardPuzzleGroupFormData
{
    public const string LATER = 'later';
    public const string WEEKLY = 'weekly';
    public const string POOL = 'pool';
    public const int POOL_SLOTS = 8;

    #[Assert\Choice(choices: [self::LATER, self::WEEKLY, self::POOL])]
    public string $mode = self::LATER;

    /**
     * @var list<EventWizardPuzzleSlotFormData>
     */
    #[Assert\Valid]
    public array $pool = [];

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
}
