<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Whether a registration by rounds asks for the division (docs/features/competitions-management/registration.md
 * "Per round") - only ever asked when a chosen round uses divisions.
 */
enum RegistrationDivisionQuestion: string
{
    case Off = 'off';
    case Optional = 'optional';
    case Required = 'required';
}
