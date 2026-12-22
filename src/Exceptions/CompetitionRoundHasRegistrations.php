<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * People registered for the round themselves, or a payment of it is noted - it is deleted only where the organiser sees
 * who and says yes (docs/features/competitions-management/registration.md "Per round")
 */
final class CompetitionRoundHasRegistrations extends ConflictHttpException
{
    public function __construct(
        readonly public int $registrationsCount,
    ) {
        parent::__construct(sprintf(
            'The round has %d registration(s) - it is not deleted. Remove it in the event management if it really has to go.',
            $registrationsCount,
        ));
    }
}
