<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Why a typed confirmation code did not confirm the address; the value is the translation key
 */
enum EmailConfirmationFailure: string
{
    case Malformed = 'email_confirmation.code.malformed';
    case Wrong = 'email_confirmation.code.wrong';
    case TooMany = 'email_confirmation.code.too_many';
}
