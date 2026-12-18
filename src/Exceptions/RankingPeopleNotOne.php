<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Two people of a ranking that cannot be one - `reason` ends the key of the message the organiser reads.
 */
final class RankingPeopleNotOne extends ConflictHttpException
{
    public const string TWO_ACCOUNTS = 'two_accounts';
    public const string SAME_EVENT = 'same_event';

    /**
     * @param self::* $reason
     */
    public function __construct(
        readonly public string $reason,
    ) {
        parent::__construct('These are two people: ' . $reason);
    }
}
