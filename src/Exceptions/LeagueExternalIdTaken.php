<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Another team of the league (a removed one included) has this ticket (LeagueEntrantTicket, case and outer spaces
 * ignored).
 */
final class LeagueExternalIdTaken extends ConflictHttpException
{
    public function __construct(
        readonly public string $externalId,
    ) {
        parent::__construct(sprintf('Another team of the league has the ticket "%s".', $externalId));
    }
}
