<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\AskedBorrow;
use SpeedPuzzling\Web\Results\BorrowAskOfPuzzle;
use SpeedPuzzling\Web\Results\BorrowRequestItemOverview;
use SpeedPuzzling\Web\Results\BorrowRequestOverview;
use SpeedPuzzling\Web\Results\ClubsBorrowAnswer;
use SpeedPuzzling\Web\Services\BorrowRequest\ClubsAskSql;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\BorrowRequestItemStatus;

/**
 * Borrow requests as their two sides see them (docs/features/wishlist-availability.md): "Asked by me" (the viewer
 * asked; the counterpart is the owner) and "Asked of me" (the viewer owns; the counterpart is the asker), one request
 * for its page, and the viewer's open asks of the puzzles on their wishlist. Only ever the viewer's own requests.
 *
 * Whoever the viewer blocks is left out (HiddenPlayers). Who asks is named to the owner even when private - asking was
 * their consent; an owner the asker can no longer see is shown by code. A private counterpart is never shown by their
 * picture. A puzzle a round has hidden since it was asked for is not told to whom it is hidden from (SecretPuzzleAccess).
 */
readonly final class GetBorrowRequests
{
    private const int LIMIT = 100;

    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
        private ClubsAskSql $clubsAskSql,
        private ClockInterface $clock,
        private SecretPuzzleAccess $secretPuzzleAccess,
    ) {
    }

    /**
     * @return list<BorrowRequestOverview> newest first
     */
    public function askedBy(string $askerId): array
    {
        return $this->requests('asker', 'br.asker_id = :viewerId', ['viewerId' => $askerId]);
    }

    /**
     * @return list<BorrowRequestOverview> newest first
     */
    public function askedOf(string $ownerId): array
    {
        return $this->requests('owner', self::answeredBy(), ['viewerId' => $ownerId]);
    }

    /**
     * Who answers a request: its owner, any member of the team of the organization asked
     * (docs/features/collections/organization-collections.md O14), or a librarian something in it was asked of (O30).
     */
    private static function answeredBy(): string
    {
        $onTeam = CollectionAccess::sqlOnTeam('br.organization_id', ':viewerId');

        $isForLibrarian = ClubsAskSql::isForLibrarian('asked', ':viewerId');

        return "(br.owner_id = :viewerId OR (br.organization_id IS NOT NULL AND ({$onTeam}"
            . " OR EXISTS (SELECT 1 FROM borrow_request_item asked WHERE asked.request_id = br.id AND {$isForLibrarian}))))";
    }

    /**
     * One request for its page - null for anybody but its asker or owner.
     */
    public function forViewer(string $requestId, string $viewerId): null|BorrowRequestOverview
    {
        if (Uuid::isValid($requestId) === false || Uuid::isValid($viewerId) === false) {
            return null;
        }

        $params = ['viewerId' => $viewerId, 'requestId' => $requestId];

        return $this->requests('asker', 'br.id = :requestId AND br.asker_id = :viewerId', $params)[0]
            ?? $this->requests('owner', 'br.id = :requestId AND ' . self::answeredBy(), $params, onItsPage: true)[0]
            ?? null;
    }

    /**
     * The viewer's open asks (waiting or yes) of these puzzles - the wishlist cards' "Asked Anna · waiting" / "Anna: yes".
     *
     * @param list<string> $puzzleIds
     * @return array<string, list<AskedBorrow>> by puzzle id
     */
    public function openOfAsker(string $askerId, array $puzzleIds): array
    {
        $puzzleIds = array_values(array_unique(array_filter(array_map(strtolower(...), $puzzleIds), static fn (string $id): bool => Uuid::isValid($id))));

        if ($puzzleIds === [] || Uuid::isValid($askerId) === false) {
            return [];
        }

        $notHidden = $this->hiddenPlayers->sqlExclude('owner.id');
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('owner');

        $query = <<<SQL
SELECT
    item.id AS item_id,
    item.request_id,
    item.puzzle_id,
    owner.id AS owner_id,
    item.organization_id,
    club.name AS organization_name,
    club.slug AS organization_slug,
    CASE WHEN {$isPrivate} THEN NULL ELSE owner.name END AS owner_name,
    owner.code AS owner_code,
    item.status
FROM borrow_request_item item
-- An organization's ask has no owner: the organization was asked (organization-collections.md O14)
LEFT JOIN player owner ON owner.id = item.owner_id
LEFT JOIN organization club ON club.id = item.organization_id
WHERE item.asker_id = :askerId
    AND item.puzzle_id = ANY(:puzzleIds)
    AND (owner.id IS NOT NULL OR club.id IS NOT NULL)
    AND item.status IN ('waiting', 'yes'){$notHidden}
ORDER BY item.status = 'yes' DESC, item.id
SQL;

        /** @var list<array{item_id: string, request_id: string, puzzle_id: string, owner_id: null|string, organization_id: null|string, organization_name: null|string, organization_slug: null|string, owner_name: null|string, owner_code: null|string, status: string}> $rows */
        $rows = $this->database
            ->executeQuery($query, [
                'askerId' => $askerId,
                'puzzleIds' => '{' . implode(',', $puzzleIds) . '}',
            ])
            ->fetchAllAssociative();

        $asked = [];

        foreach ($rows as $row) {
            $asked[$row['puzzle_id']][] = new AskedBorrow(
                itemId: $row['item_id'],
                requestId: $row['request_id'],
                puzzleId: $row['puzzle_id'],
                ownerId: $row['owner_id'],
                organizationId: $row['organization_id'],
                organizationName: $row['organization_name'],
                organizationSlug: $row['organization_slug'],
                ownerName: $row['owner_name'],
                ownerCode: $row['owner_code'],
                status: BorrowRequestItemStatus::from($row['status']),
            );
        }

        return $asked;
    }

    /**
     * Who is asking the viewer for this puzzle of theirs (waiting, or a yes not handed over yet) - shown before they put
     * it up for sale. An organization's asks are not the player's.
     *
     * @return list<BorrowAskOfPuzzle> the oldest first
     */
    public function openAsksOfPuzzle(string $ownerId, string $puzzleId): array
    {
        return $this->openAsksOfPuzzles($ownerId, [$puzzleId]);
    }

    /**
     * The same for every puzzle of a box: a request for two of them is one
     *
     * @param array<string> $puzzleIds
     * @return list<BorrowAskOfPuzzle> the oldest first
     */
    public function openAsksOfPuzzles(string $ownerId, array $puzzleIds): array
    {
        $puzzleIds = array_filter($puzzleIds, static fn (string $id): bool => Uuid::isValid($id));

        if (Uuid::isValid($ownerId) === false || $puzzleIds === []) {
            return [];
        }

        $notHidden = $this->hiddenPlayers->sqlExclude('asker.id');

        /** @var list<array{request_id: string, asker_name: null|string, asker_code: string}> $rows */
        $rows = $this->database->executeQuery(
            <<<SQL
SELECT
    item.request_id,
    -- Who asks is named to the owner even when private (asking was their consent)
    asker.name AS asker_name,
    asker.code AS asker_code
FROM borrow_request_item item
JOIN player asker ON asker.id = item.asker_id
WHERE item.owner_id = :ownerId
    AND item.puzzle_id = ANY(:puzzleIds)
    AND item.status IN ('waiting', 'yes'){$notHidden}
ORDER BY item.id
SQL,
            ['ownerId' => $ownerId, 'puzzleIds' => '{' . implode(',', $puzzleIds) . '}'],
        )->fetchAllAssociative();

        $ofRequests = [];

        foreach ($rows as $row) {
            $ofRequests[$row['request_id']] ??= $row;
        }

        return array_values(array_map(static fn (array $row): BorrowAskOfPuzzle => new BorrowAskOfPuzzle(
            requestId: $row['request_id'],
            askerName: $row['asker_name'],
            askerCode: $row['asker_code'],
        ), $ofRequests));
    }

    /**
     * @param 'asker'|'owner' $viewerRole
     * @param array<string, string> $params
     * @param bool $onItsPage with who answered for a club and where to lend it from - never for the asker
     * @return list<BorrowRequestOverview>
     */
    private function requests(string $viewerRole, string $condition, array $params, bool $onItsPage = false): array
    {
        if (Uuid::isValid($params['viewerId']) === false) {
            return [];
        }

        // The asker of a club's ask sees the organization: no player on the other side (LEFT JOIN)
        $counterpartColumn = $viewerRole === 'asker' ? 'br.owner_id' : 'br.asker_id';
        $notHidden = $this->hiddenPlayers->sqlExclude('cp.id');
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('cp');
        // Who asks is named to the owner even when private (asking was their consent)
        $name = $viewerRole === 'asker' ? "CASE WHEN {$isPrivate} THEN NULL ELSE cp.name END" : 'cp.name';
        $limit = self::LIMIT;
        $forTheClub = $onItsPage && $viewerRole === 'owner';
        // A librarian reads what was asked for from their collection, and nothing says that there is more (O30)
        $onTeam = CollectionAccess::sqlOnTeam('br.organization_id', ':viewerId');
        $isLibrarian = $viewerRole === 'owner' ? "(br.organization_id IS NOT NULL AND NOT {$onTeam})" : 'false';
        $theirs = $viewerRole === 'owner' ? "\n            AND (NOT {$isLibrarian} OR " . ClubsAskSql::isForLibrarian('item', ':viewerId') . ')' : '';
        $theirChat = $viewerRole === 'owner' ? <<<SQL
 AND (NOT {$isLibrarian} OR EXISTS (
        SELECT 1 FROM conversation chat
        WHERE chat.status = 'accepted' AND ((chat.initiator_id = :viewerId AND chat.recipient_id = br.asker_id) OR (chat.initiator_id = br.asker_id AND chat.recipient_id = :viewerId))
    ))
SQL : '';
        $clubsColumns = $forTheClub ? $this->clubsColumns($params['viewerId'], $isLibrarian) : '';
        $clubsJoin = $forTheClub ? "        LEFT JOIN player answerer ON answerer.id = item.answered_by_id\n" : '';

        $query = <<<SQL
SELECT
    br.id AS request_id,
    br.asker_id,
    br.owner_id,
    br.organization_id,
    club.name AS organization_name,
    club.slug AS organization_slug,
    cp.id AS counterpart_id,
    {$name} AS counterpart_name,
    cp.code AS counterpart_code,
    CASE WHEN {$isPrivate} THEN NULL ELSE cp.avatar END AS counterpart_avatar,
    {$isPrivate} AS counterpart_is_private,
    br.note,
    br.created_at,
    br.expires_at,
    (br.replied_at IS NOT NULL{$theirChat}) AS replied,
    {$isLibrarian} AS is_for_librarian,
    (
        SELECT json_agg(json_build_object(
            'item_id', item.id,
            'puzzle_id', p.id,
            'puzzle_name', p.name,
            'pieces_count', p.pieces_count,
            'manufacturer_name', m.name,
            'image', CASE WHEN p.hide_image_until IS NOT NULL AND p.hide_image_until > :now::timestamp THEN NULL ELSE p.image END,
            'librarians_read', item.librarians_read,
            'status', item.status{$clubsColumns}
        ) ORDER BY p.name, item.id)
        FROM borrow_request_item item
        JOIN puzzle p ON p.id = item.puzzle_id
        LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
{$clubsJoin}        WHERE item.request_id = br.id{$theirs}
    ) AS items
FROM borrow_request br
LEFT JOIN player cp ON cp.id = {$counterpartColumn}
LEFT JOIN organization club ON club.id = br.organization_id
WHERE (cp.id IS NOT NULL OR br.organization_id IS NOT NULL) AND {$condition}{$notHidden}
ORDER BY br.created_at DESC, br.id DESC
LIMIT {$limit}
SQL;

        /** @var list<array{request_id: string, asker_id: string, owner_id: null|string, organization_id: null|string, organization_name: null|string, organization_slug: null|string, counterpart_id: null|string, counterpart_name: null|string, counterpart_code: null|string, counterpart_avatar: null|string, counterpart_is_private: null|bool, note: null|string, created_at: string, expires_at: string, replied: bool, is_for_librarian: bool, items: null|string}> $rows */
        $rows = $this->database
            ->executeQuery($query, [...$params, 'now' => $this->clock->now()->format('Y-m-d H:i:s')])
            ->fetchAllAssociative();

        $itemsOf = [];

        foreach ($rows as $row) {
            /** @var list<array{item_id: string, puzzle_id: string, puzzle_name: string, pieces_count: int, manufacturer_name: null|string, image: null|string, librarians_read: bool, status: string, answered_at?: null|string, answered_by_viewer?: bool, answered_by_name?: null|string, answered_by_code?: null|string, lend_from?: null|string, is_out?: bool}> $items */
            $items = $row['items'] !== null ? json_decode($row['items'], true, flags: JSON_THROW_ON_ERROR) : [];
            $itemsOf[$row['request_id']] = $items;
        }

        // One statement for every puzzle of the page
        $puzzleIds = array_values(array_unique(array_column(array_merge(...array_values($itemsOf)), 'puzzle_id')));
        $secret = $puzzleIds === [] ? [] : $this->secretPuzzleAccess->hiddenFromPlayerAmong($puzzleIds, $params['viewerId']);

        return array_map(static function (array $row) use ($itemsOf, $secret): BorrowRequestOverview {
            $items = $itemsOf[$row['request_id']];
            // The puzzles stand by name: the hidden ones go last, in the order they were asked for - the place would tell something
            usort($items, static fn (array $a, array $b): int => isset($secret[$a['puzzle_id']]) <=> isset($secret[$b['puzzle_id']])
                ?: (isset($secret[$a['puzzle_id']]) ? $a['item_id'] <=> $b['item_id'] : 0));

            return new BorrowRequestOverview(
                requestId: $row['request_id'],
                askerId: $row['asker_id'],
                ownerId: $row['owner_id'],
                organizationId: $row['organization_id'],
                organizationName: $row['organization_name'],
                organizationSlug: $row['organization_slug'],
                counterpartId: $row['counterpart_id'],
                counterpartName: $row['counterpart_name'],
                counterpartCode: $row['counterpart_code'],
                counterpartAvatar: $row['counterpart_avatar'],
                counterpartIsPrivate: $row['counterpart_is_private'] === true,
                note: $row['note'],
                createdAt: new DateTimeImmutable($row['created_at']),
                expiresAt: new DateTimeImmutable($row['expires_at']),
                replied: $row['replied'],
                items: array_map(static fn (array $item): BorrowRequestItemOverview => new BorrowRequestItemOverview(
                    itemId: $item['item_id'],
                    puzzleId: isset($secret[$item['puzzle_id']]) ? null : $item['puzzle_id'],
                    puzzleName: isset($secret[$item['puzzle_id']]) ? null : $item['puzzle_name'],
                    piecesCount: isset($secret[$item['puzzle_id']]) ? null : $item['pieces_count'],
                    manufacturerName: isset($secret[$item['puzzle_id']]) ? null : $item['manufacturer_name'],
                    image: isset($secret[$item['puzzle_id']]) ? null : $item['image'],
                    status: BorrowRequestItemStatus::from($item['status']),
                    clubsAnswer: ($item['answered_at'] ?? null) !== null ? new ClubsBorrowAnswer(
                        at: new DateTimeImmutable($item['answered_at']),
                        isViewer: $item['answered_by_viewer'] ?? false,
                        playerName: $item['answered_by_name'] ?? null,
                        playerCode: $item['answered_by_code'] ?? null,
                        organizationName: $row['is_for_librarian'] ? $row['organization_name'] : null,
                    ) : null,
                    lendFromCollectionId: isset($secret[$item['puzzle_id']]) ? null : ($item['lend_from'] ?? null),
                    isLentOut: $item['is_out'] ?? false,
                    librariansRead: $item['librarians_read'],
                ), $items),
                isForLibrarian: $row['is_for_librarian'],
            );
        }, $rows);
    }

    /**
     * What the team of an organization reads of its own ask (organization-collections.md O25): who answered and when -
     * nobody is named who is private to the reader or has a block with them, as with "Added by" - and the collection a yes
     * is lent from: the one it was asked from while it still holds the puzzle, else the organization's first that does. And whether
     * the puzzle is out with somebody. A librarian is named nobody but themselves, and lends from what they look after (O30).
     */
    private function clubsColumns(string $viewerId, string $isLibrarian): string
    {
        $viewer = EventCollectionSql::viewer($viewerId);
        $isMasked = $this->clubsAskSql->isAnswererMasked($viewerId, 'answerer');
        $answeredAt = ClubsAskSql::answeredAt('item');
        $lendFrom = ClubsAskSql::lendFrom('item');
        $librarianLendsFrom = ClubsAskSql::lendFrom('item', $viewer);
        $isOut = ClubsAskSql::isOut('item');

        return <<<SQL
,
            'answered_at', CASE WHEN br.organization_id IS NOT NULL THEN {$answeredAt} END,
            'answered_by_viewer', COALESCE(answerer.id = {$viewer}, false),
            'answered_by_name', CASE WHEN NOT {$isMasked} AND (answerer.id = {$viewer} OR NOT {$isLibrarian}) THEN answerer.name END,
            'answered_by_code', CASE WHEN NOT {$isMasked} AND (answerer.id = {$viewer} OR NOT {$isLibrarian}) THEN answerer.code END,
            'lend_from', CASE WHEN {$isLibrarian} THEN {$librarianLendsFrom} ELSE {$lendFrom} END,
            'is_out', {$isOut}
SQL;
    }
}
