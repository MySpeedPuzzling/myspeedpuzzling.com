<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\DisplayKind;

/**
 * A display the organiser has at another event, offered in "Use a display from another event" (displays.md). Its link is
 * never read here.
 */
readonly final class DisplayOfAnotherEvent
{
    public function __construct(
        public string $displayId,
        public string $name,
        public DisplayKind $kind,
        public string $locale,
        public bool $usesLiveResults,
        public string $eventName,
        public null|string $seriesName,
        public null|DateTimeImmutable $dateFrom,
        public bool $isDraft,
        // The id its copy gets - the same form sent twice makes one display
        public string $copyId,
    ) {
    }
}
