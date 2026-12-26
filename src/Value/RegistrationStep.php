<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Where the viewer stands with the registration of an event that manages it - what the button leading to the registration
 * card says (templates/event_parts/_registration_button.html.twig).
 */
enum RegistrationStep: string
{
    /** Not in yet - or in, where people choose their rounds, without any round: there is still something to do */
    case Register = 'register';
    case Registered = 'registered';
    case Waitlisted = 'waitlisted';
}
