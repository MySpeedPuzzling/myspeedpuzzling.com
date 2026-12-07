<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\ShowOlderResultPhotosToOthers;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/result-photos.md §1 - see ShowOlderResultPhotosToOthers.
 *
 * A genuine bulk operation (CLAUDE.md "The write model works with PHP objects", the exception): a player can have
 * thousands of results with a photo, each would be loaded one by one only to create a two-column row. One set-based
 * INSERT of the rows the switch would write (ResultMedia, photos_public = true) for every result of the player with a
 * cover and no row yet; ON CONFLICT DO NOTHING keeps a row written meanwhile (a switch saved at the same moment wins).
 * The table's primary key is the result's id, so no id is created here.
 */
#[AsMessageHandler]
readonly final class ShowOlderResultPhotosToOthersHandler
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(ShowOlderResultPhotosToOthers $message): int
    {
        return (int) $this->database->executeStatement(<<<SQL
INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at)
SELECT pst.id, true, :now
FROM puzzle_solving_time pst
WHERE pst.player_id = :playerId
  AND pst.finished_puzzle_photo IS NOT NULL
  AND pst.created_via IS DISTINCT FROM 'event_import'
  AND NOT EXISTS (SELECT 1 FROM result_media rm WHERE rm.puzzle_solving_time_id = pst.id)
ON CONFLICT (puzzle_solving_time_id) DO NOTHING
SQL, [
            'playerId' => $message->playerId,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);
    }
}
