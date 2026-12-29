<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The two cards at the top of an online event's Overview (OnlineEventHostCards, event_manage/_online_host.html.twig,
 * docs/features/organizer-pages.md "Overview"): the control room of the round to run now or next, and the join link.
 */
readonly final class OnlineHostCards
{
    /**
     * @param list<EventRound> $alsoThatDay the other rounds with online timing of the same day, by start
     */
    public function __construct(
        public EventRound $round,
        public array $alsoThatDay,
        // The control room is the page's one solid button
        public bool $controlRoomIsMain,
        // Results wait and no round of today is still to come or running: "To do now" stands above the cards
        public bool $workFirst,
        // Null = the join link is off
        public null|string $joinUrl,
        // Its QR code as an <svg>
        public null|string $joinQr,
        public int $joined,
        // What the venue's door makes of the link (VenueDoor::joinLinkNote())
        public null|string $joinDoorNote,
    ) {
    }

    /**
     * The rounds whose control room the card leads to: their rows have no button for it
     *
     * @return list<string>
     */
    public function roundIds(): array
    {
        return array_map(static fn (EventRound $round): string => $round->round->id, [$this->round, ...$this->alsoThatDay]);
    }
}
