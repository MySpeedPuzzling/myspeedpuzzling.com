<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Results\LoansTogether;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\UserPuzzleStatuses;
use SpeedPuzzling\Web\Services\LoanNames;
use SpeedPuzzling\Web\Value\CollectionLook;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\ItemContents;
use SpeedPuzzling\Web\Value\OfferedPuzzle;
use SpeedPuzzling\Web\Value\OpenCollectionItem;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;
use SpeedPuzzling\Web\Value\PuzzleCardLines;
use Symfony\Contracts\Service\ResetInterface;

final class GetUserPuzzleStatuses implements ResetInterface
{
    /** @var array<string, UserPuzzleStatuses> */
    private array $cache = [];

    /** @var array<string, UserPuzzleStatuses> */
    private array $cacheForOthers = [];

    public function __construct(
        private readonly Connection $database,
        private readonly ClockInterface $clock,
        private readonly LoanNames $loanNames,
    ) {
    }

    public function reset(): void
    {
        $this->cache = $this->cacheForOthers = [];
    }

    /**
     * The player's own, told to themselves: their loans name everybody. For a page of theirs that others open: ofOwnerFor()
     */
    public function byPlayerId(null|string $playerId): UserPuzzleStatuses
    {
        if ($playerId === null) {
            return UserPuzzleStatuses::empty();
        }

        return $this->cache[$playerId] ??= $this->read($playerId);
    }

    /**
     * The owner's, on a page this viewer looks at (null = a guest). Their loans name people to others only while the viewer may open
     * the owner's lending list, and then only whom that list names to them (LoanNames)
     */
    public function ofOwnerFor(PlayerProfile $owner, null|string $viewerId): UserPuzzleStatuses
    {
        if ($owner->playerId === $viewerId) {
            return $this->byPlayerId($owner->playerId);
        }

        return $this->cacheForOthers[$owner->playerId] ??= $this->read($owner->playerId, forOthers: true, namesPeople: $owner->showsLendBorrowListTo($viewerId));
    }

