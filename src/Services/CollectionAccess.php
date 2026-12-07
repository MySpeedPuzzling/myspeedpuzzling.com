<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Security\ApiUser;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Who may see a collection - the one rule of "Only people I choose"
 * (docs/features/collections/home-collection/sharing.md).
 *
 * A collection is visible when it is public, to its owner, or - while it is SHARED - to a viewer the owner chose,
 * unless a block stands between the two (either direction, whoever wrote it) or the owner's profile is private and
 * the viewer is not on the profile's allow list (being chosen for a collection never reveals a private profile).
 * A `collection_viewer` row alone never grants anything: rows outlive a switch back to public or private.
 *
 * Controllers and API providers ask {@see self::canView()}. Queries that list collections embed the SQL fragments
 * {@see self::sqlSharedCustomCollection()} / {@see self::sqlSharedMainCollection()} for an explicit viewer id
 * (GetBorrowCandidates runs in a handler without a security token), and the viewer's own set below is built from the
 * same private condition, so there is one rule.
 *
 * Cost: nothing for public / private collections, for the owner, for guests, cron and client-credentials tokens. The
 * viewer's shared-with-me set is one index lookup (`collection_viewer.viewer_id`), run only when a signed-in
 * non-owner meets a shared collection, and memoised for the request (worker mode: {@see self::reset()}).
 */
final class CollectionAccess implements ResetInterface
{
    private bool $viewerResolved = false;

    private null|string $viewerId = null;

    /** @var null|array<string, true> "<owner id>|<collection id or main>" */
    private null|array $shared = null;

    private bool $shownShared = false;

    public function __construct(
        readonly private Security $security,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private Connection $database,
    ) {
    }

    /**
     * The signed-in player (website session or a token carrying a player), lower-case; null for guests, cron,
     * consumers and client-credentials tokens - they see public collections only.
     */
    public function viewerId(): null|string
    {
        if ($this->viewerResolved === true) {
            return $this->viewerId;
        }

        $this->viewerResolved = true;
        $user = $this->security->getUser();

        $playerId = match (true) {
            $user instanceof ApiUser => $user->getPlayer()->id->toString(),
            $user instanceof UserAccount => $this->retrieveLoggedUserProfile->getProfile()?->playerId,
            default => null,
        };

        if ($playerId !== null && Uuid::isValid($playerId)) {
            $this->viewerId = strtolower($playerId);
        }

        return $this->viewerId;
    }

    /**
     * May the current viewer open this collection? `$collectionId` null = the owner's main collection (its visibility
     * is the owner's `puzzle_collection_visibility`). Fails closed: anything but Public needs the owner or a choice.
     */
    public function canView(string $ownerId, null|string $collectionId, CollectionVisibility $visibility): bool
    {
        if ($visibility === CollectionVisibility::Public) {
            return true;
        }

        $viewerId = $this->viewerId();

        if ($viewerId === null) {
            return false;
        }

        if ($viewerId === strtolower($ownerId)) {
            return true;
        }

        if ($visibility !== CollectionVisibility::Shared) {
            return false;
        }

        $visible = isset($this->sharedWithViewer()[self::key($ownerId, $collectionId)]);

        if ($visible) {
            $this->shownShared = true;
        }

        return $visible;
    }

    /**
     * True when this request showed somebody a collection only the chosen may see: the response must never reach a
     * shared cache (SharedCollectionCacheSubscriber).
     */
    public function hasShownSharedCollection(): bool
    {
        return $this->shownShared;
    }

    /**
     * For readers that select shared collections through the SQL fragments themselves (the library list, the
     * "Shared with you" list, API v1) - what they rendered is the chosen viewer's only.
     */
    public function noteSharedCollectionShown(): void
    {
        $this->shownShared = true;
    }

    /**
     * Boolean SQL: the custom collection behind `$collectionAlias` (a `collection` row) is shared with the viewer
     * `$viewerExpr` (a uuid expression or parameter) right now. The caller adds "public OR owner" itself.
     */
    public static function sqlSharedCustomCollection(string $collectionAlias, string $viewerExpr): string
    {
        $ownerLetsIn = self::sqlOwnerLetsViewerIn("{$collectionAlias}.player_id", $viewerExpr);

        return <<<SQL
(
        {$collectionAlias}.visibility = 'shared'
        AND EXISTS (
            SELECT 1 FROM collection_viewer
            WHERE collection_viewer.collection_id = {$collectionAlias}.id
                AND collection_viewer.viewer_id = {$viewerExpr}
        )
        AND {$ownerLetsIn}
    )
SQL;
    }

