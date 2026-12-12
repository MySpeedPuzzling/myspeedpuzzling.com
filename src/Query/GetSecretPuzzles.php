<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;

/**
 * Which of the given puzzles are secret right now (PuzzleSecrecy) - for a reader that got its rows from a query
 * showing a secret puzzle's name (the recent activity hides only its picture) and must leave such rows out entirely,
 * as Home's feed does: the Android widget's "Puzzlers I follow" (docs/features/mobile-apps/widget.md). One statement.
 */
readonly final class GetSecretPuzzles
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<string> $puzzleIds
     * @return list<string>
     */
    public function among(array $puzzleIds): array
    {
        $puzzleIds = array_values(array_unique(array_filter($puzzleIds, static fn (string $id): bool => Uuid::isValid($id))));

        if ($puzzleIds === []) {
            return [];
        }

        $secret = PuzzleSecrecy::sqlSecret('p');

        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(
            "SELECT p.id FROM puzzle p WHERE p.id IN (:ids) AND {$secret}",
            ['ids' => $puzzleIds, 'now' => $this->clock->now()->format('Y-m-d H:i:s')],
            ['ids' => ArrayParameterType::STRING],
        );

        return $ids;
    }
}
