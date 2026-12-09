<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\EventTypes;
use Symfony\Component\HttpFoundation\File\UploadedFile;

readonly final class EditCompetitionSeries
{
    /**
     * @param array<string> $maintainerIds
     */
    public function __construct(
        public string $seriesId,
        public string $name,
        public null|string $shortcut,
        public null|string $description,
        public null|string $link,
        public bool $isOnline,
        public null|string $location,
        public null|string $locationCountryCode,
        // The US state, ISO 3166-2 (docs/features/us-states.md) - no default: an edit without it would clear the state
        public null|string $subdivisionCode,
        public null|UploadedFile $logo,
        public array $maintainerIds,
        // "Who can enter" and "When it happens" (docs/features/organizations/README.md)
        public null|string $eligibility,
        public null|string $schedule,
        // What kind of events (EventTypes) - null = not set
        public null|EventTypes $eventTypes,
        // An explicitly chosen slug (validated unique among series) - null keeps the slug, also on a rename
        public null|string $slug = null,
    ) {
    }
}
