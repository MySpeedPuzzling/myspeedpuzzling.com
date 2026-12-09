<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * "Shorten after the event" at an event without a date - it would never end, so names would never be shortened
 * (docs/features/competitions-management/participant-names-privacy.md "When").
 */
final class ParticipantNamesNeedEventDate extends \DomainException
{
}
