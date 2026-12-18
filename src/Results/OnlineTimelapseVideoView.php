<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\OnlineMediaStore;
use SpeedPuzzling\Web\Value\OnlineTimelapseVideoStatus;

/**
 * One time-lapse video as a page shows it (GetOnlineTimelapseVideos) - `ownerPlayerId` is set only for the owner's own
 * reads (never on a row another viewer gets); `participantName` is what the round's public results show for the entry.
 */
readonly final class OnlineTimelapseVideoView
{
    public function __construct(
        public string $videoId,
        public OnlineTimelapseVideoStatus $status,
        public null|OnlineMediaStore $store,
        public null|string $objectKey,
        public null|int $durationMs,
        public null|DateTimeImmutable $sharedAt,
        public null|DateTimeImmutable $readyAt,
        public string $participantId,
        public string $participantName,
        public string $roundId,
        public string $roundName,
        public string $competitionId,
        public string $competitionName,
        public null|string $ownerPlayerId = null,
    ) {
    }

    public function isReady(): bool
    {
        return $this->status === OnlineTimelapseVideoStatus::Ready && $this->objectKey !== null && $this->store !== null;
    }

    public function isShared(): bool
    {
        return $this->sharedAt !== null;
    }

    /**
     * Until when it is kept (PruneOnlineMediaHandler::TIMELAPSE_VIDEO_RETENTION_DAYS after it was made)
     */
    public function keptUntil(int $retentionDays): null|DateTimeImmutable
    {
        return $this->readyAt?->modify(sprintf('+%d days', $retentionDays));
    }
}
