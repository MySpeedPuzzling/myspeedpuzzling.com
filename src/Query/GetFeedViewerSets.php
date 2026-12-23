<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\HomeFeed\FeedViewerSets;

/**
 * The viewer's best solo time per puzzle for Home's "You: 41:12" (docs/features/home-feed/ranking.md), one statement on
 * a signed-in page of every chip but Market by `custom_pst_intelligence` - only the viewer's own times, shown to the viewer alone
 */
readonly final class GetFeedViewerSets
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function forViewer(string $viewerId): FeedViewerSets
    {
        if (Uuid::isValid($viewerId) === false) {
            return new FeedViewerSets();
        }

        /** @var array<string, int|string> $best */
        $best = $this->database->executeQuery(
            "SELECT CAST(t.puzzle_id AS TEXT), MIN(t.seconds_to_solve)
            FROM puzzle_solving_time t
            WHERE t.player_id = :viewerId
                AND t.puzzling_type = 'solo'
                AND t.seconds_to_solve IS NOT NULL
                AND t.suspicious = false
                AND t.pieces_placed IS NULL
            GROUP BY t.puzzle_id",
            ['viewerId' => strtolower($viewerId)],
        )->fetchAllKeyValue();

        return new FeedViewerSets(array_map('intval', $best));
    }
}
