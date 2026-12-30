<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\ManufacturerNotFound;
use SpeedPuzzling\Web\Results\AdminManufacturer;

/**
 * Brands as the internal API shows them to an admin, approved or not (docs/features/internal-api.md "Brands").
 */
readonly final class GetAdminManufacturers
{
    private const string SELECT = <<<SQL
SELECT m.id, m.name, m.slug, m.approved, m.logo, COALESCE(counted.puzzles_count, 0) AS puzzles_count
FROM manufacturer m
LEFT JOIN (
    SELECT manufacturer_id, COUNT(*) AS puzzles_count
    FROM puzzle
    GROUP BY manufacturer_id
) counted ON counted.manufacturer_id = m.id
SQL;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * The brands with the most puzzles first.
     *
     * @param null|string $search part of the name or slug, accents and letter case ignored
     * @param null|bool $withLogo null = with and without a logo
     *
     * @return list<AdminManufacturer>
     */
    public function search(null|string $search, null|bool $withLogo, int $limit, int $offset): array
    {
        [$where, $params] = self::filter($search, $withLogo);
        $select = self::SELECT;

        $rows = $this->database->fetchAllAssociative(<<<SQL
{$select}
WHERE {$where}
ORDER BY puzzles_count DESC, m.name, m.id
LIMIT :limit OFFSET :offset
SQL, [...$params, 'limit' => $limit, 'offset' => $offset]);

        return array_map(self::manufacturer(...), $rows);
    }

    public function count(null|string $search, null|bool $withLogo): int
    {
        [$where, $params] = self::filter($search, $withLogo);

        $count = $this->database->fetchOne("SELECT COUNT(*) FROM manufacturer m WHERE {$where}", $params);

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * @throws ManufacturerNotFound
     */
    public function byId(string $manufacturerId): AdminManufacturer
    {
        $row = $this->database->fetchAssociative(self::SELECT . ' WHERE m.id = :id', ['id' => $manufacturerId]);

        return $row !== false ? self::manufacturer($row) : throw new ManufacturerNotFound();
    }

    /**
     * @return array{string, array<string, string>}
     */
    private static function filter(null|string $search, null|bool $withLogo): array
    {
        $conditions = ['TRUE'];
        $params = [];

        if ($search !== null && trim($search) !== '') {
            $conditions[] = '(immutable_unaccent(m.name) ILIKE immutable_unaccent(:pattern) OR m.slug ILIKE :pattern)';
            $params['pattern'] = '%' . addcslashes(trim($search), '%_\\') . '%';
        }

        if ($withLogo !== null) {
            $conditions[] = $withLogo ? 'm.logo IS NOT NULL' : 'm.logo IS NULL';
        }

        return [implode(' AND ', $conditions), $params];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function manufacturer(array $row): AdminManufacturer
    {
        /** @var array{id: string, name: string, slug: null|string, approved: bool, logo: null|string, puzzles_count: int} $row */
        return new AdminManufacturer(
            manufacturerId: $row['id'],
            name: $row['name'],
            slug: $row['slug'],
            approved: $row['approved'],
            logo: $row['logo'],
            puzzlesCount: $row['puzzles_count'],
        );
    }
}
