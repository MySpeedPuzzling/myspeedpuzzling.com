<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\BorrowCandidate;
use SpeedPuzzling\Web\Results\OrganizationBorrowCandidate;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;
use SpeedPuzzling\Web\Value\WishedPuzzle;

/**
 * Who the asker may ask to borrow these puzzles from (docs/features/wishlist-availability.md) - the one rule, for the
 * wishlist page, the ask sheet and the AskToBorrowPuzzles handler alike. Takes the asker's id, never a security token.
 *
 * - candidate_owners: the asker's favorites. The one place to widen when anybody with a public collection may be asked.
 * - the puzzle is in a collection of theirs that anybody may see: the system collection while their "Puzzle collection"
 *   list is public, a custom collection while that collection is public - nothing that is not on their pages already;
 *   a collection shared with chosen people counts when the asker is one of them (CollectionAccess's fragments)
 * - a private owner only when they have the asker on their allow list; never with a block between the two, either way
 * - never a secret puzzle
 *
 * The wishlist (forPuzzles()) asks only about puzzles the asker wishes for (WishedPuzzle: the built-in wishlist or a
 * Wishlist collection); on a favorite's own collection page (fromOwners()) seeing the puzzle there is enough.
 */
readonly final class GetBorrowCandidates
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<string> $puzzleIds
     *
     * @return list<BorrowCandidate> per puzzle, owners by name
     */
    public function forPuzzles(string $askerId, array $puzzleIds): array
    {
        return $this->fromFavorites($askerId, $puzzleIds, null);
    }

    /**
     * What these owners could lend the asker of these puzzles, wished for or not: "Ask to borrow" on a favorite's
     * collection page, and what the AskToBorrowPuzzles handler checks again.
     *
     * @param list<string> $ownerIds
     * @param list<string> $puzzleIds
     *
     * @return list<BorrowCandidate>
     */
    public function fromOwners(string $askerId, array $ownerIds, array $puzzleIds): array
    {
        return $this->fromFavorites($askerId, $puzzleIds, $ownerIds);
    }

    /**
     * @param list<string> $puzzleIds
     * @param null|list<string> $ownerIds null = every favorite, for the puzzles the asker wishes for
     *
     * @return list<BorrowCandidate>
     */
    private function fromFavorites(string $askerId, array $puzzleIds, null|array $ownerIds): array
    {
        $ownerIds = $ownerIds === null ? null : array_values(array_filter(array_map(strtolower(...), $ownerIds), static fn (string $id): bool => Uuid::isValid($id)));
        $puzzleIds = array_values(array_unique(array_filter(array_map(strtolower(...), $puzzleIds), static fn (string $id): bool => Uuid::isValid($id))));

        if ($puzzleIds === [] || $ownerIds === [] || Uuid::isValid($askerId) === false) {
            return [];
        }

        // A list of puzzles the owner does not (necessarily) have lends nothing, whoever may see it
        $owned = OwnedCollectionItem::joinedCondition('c');
        $asked = $ownerIds === null ? WishedPuzzle::condition(':askerId', 'ci.puzzle_id') : 'owner.id = ANY(:ownerIds)';
        $sharedMain = CollectionAccess::sqlSharedMainCollection('owner', ':askerId');
        $sharedCustom = CollectionAccess::sqlSharedCustomCollection('c', ':askerId');

        $query = <<<SQL
WITH candidate_owners AS (
    SELECT DISTINCT favorite_id::uuid AS owner_id
    FROM player asker
    CROSS JOIN LATERAL json_array_elements_text(asker.favorite_players::json) AS favorite_id
    WHERE asker.id = :askerId
)
SELECT * FROM (
SELECT DISTINCT
    ci.puzzle_id,
    owner.id AS owner_id,
    owner.name AS owner_name,
    owner.code AS owner_code,
    owner.avatar AS owner_avatar,
    owner.country AS owner_country,
    EXISTS (
        SELECT 1 FROM lent_puzzle lp
        WHERE lp.owner_player_id = owner.id AND lp.puzzle_id = ci.puzzle_id
    ) AS lent_out
FROM candidate_owners
JOIN player owner ON owner.id = candidate_owners.owner_id
JOIN collection_item ci ON ci.player_id = owner.id AND ci.puzzle_id = ANY(:puzzleIds)
LEFT JOIN collection c ON c.id = ci.collection_id
JOIN puzzle p ON p.id = ci.puzzle_id
WHERE owner.id <> :askerId
    AND {$owned}
    AND (
        (ci.collection_id IS NULL AND (owner.puzzle_collection_visibility = 'public' OR {$sharedMain}))
        OR c.visibility = 'public'
        OR (c.id IS NOT NULL AND {$sharedCustom})
    )
    AND (p.hide_until IS NULL OR p.hide_until <= :now::timestamp)
    AND {$asked}
    AND (
        owner.is_private = false
        OR EXISTS (
            SELECT 1 FROM private_profile_viewer ppv
            WHERE ppv.owner_id = owner.id AND ppv.viewer_id = :askerId
        )
    )
    AND NOT EXISTS (
        SELECT 1 FROM user_block ub
        WHERE (ub.blocker_id = owner.id AND ub.blocked_id = :askerId)
            OR (ub.blocker_id = :askerId AND ub.blocked_id = owner.id)
    )
) candidates
ORDER BY candidates.puzzle_id, LOWER(candidates.owner_name) NULLS LAST, candidates.owner_code
SQL;

        /** @var list<array{puzzle_id: string, owner_id: string, owner_name: null|string, owner_code: string, owner_avatar: null|string, owner_country: null|string, lent_out: bool}> $rows */
        $rows = $this->database
            ->executeQuery($query, [
                'askerId' => strtolower($askerId),
                'puzzleIds' => '{' . implode(',', $puzzleIds) . '}',
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
                ...($ownerIds === null ? [] : ['ownerIds' => '{' . implode(',', $ownerIds) . '}']),
            ])
            ->fetchAllAssociative();

        return array_map(static fn (array $row): BorrowCandidate => new BorrowCandidate(
            puzzleId: $row['puzzle_id'],
            ownerId: $row['owner_id'],
            ownerName: $row['owner_name'],
            ownerCode: $row['owner_code'],
            ownerAvatar: $row['owner_avatar'],
            ownerCountry: $row['owner_country'],
            lentOut: $row['lent_out'],
        ), $rows);
    }

    /**
     * The organizations the asker may ask to lend these puzzles (docs/features/collections/organization-collections.md
     * O14): the puzzle is in an organization's collection the asker may see (the organization publicly visible, the
     * collection public or shared with the asker), the asker is not on its team nor looks after that collection, never a secret puzzle. Not limited to
     * favorites or wishes - the club's shelf is there to be borrowed from. Lent out = the club lent it right now. Which
     * team member gets the ask (blocks) is the handler's business: nobody here learns who is on the team.
     *
     * @param list<string> $puzzleIds
     * @return list<OrganizationBorrowCandidate>
     */
    public function fromOrganizations(string $askerId, array $puzzleIds): array
    {
        return $this->ofOrganizations($askerId, $puzzleIds, '');
    }

    /**
     * The same for the asker's own wishlist (O29): only organizations they follow, and only the collections whose team shows
     * them there. It decides what the wishlist names, never what may be asked for.
     *
     * @param list<string> $puzzleIds
     * @return list<OrganizationBorrowCandidate>
     */
    public function fromFollowedOrganizations(string $askerId, array $puzzleIds): array
    {
        return $this->ofOrganizations($askerId, $puzzleIds, <<<SQL
AND c.shown_to_followers
    AND EXISTS (SELECT 1 FROM followed_competition followed WHERE followed.organization_id = o.id AND followed.player_id = :askerId)
SQL);
    }

    /**
     * The collections of each stand in the order of the organization's page (GetOrganization): the wishlist names the first.
     *
     * @param list<string> $puzzleIds
     * @return list<OrganizationBorrowCandidate>
     */
    private function ofOrganizations(string $askerId, array $puzzleIds, string $only): array
    {
        $puzzleIds = array_values(array_unique(array_filter(array_map(strtolower(...), $puzzleIds), static fn (string $id): bool => Uuid::isValid($id))));

        if ($puzzleIds === [] || Uuid::isValid($askerId) === false) {
            return [];
        }

        $sharedCustom = CollectionAccess::sqlSharedCustomCollection('c', ':askerId');
        $onTeam = CollectionAccess::sqlOnTeam('o.id', ':askerId');
        $public = IsOrganizationPubliclyVisible::SQL_CONDITION;

        /** @var list<array{puzzle_id: string, organization_id: string, organization_name: string, collection_ids: string, librarians_read: string, lent_out: bool}> $rows */
        $rows = $this->database->executeQuery(
            <<<SQL
SELECT
    ci.puzzle_id,
    o.id AS organization_id,
    o.name AS organization_name,
    json_agg(c.id ORDER BY LOWER(c.name), c.id) AS collection_ids,
    COALESCE(json_agg(c.id) FILTER (WHERE c.librarians_answer_requests), '[]') AS librarians_read,
    EXISTS (SELECT 1 FROM lent_puzzle lp WHERE lp.organization_id = o.id AND lp.puzzle_id = ci.puzzle_id) AS lent_out
FROM collection_item ci
JOIN collection c ON c.id = ci.collection_id
JOIN organization o ON o.id = c.organization_id
JOIN puzzle p ON p.id = ci.puzzle_id
WHERE ci.puzzle_id = ANY(:puzzleIds)
    AND {$public}
    AND NOT {$onTeam}
    AND NOT EXISTS (SELECT 1 FROM collection_librarian WHERE collection_librarian.collection_id = c.id AND collection_librarian.player_id = :askerId)
    AND (c.visibility = 'public' OR {$sharedCustom})
    AND (p.hide_until IS NULL OR p.hide_until <= :now::timestamp)
    {$only}
GROUP BY ci.puzzle_id, o.id
ORDER BY ci.puzzle_id, LOWER(o.name), o.id
SQL,
            [
                'askerId' => strtolower($askerId),
                'puzzleIds' => '{' . implode(',', $puzzleIds) . '}',
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ],
        )->fetchAllAssociative();

        return array_map(static function (array $row): OrganizationBorrowCandidate {
            /** @var non-empty-list<string> $collectionIds */
            $collectionIds = json_decode($row['collection_ids'], true, flags: JSON_THROW_ON_ERROR);
            /** @var list<string> $librariansRead */
            $librariansRead = json_decode($row['librarians_read'], true, flags: JSON_THROW_ON_ERROR);

            return new OrganizationBorrowCandidate(
                puzzleId: $row['puzzle_id'],
                organizationId: $row['organization_id'],
                organizationName: $row['organization_name'],
                lentOut: $row['lent_out'],
                collectionIds: array_values(array_unique($collectionIds)),
                librariansRead: array_values(array_unique($librariansRead)),
            );
        }, $rows);
    }
}
