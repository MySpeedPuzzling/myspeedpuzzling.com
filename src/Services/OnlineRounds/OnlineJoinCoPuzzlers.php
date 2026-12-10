<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Query\GetCoPuzzlers;
use SpeedPuzzling\Web\Query\GetUserBlocks;

/**
 * The people a signed-in joiner may pick as partners on the join form (docs/features/online-competitions/join-link.md
 * D5): the registered people of their own pairs/teams (GetCoPuzzlers - the add form's suggestions, most recent and most
 * frequent first), never a guest, never themselves, never a private player masked for them (only their code is known,
 * like the partner finder's co-member picker), never a player blocked either way (GetCoPuzzlers hides the viewer's own
 * blocks; the other way is checked here - the picker shows nothing that tells a block apart). The form offers this list
 * and JoinOnlineRound accepts a pick only from it, so the endpoint never sends a request to an arbitrary player.
 */
readonly final class OnlineJoinCoPuzzlers
{
    public function __construct(
        private GetCoPuzzlers $getCoPuzzlers,
        private GetUserBlocks $getUserBlocks,
    ) {
    }

    /**
     * @return array<string, string> player id => the label the joiner sees (the display name)
     */
    public function offeredTo(string $playerId): array
    {
        $offered = [];

        foreach ($this->getCoPuzzlers->forPlayer($playerId)->people as $person) {
            if ($person->playerId === null || $person->isHidden || $person->playerId === $playerId) {
                continue;
            }

            $offered[$person->playerId] = $person->label;
        }

        if ($offered === []) {
            return [];
        }

        foreach ($this->getUserBlocks->blockedEitherWay($playerId, array_keys($offered)) as $blocked) {
            unset($offered[$blocked]);
        }

        return $offered;
    }
}
