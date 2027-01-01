<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * "Estimates for" people who have never solved together ("Choose people…", docs/features/pair-team-predictions/README.md
 * D4), kept on the player's own row (player.estimates_line_up_people): who they are without the player, and the key the
 * team of all of them has (TeamComposition) - once they solve together, that team is found by it. No team is created for
 * them: one belongs to all its members, and they would see that they were chosen.
 *
 * Only what was chosen - who of them may be shown is decided on every read (GetPlayerProfile::sqlEstimatesLineUpOf()).
 */
readonly final class EstimatesLineUpPeople
{
    /**
     * @param non-empty-list<string> $playerIds without the player, lowercase and sorted
     */
    private function __construct(
        public array $playerIds,
        public string $teamKey,
    ) {
    }

    /**
     * @param list<string> $playerIds the player's own id among them or not
     */
    public static function of(string $playerId, array $playerIds): null|self
    {
        $playerId = strtolower($playerId);
        $others = array_values(array_unique(array_diff(array_map(strtolower(...), $playerIds), [$playerId])));
        sort($others);

        return $others === [] ? null : new self($others, TeamComposition::keyFromMemberKeys([$playerId, ...$others]));
    }

    /**
     * @param array<mixed> $stored
     */
    public static function fromStored(array $stored): null|self
    {
        $playerIds = array_values(array_filter(is_array($stored['player_ids'] ?? null) ? $stored['player_ids'] : [], is_string(...)));
        $teamKey = $stored['team_key'] ?? null;

        return $playerIds === [] || !is_string($teamKey) ? null : new self($playerIds, $teamKey);
    }

    /**
     * @return array{player_ids: non-empty-list<string>, team_key: string}
     */
    public function toStored(): array
    {
        return ['player_ids' => $this->playerIds, 'team_key' => $this->teamKey];
    }
}
