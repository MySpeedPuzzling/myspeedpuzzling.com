<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\StageAct;
use SpeedPuzzling\Web\Value\StageKind;
use SpeedPuzzling\Web\Value\StageLock;
use SpeedPuzzling\Web\Value\StageScene;

/**
 * A host's click on the stage of an event day (`scope` = the day's hall, venue-parts.md §3): `act` with what it needs
 * (`scene`, `slideId`, `replace` - take over another host's screen). `version` = the number of the state the click was
 * made on - an older one is refused (StageRefusal::Outdated), so two hosts never fight. The day's stage is made on the
 * first click. Under the event's StageLock.
 *
 * `kind` (2026-12-24): which of the day's two states the click is for - the Stage (A, every page of the release before)
 * or the Broadcast (B); StageActPolicy says which act each takes. `seatId`: the commentator seat of `seat_on` / `seat_off`.
 */
readonly final class SetOnlineStage implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $scope,
        public string $playerId,
        public StageAct $act,
        public int $version,
        public null|StageScene $scene = null,
        public null|string $slideId = null,
        public bool $replace = false,
        public StageKind $kind = StageKind::Stage,
        public null|string $seatId = null,
    ) {
    }

    public function lockKey(): string
    {
        return StageLock::key($this->competitionId);
    }
}
