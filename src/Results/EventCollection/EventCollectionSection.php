<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\EventCollection;

/**
 * "Puzzles people bring" on the page of an event, an edition or a series (event_parts/_event_collection.html.twig)
 */
readonly final class EventCollectionSection
{
    public function __construct(
        public EventCollectionView $collection,
        public EventCollectionPuzzles $puzzles,
    ) {
    }
}
