<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\BorrowedPuzzleOverview;
use SpeedPuzzling\Web\Results\UnsolvedPuzzleItem;
use SpeedPuzzling\Web\Services\LoanNames;
use SpeedPuzzling\Web\Services\SecretPuzzlesOnLists;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;

readonly final class GetBorrowedPuzzles
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private SecretPuzzlesOnLists $secretPuzzlesOnLists,
        private LoanNames $loanNames,
    ) {
    }

    /**
     * @param null|string $viewerId who reads the list, null = a guest. The player whose it is reads everybody's name and every note;
     *     anybody else only whom LoanNames names (the others without name, id and picture), and the note of a loan of their own
     * @return array<BorrowedPuzzleOverview>
     */
    public function byHolderId(string $holderId, null|string $viewerId): array
    {
        $shown = $this->secretPuzzlesOnLists->sqlOnListOf($holderId, 'lp.puzzle_id');
        $toThemselves = $viewerId === $holderId;
        $note = LoanNames::sqlNote('lp.owner_player_id', $toThemselves, $viewerId);
        $typedName = $toThemselves
            ? 'COALESCE(lp.owner_name, (SELECT lending_club.name FROM organization lending_club WHERE lending_club.id = lp.organization_id))'
            : LoanNames::SQL_CLUB;
        $onlyNamed = $toThemselves ? '' : $this->loanNames->sqlOnlyNamed('owner');
        $query = <<<SQL
SELECT
    lp.id as lent_puzzle_id,
    {$note} as notes,
    lp.lent_at,
    -- A club's loan is "from <organization>" (organization-collections.md O7)
    {$typedName} as owner_text_name,
    p.id as puzzle_id,
    p.name as puzzle_name,
    p.alternative_names as puzzle_alternative_names,
    p.pieces_count,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS image,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS image_ratio,
    m.name as manufacturer_name,
    owner.id as owner_id,
    owner.name as owner_name,
    owner.code as owner_code,
    owner.avatar as owner_avatar
FROM lent_puzzle lp
JOIN puzzle p ON lp.puzzle_id = p.id
LEFT JOIN manufacturer m ON p.manufacturer_id = m.id
LEFT JOIN player owner ON lp.owner_player_id = owner.id{$onlyNamed}
WHERE lp.current_holder_player_id = :holderId
AND (lp.owner_player_id IS NULL OR lp.owner_player_id != :holderId){$shown}
ORDER BY lp.lent_at DESC
SQL;

        $data = $this->database
            ->executeQuery($query, ['holderId' => $holderId, 'now' => $this->clock->now()->format('Y-m-d H:i:s'), ...($toThemselves || $viewerId === null ? [] : ['viewerId' => $viewerId])])
            ->fetchAllAssociative();

        return array_map(static function (array $row): BorrowedPuzzleOverview {
            /** @var array{
             *     lent_puzzle_id: string,
             *     notes: string|null,
             *     lent_at: string,
             *     owner_text_name: string|null,
             *     puzzle_id: string,
             *     puzzle_name: string,
             *     puzzle_alternative_names: string,
             *     pieces_count: int,
             *     image: string|null,
             *     image_ratio: string|null,
             *     manufacturer_name: string|null,
             *     owner_id: string|null,
             *     owner_name: string|null,
             *     owner_code: string|null,
             *     owner_avatar: string|null,
             * } $row
             */

            return new BorrowedPuzzleOverview(
                lentPuzzleId: $row['lent_puzzle_id'],
                puzzleId: $row['puzzle_id'],
                puzzleName: $row['puzzle_name'],
                puzzleAlternativeNames: PuzzleNames::fromJson($row['puzzle_alternative_names']),
                piecesCount: $row['pieces_count'],
                manufacturerName: $row['manufacturer_name'],
                image: $row['image'],
                imageRatio: $row['image_ratio'] !== null ? (float) $row['image_ratio'] : null,
                ownerId: $row['owner_id'],
                ownerName: PlayerDisplayName::orNull($row['owner_name'], $row['owner_code']) ?? $row['owner_text_name'] ?? '',
                ownerAvatar: $row['owner_avatar'],
                notes: $row['notes'],
                lentAt: new DateTimeImmutable($row['lent_at']),
            );
        }, $data);
    }

    public function countByHolderId(string $holderId): int
    {
        $shown = $this->secretPuzzlesOnLists->sqlOnListOf($holderId, 'lent_puzzle.puzzle_id');
        $query = <<<SQL
SELECT COUNT(*) as item_count
FROM lent_puzzle
WHERE current_holder_player_id = :holderId
AND (owner_player_id IS NULL OR owner_player_id != :holderId){$shown}
SQL;

        $result = $this->database
            ->executeQuery($query, ['holderId' => $holderId])
            ->fetchOne();

        return is_numeric($result) ? (int) $result : 0;
    }

    public function isPuzzleBorrowedByHolder(string $holderId, string $puzzleId): bool
    {
        $query = <<<SQL
SELECT COUNT(*) as count
FROM lent_puzzle
WHERE current_holder_player_id = :holderId
AND puzzle_id = :puzzleId
AND (owner_player_id IS NULL OR owner_player_id != :holderId)
SQL;

        $result = $this->database
            ->executeQuery($query, ['holderId' => $holderId, 'puzzleId' => $puzzleId])
            ->fetchOne();

        return is_numeric($result) && (int) $result > 0;
    }

    /**
     * @param null|string $puzzleId Only the loans of this puzzle
     * @return list<UnsolvedPuzzleItem>
     */
    public function unsolvedByHolderId(string $holderId, null|string $puzzleId = null): array
    {
        // An unfinished result is not a solve (CountsAsSolve)
        $countsAsSolve = CountsAsSolve::condition('pst');
        $shown = $this->secretPuzzlesOnLists->sqlOnListOf($holderId, 'lp.puzzle_id');

        $only = $puzzleId === null ? '' : ' AND lp.puzzle_id = :puzzleId';
        $codes = PuzzleSecrecy::sqlCodes('p', 'search_codes');
        $query = <<<SQL
SELECT
    lp.id as lent_puzzle_id,
    p.id as puzzle_id,
    p.name as puzzle_name,
    p.alternative_names as puzzle_alternative_names,
    p.search_names,
    {$codes},
    p.pieces_count,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS image,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS image_ratio,
    m.name as manufacturer_name,
    lp.lent_at as added_at,
    -- A club's loan is "from <organization>" (organization-collections.md O7)
    COALESCE(lp.owner_name, (SELECT lending_club.name FROM organization lending_club WHERE lending_club.id = lp.organization_id)) as owner_text_name,
    owner.id as owner_id,
    owner.name as owner_name,
    owner.code as owner_code
FROM lent_puzzle lp
JOIN puzzle p ON lp.puzzle_id = p.id
LEFT JOIN manufacturer m ON p.manufacturer_id = m.id
LEFT JOIN player owner ON lp.owner_player_id = owner.id
WHERE lp.current_holder_player_id = :holderId
AND (lp.owner_player_id IS NULL OR lp.owner_player_id != :holderId){$shown}{$only}
AND NOT EXISTS (
    SELECT 1 FROM puzzle_solving_time pst
    WHERE pst.player_id = :holderId
      AND pst.puzzle_id = p.id
      AND {$countsAsSolve}
)
ORDER BY lp.lent_at DESC, lp.id DESC
SQL;

        $data = $this->database
            ->executeQuery($query, ['holderId' => $holderId, 'now' => $this->clock->now()->format('Y-m-d H:i:s'), ...($puzzleId === null ? [] : ['puzzleId' => $puzzleId])])
            ->fetchAllAssociative();

        return array_map(static function (array $row): UnsolvedPuzzleItem {
            /** @var array{
             *     lent_puzzle_id: string,
             *     puzzle_id: string,
             *     puzzle_name: string,
             *     puzzle_alternative_names: string,
             *     search_names: null|string,
             *     search_codes: null|string,
             *     pieces_count: int,
             *     image: string|null,
             *     image_ratio: string|null,
             *     manufacturer_name: string|null,
             *     added_at: string,
             *     owner_text_name: string|null,
             *     owner_id: string|null,
             *     owner_name: string|null,
             *     owner_code: string|null,
             * } $row
             */

            return new UnsolvedPuzzleItem(
                puzzleId: $row['puzzle_id'],
                puzzleName: $row['puzzle_name'],
                puzzleAlternativeNames: PuzzleNames::fromJson($row['puzzle_alternative_names']),
                searchNames: $row['search_names'],
                searchCodes: $row['search_codes'],
                piecesCount: $row['pieces_count'],
                manufacturerName: $row['manufacturer_name'],
                image: $row['image'],
                imageRatio: $row['image_ratio'] !== null ? (float) $row['image_ratio'] : null,
                addedAt: new DateTimeImmutable($row['added_at']),
                isBorrowed: true,
                borrowedFromPlayerId: $row['owner_id'],
                borrowedFromPlayerName: PlayerDisplayName::orNull($row['owner_name'], $row['owner_code']) ?? $row['owner_text_name'],
                lentPuzzleId: $row['lent_puzzle_id'],
            );
        }, $data);
    }

    public function countUnsolvedByHolderId(string $holderId): int
    {
        // An unfinished result is not a solve (CountsAsSolve)
        $countsAsSolve = CountsAsSolve::condition('pst');
        $shown = $this->secretPuzzlesOnLists->sqlOnListOf($holderId, 'lp.puzzle_id');

        $query = <<<SQL
SELECT COUNT(*) as item_count
FROM lent_puzzle lp
JOIN puzzle p ON lp.puzzle_id = p.id
WHERE lp.current_holder_player_id = :holderId
AND (lp.owner_player_id IS NULL OR lp.owner_player_id != :holderId){$shown}
AND NOT EXISTS (
    SELECT 1 FROM puzzle_solving_time pst
    WHERE pst.player_id = :holderId
      AND pst.puzzle_id = p.id
      AND {$countsAsSolve}
)
SQL;

        $result = $this->database
            ->executeQuery($query, ['holderId' => $holderId])
            ->fetchOne();

        return is_numeric($result) ? (int) $result : 0;
    }
}
