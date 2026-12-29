<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;

/**
 * A host creates or changes a giveaway of the event (docs/features/online-competitions/venue-parts.md §6 "Steps" 1-2):
 * its title, prizes (`id` null = a new one; a prize left out is deleted unless somebody holds it), who can win (`pool`
 * = OnlineGiveawayPool value), single names taken out, whether a winner of another giveaway may win here too. The host's
 * right is the controller's (ONLINE_ROUNDS_MANAGE). Under the event's participants lock, like every giveaway write.
 */
readonly final class SaveOnlineGiveaway implements SerializedByLock
{
    /**
     * @param list<string> $excludedParticipantIds
     * @param list<array{id: null|string, label: string, pieces: int}> $prizes
     */
    public function __construct(
        public string $giveawayId,
        public string $competitionId,
        public string $hostPlayerId,
        public string $title,
        public string $pool,
        public bool $repeatWinners,
        public array $excludedParticipantIds,
        public array $prizes,
        // "Also people who solved it offline"
        public bool $includeOffline = false,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
