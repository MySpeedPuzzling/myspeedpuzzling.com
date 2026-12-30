<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Whether a registration asks for a phone number (docs/features/competitions-management/registration.md "Phone number") -
 * every event starts with Off.
 */
enum RegistrationPhoneQuestion: string
{
    case Off = 'off';
    case Optional = 'optional';
    case Required = 'required';
}
