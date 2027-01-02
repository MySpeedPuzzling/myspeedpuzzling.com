<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\StopwatchKind;
use DateTimeImmutable;

/**
 * A stopwatch as somebody sees it who may join it, or has joined and waits for its start
 */
readonly final class StopwatchToJoin
{
    public function __construct(
        public string $stopwatchId,
        public bool $isOwner,
        public string $ownerId,
        public string $ownerName,
        public null|string $ownerCountry,
        public null|string $ownerAvatar,
        // Private for this viewer: named, because they asked the viewer to join, but without a face
        public bool $isOwnerPrivate,
        // May be secret for this viewer: SecretPuzzleAccess decides
        public null|string $puzzleId,
        // With the owner, and with everybody on the list whether they joined or not
        public int $peopleCount,
        public bool $isOnList,
        public bool $isJoined,
        public bool $isFull,
        public bool $hasSomebodyTheyBlocked,
        // Their place on the list, null: they are not on it
        public null|string $personId,
        // Their own clock in it, once it has started and they have joined
        public null|string $ownStopwatchId,
        // The common start, also while the phones still count down to it. null: it waits for it
        public null|DateTimeImmutable $startsAt = null,
        public StopwatchKind $kind = StopwatchKind::Each,
    ) {
    }
}
