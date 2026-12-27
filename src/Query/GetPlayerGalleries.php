<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\GalleryOverview;
use SpeedPuzzling\Web\Results\SharedGalleryOverview;
use SpeedPuzzling\Web\Services\Gallery\GalleryAccess;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultPhotosVisibility;
use SpeedPuzzling\Web\Value\GallerySource;
use SpeedPuzzling\Web\Value\GalleryVisibility;

/**
 * A player's albums (docs/features/galleries.md §5.1), one statement each:
 * - ownedBy(): for their owner only (`my_galleries`, the "Add to gallery" modal) - no other player, no photo shown to
 *   anybody else, so no block or masking rule applies;
 * - onProfile(): the albums on a profile for this viewer (the profile's row, `player_galleries`): "On my profile" ones
 *   and the "Chosen people" ones naming the viewer, never while the owner is masked for them or a block stands between
 *   the two (either way), never hidden by moderators;
 * - sharedWith(): "Shared with you" in `my_galleries` - the "Chosen people" albums naming the viewer, under the same
 *   gate.
 * Their covers and counts are what the gallery page shows this viewer (GetSharedResultPhotos' guest listing: the
 * album's own finishes, not needing verification, shown in the owner's gallery, nobody of it hidden from the viewer).
 * The photo wall is GetGallery::photoWallOf()'s.
 */
