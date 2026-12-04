<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Only an empty organization can be deleted (docs/features/organizations/README.md, P4) - its series and one-time
 * events are moved out (or into another organization) first, and its leagues moved or deleted
 * (docs/features/leagues/README.md "Home").
 */
final class OrganizationNotEmpty extends ConflictHttpException
{
    public function __construct(
        readonly public int $seriesCount,
        readonly public int $eventCount,
        readonly public int $leagueCount = 0,
    ) {
        parent::__construct(sprintf(
            'The organization still has %d series and %d one-time event(s) - move them out of it first.',
            $seriesCount,
            $eventCount,
        ) . ($leagueCount > 0 ? sprintf(' It is the home of %d league(s) - move or delete them first.', $leagueCount) : ''));
    }
}