    private function read(string $playerId, bool $forOthers = false, bool $namesPeople = true): UserPuzzleStatuses
    {
        // Fetch all statuses in one query using UNION ALL
        // Includes holder/owner names for lent/borrowed and listing type for sell/swap
        // Team membership is a jsonb containment test so it can use custom_pst_team_puzzlers_gin -
        // an EXISTS over json_array_elements() scanned every team time (~230 ms, Sentry WEB-C1).
        // Solved = a solve of it - an unfinished result is none (CountsAsSolve)
        $countsAsSolve = CountsAsSolve::condition('puzzle_solving_time');
        // For the height the puzzle's card opens at (PuzzleCardLines): a list knows it before the card comes
        $kindOfTime = PuzzleCardLines::sqlKindOfTime('puzzle_solving_time');
        $pictureIsSecret = PuzzleCardLines::sqlPictureIsSecret('puzzle_solving_time.puzzle_id');
        // A puzzle on a list of the player's that does not count as owned is in no collection of their own puzzles (and
        // so never "unsolved"), but puzzleCollections names the list
        $owned = OwnedCollectionItem::joinedCondition('c');
        // ...and one finished on such a list is not on it any more
        $open = OpenCollectionItem::joinedCondition('ci', 'c');
        // What a "Remove from X" of its menus has to ask about, null = nothing (puzzle/_dropdown_removals.html.twig)
        $contents = ItemContents::sql('ci');
        $offeredPuzzles = OfferedPuzzle::pairs();
        // Loans of one box between the same two people come back together (LoansTogether): the boxes of the puzzle, none of a
        // puzzle hidden now (a box tells what it is, GetPuzzleBoxes), and who is on the other side
        $boxesOfLoan = <<<'SQL'
(SELECT string_agg(place.puzzle_box_id::text, ',') FROM puzzle_box_item place INNER JOIN puzzle boxed ON boxed.id = place.puzzle_id WHERE place.puzzle_id = lp.puzzle_id AND place.whole_as_one = false AND (boxed.hide_until IS NULL OR boxed.hide_until <= :now::timestamp) AND (boxed.hide_image_until IS NULL OR boxed.hide_image_until <= :now::timestamp))
SQL;
        $owner = "COALESCE(lp.owner_player_id::text, 'club ' || lp.organization_id::text, 'name ' || NULLIF(LOWER(BTRIM(lp.owner_name)), ''))";
        $holder = "COALESCE(lp.current_holder_player_id::text, 'name ' || NULLIF(LOWER(BTRIM(lp.current_holder_name)), ''))";
        $ownerName = "COALESCE(NULLIF(BTRIM(owner.name), ''), '#' || UPPER(owner.code), lp.owner_name, lending_club.name, '')";
        $holderName = "COALESCE(NULLIF(BTRIM(holder.name), ''), '#' || UPPER(holder.code), lp.current_holder_name, '')";
        $onlyNamedOwner = $onlyNamedHolder = '';

        if ($forOthers) {
            $club = LoanNames::SQL_CLUB;
            $ownerName = $namesPeople ? "COALESCE(NULLIF(BTRIM(owner.name), ''), '#' || UPPER(owner.code), {$club}, '')" : "''";
            $holderName = $namesPeople ? "COALESCE(NULLIF(BTRIM(holder.name), ''), '#' || UPPER(holder.code), '')" : "''";
            $onlyNamedOwner = $this->loanNames->sqlOnlyNamed('owner');
            $onlyNamedHolder = $this->loanNames->sqlOnlyNamed('holder');
        }

        $query = <<<SQL
SELECT puzzle_id, NULL::text as lent_puzzle_id, NULL::text as collection_id, NULL::text as collection_name, NULL::text as sell_swap_item_id, NULL::text as holder_name, NULL::text as owner_name, NULL::text as listing_type, NULL::boolean as reserved, NULL::text as collection_type, NULL::text as collection_icon, NULL::text as collection_color, NULL::boolean as of_organization, NULL::text as contents, {$kindOfTime} as kind_of_time, {$pictureIsSecret} as picture_is_secret, NULL::text as loan_with, NULL::text as loan_boxes, 'solved' as status FROM puzzle_solving_time WHERE (player_id = :playerId OR (team IS NOT NULL AND (team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID))))) AND {$countsAsSolve}
UNION ALL
SELECT puzzle_id, NULL::text as lent_puzzle_id, NULL::text as collection_id, NULL::text as collection_name, NULL::text as sell_swap_item_id, NULL::text as holder_name, NULL::text as owner_name, NULL::text as listing_type, NULL::boolean as reserved, NULL::text as collection_type, NULL::text as collection_icon, NULL::text as collection_color, NULL::boolean as of_organization, NULL::text as contents, NULL::text as kind_of_time, NULL::boolean as picture_is_secret, NULL::text as loan_with, NULL::text as loan_boxes, 'wishlist' as status FROM wish_list_item WHERE player_id = :playerId
UNION ALL
SELECT ci.puzzle_id, NULL::text as lent_puzzle_id, COALESCE(c.id::text, '__system_collection__') as collection_id, c.name as collection_name, NULL::text as sell_swap_item_id, NULL::text as holder_name, NULL::text as owner_name, NULL::text as listing_type, NULL::boolean as reserved, c.type as collection_type, c.icon as collection_icon, c.color as collection_color, c.organization_id IS NOT NULL as of_organization, {$contents} as contents, NULL::text as kind_of_time, NULL::boolean as picture_is_secret, NULL::text as loan_with, NULL::text as loan_boxes, CASE WHEN {$owned} THEN 'collection' ELSE 'list' END as status
FROM collection_item ci
LEFT JOIN collection c ON c.id = ci.collection_id
WHERE ci.player_id = :playerId AND {$open}
UNION ALL
SELECT lp.puzzle_id, lp.id::text as lent_puzzle_id, NULL::text as collection_id, NULL::text as collection_name, NULL::text as sell_swap_item_id, NULL::text as holder_name, {$ownerName} as owner_name, NULL::text as listing_type, NULL::boolean as reserved, NULL::text as collection_type, NULL::text as collection_icon, NULL::text as collection_color, NULL::boolean as of_organization, NULLIF(BTRIM(lp.notes), '') as contents, NULL::text as kind_of_time, NULL::boolean as picture_is_secret, {$owner} as loan_with, {$boxesOfLoan} as loan_boxes, 'borrowed' as status
FROM lent_puzzle lp
LEFT JOIN player owner ON lp.owner_player_id = owner.id{$onlyNamedOwner}
LEFT JOIN organization lending_club ON lending_club.id = lp.organization_id
WHERE lp.current_holder_player_id = :playerId
AND (lp.owner_player_id IS NULL OR lp.owner_player_id != :playerId)
UNION ALL
SELECT lp.puzzle_id, lp.id::text as lent_puzzle_id, NULL::text as collection_id, NULL::text as collection_name, NULL::text as sell_swap_item_id, {$holderName} as holder_name, NULL::text as owner_name, NULL::text as listing_type, NULL::boolean as reserved, NULL::text as collection_type, NULL::text as collection_icon, NULL::text as collection_color, NULL::boolean as of_organization, NULLIF(BTRIM(lp.notes), '') as contents, NULL::text as kind_of_time, NULL::boolean as picture_is_secret, {$holder} as loan_with, {$boxesOfLoan} as loan_boxes, 'lent' as status
FROM lent_puzzle lp
LEFT JOIN player holder ON lp.current_holder_player_id = holder.id{$onlyNamedHolder}
WHERE lp.owner_player_id = :playerId
UNION ALL
SELECT offered.puzzle_id, NULL::text as lent_puzzle_id, NULL::text as collection_id, ssli.box_name::text as collection_name, ssli.id::text as sell_swap_item_id, NULL::text as holder_name, COALESCE(rp.name, '#' || UPPER(rp.code), ssli.reserved_for_name, '') as owner_name, ssli.listing_type, ssli.reserved, NULL::text as collection_type, NULL::text as collection_icon, NULL::text as collection_color, NULL::boolean as of_organization, NULL::text as contents, NULL::text as kind_of_time, NULL::boolean as picture_is_secret, NULL::text as loan_with, NULL::text as loan_boxes, CASE WHEN offered.of_box THEN 'sell_swap_box' ELSE 'sell_swap' END as status FROM sell_swap_list_item ssli JOIN {$offeredPuzzles} offered ON offered.listing_id = ssli.id LEFT JOIN player rp ON ssli.reserved_for_player_id = rp.id WHERE ssli.player_id = :playerId
SQL;

        /** @var array<array{puzzle_id: string, lent_puzzle_id: string|null, collection_id: string|null, collection_name: string|null, sell_swap_item_id: string|null, holder_name: string|null, owner_name: string|null, listing_type: string|null, reserved: bool|null, collection_type: string|null, collection_icon: string|null, collection_color: string|null, of_organization: bool|null, contents: string|null, kind_of_time: string|null, picture_is_secret: bool|null, loan_with: string|null, loan_boxes: string|null, status: string}> $rows */
        $rows = $this->database
            ->executeQuery($query, ['playerId' => $playerId, 'now' => $this->clock->now()->format('Y-m-d H:i:s')])
            ->fetchAllAssociative();

        // Process results into separate arrays
        $solved = [];
        /** @var array<string, array<string, true>> $kindsOfTimes */
        $kindsOfTimes = $secretPictures = [];
        $wishlist = [];
        $collection = [];
        $borrowed = [];
        $lent = [];
        $sellSwap = [];
        $lentPuzzleIds = [];
        /** @var array<string, true> $loansWithNote */
        $loansWithNote = [];
        $borrowedPuzzleIds = [];
        /** @var array<string, array<string, list<string>>> $loansOfBoxes */
        $loansOfBoxes = [];
        /** @var array<string, string> $personOfLoan */
        $personOfLoan = [];
        $sellSwapItemIds = [];
        /** @var array<string, array<string, string>> $puzzleCollections */
        $puzzleCollections = [];
        /** @var array<string, CollectionType> $collectionTypes */
        $collectionTypes = [];
        /** @var array<string, CollectionLook> $collectionLooks */
        $collectionLooks = [];
        /** @var array<string, true> $organizationCollections */
        $organizationCollections = [];
        /** @var array<string, array<string, ItemContents>> $itemContents */
        $itemContents = [];
        /** @var array<string, string> $lentToNames */
        $lentToNames = [];
        /** @var array<string, string> $borrowedFromNames */
        $borrowedFromNames = [];
        /** @var array<string, string> $sellSwapTypes */
        $sellSwapTypes = [];
        /** @var array<string, bool> $sellSwapReserved */
        $sellSwapReserved = [];
        /** @var array<string, string> $sellSwapReservedNames */
        $sellSwapReservedNames = [];
        $boxOffers = $sellSwapBoxes = [];

        foreach ($rows as $row) {
            $puzzleId = $row['puzzle_id'];

            if ($row['lent_puzzle_id'] !== null && $row['loan_with'] !== null && $row['loan_boxes'] !== null) {
                foreach (explode(',', $row['loan_boxes']) as $boxId) {
                    $loansOfBoxes["{$row['status']} {$boxId}"][$row['loan_with']][] = $row['lent_puzzle_id'];
                }

                $personOfLoan[$row['lent_puzzle_id']] = trim(($row['status'] === 'lent' ? $row['holder_name'] : $row['owner_name']) ?? '');
            }

            switch ($row['status']) {
                case 'solved':
                    $solved[$puzzleId] = true;

                    if ($row['kind_of_time'] !== null) {
                        $kindsOfTimes[$puzzleId][$row['kind_of_time']] = true;
                        $secretPictures[$puzzleId] = $row['picture_is_secret'] === true;
                    }
                    break;
                case 'wishlist':
                    $wishlist[$puzzleId] = true;
                    break;
                case 'collection':
                case 'list':
                    if ($row['status'] === 'collection') {
                        $collection[$puzzleId] = true;
                    }
                    // Build puzzleCollections mapping: puzzleId => [collectionId => collectionName]
                    if ($row['collection_id'] !== null) {
                        if (!isset($puzzleCollections[$puzzleId])) {
                            $puzzleCollections[$puzzleId] = [];
                        }
                        // Use collection name or '__system_collection__' marker for system collection
                        $puzzleCollections[$puzzleId][$row['collection_id']] = $row['collection_name'] ?? '__system_collection__';

                        if ($row['contents'] !== null) {
                            $itemContents[$puzzleId][$row['collection_id']] = ItemContents::fromJson($row['contents']);
                        }

                        if ($row['collection_type'] !== null) {
                            $collectionTypes[$row['collection_id']] ??= CollectionType::from($row['collection_type']);
                            $collectionLooks[$row['collection_id']] ??= CollectionLook::fromStored($row['collection_type'], $row['collection_icon'], $row['collection_color']);

                            if ($row['of_organization'] === true) {
                                $organizationCollections[$row['collection_id']] = true;
                            }
                        }
                    }
                    break;
                case 'borrowed':
                    $borrowed[$puzzleId] = true;
                    if ($row['lent_puzzle_id'] !== null) {
                        $borrowedPuzzleIds[$puzzleId] = $row['lent_puzzle_id'];

                        if ($row['contents'] !== null) {
                            $loansWithNote[$row['lent_puzzle_id']] = true;
                        }
                    }
                    if ($row['owner_name'] !== null && $row['owner_name'] !== '') {
                        $borrowedFromNames[$puzzleId] = $row['owner_name'];
                    }
                    break;
                case 'lent':
                    $lent[$puzzleId] = true;
                    if ($row['lent_puzzle_id'] !== null) {
                        $lentPuzzleIds[$puzzleId] = $row['lent_puzzle_id'];

                        if ($row['contents'] !== null) {
                            $loansWithNote[$row['lent_puzzle_id']] = true;
                        }
                    }
                    if ($row['holder_name'] !== null && $row['holder_name'] !== '') {
                        $lentToNames[$puzzleId] = $row['holder_name'];
                    }
                    break;
                case 'sell_swap':
                    $sellSwap[$puzzleId] = true;
                    if ($row['sell_swap_item_id'] !== null) {
                        $sellSwapItemIds[$puzzleId] = $row['sell_swap_item_id'];
                    }
                    if ($row['listing_type'] !== null) {
                        $sellSwapTypes[$puzzleId] = $row['listing_type'];
                    }
                    if ($row['reserved']) {
                        $sellSwapReserved[$puzzleId] = true;
                        if ($row['owner_name'] !== null && $row['owner_name'] !== '') {
                            $sellSwapReservedNames[$puzzleId] = $row['owner_name'];
                        }
                    }
                    break;
                case 'sell_swap_box':
                    $boxOffers[] = $row;
                    break;
            }
        }

        // The offer of the puzzle alone before one of a box it is in, whichever came first
        foreach ($boxOffers as $row) {
            if (isset($sellSwap[$row['puzzle_id']]) || $row['sell_swap_item_id'] === null || $row['listing_type'] === null) {
                continue;
            }

            $sellSwap[$row['puzzle_id']] = true;
            $sellSwapItemIds[$row['puzzle_id']] = $row['sell_swap_item_id'];
            $sellSwapTypes[$row['puzzle_id']] = $row['listing_type'];
            // The box's name stands in the column of the collection's
            $sellSwapBoxes[$row['puzzle_id']] = (string) $row['collection_name'];

            if ($row['reserved'] === true) {
                $sellSwapReserved[$row['puzzle_id']] = true;

                if ($row['owner_name'] !== null && $row['owner_name'] !== '') {
                    $sellSwapReservedNames[$row['puzzle_id']] = $row['owner_name'];
                }
            }
        }

        // Compute unsolved: puzzles in collection or borrowed that are NOT solved
        $unsolved = [];
        foreach (array_keys($collection) as $puzzleId) {
            if (!isset($solved[$puzzleId])) {
                $unsolved[$puzzleId] = true;
            }
        }
        foreach (array_keys($borrowed) as $puzzleId) {
            if (!isset($solved[$puzzleId])) {
                $unsolved[$puzzleId] = true;
            }
        }

        // The database gives them in no fixed order, and every "Remove from …" line follows it: the main collection first,
        // the others by name, then by id
        foreach ($puzzleCollections as &$held) {
            if (count($held) > 1) {
                uksort($held, static fn (string $a, string $b): int => [$a !== Collection::SYSTEM_ID, mb_strtolower($held[$a]), $a] <=> [$b !== Collection::SYSTEM_ID, mb_strtolower($held[$b]), $b]);
            }
        }
        unset($held);

        return new UserPuzzleStatuses(
            solved: array_keys($solved),
            wishlist: array_keys($wishlist),
            unsolved: array_keys($unsolved),
            collection: array_keys($collection),
            borrowed: array_keys($borrowed),
            lent: array_keys($lent),
            sellSwap: array_keys($sellSwap),
            lentPuzzleIds: $lentPuzzleIds,
            borrowedPuzzleIds: $borrowedPuzzleIds,
            loansWithNote: $loansWithNote,
            loansTogether: self::together($loansOfBoxes, $loansWithNote, $personOfLoan),
            puzzleCollections: $puzzleCollections,
            sellSwapItemIds: $sellSwapItemIds,
            lentToNames: $lentToNames,
            borrowedFromNames: $borrowedFromNames,
            sellSwapTypes: $sellSwapTypes,
            sellSwapBoxes: $sellSwapBoxes,
            sellSwapReserved: array_keys($sellSwapReserved),
            sellSwapReservedNames: $sellSwapReservedNames,
            collectionTypes: $collectionTypes,
            organizationCollections: $organizationCollections,
            collectionLooks: $collectionLooks,
            itemContents: $itemContents,
            waitingTimes: $forOthers ? [] : array_map(
                static fn (): bool => true,
                array_filter($kindsOfTimes, static fn (array $kinds): bool => isset($kinds[PuzzleCardLines::SOLO_WAITING]) || isset($kinds[PuzzleCardLines::GROUP_WAITING])),
            ),
            puzzleCardLines: array_combine(array_keys($kindsOfTimes), array_map(PuzzleCardLines::of(...), $kindsOfTimes, $secretPictures)),
        );
    }

    /**
     * Each loan with the most others it can come back with, when its puzzle is in several boxes
     *
     * @param array<string, array<string, list<string>>> $loansOfBoxes the loans of one box, on one side, by the person they are with
     * @param array<string, true> $loansWithNote
     * @param array<string, string> $personOfLoan
     * @return array<string, LoansTogether>
     */
    private static function together(array $loansOfBoxes, array $loansWithNote, array $personOfLoan): array
    {
        $together = [];

        foreach ($loansOfBoxes as $loansOfBox) {
            foreach ($loansOfBox as $loanIds) {
                if (count($loanIds) < 2) {
                    continue;
                }

                // A name typed in two ways: the one with capitals comes first
                $person = min(array_map(static fn (string $loanId): string => $personOfLoan[$loanId] ?? '', $loanIds));
                $loans = new LoansTogether(
                    loanIds: $loanIds,
                    withNote: count(array_intersect_key(array_fill_keys($loanIds, true), $loansWithNote)),
                    person: count($loansOfBox) > 1 && $person !== '' ? $person : null,
                );

                foreach ($loanIds as $loanId) {
                    if ($loans->count() > (($together[$loanId] ?? null)?->count() ?? 0)) {
                        $together[$loanId] = $loans;
                    }
                }
            }
        }

        return $together;
    }
}
