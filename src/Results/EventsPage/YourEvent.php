<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\EventsPage;

readonly final class YourEvent
{
    public const string MARK_GOING = 'going';
    // Registered, and waiting for a spot
    public const string MARK_WAITING = 'waiting';
    public const string MARK_FOLLOWING = 'following';

    /**
     * @param 'going'|'waiting'|'following' $mark
     */
    public function __construct(
        public AgendaRow $row,
        public string $mark,
        // "Your registration" - null: the event's page says all of it
        public null|string $registrationUrl = null,
    ) {
    }
}
