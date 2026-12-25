<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\GalleryView;
use SpeedPuzzling\Web\Services\Gallery\GalleryAccess;
use SpeedPuzzling\Web\Value\GallerySource;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use SpeedPuzzling\Web\Value\OnlineToken;

/**
 * One gallery as this request's viewer meets it (docs/features/galleries.md §5.1) - one statement: the gallery, its
 * owner, and for the viewer whether a block stands between the two (either way, whoever wrote it - an admin's block
 * too), whether they are on the owner's allow list and whether the owner chose them. GalleryAccess decides from the row
 * alone, so nothing here says who may see it.
 *
 * The owner's `is_private` is read raw on purpose: it is the gallery's gate (GalleryAccess, with the allow-list flag of
 * this very row), never shown - a page shows the owner only after canView() said yes.
 */
readonly final class GetGallery
{
    public function __construct(
        private Connection $database,
        private GalleryAccess $galleryAccess,
    ) {
    }

    /**
     * By its share token (`/g/`, the gallery page, the card) - null for a token no gallery has
     */
    public function byToken(string $token): null|GalleryView
    {
        if (OnlineToken::looksValid($token) === false) {
            return null;
        }

        return $this->one('g.share_token = :subject', $token, $this->galleryAccess->viewerId());
    }

    /**
     * By its share token, read for nobody: what a guest with the link meets - the card's rule, whoever asks (§5.3)
     */
    public function byTokenForGuests(string $token): null|GalleryView
    {
        if (OnlineToken::looksValid($token) === false) {
            return null;
        }

        return $this->one('g.share_token = :subject', $token, null);
    }

    /**
     * By its id (the owner's routes, a report) - null for an unknown id
     */
    public function byId(string $galleryId): null|GalleryView
    {
        if (Uuid::isValid($galleryId) === false) {
            return null;
        }

        return $this->one('g.id = CAST(:subject AS UUID)', $galleryId, $this->galleryAccess->viewerId());
    }

    /**
     * By its id, read for a given player - a report's or a block's handler decides for its reporter, not for whoever this
     * request's viewer is (GalleryAccess::mayReport()); null for an unknown id
     */
    public function byIdFor(string $galleryId, null|string $viewerId): null|GalleryView
    {
        if (Uuid::isValid($galleryId) === false || ($viewerId !== null && Uuid::isValid($viewerId) === false)) {
            return null;
        }

        return $this->one('g.id = CAST(:subject AS UUID)', $galleryId, $viewerId === null ? null : strtolower($viewerId));
    }

    /**
     * The player's photo wall - null while they never shared it (the first "Share my photos" creates the row)
     */
    public function photoWallOf(string $ownerId): null|GalleryView
    {
        if (Uuid::isValid($ownerId) === false) {
            return null;
        }

        return $this->one(
            "g.owner_id = CAST(:subject AS UUID) AND g.source = '" . GallerySource::PhotoWall->value . "'",
            $ownerId,
            $this->galleryAccess->viewerId(),
        );
    }

    /**
     * The player's links that work only while their profile is public: shared by link, never confirmed as a private
     * player - Edit profile says they stop working when the profile turns private, and that they are Paused once it is
     * (§3.2)
     */
    public function linksWithoutPrivateConfirmationOf(string $ownerId): int
    {
        if (Uuid::isValid($ownerId) === false) {
            return 0;
        }

        $count = $this->database->fetchOne(
            "SELECT COUNT(*) FROM gallery WHERE owner_id = :ownerId AND visibility = '" . GalleryVisibility::Link->value . "' AND link_shared_while_private = false AND hidden_by_moderators_at IS NULL",
            ['ownerId' => $ownerId],
        );
        assert(is_int($count) || is_string($count));

        return (int) $count;
    }

    private function one(string $where, string $subject, null|string $viewerId): null|GalleryView
    {
        $query = <<<SQL
SELECT
    g.id,
    g.source,
    g.visibility,
    g.title,
    g.description,
    g.share_token,
    g.link_stopped_at,
    g.cover_solving_time_id,
    g.link_shared_while_private,
    g.hidden_by_moderators_at IS NOT NULL AS hidden_by_moderators,
    g.updated_at,
    owner.id AS owner_id,
    owner.name AS owner_name,
    owner.code AS owner_code,
    owner.avatar AS owner_avatar,
    owner.country AS owner_country,
    owner.is_private AS owner_is_private,
    owner.locale AS owner_locale,
    EXISTS (
        SELECT 1 FROM user_block
        WHERE (user_block.blocker_id = g.owner_id AND user_block.blocked_id = CAST(:viewerId AS UUID))
            OR (user_block.blocker_id = CAST(:viewerId AS UUID) AND user_block.blocked_id = g.owner_id)
    ) AS blocked_either_way,
    EXISTS (
        SELECT 1 FROM private_profile_viewer
        WHERE private_profile_viewer.owner_id = g.owner_id
            AND private_profile_viewer.viewer_id = CAST(:viewerId AS UUID)
    ) AS viewer_on_allow_list,
    EXISTS (
        SELECT 1 FROM gallery_viewer
        WHERE gallery_viewer.gallery_id = g.id
            AND gallery_viewer.viewer_id = CAST(:viewerId AS UUID)
    ) AS viewer_chosen
FROM gallery g
JOIN player owner ON owner.id = g.owner_id
WHERE {$where}
SQL;

        /**
         * @var false|array{
         *     id: string,
         *     source: string,
         *     visibility: string,
         *     title: null|string,
         *     description: null|string,
         *     share_token: string,
         *     link_stopped_at: null|string,
         *     cover_solving_time_id: null|string,
         *     link_shared_while_private: bool,
         *     hidden_by_moderators: bool,
         *     updated_at: string,
         *     owner_id: string,
         *     owner_name: null|string,
         *     owner_code: string,
         *     owner_avatar: null|string,
         *     owner_country: null|string,
         *     owner_is_private: bool,
         *     owner_locale: null|string,
         *     blocked_either_way: bool,
         *     viewer_on_allow_list: bool,
         *     viewer_chosen: bool,
         * } $row
         */
        $row = $this->database->fetchAssociative($query, [
            'subject' => $subject,
            'viewerId' => $viewerId,
        ]);

        if ($row === false) {
            return null;
        }

        // A private owner's confirmed link shows their name and photo; their country only to who sees their profile
        $seesOwner = $row['owner_is_private'] === false || $row['viewer_on_allow_list'] || $row['owner_id'] === $viewerId;

        return new GalleryView(
            galleryId: $row['id'],
            source: GallerySource::from($row['source']),
            visibility: GalleryVisibility::from($row['visibility']),
            title: $row['title'],
            description: $row['description'],
            shareToken: $row['share_token'],
            linkStoppedAt: $row['link_stopped_at'] === null ? null : new DateTimeImmutable($row['link_stopped_at']),
            coverSolvingTimeId: $row['cover_solving_time_id'],
            linkSharedWhilePrivate: $row['link_shared_while_private'],
            hiddenByModerators: $row['hidden_by_moderators'],
            updatedAt: new DateTimeImmutable($row['updated_at']),
            ownerId: $row['owner_id'],
            ownerName: $row['owner_name'],
            ownerCode: strtoupper($row['owner_code']),
            ownerAvatar: $row['owner_avatar'],
            ownerIsPrivate: $row['owner_is_private'],
            viewerId: $viewerId,
            blockedEitherWay: $row['blocked_either_way'],
            viewerOnAllowList: $row['viewer_on_allow_list'],
            viewerChosen: $row['viewer_chosen'],
            ownerLocale: $row['owner_locale'],
            ownerCountry: $seesOwner ? $row['owner_country'] : null,
        );
    }
}
