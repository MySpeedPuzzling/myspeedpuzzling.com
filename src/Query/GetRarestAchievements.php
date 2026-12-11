<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\RarestAchievement;
use SpeedPuzzling\Web\Services\AchievementRarityProvider;
use SpeedPuzzling\Web\Value\BadgeTier;
use SpeedPuzzling\Web\Value\BadgeType;

/**
 * Each shown row's rarest achievement on the Achievement Points board (docs/features/leaderboards.md "Progress boards"):
 * one statement for the rows on screen, the rarity from the cached shares (AchievementRarityProvider - no statement
 * of its own while cached).
 *
 * Tiered achievements only: the single-tier ones say nothing about hunting (Supporter = membership, which everybody on
 * this members' board has; Santa Claus is secret). Rarest = the smallest share of puzzlers holding that tier; a tie
 * goes to the higher tier, then to the achievement listed first (BadgeType order) - stable across reloads.
 */
readonly class GetRarestAchievements
{
    public function __construct(
        private Connection $database,
        private AchievementRarityProvider $rarity,
    ) {
    }

    /**
     * @param list<string> $playerIds players already on the board for this viewer (GetXpLeaderboard::board())
     * @return array<string, RarestAchievement> player id → their rarest tier; players holding no tiered one are left out
     */
    public function ofPlayers(array $playerIds): array
    {
        if ($playerIds === []) {
            return [];
        }

        /** @var list<array{player_id: string, type: string, tier: int|string}> $rows */
        $rows = $this->database->executeQuery(
            'SELECT b.player_id, b.type, b.tier FROM badge b WHERE b.player_id IN (:ids) AND b.tier IS NOT NULL',
            ['ids' => $playerIds],
            ['ids' => ArrayParameterType::STRING],
        )->fetchAllAssociative();

        $percentages = $this->rarity->percentages();
        $typeOrder = array_flip(array_map(static fn (BadgeType $type): string => $type->value, BadgeType::cases()));

        /** @var array<string, array{achievement: RarestAchievement, order: int}> $rarest */
        $rarest = [];

        foreach ($rows as $row) {
            $type = BadgeType::tryFrom($row['type']);
            $tier = BadgeTier::tryFrom((int) $row['tier']);

            if ($type === null || $tier === null || $type->isTiered() === false) {
                continue;
            }

            $candidate = new RarestAchievement($type, $tier, $percentages[$type->value][$tier->value] ?? 0.0);
            $order = $typeOrder[$type->value];
            $current = $rarest[$row['player_id']] ?? null;

            if ($current === null || $this->isRarer($candidate, $order, $current['achievement'], $current['order'])) {
                $rarest[$row['player_id']] = ['achievement' => $candidate, 'order' => $order];
            }
        }

        return array_map(static fn (array $entry): RarestAchievement => $entry['achievement'], $rarest);
    }

    private function isRarer(RarestAchievement $candidate, int $candidateOrder, RarestAchievement $current, int $currentOrder): bool
    {
        return [$candidate->percent, -$candidate->tier->value, $candidateOrder]
            < [$current->percent, -$current->tier->value, $currentOrder];
    }
}
