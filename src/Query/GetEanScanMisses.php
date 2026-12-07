<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\EanScanMissGroup;
use SpeedPuzzling\Web\Results\EanScanMissStats;
use SpeedPuzzling\Web\Value\EanScanMissResolution;
use SpeedPuzzling\Web\Value\Platform;
use SpeedPuzzling\Web\Value\ScanSurface;

/**
 * The "Unknown barcodes" page (docs/features/barcode-scanner/scan-misses.md): the missed barcodes grouped by code. Whether
 * a code is resolved - and how - is derived from the catalogue as it is now, never stored on the miss:
 * - the code is on a puzzle now (`puzzle.ean`, any of its comma-separated codes, without leading zeros like
 *   Value\Ean::normalized()) → resolved;
 * - an approved change request of one of the players who missed it proposed it → they linked it;
 * - a puzzle carrying it was added by one of them → they added it;
 * - otherwise somebody else put it on a puzzle.
 */
readonly final class GetEanScanMisses
{
    /** Every code of the catalogue, normalized, with the earliest-added puzzle carrying it */
    private const string CATALOGUE_CTE = <<<SQL
catalogue AS (
    SELECT DISTINCT ON (code.ean) code.ean, puzzle.id AS puzzle_id, puzzle.name AS puzzle_name, puzzle.added_by_user_id
    FROM puzzle
    CROSS JOIN LATERAL (SELECT ltrim(trim(listed), '0') AS ean FROM unnest(string_to_array(puzzle.ean, ',')) AS listed) code
    WHERE puzzle.ean IS NOT NULL AND puzzle.ean <> '' AND code.ean <> ''
    ORDER BY code.ean, puzzle.added_at NULLS LAST, puzzle.id
)
SQL;

    private const string GROUPS_CTE = <<<SQL
miss_groups AS (
    SELECT
        miss.ean,
        COUNT(*) AS scans,
        COUNT(DISTINCT miss.player_id) AS players,
        MIN(miss.scanned_at) AS first_seen_at,
        MAX(miss.scanned_at) AS last_seen_at,
        string_agg(DISTINCT miss.surface, ',') AS surfaces,
        string_agg(DISTINCT miss.platform, ',') AS platforms,
        array_agg(DISTINCT miss.player_id) AS player_ids
    FROM ean_scan_miss miss
    GROUP BY miss.ean
)
SQL;

    /** A comma-separated code list (spaces dropped) holds the group's code */
    private const string LIST_HOLDS_CODE = "(',' || replace(%s, ' ', '') || ',') LIKE ('%%,' || miss_groups.ean || ',%%')";

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * The codes no puzzle carries yet - the ones most players missed first, then the latest.
     *
     * @return list<EanScanMissGroup>
     */
    public function unresolved(int $limit = 200): array
    {
        $catalogue = self::CATALOGUE_CTE;
        $groups = self::GROUPS_CTE;
        $pending = sprintf(self::LIST_HOLDS_CODE, 'request.proposed_ean');

        $rows = $this->database->executeQuery(<<<SQL
WITH {$catalogue}, {$groups}
SELECT
    miss_groups.*,
    EXISTS (
        SELECT 1 FROM puzzle_change_request request
        WHERE request.status = 'pending' AND request.proposed_ean IS NOT NULL AND {$pending}
    ) AS proposal_pending
FROM miss_groups
LEFT JOIN catalogue ON catalogue.ean = miss_groups.ean
WHERE catalogue.ean IS NULL
ORDER BY miss_groups.players DESC, miss_groups.last_seen_at DESC, miss_groups.ean
LIMIT :limit
SQL, ['limit' => $limit])->fetchAllAssociative();

        return $this->hydrate($rows);
    }

    /**
     * The codes missed since $since that a puzzle carries by now, and how they got there - the latest first.
     *
     * @return list<EanScanMissGroup>
     */
    public function resolvedSince(DateTimeImmutable $since, int $limit = 100): array
    {
        $catalogue = self::CATALOGUE_CTE;
        $groups = self::GROUPS_CTE;
        $linked = sprintf(self::LIST_HOLDS_CODE, 'request.proposed_ean');

        $rows = $this->database->executeQuery(<<<SQL
WITH {$catalogue}, {$groups}
SELECT
    miss_groups.*,
    false AS proposal_pending,
    catalogue.puzzle_id,
    catalogue.puzzle_name,
    CASE
        WHEN EXISTS (
            SELECT 1 FROM puzzle_change_request request
            WHERE request.status = 'approved'
              AND request.reporter_id = ANY (miss_groups.player_ids)
              AND request.proposed_ean IS NOT NULL
              AND {$linked}
        ) THEN 'linked_by_scanner'
        WHEN catalogue.added_by_user_id = ANY (miss_groups.player_ids) THEN 'added_by_scanner'
        ELSE 'elsewhere_later'
    END AS resolution
FROM miss_groups
JOIN catalogue ON catalogue.ean = miss_groups.ean
WHERE miss_groups.last_seen_at >= :since
ORDER BY miss_groups.last_seen_at DESC, miss_groups.ean
LIMIT :limit
SQL, ['since' => $since->format('Y-m-d H:i:s'), 'limit' => $limit])->fetchAllAssociative();

        return $this->hydrate($rows);
    }

    public function stats(DateTimeImmutable $now): EanScanMissStats
    {
        $catalogue = self::CATALOGUE_CTE;

        $row = $this->database->executeQuery(<<<SQL
WITH {$catalogue}
SELECT
    COUNT(*) FILTER (WHERE miss.scanned_at >= :since7) AS misses_7,
    COUNT(*) FILTER (WHERE miss.scanned_at >= :since30) AS misses_30,
    COUNT(DISTINCT miss.ean) FILTER (WHERE miss.scanned_at >= :since30) AS codes_30,
    COUNT(DISTINCT miss.ean) FILTER (WHERE miss.scanned_at >= :since30 AND catalogue.ean IS NOT NULL) AS codes_30_resolved
FROM ean_scan_miss miss
LEFT JOIN catalogue ON catalogue.ean = miss.ean
SQL, [
            'since7' => $now->modify('-7 days')->format('Y-m-d H:i:s'),
            'since30' => $now->modify('-30 days')->format('Y-m-d H:i:s'),
        ])->fetchAssociative();

        /** @var array{misses_7: int|string, misses_30: int|string, codes_30: int|string, codes_30_resolved: int|string} $row */
        return new EanScanMissStats(
            missesLast7Days: (int) $row['misses_7'],
            missesLast30Days: (int) $row['misses_30'],
            codesLast30Days: (int) $row['codes_30'],
            codesLast30DaysResolved: (int) $row['codes_30_resolved'],
        );
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<EanScanMissGroup>
     */
    private function hydrate(array $rows): array
    {
        $brands = $rows === [] ? [] : $this->brandPrefixes();
        $groups = [];

        foreach ($rows as $row) {
            /** @var array{ean: string, scans: int|string, players: int|string, first_seen_at: string, last_seen_at: string, surfaces: string, platforms: string, proposal_pending: bool, puzzle_id?: null|string, puzzle_name?: null|string, resolution?: null|string} $row */
            $groups[] = new EanScanMissGroup(
                ean: $row['ean'],
                scans: (int) $row['scans'],
                players: (int) $row['players'],
                firstSeenAt: new DateTimeImmutable($row['first_seen_at']),
                lastSeenAt: new DateTimeImmutable($row['last_seen_at']),
                surfaces: array_map(static fn (string $surface): ScanSurface => ScanSurface::fromInput($surface), explode(',', $row['surfaces'])),
                platforms: array_values(array_filter(array_map(static fn (string $platform): null|Platform => Platform::tryFrom($platform), explode(',', $row['platforms'])))),
                brands: $this->brandsOf($row['ean'], $brands),
                proposalPending: $row['proposal_pending'],
                resolution: isset($row['resolution']) ? EanScanMissResolution::from($row['resolution']) : null,
                puzzleId: $row['puzzle_id'] ?? null,
                puzzleName: $row['puzzle_name'] ?? null,
            );
        }

        return $groups;
    }

    /**
     * Every approved brand's EAN prefixes (`manufacturer.ean_prefix`, comma-separated, leading zeros dropped like the codes).
     *
     * @return list<array{prefix: string, brand: string}>
     */
    private function brandPrefixes(): array
    {
        /** @var list<array{name: string, ean_prefix: string}> $rows */
        $rows = $this->database->executeQuery(
            "SELECT name, ean_prefix FROM manufacturer WHERE approved = true AND ean_prefix IS NOT NULL AND ean_prefix <> ''",
        )->fetchAllAssociative();

        $prefixes = [];

        foreach ($rows as $row) {
            foreach (explode(',', $row['ean_prefix']) as $prefix) {
                $prefix = ltrim(preg_replace('/\D+/', '', $prefix) ?? '', '0');

                // A shorter prefix than a GS1 company prefix's shortest form would name half the catalogue
                if (strlen($prefix) >= 5) {
                    $prefixes[] = ['prefix' => $prefix, 'brand' => $row['name']];
                }
            }
        }

        return $prefixes;
    }

    /**
     * The brands of the longest prefix the code starts with (two brands can share one - a duplicate brand).
     *
     * @param list<array{prefix: string, brand: string}> $prefixes
     * @return list<string>
     */
    private function brandsOf(string $ean, array $prefixes): array
    {
        $longest = 0;
        $brands = [];

        foreach ($prefixes as ['prefix' => $prefix, 'brand' => $brand]) {
            if (!str_starts_with($ean, $prefix) || strlen($prefix) < $longest) {
                continue;
            }

            if (strlen($prefix) > $longest) {
                $longest = strlen($prefix);
                $brands = [];
            }

            $brands[$brand] = $brand;
        }

        return array_values($brands);
    }
}
