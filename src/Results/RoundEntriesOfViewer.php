<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * A published round and the entries of it OfficialEntryProfileStates gives their "Add to my profile" state
 */
readonly final class RoundEntriesOfViewer
{
    /**
     * @param list<PublishedRoundEntry> $entries
     * @param array<string, string> $linkableTimeIds per entry ref the viewer's time its "This is my time" links
     */
    public function __construct(
        public EditionRoundDetail $round,
        public array $entries,
        // What the entries came with: how many puzzles the round has, and what is known of the viewer in it
        public OfficialRoundEntrants $view,
        public array $linkableTimeIds = [],
    ) {
    }

    /**
     * @param list<PublishedRoundEntry> $entries
     * @param array<string, string> $linkableTimeIds
     */
    public function with(array $entries, array $linkableTimeIds = []): self
    {
        return new self($this->round, $entries, $this->view, $linkableTimeIds);
    }
}
