<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Value\SkillTier;

/**
 * The skill tier icon beside a name on Home's feed cards (the old Recent activity's, _leaderboard_player.html.twig):
 * one statement for a page's people. A player who opted out of rankings has no entry (no icon); a player without a
 * computed tier is "unknown" - as on the leaderboards. Members-only is the caller's rule (HomeFeedTiers).
 */
readonly final class GetFeedSkillTiers
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param list<string> $playerIds
     * @return array<string, string> player id => the tier's icon name ("rank-<name>")
     */
    public function byPlayerIds(array $playerIds): array
    {
        if ($playerIds === []) {
            return [];
        }

        /** @var list<array{id: string, skill_tier: null|int|string}> $rows */
        $rows = $this->database->executeQuery(
            'SELECT p.id, ps.skill_tier
            FROM player p
            LEFT JOIN player_skill ps ON ps.player_id = p.id AND ps.pieces_count = 500
            WHERE p.id = ANY(:ids) AND p.ranking_opted_out = false',
            ['ids' => '{' . implode(',', array_unique($playerIds)) . '}'],
        )->fetchAllAssociative();

        $tiers = [];

        foreach ($rows as $row) {
            $tier = $row['skill_tier'] !== null ? SkillTier::tryFrom((int) $row['skill_tier']) : null;
            $tiers[$row['id']] = $tier !== null ? strtolower($tier->name) : 'unknown';
        }

        return $tiers;
    }
}
