<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\EventDetail;

use SpeedPuzzling\Web\Results\EventsPage\AgendaRow;
use SpeedPuzzling\Web\Value\RegistrationStep;

/**
 * The series page's Next card: the first live session, else the first upcoming one (never a long span). `row.when` is
 * null beyond 30 days - the leaf says the day, the template adds the year when it is not this one.
 */
readonly final class SeriesNextCard
{
    public function __construct(
        public AgendaRow $row,
        public string $competitionId,
        public bool $isGoing,
        public bool $registrationManaged,
        public RegistrationStep $registrationStep,
        // Managed here and open now
        public bool $registrationOpen,
        // external, only while registration is not managed here
        public null|string $registrationLink,
        public bool $isPublic,
    ) {
    }

    /**
     * "I'm going!" or "Registration" stands on the card (series/_next.html.twig): the coral button of the screen - white while
     * nobody can register, and once they are in
     */
    public function hasMainButton(): bool
    {
        return $this->isPublic && $this->row->url !== null && ($this->registrationManaged ? $this->registrationOpen && $this->registrationStep === RegistrationStep::Register : !$this->isGoing);
    }
}
