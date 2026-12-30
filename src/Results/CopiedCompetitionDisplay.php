<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What the organiser should look at in a display copied from another event (CopyCompetitionDisplayToEvent) - only what is
 * true for this copy.
 */
readonly final class CopiedCompetitionDisplay
{
    /**
     * @param list<string> $typedTexts what was typed into the design for the other event, as it stands
     */
    public function __construct(
        public array $typedTexts = [],
        public bool $hasOwnQrAddress = false,
        // It showed certain rounds of the other event, here it shows the current one
        public bool $roundLeftBehind = false,
        // A board showed a division this event does not have
        public bool $divisionMissing = false,
        // It showed results before they were published, here only after
        public bool $liveResultsOff = false,
        public bool $picturesMissing = false,
    ) {
    }

    public function hasSomethingToCheck(): bool
    {
        return $this->typedTexts !== [] || $this->hasOwnQrAddress || $this->roundLeftBehind || $this->divisionMissing
            || $this->liveResultsOff || $this->picturesMissing;
    }
}
