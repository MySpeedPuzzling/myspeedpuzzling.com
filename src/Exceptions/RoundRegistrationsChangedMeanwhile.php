<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Somebody registered for the round, paid or left it after the organiser was told what goes with it
 * (DeleteCompetitionRound::$confirmedRegistrationsHash) - nothing is deleted, the page asks again
 */
final class RoundRegistrationsChangedMeanwhile extends ConflictHttpException
{
}
