<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Value\Ean;
use SpeedPuzzling\Web\Value\EanList;

/**
 * "Is it this one?" on a missed scan (docs/features/barcode-scanner/missed-scan-suggestions.md): the puzzles another
 * player suggested the scanned code for, while no moderator has decided yet. Never the player's own suggestions -
 * somebody else with the same box is what confirms them. Read side as FindPuzzlesByBrandCodeInEan: a hidden puzzle, a
 * secret picture and a box confirmed to have no barcode are never suggested, nor a puzzle the code was declined for.
 */
readonly final class FindPuzzlesByWaitingEan
{
    private const int LIMIT = 5;

    public function __construct(
        private Connection $database,
        private GetPuzzleOverview $getPuzzleOverview,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param null|string $playerId who scanned, null = a guest: what waits for a moderator is for signed-in players only
     *
     * @return list<PuzzleOverview> most suggested first
     */
    public function byScannedCode(string $code, null|string $playerId): array
    {
        $ean = Ean::tryFrom($code)?->normalized();

        if ($ean === null || $playerId === null) {
            return [];
        }

        $query = <<<SQL
SELECT r.puzzle_id, r.status, r.proposed_ean, r.original_ean
FROM puzzle_change_request r
JOIN puzzle ON puzzle.id = r.puzzle_id
WHERE r.proposed_ean LIKE :fragment
    AND r.status IN ('pending', 'rejected')
    AND (r.source IS NULL OR r.source = 'player')
    AND (r.status = 'rejected' OR r.reporter_id <> :playerId)
    AND puzzle.ean_absent_confirmed_at IS NULL
    AND (puzzle.hide_until IS NULL OR puzzle.hide_until <= :now::timestamp)
    AND (puzzle.hide_image_until IS NULL OR puzzle.hide_image_until <= :now::timestamp)
ORDER BY r.submitted_at, r.id
SQL;

        /** @var list<array{puzzle_id: string, status: string, proposed_ean: string, original_ean: null|string}> $rows */
        $rows = $this->database->executeQuery($query, [
            'fragment' => '%' . ltrim($ean, '0') . '%',
            'playerId' => $playerId,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ])->fetchAllAssociative();

        $scanned = EanList::fromStored($ean);
        $votes = [];
        $declined = [];

        foreach ($rows as $row) {
            $added = EanList::fromStored($row['proposed_ean'])->without(EanList::fromStored($row['original_ean']));

            // A longer code holding these digits, or a code the puzzle had already
            if ($scanned->without($added)->isEmpty() === false) {
                continue;
            }

            if ($row['status'] === 'rejected') {
                $declined[$row['puzzle_id']] = true;
            } else {
                $votes[$row['puzzle_id']] = ($votes[$row['puzzle_id']] ?? 0) + 1;
            }
        }

        $votes = array_diff_key($votes, $declined);
        arsort($votes);
        $ids = array_slice(array_keys($votes), 0, self::LIMIT);

        $overviews = $this->getPuzzleOverview->byIds($ids);

        return array_values(array_filter(array_map(
            static fn (string $id): null|PuzzleOverview => $overviews[$id] ?? null,
            $ids,
        )));
    }
}
