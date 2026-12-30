<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Generator;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Value\AiExport;
use SpeedPuzzling\Web\Value\ChangeRequestArtists;
use SpeedPuzzling\Web\Value\PredictorKind;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\ProposedPicturePlace;
use SpeedPuzzling\Web\Value\PuzzleProposalChanges;
use SpeedPuzzling\Web\Value\PuzzleProposalField;
use SpeedPuzzling\Web\Value\ShownPredictionModel;

/**
 * The records of the AI exports (docs/features/internal-api.md "AI exports"), already shaped for NDJSON: camelCase
 * keys, ids as UUID strings, timestamps ISO-8601 UTC (`…Z` - the database keeps UTC without a zone).
 *
 * Read in keyset chunks of CHUNK_SIZE rows, so a whole export never sits in memory (pdo_pgsql buffers every result
 * set whole). One "now" for every chunk of a run, so a secret puzzle is either in or out for the whole export.
 *
 * What never leaves through here (D3 of the ai repository, .claude/rules/queries.md): e-mails, names (players', guests',
 * the free-text lending names, the typed buyer / seller names of a sale, puzzle / brand / artist / tag names), free text
 * (comments, notes, listing descriptions, rejection reasons, moderator notes, proposed values of a change request - only
 * the names of its fields), custom field values, photos or storage paths, shipping details; secret puzzles (hide_until /
 * hide_image_until ahead) with every row about them; suspicious and unfinished results in `solves` and `predictions`; guests - only
 * registered players' ids; who reviewed or decided anything. A deleted account's rows are gone or turned into guests by
 * DeletePlayerHandler, so it never appears. Private players and blocklists are not applied (no viewer; Jan's decision,
 * the doc's "Decided by Jan"); unapproved puzzles are included.
 *
 * The one deliberate exception to "no free text": the `searches` export carries the text typed into the site and puzzle
 * search (search_query_log, decision D10 of the ai repository) - typed into a search box, never tied to any player (the
 * log stores no player, session, IP or user agent; docs/features/search-query-log.md).
 *
 * Exports: solves, shelf, wishes, lends, searches; market (listings + completed sales/swaps), catalogue (one record per
 * puzzle), decisions (time verification, change and merge requests as labels), notifications (one per notification), pushes
 * (one per push sent to the apps, with when it was opened), predictions (one per stored side-by-side prediction of a
 * time - every predictor and model version - next to the result's outcome).
 */
