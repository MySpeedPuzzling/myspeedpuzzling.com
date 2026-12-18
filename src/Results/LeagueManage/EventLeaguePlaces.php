<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

/**
 * An event holding the nights of some places of a league whose other places are events of their own - what its manage
 * page and edit form say at the top (EventLeaguePlacesNotes), so its details are filled for its own place only.
 */
final readonly class EventLeaguePlaces
{
    /**
     * @param non-empty-list<string> $places this event's places in the league
     * @param list<array{competitionId: string, name: string}> $otherEvents the league's other events the viewer may
     *        edit, named by their places (or, without one, by the event's name)
     * @param int $otherPlacesHidden places (events without one: 1 each) of events the viewer may not edit - counted only
     */
    public function __construct(
        public string $leagueId,
        public string $leagueName,
        public bool $leagueEditable,
        public array $places,
        public array $otherEvents,
        public int $otherPlacesHidden,
    ) {
    }
}
