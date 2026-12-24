<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * Only the link in the person's own registration e-mail, or the organiser, connects this participant to an account
 */
final class ParticipantRegisteredWithoutAccount extends \Exception
{
}
