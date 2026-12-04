<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * SetLeagueDivisions would clear something without `confirmClearing`: a division going away still has teams or week
 * rounds (`in_use`), or the league's first division would leave week rounds without a division (`unmapped_rounds`).
 */
final class LeagueDivisionsInUse extends ConflictHttpException
{
    public const string IN_USE = 'in_use';
    public const string UNMAPPED_ROUNDS = 'unmapped_rounds';

    /**
     * @param list<string> $divisionNames the divisions going away that are in use (empty for unmapped_rounds)
     */
    public function __construct(
        readonly public string $reason,
        readonly public array $divisionNames,
        readonly public int $entrantCount,
        readonly public int $weekRoundCount,
    ) {
        parent::__construct(sprintf('The change would clear the division of %d team(s) and remove %d week round(s) - confirm it.', $entrantCount, $weekRoundCount));
    }
}
