<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\ClubsBorrowAnswer;
use SpeedPuzzling\Web\Results\OrganizationLending\OrganizationAsk;
use SpeedPuzzling\Web\Results\OrganizationLending\OrganizationAsks;
use SpeedPuzzling\Web\Services\BorrowRequest\ClubsAskSql;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\BorrowRequestItemStatus;

/**
 * What people ask an organization to lend them, for the page "Lending" of its team
 * (docs/features/collections/organization-collections.md O26), and for a librarian what was asked for from the collections they
 * look after, where the team lets librarians answer (O30). The caller has checked that the reader is on the team, or passes
 * `$asLibrarian`.
 *
 * Whoever the reader blocks is left out (HiddenPlayers), and so are the reader's own asks: the others on the team answer
 * those. The list and the number beside the links to it share one condition ({@see self::shownTo()}).
 */
readonly final class GetOrganizationAsks
{
    private const string ANSWERED_LATELY = '30 days';
    private const int LIMIT = 200;

    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private ClubsAskSql $clubsAskSql,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private ClockInterface $clock,
    ) {
    }

    public function shownOn(string $organizationId, string $viewerId, bool $asLibrarian): OrganizationAsks
    {
        if (Uuid::isValid($organizationId) === false || Uuid::isValid($viewerId) === false) {
            return OrganizationAsks::of([]);
        }

        $shown = $this->shownTo($asLibrarian);
        // A librarian reads the organization's name in place of anybody else's
        $isMasked = $asLibrarian ? 'answerer.id <> :viewerId' : $this->clubsAskSql->isAnswererMasked($viewerId, 'answerer');
        $answeredAt = ClubsAskSql::answeredAt('item');
        $lendFrom = ClubsAskSql::lendFrom('item', $asLibrarian ? ':viewerId' : null);
        $isOut = ClubsAskSql::isOut('item');
        $clubsName = $asLibrarian ? '(SELECT club.name FROM organization club WHERE club.id = item.organization_id)' : 'NULL::varchar';
        $limit = self::LIMIT;

        /** @var list<array{item_id: string, request_id: string, status: string, puzzle_id: string, puzzle_name: string, pieces_count: int, manufacturer_name: null|string, image: null|string, asker_name: null|string, asker_code: string, note: null|string, created_at: string, answered_at: null|string, answered_by_viewer: bool, answered_by_name: null|string, answered_by_code: null|string, organization_name: null|string, lend_from: null|string, is_out: bool, nobody_wrote: bool}> $rows */
        $rows = $this->database->executeQuery(<<<SQL
SELECT
    item.id AS item_id,
    item.request_id,
    item.status,
    p.id AS puzzle_id,
    p.name AS puzzle_name,
    p.pieces_count,
    m.name AS manufacturer_name,
    CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END AS image,
    -- Who asks is named to the team even when private (asking was their consent)
    asker.name AS asker_name,
    asker.code AS asker_code,
    br.note,
    br.created_at,
    {$answeredAt} AS answered_at,
    COALESCE(answerer.id = :viewerId, false) AS answered_by_viewer,
    CASE WHEN NOT {$isMasked} THEN answerer.name END AS answered_by_name,
    CASE WHEN NOT {$isMasked} THEN answerer.code END AS answered_by_code,
    {$clubsName} AS organization_name,
    {$lendFrom} AS lend_from,
    {$isOut} AS is_out,
    -- A librarian's yes opens no chat (O30): until somebody writes, the asker waits for it
    (item.status = 'yes' AND item.librarians_read AND br.replied_at IS NULL) AS nobody_wrote
FROM borrow_request_item item
JOIN borrow_request br ON br.id = item.request_id
JOIN player asker ON asker.id = item.asker_id
JOIN puzzle p ON p.id = item.puzzle_id
LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
LEFT JOIN player answerer ON answerer.id = item.answered_by_id
WHERE {$shown}
    AND (
        item.status IN ('waiting', 'yes')
        -- An ask nobody answered and that ran out, or was taken back before, is no answer
        OR ((item.answered_at IS NOT NULL OR item.status = 'lent') AND COALESCE(item.closed_at, item.answered_at) > :now::timestamp - :lately::interval)
    )
ORDER BY
    CASE item.status WHEN 'waiting' THEN 0 WHEN 'yes' THEN 1 ELSE 2 END,
    -- Whoever has waited longest stands on top, for an answer and for the puzzle; what is over starts with the latest
    CASE item.status WHEN 'waiting' THEN br.created_at WHEN 'yes' THEN item.answered_at END,
    CASE WHEN item.status NOT IN ('waiting', 'yes') THEN COALESCE(item.closed_at, item.answered_at) END DESC,
    br.id,
    CASE WHEN item.status = 'waiting' THEN p.name END,
    item.id
LIMIT {$limit}
SQL, [
            'organizationId' => $organizationId,
            'viewerId' => $viewerId,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            'lately' => self::ANSWERED_LATELY,
        ])->fetchAllAssociative();

        $secret = $rows === [] ? [] : $this->secretPuzzleAccess->hiddenFromViewerAmong(array_column($rows, 'puzzle_id'));

        // Two people who want the same box, not one who asked twice
        $openAskers = [];

        foreach ($rows as $row) {
            if (BorrowRequestItemStatus::from($row['status'])->isOpen()) {
                $openAskers[$row['puzzle_id']][$row['asker_code']] = true;
            }
        }

        return OrganizationAsks::of(array_map(static function (array $row) use ($secret, $openAskers): OrganizationAsk {
            $isSecret = isset($secret[$row['puzzle_id']]);

            return new OrganizationAsk(
                itemId: $row['item_id'],
                requestId: $row['request_id'],
                status: BorrowRequestItemStatus::from($row['status']),
                puzzleId: $isSecret ? null : $row['puzzle_id'],
                puzzleName: $isSecret ? null : $row['puzzle_name'],
                piecesCount: $isSecret ? null : $row['pieces_count'],
                manufacturerName: $isSecret ? null : $row['manufacturer_name'],
                image: $isSecret ? null : $row['image'],
                askerName: $row['asker_name'],
                askerCode: $row['asker_code'],
                note: $row['note'],
                askedAt: new DateTimeImmutable($row['created_at']),
                answer: $row['answered_at'] === null ? null : new ClubsBorrowAnswer(
                    at: new DateTimeImmutable($row['answered_at']),
                    isViewer: $row['answered_by_viewer'],
                    playerName: $row['answered_by_name'],
                    playerCode: $row['answered_by_code'],
                    organizationName: $row['organization_name'],
                ),
                lendFromCollectionId: $isSecret ? null : $row['lend_from'],
                isOut: $row['is_out'],
                openAskers: count($openAskers[$row['puzzle_id']] ?? []),
                nobodyWrote: $row['nobody_wrote'],
            );
        }, $rows));
    }

    /**
     * How many requests wait for the reader's answer - the number beside the links to the page, the rows of its first part. Null
     * for a librarian none of whose collections lets them answer: the page is not there for them
     */
    public function waitingFor(string $organizationId, string $viewerId, bool $asLibrarian): null|int
    {
        if (Uuid::isValid($organizationId) === false || Uuid::isValid($viewerId) === false) {
            return $asLibrarian ? null : 0;
        }

        $mayAnswer = $asLibrarian ? <<<SQL
EXISTS (
    SELECT 1 FROM collection shelf
    JOIN collection_librarian looks_after ON looks_after.collection_id = shelf.id AND looks_after.player_id = :viewerId
    WHERE shelf.organization_id = :organizationId AND shelf.librarians_answer_requests
)
SQL : 'true';

        /** @var null|int $waiting */
        $waiting = $this->database->executeQuery(
            "SELECT CASE WHEN {$mayAnswer} THEN (SELECT COUNT(DISTINCT item.request_id) FROM borrow_request_item item WHERE {$this->shownTo($asLibrarian)} AND item.status = 'waiting') END",
            ['organizationId' => $organizationId, 'viewerId' => $viewerId],
        )->fetchOne();

        return $waiting;
    }

    private function shownTo(bool $asLibrarian): string
    {
        $theirs = $asLibrarian ? ' AND ' . ClubsAskSql::isForLibrarian('item', ':viewerId') : '';

        return "item.organization_id = :organizationId AND item.asker_id <> :viewerId{$this->hiddenPlayers->sqlExclude('item.asker_id')}{$theirs}";
    }
}