    /**
     * Boolean SQL: the main collection of the player behind `$ownerAlias` (a `player` row) is shared with the viewer
     * `$viewerExpr` right now.
     */
    public static function sqlSharedMainCollection(string $ownerAlias, string $viewerExpr): string
    {
        $ownerLetsIn = self::sqlOwnerLetsViewerIn("{$ownerAlias}.id", $viewerExpr);

        return <<<SQL
(
        {$ownerAlias}.puzzle_collection_visibility = 'shared'
        AND EXISTS (
            SELECT 1 FROM collection_viewer
            WHERE collection_viewer.owner_id = {$ownerAlias}.id
                AND collection_viewer.collection_id IS NULL
                AND collection_viewer.viewer_id = {$viewerExpr}
        )
        AND {$ownerLetsIn}
    )
SQL;
    }

    /**
     * Boolean SQL for a `collection_viewer` row (alias `$rowAlias`) of the viewer: does it count right now? The
     * collection (or the owner's main collection) is still shared, and the owner lets the viewer in. Used by the
     * viewer's own set and the "Shared with you" list.
     */
    public static function sqlViewerRowCounts(string $rowAlias, string $viewerExpr): string
    {
        $ownerLetsIn = self::sqlOwnerLetsViewerIn("{$rowAlias}.owner_id", $viewerExpr);

        return <<<SQL
(
        (
            ({$rowAlias}.collection_id IS NULL AND EXISTS (
                SELECT 1 FROM player shared_owner
                WHERE shared_owner.id = {$rowAlias}.owner_id AND shared_owner.puzzle_collection_visibility = 'shared'
            ))
            OR EXISTS (
                SELECT 1 FROM collection shared_collection
                WHERE shared_collection.id = {$rowAlias}.collection_id
                    AND shared_collection.player_id = {$rowAlias}.owner_id
                    AND shared_collection.visibility = 'shared'
            )
        )
        AND {$ownerLetsIn}
    )
SQL;
    }

    public function reset(): void
    {
        $this->viewerResolved = false;
        $this->viewerId = null;
        $this->shared = null;
        $this->shownShared = false;
    }

    /**
     * No block either way, and a private profile only with the viewer on its allow list. The raw `is_private` on
     * purpose: what matters is the owner's own setting, not how the owner looks to this viewer.
     */
    private static function sqlOwnerLetsViewerIn(string $ownerIdExpr, string $viewerExpr): string
    {
        return <<<SQL
NOT EXISTS (
            SELECT 1 FROM user_block
            WHERE (user_block.blocker_id = {$ownerIdExpr} AND user_block.blocked_id = {$viewerExpr})
                OR (user_block.blocker_id = {$viewerExpr} AND user_block.blocked_id = {$ownerIdExpr})
        )
        AND NOT EXISTS (
            SELECT 1 FROM player private_owner
            WHERE private_owner.id = {$ownerIdExpr}
                AND private_owner.is_private = true
                AND NOT EXISTS (
                    SELECT 1 FROM private_profile_viewer
                    WHERE private_profile_viewer.owner_id = {$ownerIdExpr}
                        AND private_profile_viewer.viewer_id = {$viewerExpr}
                )
        )
SQL;
    }

    /**
     * @return array<string, true>
     */
    private function sharedWithViewer(): array
    {
        if ($this->shared !== null) {
            return $this->shared;
        }

        $this->shared = [];
        $viewerId = $this->viewerId();

        if ($viewerId === null) {
            return $this->shared;
        }

        $counts = self::sqlViewerRowCounts('cv', ':viewerId');

        /** @var list<array{owner_id: string, collection_id: null|string}> $rows */
        $rows = $this->database
            ->executeQuery(
                <<<SQL
SELECT cv.owner_id, cv.collection_id
FROM collection_viewer cv
WHERE cv.viewer_id = :viewerId
    AND {$counts}
SQL,
                ['viewerId' => $viewerId],
            )
            ->fetchAllAssociative();

        foreach ($rows as $row) {
            $this->shared[self::key($row['owner_id'], $row['collection_id'])] = true;
        }

        return $this->shared;
    }

    private static function key(string $ownerId, null|string $collectionId): string
    {
        return strtolower($ownerId) . '|' . ($collectionId === null ? 'main' : strtolower($collectionId));
    }
}
