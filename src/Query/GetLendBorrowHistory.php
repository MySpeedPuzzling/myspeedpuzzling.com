<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\HistoryPerson;
use SpeedPuzzling\Web\Results\LendBorrowHistoryItem;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\TransferType;

readonly final class GetLendBorrowHistory
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * @return array<LendBorrowHistoryItem>
     */
    public function byPlayerId(string $playerId): array
    {
        $fromIsPrivate = $this->privateProfileAccess->sqlIsPrivate('from_player');
        $toIsPrivate = $this->privateProfileAccess->sqlIsPrivate('to_player');
        $ownerIsPrivate = $this->privateProfileAccess->sqlIsPrivate('owner_player');
        $query = <<<SQL
SELECT
    lpt.id as transfer_id,
    lpt.transferred_at,
    lpt.transfer_type,
    lpt.from_player_name as from_text_name,
    lpt.to_player_name as to_text_name,
    lpt.owner_name as owner_text_name,
    from_player.id as from_player_id,
    from_player.name as from_player_name,
    from_player.code as from_player_code,
    CASE WHEN {$fromIsPrivate} THEN NULL ELSE from_player.country END as from_player_country,
    CASE WHEN {$fromIsPrivate} THEN NULL ELSE from_player.avatar END as from_player_avatar,
    COALESCE({$fromIsPrivate}, false) as from_player_is_private,
    to_player.id as to_player_id,
    to_player.name as to_player_name,
    to_player.code as to_player_code,
    CASE WHEN {$toIsPrivate} THEN NULL ELSE to_player.country END as to_player_country,
    CASE WHEN {$toIsPrivate} THEN NULL ELSE to_player.avatar END as to_player_avatar,
    COALESCE({$toIsPrivate}, false) as to_player_is_private,
    owner_player.id as owner_player_id,
    owner_player.name as owner_player_name,
    owner_player.code as owner_player_code,
    CASE WHEN {$ownerIsPrivate} THEN NULL ELSE owner_player.country END as owner_player_country,
    CASE WHEN {$ownerIsPrivate} THEN NULL ELSE owner_player.avatar END as owner_player_avatar,
    COALESCE({$ownerIsPrivate}, false) as owner_player_is_private,
    p.id as puzzle_id,
    p.name as puzzle_name,
    p.pieces_count,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS image,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image_ratio END AS image_ratio,
    m.name as manufacturer_name,
    lpt.lent_puzzle_id IS NOT NULL as is_active
FROM lent_puzzle_transfer lpt
LEFT JOIN puzzle p ON lpt.puzzle_id = p.id
LEFT JOIN manufacturer m ON p.manufacturer_id = m.id
LEFT JOIN player from_player ON lpt.from_player_id = from_player.id
LEFT JOIN player to_player ON lpt.to_player_id = to_player.id
LEFT JOIN player owner_player ON lpt.owner_player_id = owner_player.id
WHERE lpt.from_player_id = :playerId
   OR lpt.to_player_id = :playerId
   OR lpt.owner_player_id = :playerId
ORDER BY lpt.transferred_at DESC
SQL;

        $data = $this->database
            ->executeQuery($query, ['playerId' => $playerId, 'now' => $this->clock->now()->format('Y-m-d H:i:s')])
            ->fetchAllAssociative();

        return array_map(static function (array $row): LendBorrowHistoryItem {
            /** @var array{
             *     transfer_id: string,
             *     transferred_at: string,
             *     transfer_type: string,
             *     from_text_name: string|null,
             *     to_text_name: string|null,
             *     owner_text_name: string|null,
             *     from_player_id: string|null,
             *     from_player_name: string|null,
             *     from_player_code: string|null,
             *     from_player_country: string|null,
             *     from_player_avatar: string|null,
             *     from_player_is_private: bool,
             *     to_player_id: string|null,
             *     to_player_name: string|null,
             *     to_player_code: string|null,
             *     to_player_country: string|null,
             *     to_player_avatar: string|null,
             *     to_player_is_private: bool,
             *     owner_player_id: string|null,
             *     owner_player_name: string|null,
             *     owner_player_code: string|null,
             *     owner_player_country: string|null,
             *     owner_player_avatar: string|null,
             *     owner_player_is_private: bool,
             *     puzzle_id: string|null,
             *     puzzle_name: string|null,
             *     pieces_count: int|null,
             *     image: string|null,
             *     image_ratio: string|null,
             *     manufacturer_name: string|null,
             *     is_active: bool,
             * } $row
             */

            return new LendBorrowHistoryItem(
                transferId: $row['transfer_id'],
                puzzleId: $row['puzzle_id'],
                puzzleName: $row['puzzle_name'],
                piecesCount: $row['pieces_count'] !== null ? (int) $row['pieces_count'] : null,
                manufacturerName: $row['manufacturer_name'],
                image: $row['image'],
                imageRatio: $row['image_ratio'] !== null ? (float) $row['image_ratio'] : null,
                transferType: TransferType::from($row['transfer_type']),
                from: HistoryPerson::of(
                    playerId: $row['from_player_id'],
                    playerName: $row['from_player_name'],
                    playerCode: $row['from_player_code'],
                    playerCountry: $row['from_player_country'],
                    playerAvatar: $row['from_player_avatar'],
                    isPrivate: $row['from_player_is_private'],
                    typedName: $row['from_text_name'],
                ),
                to: HistoryPerson::of(
                    playerId: $row['to_player_id'],
                    playerName: $row['to_player_name'],
                    playerCode: $row['to_player_code'],
                    playerCountry: $row['to_player_country'],
                    playerAvatar: $row['to_player_avatar'],
                    isPrivate: $row['to_player_is_private'],
                    typedName: $row['to_text_name'],
                ),
                owner: HistoryPerson::of(
                    playerId: $row['owner_player_id'],
                    playerName: $row['owner_player_name'],
                    playerCode: $row['owner_player_code'],
                    playerCountry: $row['owner_player_country'],
                    playerAvatar: $row['owner_player_avatar'],
                    isPrivate: $row['owner_player_is_private'],
                    typedName: $row['owner_text_name'],
                ),
                transferredAt: new DateTimeImmutable($row['transferred_at']),
                isActive: (bool) $row['is_active'],
            );
        }, $data);
    }
}
