<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\EventTypes;

readonly final class AddEdition
{
    public function __construct(
        public UuidInterface $competitionId,
        public string $seriesId,
        public string $name,
        public null|DateTimeImmutable $dateFrom,
        public null|DateTimeImmutable $dateTo,
        public null|string $registrationLink,
        public null|string $resultsLink,
        public null|string $link = null,
        public null|string $description = null,
        // "Who can enter" - null shows its series'
        public null|string $eligibility = null,
        // What kind of event - null = its series'
        public null|EventTypes $eventTypes = null,
        public bool $isDraft = false,
        // An explicitly chosen slug (validated, free in the series) - null generates it from the name
        public null|string $slug = null,
        // Where it is - null = its series' country
        public null|string $locationCountryCode = null,
    ) {
    }
}
