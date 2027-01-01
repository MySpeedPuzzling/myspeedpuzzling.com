<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\WithHttpStatus;

/**
 * The name appeared in an event or a ranking whose lock the deletion does not hold, between the look for the places and the
 * deletion. Nothing was written - asked again, it is found there.
 */
#[WithHttpStatus(Response::HTTP_CONFLICT)]
final class PlacesOfNameChangedMeanwhile extends \DomainException
{
}
