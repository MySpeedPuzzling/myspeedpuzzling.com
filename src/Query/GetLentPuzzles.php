<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\LentPuzzleOverview;
use SpeedPuzzling\Web\Services\LoanNames;
use SpeedPuzzling\Web\Services\SecretPuzzlesOnLists;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\PuzzleNames;

readonly final class GetLentPuzzles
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
     * @return array<LentPuzzleOverview>
     */
    public function byOwnerId(string $ownerId, null|string $viewerId): array
    {
        $shown = $this->secretPuzzlesOnLists->sqlOnListOf($ownerId, 'lp.puzzle_id');
        $toThemselves = $viewerId === $ownerId;
        $note = LoanNames::sqlNote('lp.current_holder_player_id', $toThemselves, $viewerId);
        $typedName = $toThemselves ? 'lp.current_holder_name' : 'NULL::text';
        $onlyNamed = $toThemselves ? '' : $this->loanNames->sqlOnlyNamed('holder');
        $query = <<<SQL
SELECT
    lp.id as lent_puzzle_id,
    {$note} as notes,
    lp.lent_at,
    {$typedName} as holder_text_name,
    p.id as puzzle_id,
    p.name as puzzle_name,
    p.alternative_names as puzzle_alternative_names,
    p.pieces_count,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS image,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS image_ratio,
    m.name as manufacturer_name,
    holder.id as current_holder_id,
    holder.name as current_holder_name,
    holder.code as current_holder_code,
    holder.avatar as current_holder_avatar
FROM lent_puzzle lp
JOIN puzzle p ON lp.puzzle_id = p.id
LEFT JOIN manufacturer m ON p.manufacturer_id = m.id
LEFT JOIN player holder ON lp.current_holder_player_id = holder.id{$onlyNamed}
WHERE lp.owner_player_id = :ownerId{$shown}
ORDER BY lp.lent_at DESC
SQL;

        $data = $this->database
            ->executeQuery($query, ['ownerId' => $ownerId, 'now' => $this->clock->now()->format('Y-m-d H:i:s'), ...($toThemselves || $viewerId === null ? [] : ['viewerId' => $viewerId])])
            ->fetchAllAssociative();

        return array_map(static function (array $row): LentPuzzleOverview {
            /** @var array{
             *     lent_puzzle_id: string,
             *     notes: string|null,
             *     lent_at: string,
             *     holder_text_name: string|null,
             *     puzzle_id: string,
             *     puzzle_name: string,
             *     puzzle_alternative_names: string,
             *     pieces_count: int,
             *     image: string|null,
             *     image_ratio: string|null,
             *     manufacturer_name: string|null,
             *     current_holder_id: string|null,
             *     current_holder_name: string|null,
             *     current_holder_code: string|null,
             *     current_holder_avatar: string|null,
             * } $row
             */

            return new LentPuzzleOverview(
                lentPuzzleId: $row['lent_puzzle_id'],
                puzzleId: $row['puzzle_id'],
                puzzleName: $row['puzzle_name'],
                puzzleAlternativeNames: PuzzleNames::fromJson($row['puzzle_alternative_names']),
                piecesCount: $row['pieces_count'],
                manufacturerName: $row['manufacturer_name'],
                image: $row['image'],
                imageRatio: $row['image_ratio'] !== null ? (float) $row['image_ratio'] : null,
                currentHolderId: $row['current_holder_id'],
                currentHolderName: PlayerDisplayName::orNull($row['current_holder_name'], $row['current_holder_code']) ?? $row['holder_text_name'] ?? '',
                currentHolderAvatar: $row['current_holder_avatar'],
                notes: $row['notes'],
                lentAt: new DateTimeImmutable($row['lent_at']),
            );
        }, $data);
    }

    public function countByOwnerId(string $ownerId): int
    {
        $shown = $this->secretPuzzlesOnLists->sqlOnListOf($ownerId, 'lent_puzzle.puzzle_id');
        $query = <<<SQL
SELECT COUNT(*) as item_count
FROM lent_puzzle
WHERE owner_player_id = :ownerId{$shown}
SQL;

        $result = $this->database
            ->executeQuery($query, ['ownerId' => $ownerId])
            ->fetchOne();

        return is_numeric($result) ? (int) $result : 0;
    }

    public function isPuzzleLentByOwner(string $ownerId, string $puzzleId): bool
    {
        $query = <<<SQL
SELECT COUNT(*) as count
FROM lent_puzzle
WHERE owner_player_id = :ownerId AND puzzle_id = :puzzleId
SQL;

        $result = $this->database
            ->executeQuery($query, ['ownerId' => $ownerId, 'puzzleId' => $puzzleId])
            ->fetchOne();

        return is_numeric($result) && (int) $result > 0;
    }

    public function getByPuzzleIdAndOwnerId(string $puzzleId, string $ownerId): null|LentPuzzleOverview
    {
        $query = <<<SQL
SELECT
    lp.id as lent_puzzle_id,
    lp.notes,
    lp.lent_at,
    lp.current_holder_name as holder_text_name,
    p.id as puzzle_id,
    p.name as puzzle_name,
    p.alternative_names as puzzle_alternative_names,
    p.pieces_count,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS image,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS image_ratio,
    m.name as manufacturer_name,
    holder.id as current_holder_id,
    holder.name as current_holder_name,
    holder.code as current_holder_code,
    holder.avatar as current_holder_avatar
FROM lent_puzzle lp
JOIN puzzle p ON lp.puzzle_id = p.id
LEFT JOIN manufacturer m ON p.manufacturer_id = m.id
LEFT JOIN player holder ON lp.current_holder_player_id = holder.id
WHERE lp.owner_player_id = :ownerId AND lp.puzzle_id = :puzzleId
SQL;

        /** @var array{
         *     lent_puzzle_id: string,
         *     notes: string|null,
         *     lent_at: string,
         *     holder_text_name: string|null,
         *     puzzle_id: string,
         *     puzzle_name: string,
         *     puzzle_alternative_names: string,
         *     pieces_count: int,
         *     image: string|null,
         *     image_ratio: string|null,
         *     manufacturer_name: string|null,
         *     current_holder_id: string|null,
         *     current_holder_name: string|null,
         *     current_holder_code: string|null,
         *     current_holder_avatar: string|null,
         * }|false $row
         */
        $row = $this->database
            ->executeQuery($query, ['ownerId' => $ownerId, 'puzzleId' => $puzzleId, 'now' => $this->clock->now()->format('Y-m-d H:i:s')])
            ->fetchAssociative();

        if ($row === false) {
            return null;
        }

        return new LentPuzzleOverview(
            lentPuzzleId: $row['lent_puzzle_id'],
            puzzleId: $row['puzzle_id'],
            puzzleName: $row['puzzle_name'],
            puzzleAlternativeNames: PuzzleNames::fromJson($row['puzzle_alternative_names']),
            piecesCount: $row['pieces_count'],
            manufacturerName: $row['manufacturer_name'],
            image: $row['image'],
            imageRatio: $row['image_ratio'] !== null ? (float) $row['image_ratio'] : null,
            currentHolderId: $row['current_holder_id'],
            currentHolderName: PlayerDisplayName::orNull($row['current_holder_name'], $row['current_holder_code']) ?? $row['holder_text_name'] ?? '',
            currentHolderAvatar: $row['current_holder_avatar'],
            notes: $row['notes'],
            lentAt: new DateTimeImmutable($row['lent_at']),
        );
    }
}
