<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionDisplaysLock;
use SpeedPuzzling\Web\Value\DisplayKind;

/**
 * The row of a display copied from another event - only CopyCompetitionDisplayToEventHandler sends it, with a design whose
 * pictures are $competitionId's already. The handler answers whether it was added (false = this id is there already).
 */
readonly final class AddCopiedCompetitionDisplay implements SerializedByLock
{
    /**
     * @param array<string, mixed> $design normalised for $competitionId
     */
    public function __construct(
        public UuidInterface $displayId,
        public string $competitionId,
        public DisplayKind $kind,
        public string $name,
        public string $nameWhenTaken,
        public string $locale,
        public array $design,
        public null|string $actorPlayerId,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionDisplaysLock::key($this->competitionId);
    }
}
