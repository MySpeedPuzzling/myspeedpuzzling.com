<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\LendBorrowCounterparty;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * The people an organization has lent to before, the latest first - what the lend window of its collections offers before
 * anything is typed (docs/features/collections/organization-collections.md O24). For whoever lends there: nobody the
 * viewer blocked; for the team a private player by code alone, like among the favourites.
 */
readonly final class GetOrganizationBorrowers
{
    private const int LIMIT = 12;

    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * `$librarianOf` = asked by a librarian of this collection (O23), who is not told whom the rest of the club lends to: only
     * hand-overs out of it, by what each of them recorded - never guessed from where the puzzle stands today, so one from before
     * that was recorded is the team's alone. Somebody private to them is left out, as the cards do not name them either.
     *
     * @return list<LendBorrowCounterparty>
     */
    public function before(string $organizationId, string $viewerId, null|string $librarianOf): array
    {
        $notHidden = $this->hiddenPlayers->sqlExclude('borrower.id');
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('borrower');
        $ofLibrarian = '';

        if ($librarianOf !== null) {
            $isBlocked = EventCollectionSql::isBlocked(EventCollectionSql::viewer($viewerId), 'borrower.id');
            $ofLibrarian = <<<SQL

    AND COALESCE({$isPrivate} OR {$isBlocked}, false) = false
    AND lpt.collection_id = :librarianOf
SQL;
        }

        /** @var list<array{code: null|string, name: null|string, avatar: null|string, country: null|string, is_hidden: bool, typed_name: null|string, times: int}> $rows */
        $rows = $this->database->executeQuery(<<<SQL
SELECT
    borrower.code,
    CASE WHEN {$isPrivate} THEN NULL ELSE borrower.name END AS name,
    CASE WHEN {$isPrivate} THEN NULL ELSE borrower.avatar END AS avatar,
    CASE WHEN {$isPrivate} THEN NULL ELSE borrower.country END AS country,
    COALESCE({$isPrivate}, false) AS is_hidden,
    CASE WHEN borrower.id IS NULL THEN TRIM(lpt.to_player_name) END AS typed_name,
    COUNT(*) AS times
FROM lent_puzzle_transfer lpt
LEFT JOIN player borrower ON borrower.id = lpt.to_player_id
WHERE lpt.organization_id = :organizationId
    AND lpt.transfer_type <> 'return'
    AND (borrower.id IS NOT NULL OR TRIM(lpt.to_player_name) <> '')
    AND borrower.id IS DISTINCT FROM CAST(:viewerId AS uuid){$notHidden}{$ofLibrarian}
GROUP BY borrower.id, CASE WHEN borrower.id IS NULL THEN TRIM(lpt.to_player_name) END
ORDER BY MAX(lpt.transferred_at) DESC, borrower.code, typed_name
LIMIT :limit
SQL, ['organizationId' => $organizationId, 'viewerId' => $viewerId, 'limit' => self::LIMIT, ...($librarianOf !== null ? ['librarianOf' => $librarianOf] : [])])->fetchAllAssociative();

        return array_map(static function (array $row): LendBorrowCounterparty {
            $code = $row['code'] !== null ? strtoupper($row['code']) : null;

            return new LendBorrowCounterparty(
                role: 'lend',
                value: $code !== null ? '#' . $code : ($row['typed_name'] ?? ''),
                label: $code !== null ? PlayerDisplayName::of($row['name'], $code) : ($row['typed_name'] ?? ''),
                code: $code,
                avatar: $row['avatar'],
                country: $row['country'],
                times: $row['times'],
                isHidden: $row['is_hidden'],
            );
        }, $rows);
    }
}