readonly final class GetPlayerGalleries
{
    public function __construct(
        private Connection $database,
        private GalleryAccess $galleryAccess,
        private ResultPhotosVisibility $resultPhotosVisibility,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The albums on a profile for this request's viewer, newest first: its owner sees every "On my profile" and "Chosen
     * people" album of theirs (their own view: what a guest with the link would be shown of each); anybody else the
     * "On my profile" ones and the "Chosen people" ones that name them - only those showing them a photo. A page that
     * lists one for who the viewer is (chosen, the allow list) notes it (GalleryAccess::noteSharedGalleryShown()).
     *
     * @return list<SharedGalleryOverview>
     */
    public function onProfile(string $ownerId): array
    {
        if (Uuid::isValid($ownerId) === false) {
            return [];
        }

        $viewerId = $this->galleryAccess->viewerId();
        $ownersView = $viewerId !== null && $viewerId === strtolower($ownerId);
        $album = GallerySource::Album->value;
        $profile = GalleryVisibility::Profile->value;
        $chosen = GalleryVisibility::Chosen->value;

        $where = $ownersView
            ? "g.visibility IN ('{$profile}', '{$chosen}')"
            : "(g.visibility = '{$profile}' OR (g.visibility = '{$chosen}' AND " . self::sqlChosen('g', ':viewerId') . '))'
                . "\n    AND NOT {$this->privateProfileAccess->sqlIsPrivate('owner')}"
                . "\n    AND NOT " . self::sqlBlockedEitherWay('g.owner_id', ':viewerId')
                . "\n    AND facts.photos > 0";
        $parameters = $ownersView ? ['ownerId' => strtolower($ownerId)] : ['ownerId' => strtolower($ownerId), 'viewerId' => $viewerId];

        $galleries = $this->overviews(<<<SQL
FROM gallery g
JOIN player owner ON owner.id = g.owner_id
CROSS JOIN LATERAL ({$this->sqlFacts($ownersView)}) facts
WHERE g.owner_id = :ownerId
    AND g.source = '{$album}'
    AND g.hidden_by_moderators_at IS NULL
    AND {$where}
ORDER BY g.created_at DESC, g.id DESC
SQL, $parameters, $ownersView);

        $this->noteShownFor($galleries, $ownersView);

        return $galleries;
    }

    /**
     * "Shared with you" (`my_galleries`): the "Chosen people" albums naming this player that they may open right now
     * (§3.2), the newest choice first
     *
     * @return list<SharedGalleryOverview>
     */
    public function sharedWith(string $viewerId): array
    {
        if (Uuid::isValid($viewerId) === false || $this->galleryAccess->viewerId() !== strtolower($viewerId)) {
            return [];
        }

        $album = GallerySource::Album->value;
        $chosen = GalleryVisibility::Chosen->value;
        $blocked = self::sqlBlockedEitherWay('g.owner_id', ':viewerId');

        $galleries = $this->overviews(<<<SQL
FROM gallery_viewer chosen_viewer
JOIN gallery g ON g.id = chosen_viewer.gallery_id
JOIN player owner ON owner.id = g.owner_id
CROSS JOIN LATERAL ({$this->sqlFacts(false)}) facts
WHERE chosen_viewer.viewer_id = :viewerId
    AND g.owner_id <> :viewerId
    AND g.source = '{$album}'
    AND g.visibility = '{$chosen}'
    AND g.hidden_by_moderators_at IS NULL
    AND NOT {$this->privateProfileAccess->sqlIsPrivate('owner')}
    AND NOT {$blocked}
ORDER BY chosen_viewer.added_at DESC, g.id DESC
SQL, ['viewerId' => strtolower($viewerId)], false);

        $this->noteShownFor($galleries, false);

        return $galleries;
    }

    /**
     * Newest change first
     *
     * @param bool $ownerIsPrivate the signed-in owner's own setting (their profile) - whether a link works for them
     * @param list<string> $askedResultIds results the "Add to gallery" modal adds: how many of them each album holds
     * @return list<GalleryOverview>
     */
    public function ownedBy(string $ownerId, bool $ownerIsPrivate, array $askedResultIds = []): array
    {
        if (Uuid::isValid($ownerId) === false) {
            return [];
        }

        $asked = array_values(array_filter(array_map(strtolower(...), $askedResultIds), Uuid::isValid(...)));
        $album = GallerySource::Album->value;
        // D3 on read: a result the owner was edited out of shows no photo of theirs, not even as the cover
        $ownersOwn = ResultPhotosVisibility::sqlEditableBy('pst', ':ownerId');
        $sharedWith = self::sqlSharedWith();

        $query = <<<SQL
SELECT
    g.id,
    g.title,
    g.visibility,
    g.link_shared_while_private,
    g.hidden_by_moderators_at IS NOT NULL AS hidden_by_moderators,
    g.link_stopped_at IS NOT NULL AS link_stopped,
    (SELECT COUNT(*) FROM gallery_item gi WHERE gi.gallery_id = g.id) AS items,
    {$sharedWith} AS shared_with,
    (
        SELECT pst.finished_puzzle_photo
        FROM gallery_item gi
        JOIN puzzle_solving_time pst ON pst.id = gi.puzzle_solving_time_id
        WHERE gi.gallery_id = g.id
            AND pst.finished_puzzle_photo IS NOT NULL
            AND {$ownersOwn}
        ORDER BY (gi.puzzle_solving_time_id = g.cover_solving_time_id) IS TRUE DESC, gi.sort, gi.added_at
        LIMIT 1
    ) AS cover_path,
    (
        SELECT COUNT(*) FROM gallery_item gi
        WHERE gi.gallery_id = g.id AND gi.puzzle_solving_time_id = ANY(CAST(:asked AS UUID[]))
    ) AS contains_asked
FROM gallery g
WHERE g.owner_id = :ownerId
    AND g.source = '{$album}'
ORDER BY g.updated_at DESC, g.id DESC
SQL;

        /**
         * @var list<array{
         *     id: string,
         *     title: null|string,
         *     visibility: string,
         *     link_shared_while_private: bool,
         *     hidden_by_moderators: bool,
         *     link_stopped: bool,
         *     items: int|string,
         *     shared_with: null|int,
         *     cover_path: null|string,
         *     contains_asked: int|string,
         * }> $rows
         */
        $rows = $this->database->fetchAllAssociative($query, [
            'ownerId' => strtolower($ownerId),
            'asked' => '{' . implode(',', $asked) . '}',
        ]);

        return array_map(static function (array $row) use ($ownerIsPrivate): GalleryOverview {
            $visibility = GalleryVisibility::from($row['visibility']);

            return new GalleryOverview(
                galleryId: $row['id'],
                title: (string) $row['title'],
                visibility: $visibility,
                linkSharedWhilePrivate: $row['link_shared_while_private'],
                ownerIsPrivate: $ownerIsPrivate,
                hiddenByModerators: $row['hidden_by_moderators'],
                linkStopped: $row['link_stopped'] && $visibility === GalleryVisibility::OnlyMe,
                items: (int) $row['items'],
                coverPath: $row['cover_path'],
                sharedWith: $row['shared_with'],
                containsAsked: (int) $row['contains_asked'],
            );
        }, $rows);
    }

    /**
     * @param array<string, null|string> $parameters
     * @return list<SharedGalleryOverview>
     */
    private function overviews(string $from, array $parameters, bool $ownersView): array
    {
        $sharedWith = $ownersView ? self::sqlSharedWith() : 'CAST(NULL AS BIGINT)';

        $query = <<<SQL
SELECT
    g.id,
    g.title,
    g.visibility,
    g.share_token,
    owner.id AS owner_id,
    owner.name AS owner_name,
    owner.code AS owner_code,
    owner.avatar AS owner_avatar,
    facts.photos,
    facts.cover_path,
    {$sharedWith} AS shared_with
{$from}
SQL;

        /**
         * @var list<array{
         *     id: string,
         *     title: null|string,
         *     visibility: string,
         *     share_token: string,
         *     owner_id: string,
         *     owner_name: null|string,
         *     owner_code: string,
         *     owner_avatar: null|string,
         *     photos: int|string,
         *     cover_path: null|string,
         *     shared_with: null|int,
         * }> $rows
         */
        $rows = $this->database->fetchAllAssociative($query, [
            ...$parameters,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);

        return array_map(static fn (array $row): SharedGalleryOverview => new SharedGalleryOverview(
            galleryId: $row['id'],
            title: (string) $row['title'],
            visibility: GalleryVisibility::from($row['visibility']),
            shareToken: $row['share_token'],
            ownerId: $row['owner_id'],
            ownerName: $row['owner_name'],
            ownerCode: strtoupper($row['owner_code']),
            ownerAvatar: $row['owner_avatar'],
            coverPath: $row['cover_path'],
            photos: (int) $row['photos'],
            sharedWith: $row['shared_with'],
        ), $rows);
    }

    /**
     * How many people album `g` is shown to, as its owner reads it ("Shared with 3", the number of `gallery_sharing`) - null
     * unless it is "Only people I choose". For the owner's own lists only: nobody else is told that there are others.
     */
    private static function sqlSharedWith(): string
    {
        $chosen = GalleryVisibility::Chosen->value;

        return "CASE WHEN g.visibility = '{$chosen}' THEN (SELECT COUNT(*) FROM gallery_viewer WHERE gallery_viewer.gallery_id = g.id) END";
    }

    /**
     * How many photos of album `g` the viewer is shown and its cover - the conditions of GetSharedResultPhotos' gallery
     * listing (AlbumItemsSource + listedPhotos()): the owner's own finishes with a photo (D3), not needing verification,
     * with a tracker, shown in the owner's gallery - for the viewer (every other member masked for them, nobody hidden
     * from them), or for everybody in the owner's own view. The cover is the picked finish's, else the first one's.
     */
    private function sqlFacts(bool $ownersView): string
    {
        $owner = 'g.owner_id';
        $editable = ResultPhotosVisibility::sqlEditableBy('pst', $owner);
        $shown = $ownersView
            ? ResultPhotosVisibility::sqlShownInOwnersGalleryToEveryone('pst', 'puzzle', $owner)
            : $this->resultPhotosVisibility->sqlShownInOwnersGallery('pst', 'puzzle', $owner);
        $notHidden = $ownersView ? '' : $this->hiddenPlayers->sqlExclude('pst.player_id') . $this->hiddenPlayers->sqlExcludeTeam('pst.team');

        return <<<SQL
SELECT
        COALESCE(SUM(1 + (SELECT COUNT(*) FROM result_photo rp WHERE rp.puzzle_solving_time_id = pst.id)), 0) AS photos,
        (ARRAY_AGG(pst.finished_puzzle_photo ORDER BY (pst.id = g.cover_solving_time_id) IS TRUE DESC, gi.sort, pst.id))[1] AS cover_path
    FROM gallery_item gi
    JOIN puzzle_solving_time pst ON pst.id = gi.puzzle_solving_time_id
    JOIN puzzle ON puzzle.id = pst.puzzle_id
    WHERE gi.gallery_id = g.id
        AND pst.finished_puzzle_photo IS NOT NULL
        AND {$editable}
        AND pst.suspicious = false
        AND pst.player_id IS NOT NULL
        AND {$shown}
        {$notHidden}
SQL;
    }

    /**
     * Boolean SQL: the owner chose `$viewer` (a uuid parameter, NULL for a guest) for album `$galleryAlias`
     */
    private static function sqlChosen(string $galleryAlias, string $viewer): string
    {
        return "EXISTS (SELECT 1 FROM gallery_viewer WHERE gallery_viewer.gallery_id = {$galleryAlias}.id AND gallery_viewer.viewer_id = CAST({$viewer} AS UUID))";
    }

    /**
     * Boolean SQL: a block stands between the owner and the viewer, either way, whoever wrote it (an admin's too) -
     * GetGallery's rule; false for a guest
     */
    private static function sqlBlockedEitherWay(string $ownerColumn, string $viewer): string
    {
        return "EXISTS (SELECT 1 FROM user_block WHERE (user_block.blocker_id = {$ownerColumn} AND user_block.blocked_id = CAST({$viewer} AS UUID)) OR (user_block.blocker_id = CAST({$viewer} AS UUID) AND user_block.blocked_id = {$ownerColumn}))";
    }

    /**
     * @param list<SharedGalleryOverview> $galleries
     */
    private function noteShownFor(array $galleries, bool $ownersView): void
    {
        foreach ($galleries as $gallery) {
            // Shown because of who the viewer is: chosen, or on a private owner's allow list (a public owner's profile
            // album is everybody's) - never through a shared cache
            if ($ownersView === false && ($gallery->visibility === GalleryVisibility::Chosen || $this->privateProfileAccess->isRevealed($gallery->ownerId))) {
                $this->galleryAccess->noteSharedGalleryShown();
            }
        }
    }
}
