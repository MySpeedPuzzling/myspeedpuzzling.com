<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLocks;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\EventTypes;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A series in person that becomes an online one holds the participants lock of each of its editions: a pair or team registered as
 * a whole while the handler looks for them would stay at an online event, which has none. An ordinary edit takes no event's lock.
 */
readonly final class EditCompetitionSeries implements SerializedByLocks
{
    /**
     * @param array<string> $maintainerIds
     * @param list<string> $editionsGoingOnline of a series in person that becomes an online one (GetSeriesEditionIds)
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
        public null|UploadedFile $logo,
        public array $maintainerIds,
        // "Who can enter" and "When it happens" (docs/features/organizations/README.md)
        public null|string $eligibility,
        public null|string $schedule,
        // What kind of events (EventTypes) - null = not set
        public null|EventTypes $eventTypes,
        public array $editionsGoingOnline,
        // An explicitly chosen slug (validated unique among series) - null keeps the slug, also on a rename
        public null|string $slug = null,
        // Drop its own logo - it then shows its organization's (EventLogo); a new logo in the same message wins
        public bool $removeLogo = false,
    ) {
    }

    public function lockKey(): string
    {
        return 'competition-series-' . strtolower($this->seriesId);
    }

    public function moreLockKeys(): array
    {
        return array_map(CompetitionParticipantsLock::key(...), $this->editionsGoingOnline);
    }
}
