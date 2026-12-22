<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use SpeedPuzzling\Web\Entity\StudioInvite;
use SpeedPuzzling\Web\Services\LiveVideo\StudioInviteSignal;
use SpeedPuzzling\Web\Value\LoungeDay;

/**
 * The open invitation to the stage of a participant, where the stage's read finds it without Postgres
 * (venue-parts.md §3 "People on the stage", ApiStageController `me.invite`) - the studio's signal store
 * (StudioInviteSignal, redis-state, expiring with the invitation) under a key of its own: `stage:{scope}` stands where
 * the studio has a round id, so a page that knows only the studio (an old page, the heartbeat's `studioInviteId`) never
 * sees a stage invitation. Raised once AskToStage is committed, cleared on the answer and on the host's end. A hint only:
 * the row is the truth (AnswerStageInvite decides).
 */
final readonly class StageInviteSignal
{
    public function __construct(
        private StudioInviteSignal $studioInviteSignal,
    ) {
    }

    public function raise(StudioInvite $invite, string $scope, int $ttlSeconds): void
    {
        $this->studioInviteSignal->raise(self::key($scope), $invite->participant->id->toString(), $invite->id->toString(), $ttlSeconds);
    }

    public function open(LoungeDay $day, string $participantId): null|string
    {
        return $this->studioInviteSignal->open(self::key($day->scope), $participantId);
    }

    public function clear(StudioInvite $invite, string $scope): void
    {
        $this->studioInviteSignal->clear(self::key($scope), $invite->participant->id->toString(), $invite->id->toString());
    }

    private static function key(string $scope): string
    {
        return 'stage:' . strtolower($scope);
    }
}
