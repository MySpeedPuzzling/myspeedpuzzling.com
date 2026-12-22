<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The organiser's settings of a registration by rounds (docs/features/competitions-management/registration.md "Per round")
 */
final readonly class RoundChoiceSettings
{
    public function __construct(
        public bool $byRound,
        public RegistrationDivisionQuestion $divisionQuestion = RegistrationDivisionQuestion::Off,
        /** @var list<RoundPlaces> only the rounds to change */
        public array $places = [],
    ) {
    }
}