readonly final class GetAiExportRows
{
    public const int CHUNK_SIZE = 5000;

    private const string NIL_UUID = '00000000-0000-0000-0000-000000000000';

    private const string ISO_UTC = 'YYYY-MM-DD"T"HH24:MI:SS"Z"';

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    public function rows(AiExport $export, int $chunkSize = self::CHUNK_SIZE): Generator
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $chunkSize = max(1, $chunkSize);

        return match ($export) {
            AiExport::Solves => $this->solves($now, $chunkSize),
            // A player's items come whole in one chunk - a tenth as many players as rows
            AiExport::Shelf => $this->shelf($now, max(1, intdiv($chunkSize, 10))),
            AiExport::Wishes => $this->wishes($now, $chunkSize),
            AiExport::Lends => $this->lends($now, $chunkSize),
            AiExport::Searches => $this->searches($chunkSize),
            AiExport::Market => $this->market($now, $chunkSize),
            AiExport::Catalogue => $this->catalogue($now, $chunkSize),
            AiExport::Decisions => $this->decisions($now, $chunkSize),
            AiExport::Notifications => $this->notifications($chunkSize),
            AiExport::Pushes => $this->pushes($chunkSize),
            AiExport::Predictions => $this->predictions($now, $chunkSize),
        };
    }

    /**
     * One record per registered player of a timed or untimed solve (a relay team's result of one puzzle has no time of
     * its own - IsRelayResult - and reads like an untimed team solve): the tracking player of a solo result, every
     * registered member of a pair/team (guests left out), so (id, playerId) is unique and a group result appears
     * once per member. Suspicious and unfinished (pieces placed) results are left out entirely.
     *
     * @return Generator<int, array<string, mixed>>
     */
    private function solves(string $now, int $chunkSize): Generator
    {
        $iso = self::ISO_UTC;
        $hidden = self::secretPuzzleExcluded('p');
        $countsAsSolve = CountsAsSolve::condition('pst');
        $after = self::NIL_UUID;

        do {
            $rows = $this->database->executeQuery(
                <<<SQL
WITH chunk AS (
    SELECT
        pst.id,
        pst.puzzle_id,
        pst.player_id,
        pst.puzzling_team_id,
        pst.puzzling_type,
        pst.seconds_to_solve,
        pst.first_attempt,
        pst.unboxed,
        COALESCE(pst.finished_at, pst.tracked_at) AS solved_at,
        CASE WHEN pst.finished_at IS NOT NULL THEN pst.finished_at_precision END AS solved_at_precision
    FROM puzzle_solving_time pst
    JOIN puzzle p ON p.id = pst.puzzle_id
    WHERE pst.id > :after
        AND pst.suspicious = false
        AND {$countsAsSolve}
        AND {$hidden}
    ORDER BY pst.id
    LIMIT :limit
)
SELECT
    chunk.id::text AS id,
    chunk.puzzle_id::text AS puzzle_id,
    member.player_id::text AS player_id,
    to_char(chunk.solved_at, '{$iso}') AS solved_at,
    chunk.solved_at_precision,
    chunk.seconds_to_solve,
    chunk.first_attempt,
    chunk.unboxed,
    chunk.puzzling_type
FROM chunk
LEFT JOIN LATERAL (
    SELECT chunk.player_id AS player_id WHERE chunk.puzzling_team_id IS NULL
    UNION ALL
    SELECT ptm.player_id FROM puzzling_team_member ptm WHERE ptm.team_id = chunk.puzzling_team_id
) member ON true
ORDER BY chunk.id, member.player_id
SQL,
                ['after' => $after, 'now' => $now, 'limit' => $chunkSize],
            )->fetchAllAssociative();

            $timesInChunk = [];

            foreach ($rows as $row) {
                /** @var array{id: string, puzzle_id: string, player_id: null|string, solved_at: string, solved_at_precision: null|string, seconds_to_solve: null|int, first_attempt: bool, unboxed: bool, puzzling_type: string} $row */
                $timesInChunk[$row['id']] = true;
                $after = $row['id'];

                // A tracker-less imported result or a guest member: no registered player, no record
                if ($row['player_id'] === null) {
                    continue;
                }

                yield [
                    'id' => $row['id'],
                    'puzzleId' => $row['puzzle_id'],
                    'playerId' => $row['player_id'],
                    'solvedAt' => $row['solved_at'],
                    // null = the moment is known; day / month / year = an imported or typed date known only to
                    // that, standing on its first moment (DatePrecision)
                    'solvedAtPrecision' => $row['solved_at_precision'],
                    'seconds' => $row['seconds_to_solve'],
                    'firstAttempt' => $row['first_attempt'],
                    'unboxed' => $row['unboxed'],
                    'kind' => match ($row['puzzling_type']) {
                        'duo' => 'pair',
                        'team' => 'team',
                        default => 'solo',
                    },
                ];
            }
        } while (count($timesInChunk) === $chunkSize);
    }

    /**
     * What a player owns: one record per player and puzzle, whatever collections of their own puzzles it sits in
     * (OwnedCollectionItem; addedAt = the earliest).
     * Whether they solved it is left to the consumer (the solves export) - one rule for "solved", not two.
     *
     * @return Generator<int, array<string, mixed>>
     */
    private function shelf(string $now, int $playersPerChunk): Generator
    {
        $iso = self::ISO_UTC;
        $owned = OwnedCollectionItem::condition('ci');
        $hidden = self::secretPuzzleExcluded('p');
        $afterPlayer = self::NIL_UUID;

        // Chunked by players (player's primary key), not by (player, puzzle): a row-value keyset over the grouped
        // items would re-read and re-sort every remaining item for each chunk
        do {
            /** @var list<string> $playerIds */
            $playerIds = $this->database->executeQuery(
                'SELECT id::text FROM player WHERE id > :after ORDER BY id LIMIT :limit',
                ['after' => $afterPlayer, 'limit' => $playersPerChunk],
            )->fetchFirstColumn();

            if ($playerIds === []) {
                break;
            }

            $afterPlayer = $playerIds[array_key_last($playerIds)];

            $rows = $this->database->executeQuery(
                <<<SQL
SELECT
    ci.player_id::text AS player_id,
    ci.puzzle_id::text AS puzzle_id,
    to_char(MIN(ci.added_at), '{$iso}') AS added_at
FROM collection_item ci
JOIN puzzle p ON p.id = ci.puzzle_id
WHERE ci.player_id IN (:players)
    AND {$owned}
    AND {$hidden}
GROUP BY ci.player_id, ci.puzzle_id
ORDER BY ci.player_id, ci.puzzle_id
SQL,
                ['players' => $playerIds, 'now' => $now],
                ['players' => ArrayParameterType::STRING],
            )->fetchAllAssociative();

            foreach ($rows as $row) {
                /** @var array{player_id: string, puzzle_id: string, added_at: string} $row */
                yield [
                    'playerId' => $row['player_id'],
                    'puzzleId' => $row['puzzle_id'],
                    'addedAt' => $row['added_at'],
                ];
            }
        } while (count($playerIds) === $playersPerChunk);
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    private function wishes(string $now, int $chunkSize): Generator
    {
        $iso = self::ISO_UTC;
        $hidden = self::secretPuzzleExcluded('p');
        $after = self::NIL_UUID;

        do {
            $rows = $this->database->executeQuery(
                <<<SQL
SELECT
    w.id::text AS id,
    w.player_id::text AS player_id,
    w.puzzle_id::text AS puzzle_id,
    to_char(w.added_at, '{$iso}') AS added_at
FROM wish_list_item w
JOIN puzzle p ON p.id = w.puzzle_id
WHERE w.id > :after
    AND {$hidden}
ORDER BY w.id
LIMIT :limit
SQL,
                ['after' => $after, 'now' => $now, 'limit' => $chunkSize],
            )->fetchAllAssociative();

            foreach ($rows as $row) {
                /** @var array{id: string, player_id: string, puzzle_id: string, added_at: string} $row */
                $after = $row['id'];

                yield [
                    'playerId' => $row['player_id'],
                    'puzzleId' => $row['puzzle_id'],
                    'addedAt' => $row['added_at'],
                ];
            }
        } while (count($rows) === $chunkSize);
    }

    /**
     * Every hand-over of a lent puzzle (lent_puzzle_transfer, kept after the lending ended): a side that is not a
     * registered player (a name typed by hand) is null - the name never leaves; a hand-over with neither side a player,
     * or without a known puzzle, is left out. `type` = initial_lend | pass | return.
     *
     * @return Generator<int, array<string, mixed>>
     */
    private function lends(string $now, int $chunkSize): Generator
    {
        $iso = self::ISO_UTC;
        $hidden = self::secretPuzzleExcluded('p');
        $after = self::NIL_UUID;

        do {
            $rows = $this->database->executeQuery(
                <<<SQL
SELECT
    t.id::text AS id,
    p.id::text AS puzzle_id,
    t.from_player_id::text AS from_player_id,
    t.to_player_id::text AS to_player_id,
    to_char(t.transferred_at, '{$iso}') AS transferred_at,
    t.transfer_type
FROM lent_puzzle_transfer t
LEFT JOIN lent_puzzle lp ON lp.id = t.lent_puzzle_id
JOIN puzzle p ON p.id = COALESCE(t.puzzle_id, lp.puzzle_id)
WHERE t.id > :after
    AND (t.from_player_id IS NOT NULL OR t.to_player_id IS NOT NULL)
    AND {$hidden}
ORDER BY t.id
LIMIT :limit
SQL,
                ['after' => $after, 'now' => $now, 'limit' => $chunkSize],
            )->fetchAllAssociative();

            foreach ($rows as $row) {
                /** @var array{id: string, puzzle_id: string, from_player_id: null|string, to_player_id: null|string, transferred_at: string, transfer_type: string} $row */
                $after = $row['id'];

                yield [
                    'id' => $row['id'],
                    'puzzleId' => $row['puzzle_id'],
                    'fromPlayerId' => $row['from_player_id'],
                    'toPlayerId' => $row['to_player_id'],
                    'at' => $row['transferred_at'],
                    'type' => $row['transfer_type'],
                ];
            }
        } while (count($rows) === $chunkSize);
    }

    /**
     * Every logged search of the last 90 days (search_query_log, pruned daily), oldest first - the uuid7 id is the
     * keyset cursor and stays inside: a record says what was searched, never who or which row.
     *
     * @return Generator<int, array<string, mixed>>
     */
    private function searches(int $chunkSize): Generator
    {
        $iso = self::ISO_UTC;
        $after = self::NIL_UUID;

        do {
            $rows = $this->database->executeQuery(
                <<<SQL
SELECT
    s.id::text AS id,
    to_char(s.searched_at, '{$iso}') AS searched_at,
    s.query,
    s.locale,
    s.surface,
    s.result_count,
    s.signed_in,
    s.platform
FROM search_query_log s
WHERE s.id > :after
ORDER BY s.id
LIMIT :limit
SQL,
                ['after' => $after, 'limit' => $chunkSize],
            )->fetchAllAssociative();

            foreach ($rows as $row) {
                /** @var array{id: string, searched_at: string, query: string, locale: string, surface: string, result_count: null|int, signed_in: bool, platform: string} $row */
                $after = $row['id'];

                yield [
                    'at' => $row['searched_at'],
                    'query' => $row['query'],
                    'locale' => $row['locale'],
                    'surface' => $row['surface'],
                    'resultCount' => $row['result_count'],
                    'signedIn' => $row['signed_in'],
                    'platform' => $row['platform'],
                ];
            }
        } while (count($rows) === $chunkSize);
    }

    /**
     * The marketplace: `kind` = `listing` (sell_swap_list_item - what is offered now; a listing is deleted when it is
     * sold or withdrawn, so there is no history of listings) or `sale` (sold_swapped_item - a completed sale/swap, its
     * own id, no link back to the listing it was; since 2026-12-12 it keeps the listing's `listedAt` and `condition`, and
     * its `price` is the listing's price at the moment of the sale - there is no separate final price). Every record
     * carries every key, null where it does not apply.
     * A side that is not a registered player (a typed name, an anonymised account) is null - the name never leaves; a
     * sale with neither side a player is left out. `buyerId` of a listing = the player it is reserved for (only while
     * that player exists). `currency` = the seller's ISO currency setting now (not when listed or sold), null for a
     * custom text currency. Never the listing's comment, photos or the seller's shipping settings.
     * `puzzleIds` = every puzzle of a whole box in one offer (`puzzleId` its first one): the price is for all of them. Null for
     * one puzzle. Never the box's name; a box with a secret puzzle is left out altogether.
     *
     * @return Generator<int, array<string, mixed>>
     */
    private function market(string $now, int $chunkSize): Generator
    {
        $iso = self::ISO_UTC;
        $hidden = self::secretPuzzleExcluded('p');
        $secretInBox = self::secretPuzzle('in_box');
        $currency = self::sellerCurrency('seller');
        $after = self::NIL_UUID;

        do {
            $rows = $this->database->executeQuery(
                <<<SQL
SELECT
    l.id::text AS id,
    l.puzzle_id::text AS puzzle_id,
    l.player_id::text AS seller_id,
    reserved_for.id::text AS buyer_id,
    l.listing_type,
    l.price,
    {$currency} AS currency,
    l.condition,
    to_char(l.added_at, '{$iso}') AS listed_at,
    l.reserved,
    l.published_on_marketplace,
    CASE WHEN l.box_name IS NOT NULL THEN (
        SELECT json_agg(inside.puzzle_id ORDER BY inside.position) FROM sell_swap_list_item_box_puzzle inside WHERE inside.listing_id = l.id
    ) END AS other_puzzle_ids
FROM sell_swap_list_item l
JOIN puzzle p ON p.id = l.puzzle_id
JOIN player seller ON seller.id = l.player_id
LEFT JOIN player reserved_for ON reserved_for.id = l.reserved_for_player_id
WHERE l.id > :after
    AND {$hidden}
    AND NOT EXISTS (
        SELECT 1 FROM sell_swap_list_item_box_puzzle other_puzzle JOIN puzzle in_box ON in_box.id = other_puzzle.puzzle_id
        WHERE other_puzzle.listing_id = l.id AND {$secretInBox}
    )
ORDER BY l.id
LIMIT :limit
SQL,
                ['after' => $after, 'now' => $now, 'limit' => $chunkSize],
            )->fetchAllAssociative();

            foreach ($rows as $row) {
                /** @var array{id: string, puzzle_id: string, seller_id: string, buyer_id: null|string, listing_type: string, price: null|float|string, currency: null|string, condition: string, listed_at: string, reserved: bool, published_on_marketplace: bool, other_puzzle_ids: null|string} $row */
                $after = $row['id'];

                yield [
                    'kind' => 'listing',
                    'id' => $row['id'],
                    'puzzleId' => $row['puzzle_id'],
                    'puzzleIds' => self::puzzleIdsOfBox($row['puzzle_id'], $row['other_puzzle_ids']),
                    'sellerId' => $row['seller_id'],
                    'buyerId' => $row['buyer_id'],
                    'listingType' => $row['listing_type'],
                    'price' => $row['price'] !== null ? (float) $row['price'] : null,
                    'currency' => $row['currency'],
                    'condition' => $row['condition'],
                    'listedAt' => $row['listed_at'],
                    'completedAt' => null,
                    'status' => match (true) {
                        $row['reserved'] => 'reserved',
                        $row['published_on_marketplace'] => 'published',
                        default => 'unpublished',
                    },
                ];
            }
        } while (count($rows) === $chunkSize);

        $after = self::NIL_UUID;

        do {
            $rows = $this->database->executeQuery(
                <<<SQL
SELECT
    s.id::text AS id,
    s.puzzle_id::text AS puzzle_id,
    s.seller_id::text AS seller_id,
    s.buyer_player_id::text AS buyer_id,
    s.listing_type,
    s.price,
    {$currency} AS currency,
    s.condition,
    to_char(s.listed_at, '{$iso}') AS listed_at,
    to_char(s.sold_at, '{$iso}') AS completed_at,
    CASE WHEN s.box_name IS NOT NULL THEN (
        SELECT json_agg(inside.puzzle_id ORDER BY inside.position) FROM sold_swapped_item_box_puzzle inside WHERE inside.sale_id = s.id
    ) END AS other_puzzle_ids
FROM sold_swapped_item s
JOIN puzzle p ON p.id = s.puzzle_id
LEFT JOIN player seller ON seller.id = s.seller_id
WHERE s.id > :after
    AND (s.seller_id IS NOT NULL OR s.buyer_player_id IS NOT NULL)
    AND {$hidden}
    AND NOT EXISTS (
        SELECT 1 FROM sold_swapped_item_box_puzzle other_puzzle JOIN puzzle in_box ON in_box.id = other_puzzle.puzzle_id
        WHERE other_puzzle.sale_id = s.id AND {$secretInBox}
    )
ORDER BY s.id
LIMIT :limit
SQL,
                ['after' => $after, 'now' => $now, 'limit' => $chunkSize],
            )->fetchAllAssociative();

            foreach ($rows as $row) {
                /** @var array{id: string, puzzle_id: string, seller_id: null|string, buyer_id: null|string, listing_type: string, price: null|float|string, currency: null|string, condition: null|string, listed_at: null|string, completed_at: string, other_puzzle_ids: null|string} $row */
                $after = $row['id'];

                yield [
                    'kind' => 'sale',
                    'id' => $row['id'],
                    'puzzleId' => $row['puzzle_id'],
                    'puzzleIds' => self::puzzleIdsOfBox($row['puzzle_id'], $row['other_puzzle_ids']),
                    'sellerId' => $row['seller_id'],
                    'buyerId' => $row['buyer_id'],
                    'listingType' => $row['listing_type'],
                    'price' => $row['price'] !== null ? (float) $row['price'] : null,
                    'currency' => $row['currency'],
                    // Copied from the listing when it was sold (AI-92); null on sales recorded before 2026-12-12
                    'condition' => $row['condition'],
                    'listedAt' => $row['listed_at'],
                    'completedAt' => $row['completed_at'],
                    'status' => 'completed',
                ];
            }
        } while (count($rows) === $chunkSize);
    }

    /**
     * One record per puzzle (secret ones left out, unapproved included): pieces, brand, approval, when added, whether it
     * has an EAN, its competition tags (`tag_puzzle` - a tag of an event that is not public is left out like everywhere,
     * GetTags), its artists in order, and the stored difficulty (puzzle_difficulty, null = not computed). Never a name, a code, a
     * picture or who added it. The chunk of puzzles is picked first (primary key), the tags and artists are read for
     * that chunk only.
     *
     * @return Generator<int, array<string, mixed>>
     */
    private function catalogue(string $now, int $chunkSize): Generator
    {
        $iso = self::ISO_UTC;
        $hidden = self::secretPuzzleExcluded('p');
        $mayBeNamed = GetTags::sqlMayBeNamed('t');
        $after = self::NIL_UUID;

        do {
            $rows = $this->database->executeQuery(
                <<<SQL
WITH chunk AS (
    SELECT p.id, p.pieces_count, p.manufacturer_id, p.approved, p.added_at, p.ean
    FROM puzzle p
    WHERE p.id > :after
        AND {$hidden}
    ORDER BY p.id
    LIMIT :limit
)
SELECT
    chunk.id::text AS id,
    chunk.pieces_count,
    chunk.manufacturer_id::text AS brand_id,
    chunk.approved,
    to_char(chunk.added_at, '{$iso}') AS added_at,
    (chunk.ean IS NOT NULL AND chunk.ean <> '') AS has_ean,
    (
        SELECT COALESCE(json_agg(tp.tag_id::text ORDER BY tp.tag_id), '[]')
        FROM tag_puzzle tp
        JOIN tag t ON t.id = tp.tag_id
        WHERE tp.puzzle_id = chunk.id AND {$mayBeNamed}
    ) AS tag_ids,
    (
        SELECT COALESCE(json_agg(pa.artist_id::text ORDER BY pa.position, pa.artist_id), '[]')
        FROM puzzle_artist pa
        WHERE pa.puzzle_id = chunk.id
    ) AS artist_ids,
    pd.difficulty_score,
    pd.difficulty_tier,
    pd.confidence AS difficulty_confidence
FROM chunk
LEFT JOIN puzzle_difficulty pd ON pd.puzzle_id = chunk.id
ORDER BY chunk.id
SQL,
                ['after' => $after, 'now' => $now, 'limit' => $chunkSize],
            )->fetchAllAssociative();

            foreach ($rows as $row) {
                /** @var array{id: string, pieces_count: int, brand_id: null|string, approved: bool, added_at: null|string, has_ean: bool, tag_ids: string, artist_ids: string, difficulty_score: null|float|string, difficulty_tier: null|int, difficulty_confidence: null|string} $row */
                $after = $row['id'];

                yield [
                    'id' => $row['id'],
                    'piecesCount' => $row['pieces_count'],
                    'brandId' => $row['brand_id'],
                    'approved' => $row['approved'],
                    'addedAt' => $row['added_at'],
                    'hasEan' => $row['has_ean'],
                    'tagIds' => self::stringList($row['tag_ids']),
                    'artistIds' => self::stringList($row['artist_ids']),
                    'difficultyScore' => $row['difficulty_score'] !== null ? (float) $row['difficulty_score'] : null,
                    'difficultyTier' => $row['difficulty_tier'],
                    'difficultyConfidence' => $row['difficulty_confidence'],
                ];
            }
        } while (count($rows) === $chunkSize);
    }

    /**
     * Moderation decisions as labels, `kind` = `time_verification` (every entry of suspicious_time_decision - a verdict
     * on a result, or on a puzzle for the puzzle-level kinds: `subjectId` = the result, null for those), then
     * `change_request`, then `merge_request` (decided ones only - pending requests are no decision yet). Every record
     * carries every key, null where it does not apply. Never who decided, a note, a rejection reason or a proposed value:
     * a change request's `fields` are the names of the fields it really changed (PuzzleProposalChanges). A decision
     * touching a secret puzzle (its puzzle, a merge's source, survivor or any reported puzzle) is left out; the decision
     * log has no foreign keys, so a puzzle merged away since is checked by NOT EXISTS, not joined.
     *
     * @return Generator<int, array<string, mixed>>
     */
    private function decisions(string $now, int $chunkSize): Generator
    {
        yield from $this->timeVerifications($now, $chunkSize);
        yield from $this->changeRequestDecisions($now, $chunkSize);
        yield from $this->mergeRequestDecisions($now, $chunkSize);
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    private function timeVerifications(string $now, int $chunkSize): Generator
    {
        $iso = self::ISO_UTC;
        $secret = self::secretPuzzle('sp');
        $after = self::NIL_UUID;

        do {
            $rows = $this->database->executeQuery(
                <<<SQL
SELECT
    d.id::text AS id,
    d.time_id::text AS time_id,
    d.puzzle_id::text AS puzzle_id,
    to_char(c.detected_at, '{$iso}') AS created_at,
    to_char(d.decided_at, '{$iso}') AS decided_at,
    d.decision,
    c.origin
FROM suspicious_time_decision d
LEFT JOIN suspicious_time_case c ON c.id = d.case_id
WHERE d.id > :after
    AND NOT EXISTS (SELECT 1 FROM puzzle sp WHERE sp.id = d.puzzle_id AND {$secret})
ORDER BY d.id
LIMIT :limit
SQL,
                ['after' => $after, 'now' => $now, 'limit' => $chunkSize],
            )->fetchAllAssociative();

            foreach ($rows as $row) {
                /** @var array{id: string, time_id: null|string, puzzle_id: string, created_at: null|string, decided_at: string, decision: string, origin: null|string} $row */
                $after = $row['id'];

                yield [
                    'kind' => 'time_verification',
                    'id' => $row['id'],
                    'subjectId' => $row['time_id'],
                    'puzzleId' => $row['puzzle_id'],
                    'puzzleIds' => null,
                    // When the case was raised (null = the decision has no case)
                    'createdAt' => $row['created_at'],
                    'decidedAt' => $row['decided_at'],
                    'outcome' => $row['decision'],
                    'fields' => null,
                    // detector | manual | moderator - how the case was raised
                    'source' => $row['origin'],
                ];
            }
        } while (count($rows) === $chunkSize);
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    private function changeRequestDecisions(string $now, int $chunkSize): Generator
    {
        $iso = self::ISO_UTC;
        $hidden = self::secretPuzzleExcluded('p');
        $after = self::NIL_UUID;

        do {
            // The proposed / original values are read only to tell which fields changed - none of them is yielded
            $rows = $this->database->executeQuery(
                <<<SQL
SELECT
    pcr.id::text AS id,
    pcr.puzzle_id::text AS puzzle_id,
    to_char(pcr.submitted_at, '{$iso}') AS created_at,
    to_char(pcr.reviewed_at, '{$iso}') AS decided_at,
    pcr.status,
    pcr.source,
    pcr.proposed_name,
    pcr.original_name,
    pcr.proposed_manufacturer_id::text AS proposed_manufacturer_id,
    pcr.original_manufacturer_id::text AS original_manufacturer_id,
    pcr.proposed_pieces_count,
    pcr.original_pieces_count,
    pcr.proposed_ean,
    pcr.original_ean,
    pcr.proposed_identification_number,
    pcr.original_identification_number,
    pcr.proposed_image,
    pcr.proposed_image_place,
    pcr.wrong_box_picture IS NOT NULL AS says_box_picture_wrong,
    pcr.proposed_alternative_names,
    pcr.original_alternative_names,
    pcr.proposed_name_language,
    pcr.original_name_language,
    pcr.proposed_ean_absent,
    pcr.original_ean_absent,
    pcr.proposed_artists,
    pcr.original_artists
FROM puzzle_change_request pcr
JOIN puzzle p ON p.id = pcr.puzzle_id
WHERE pcr.id > :after
    AND pcr.status <> 'pending'
    AND {$hidden}
ORDER BY pcr.id
LIMIT :limit
SQL,
                ['after' => $after, 'now' => $now, 'limit' => $chunkSize],
            )->fetchAllAssociative();

            foreach ($rows as $row) {
                /** @var array{id: string, puzzle_id: string, created_at: string, decided_at: null|string, status: string, source: null|string, proposed_name: null|string, original_name: string, proposed_manufacturer_id: null|string, original_manufacturer_id: null|string, proposed_pieces_count: null|int, original_pieces_count: int, proposed_ean: null|string, original_ean: null|string, proposed_identification_number: null|string, original_identification_number: null|string, proposed_image: null|string, proposed_image_place: null|string, says_box_picture_wrong: bool, proposed_alternative_names: null|string, original_alternative_names: null|string, proposed_name_language: null|string, original_name_language: null|string, proposed_ean_absent: null|bool, original_ean_absent: bool, proposed_artists: null|string, original_artists: null|string} $row */
                $after = $row['id'];

                $changes = new PuzzleProposalChanges(
                    proposedName: $row['proposed_name'],
                    originalName: $row['original_name'],
                    proposedManufacturerId: $row['proposed_manufacturer_id'],
                    originalManufacturerId: $row['original_manufacturer_id'],
                    proposedPiecesCount: $row['proposed_pieces_count'],
                    originalPiecesCount: $row['original_pieces_count'],
                    proposedEan: $row['proposed_ean'],
                    originalEan: $row['original_ean'],
                    proposedIdentificationNumber: $row['proposed_identification_number'],
                    originalIdentificationNumber: $row['original_identification_number'],
                    proposedImage: $row['proposed_image'],
                    proposedImagePlace: ProposedPicturePlace::fromStored($row['proposed_image_place']),
                    saysBoxPictureWrong: $row['says_box_picture_wrong'],
                    proposedAlternativeNames: $row['proposed_alternative_names'] !== null ? PuzzleNames::fromJson($row['proposed_alternative_names']) : null,
                    originalAlternativeNames: $row['original_alternative_names'] !== null ? PuzzleNames::fromJson($row['original_alternative_names']) : null,
                    proposedNameLanguage: $row['proposed_name_language'],
                    originalNameLanguage: $row['original_name_language'],
                    proposedEanAbsent: $row['proposed_ean_absent'],
                    originalEanAbsent: $row['original_ean_absent'],
                    proposedArtists: ChangeRequestArtists::fromJson($row['proposed_artists']),
                    originalArtists: ChangeRequestArtists::fromJson($row['original_artists']),
                );

                yield [
                    'kind' => 'change_request',
                    'id' => $row['id'],
                    'subjectId' => $row['id'],
                    'puzzleId' => $row['puzzle_id'],
                    'puzzleIds' => null,
                    'createdAt' => $row['created_at'],
                    'decidedAt' => $row['decided_at'],
                    // approved | rejected | outdated
                    'outcome' => $row['status'],
                    'fields' => array_map(
                        static fn (PuzzleProposalField $field): string => $field->value,
                        $changes->changedFields(),
                    ),
                    // player | internal_api | image_pipeline - who filed it (null = filed before it was recorded)
                    'source' => $row['source'],
                ];
            }
        } while (count($rows) === $chunkSize);
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    private function mergeRequestDecisions(string $now, int $chunkSize): Generator
    {
        $iso = self::ISO_UTC;
        $secret = self::secretPuzzle('sp');
        $after = self::NIL_UUID;

        do {
            $rows = $this->database->executeQuery(
                <<<SQL
SELECT
    pmr.id::text AS id,
    COALESCE(pmr.survivor_puzzle_id, pmr.source_puzzle_id)::text AS puzzle_id,
    pmr.reported_duplicate_puzzle_ids::text AS puzzle_ids,
    to_char(pmr.submitted_at, '{$iso}') AS created_at,
    to_char(COALESCE(pmr.reverted_at, pmr.reviewed_at), '{$iso}') AS decided_at,
    pmr.status
FROM puzzle_merge_request pmr
WHERE pmr.id > :after
    AND pmr.status <> 'pending'
    AND NOT EXISTS (
        SELECT 1 FROM puzzle sp
        WHERE (
            sp.id = pmr.source_puzzle_id
            OR sp.id = pmr.survivor_puzzle_id
            OR sp.id::text IN (SELECT jsonb_array_elements_text(pmr.reported_duplicate_puzzle_ids::jsonb))
        )
            AND {$secret}
    )
ORDER BY pmr.id
LIMIT :limit
SQL,
                ['after' => $after, 'now' => $now, 'limit' => $chunkSize],
            )->fetchAllAssociative();

            foreach ($rows as $row) {
                /** @var array{id: string, puzzle_id: null|string, puzzle_ids: string, created_at: string, decided_at: null|string, status: string} $row */
                $after = $row['id'];

                yield [
                    'kind' => 'merge_request',
                    'id' => $row['id'],
                    'subjectId' => $row['id'],
                    // The survivor of an approved merge, else the puzzle it was reported from (null = deleted since)
                    'puzzleId' => $row['puzzle_id'],
                    // Every puzzle reported as one (the source included) - many are merged away since
                    'puzzleIds' => self::stringList($row['puzzle_ids']),
                    'createdAt' => $row['created_at'],
                    // A reverted merge: when it was reverted
                    'decidedAt' => $row['decided_at'],
                    // approved | rejected | outdated | reverted
                    'outcome' => $row['status'],
                    'fields' => null,
                    'source' => null,
                ];
            }
        } while (count($rows) === $chunkSize);
    }

    /**
     * One record per notification (the plain table by primary key - no joins, no target or actor). History is
     * partial: read SubscribedPlayerAddedTime notifications older than 90 days are pruned daily
     * (myspeedpuzzling:prune-read-notifications).
     *
     * @return Generator<int, array<string, mixed>>
     */
    private function notifications(int $chunkSize): Generator
    {
        $iso = self::ISO_UTC;
        $after = self::NIL_UUID;

        do {
            $rows = $this->database->executeQuery(
                <<<SQL
SELECT
    n.id::text AS id,
    n.player_id::text AS player_id,
    n.type,
    to_char(n.notified_at, '{$iso}') AS created_at,
    to_char(n.read_at, '{$iso}') AS read_at
FROM notification n
WHERE n.id > :after
ORDER BY n.id
LIMIT :limit
SQL,
                ['after' => $after, 'limit' => $chunkSize],
            )->fetchAllAssociative();

            foreach ($rows as $row) {
                /** @var array{id: string, player_id: string, type: string, created_at: string, read_at: null|string} $row */
                $after = $row['id'];

                yield [
                    'id' => $row['id'],
                    'playerId' => $row['player_id'],
                    'type' => $row['type'],
                    'createdAt' => $row['created_at'],
                    'readAt' => $row['read_at'],
                ];
            }
        } while (count($rows) === $chunkSize);
    }

    /**
     * One record per push sent to the apps (sent_push, by primary key, no joins): its category, the notification type and
     * the bell row it came from (`notificationId` joins the `notifications` export; null for a chat message - no type
     * either - and for a followed player's time), how many phones it went to, when it was sent and when the player first
     * opened its page from the push (null = not opened, or opened from an app build or a session that lost the marker).
     * A push dropped by the burst limit or by the settings was never sent and has no record; one that APNs / FCM
     * refused later still has one. History starts when the table did (2026-12).
     *
     * @return Generator<int, array<string, mixed>>
     */
    private function pushes(int $chunkSize): Generator
    {
        $iso = self::ISO_UTC;
        $after = self::NIL_UUID;

        do {
            $rows = $this->database->executeQuery(
                <<<SQL
SELECT
    s.id::text AS id,
    s.player_id::text AS player_id,
    s.category,
    s.notification_type,
    s.notification_id::text AS notification_id,
    s.devices,
    to_char(s.sent_at, '{$iso}') AS sent_at,
    to_char(s.opened_at, '{$iso}') AS opened_at
FROM sent_push s
WHERE s.id > :after
ORDER BY s.id
LIMIT :limit
SQL,
                ['after' => $after, 'limit' => $chunkSize],
            )->fetchAllAssociative();

            foreach ($rows as $row) {
                /** @var array{id: string, player_id: string, category: string, notification_type: null|string, notification_id: null|string, devices: int|string, sent_at: string, opened_at: null|string} $row */
                $after = $row['id'];

                yield [
                    'id' => $row['id'],
                    'playerId' => $row['player_id'],
                    'category' => $row['category'],
                    'notificationType' => $row['notification_type'],
                    'notificationId' => $row['notification_id'],
                    'devices' => (int) $row['devices'],
                    'sentAt' => $row['sent_at'],
                    'openedAt' => $row['opened_at'],
                ];
            }
        } while (count($rows) === $chunkSize);
    }

    /**
     * One record per solving_time_prediction row (docs/features/puzzle-intelligence/prediction-history.md "Side by side")
     * - every predictor and model version, live and reconstructed, solo rows and the pair/team ones (`group`,
     * `group_baseline`, `group_shown`) - next to its result's outcome. The result's rules are the `solves` export's:
     * suspicious and unfinished results and secret puzzles are left out with every prediction of them.
     *
     * `shown` = these are the numbers the result page showed (or its matching "not predictable"): a `group_shown` row always
 * (GetGroupShownPrediction reads it as stored until the daily sweep removes a stale one); a solo row when it is the
     * predictor and version of the time's frozen shown prediction (puzzle_solving_time.prediction_model_version - a
     * candidate version = the `candidate` predictor, else `statistical`) AND says the same (predictable, centre). A
     * prior-only prediction is stored on the side row but shown as "not predictable", and a reconstructed side row can be
     * recomputed after the shown columns froze - both are `shown: false`. Shown predictions older than the side rows
     * (model versions 1-2) have no row, so they are not in this export.
     *
     * `playerId` = the tracking player of a solo result; null on a pair/team result (its line-up is in `solves`, by
     * `timeId`). The row's `fingerprint` (what a group_shown row was made for) stays inside.
     *
     * @return Generator<int, array<string, mixed>>
     */
    private function predictions(string $now, int $chunkSize): Generator
    {
        $iso = self::ISO_UTC;
        $hidden = self::secretPuzzleExcluded('p');
        $countsAsSolve = CountsAsSolve::condition('pst');
        $candidateShown = ShownPredictionModel::candidateShownSql('pst');
        $candidate = PredictorKind::Candidate->value;
        $statistical = PredictorKind::Statistical->value;
        $groupShown = PredictorKind::GroupShown->value;
        $after = self::NIL_UUID;

        do {
            $rows = $this->database->executeQuery(
                <<<SQL
SELECT
    stp.id::text AS id,
    stp.time_id::text AS time_id,
    pst.puzzle_id::text AS puzzle_id,
    CASE WHEN pst.puzzling_team_id IS NULL THEN pst.player_id::text END AS player_id,
    pst.puzzling_type,
    stp.predictor,
    stp.model_version,
    stp.source,
    stp.predictable,
    stp.method,
    CASE
        WHEN stp.predictor = '{$groupShown}' THEN true
        WHEN pst.prediction_model_version IS NULL THEN false
        ELSE stp.predictor = CASE WHEN {$candidateShown} THEN '{$candidate}' ELSE '{$statistical}' END
            AND stp.model_version = pst.prediction_model_version
            AND stp.predictable IS NOT DISTINCT FROM pst.predictable
            AND stp.predicted_seconds IS NOT DISTINCT FROM pst.predicted_seconds
    END AS shown,
    stp.rough,
    stp.basis,
    stp.results_together,
    stp.predicted_seconds,
    stp.range50_low,
    stp.range50_high,
    stp.range80_low,
    stp.range80_high,
    stp.difficulty_used,
    stp.difficulty_source,
    stp.k_indices,
    stp.pace_source,
    stp.prior_log,
    stp.window_bucket,
    stp.image_model,
    stp.image_model_version,
    stp.image_kind,
    to_char(stp.computed_at, '{$iso}') AS computed_at,
    pst.seconds_to_solve,
    to_char(COALESCE(pst.finished_at, pst.tracked_at), '{$iso}') AS solved_at,
    pst.first_attempt,
    pst.unboxed
FROM solving_time_prediction stp
JOIN puzzle_solving_time pst ON pst.id = stp.time_id
JOIN puzzle p ON p.id = pst.puzzle_id
WHERE stp.id > :after
    AND pst.suspicious = false
    AND {$countsAsSolve}
    AND {$hidden}
ORDER BY stp.id
LIMIT :limit
SQL,
                ['after' => $after, 'now' => $now, 'limit' => $chunkSize],
            )->fetchAllAssociative();

            foreach ($rows as $row) {
                /** @var array{id: string, time_id: string, puzzle_id: string, player_id: null|string, puzzling_type: string, predictor: string, model_version: int, source: string, predictable: bool, method: null|string, shown: bool, rough: null|bool, basis: null|string, results_together: null|int, predicted_seconds: null|int, range50_low: null|int, range50_high: null|int, range80_low: null|int, range80_high: null|int, difficulty_used: null|float|string, difficulty_source: null|string, k_indices: null|int, pace_source: null|string, prior_log: null|float|string, window_bucket: null|string, image_model: null|string, image_model_version: null|string, image_kind: null|string, computed_at: string, seconds_to_solve: null|int, solved_at: string, first_attempt: bool, unboxed: bool} $row */
                $after = $row['id'];

                yield [
                    'id' => $row['id'],
                    'timeId' => $row['time_id'],
                    'puzzleId' => $row['puzzle_id'],
                    'playerId' => $row['player_id'],
                    'kind' => match ($row['puzzling_type']) {
                        'duo' => 'pair',
                        'team' => 'team',
                        default => 'solo',
                    },
                    // PredictorKind: statistical | image | blend | candidate | group | group_baseline | group_shown
                    'predictor' => $row['predictor'],
                    'modelVersion' => $row['model_version'],
                    // live (predicted when the time was added) | reconstructed (as of the solve, later)
                    'source' => $row['source'],
                    'predictable' => $row['predictable'],
                    // personal (a repeat) | statistical (a first try); null when not predictable
                    'method' => $row['method'],
                    'shown' => $row['shown'],
                    // group_shown only: shown rough (no "likely" window); what it rested on (together | members |
                    // own_time) and the line-up's results counted
                    'rough' => $row['rough'],
                    'basis' => $row['basis'],
                    'resultsTogether' => $row['results_together'],
                    'predictedSeconds' => $row['predicted_seconds'],
                    'range50Low' => $row['range50_low'],
                    'range50High' => $row['range50_high'],
                    'range80Low' => $row['range80_low'],
                    'range80High' => $row['range80_high'],
                    // First tries: the difficulty (index scale) used, what it rested on (solves | shrunk | image), the
                    // puzzle's index count then (0 = the prior alone) and the prior (log) it was shrunk toward
                    'difficultyUsed' => $row['difficulty_used'] !== null ? (float) $row['difficulty_used'] : null,
                    'difficultySource' => $row['difficulty_source'],
                    'kIndices' => $row['k_indices'],
                    // PaceSource: own | interpolated | scaled_500 | pooled | pooled_few | pooled_own
                    'paceSource' => $row['pace_source'],
                    'priorLog' => $row['prior_log'] !== null ? (float) $row['prior_log'] : null,
                    // The calibration bucket of the windows (WindowBucket::key())
                    'windowBucket' => $row['window_bucket'],
                    // image / blend rows: the picture estimate's model, its version and what the picture shows
                    'imageModel' => $row['image_model'],
                    'imageModelVersion' => $row['image_model_version'],
                    'imageKind' => $row['image_kind'],
                    // When the row was written (a reconstruction: later than the solve, from the data before it)
                    'computedAt' => $row['computed_at'],
                    'actualSeconds' => $row['seconds_to_solve'],
                    'solvedAt' => $row['solved_at'],
                    'firstAttempt' => $row['first_attempt'],
                    'unboxed' => $row['unboxed'],
                ];
            }
        } while (count($rows) === $chunkSize);
    }

    /**
     * @return null|list<string>
     */
    private static function puzzleIdsOfBox(string $first, null|string $others): null|array
    {
        if ($others === null) {
            return null;
        }

        /** @var list<string> $others */
        $others = json_decode($others, true, flags: JSON_THROW_ON_ERROR);

        return [$first, ...$others];
    }

    /**
     * The seller's ISO currency setting (SellSwapListSettings::$currency) - 'custom' or anything else that is not a
     * three-letter code is null: a custom currency is the seller's own text.
     */
    private static function sellerCurrency(string $playerAlias): string
    {
        return "CASE WHEN {$playerAlias}.sell_swap_list_settings->>'currency' ~ '^[A-Z]{3}$' THEN {$playerAlias}.sell_swap_list_settings->>'currency' END";
    }

    /**
     * @return list<string>
     */
    private static function stringList(string $json): array
    {
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        if (!is_array($decoded)) {
            return [];
        }

        return array_values(array_filter($decoded, is_string(...)));
    }

    /**
     * The opposite of secretPuzzleExcluded(): a reveal date ahead for the puzzle or its picture.
     */
    private static function secretPuzzle(string $alias): string
    {
        return "(({$alias}.hide_until IS NOT NULL AND {$alias}.hide_until > :now) OR ({$alias}.hide_image_until IS NOT NULL AND {$alias}.hide_image_until > :now))";
    }

    /**
     * Secret puzzles (a reveal date ahead for the puzzle or its picture) never leave: no training row for them.
     */
    private static function secretPuzzleExcluded(string $alias): string
    {
        return "({$alias}.hide_until IS NULL OR {$alias}.hide_until <= :now) AND ({$alias}.hide_image_until IS NULL OR {$alias}.hide_image_until <= :now)";
    }
}
