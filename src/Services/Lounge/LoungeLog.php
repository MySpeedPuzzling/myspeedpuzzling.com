<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\OnlineModerationAction;
use SpeedPuzzling\Web\Repository\OnlineModerationActionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\OnlineModerationActionType;

/**
 * Writes one line of a lounge's moderation log (online_moderation_action, venue-parts.md §4 "What happened") - called by
 * the handlers of the hosts' actions, inside their transaction.
 */
final readonly class LoungeLog
{
    public function __construct(
        private OnlineModerationActionRepository $onlineModerationActionRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    public function record(
        Competition $competition,
        string $scope,
        OnlineModerationActionType $action,
        null|string $hostPlayerId,
        null|CompetitionParticipant $participant = null,
    ): void {
        $this->onlineModerationActionRepository->save(new OnlineModerationAction(
            id: Uuid::uuid7(),
            competition: $competition,
            scope: strtolower($scope),
            action: $action,
            host: $hostPlayerId === null ? null : $this->playerRepository->get($hostPlayerId),
            participant: $participant,
            happenedAt: $this->clock->now(),
        ));
    }
}
