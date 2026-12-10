<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Closure;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Security\ApiUser;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The private players who let the current viewer see them - see
 * docs/features/private-profile-allow-list.md.
 *
 * This is the ONLY code that may ever unmask a private player. Read-side queries select
 * {@see self::sqlIsPrivate()} instead of the raw `is_private` column, so "is private" everywhere
 * downstream (results, templates, API) means "hidden from this viewer". Anything that does not go
 * through here keeps hiding - every omission fails towards privacy.
 *
 * Nearly every viewer is on nobody's allow list, and then the fragment is the bare column: the
 * query text and its plan are exactly what they were before the feature existed. The ids ride on
 * the viewer's own profile, which every signed-in web request loads anyway, or share the
 * blocklist's one lookup for an API token (ApiViewerRelations) - the feature costs no query of
 * its own. No signed-in viewer (guests, cron, async consumers,
 * client-credentials API tokens) means nobody is revealed - guest pages are shared-cached and
 * must never depend on anyone's allow list.
 */
final class PrivateProfileAccess implements ResetInterface
{
    private bool $resolved = false;

    /** @var list<string> */
    private array $ids = [];

    public function __construct(
        readonly private Security $security,
        /**
         * A closure, not the service: RetrieveLoggedUserProfile -> GetPlayerProfile -> this class.
         *
         * @var Closure(): RetrieveLoggedUserProfile
         */
        #[AutowireServiceClosure(RetrieveLoggedUserProfile::class)]
        readonly private Closure $retrieveLoggedUserProfile,
        readonly private ApiViewerRelations $apiViewerRelations,
    ) {
    }

    /**
     * @return list<string>
     */
    public function revealedIds(): array
    {
        $this->resolve();

        return $this->ids;
    }

    public function isRevealed(null|string $playerId): bool
    {
        if ($playerId === null) {
            return false;
        }

        return in_array(strtolower($playerId), $this->revealedIds(), true);
    }

    /**
     * True once a request has asked and the viewer turned out to be on somebody's allow list: what
     * was rendered may name a private player, so the response must never be shared.
     */
    public function hasRevealedSomebody(): bool
    {
        return $this->resolved === true && $this->ids !== [];
    }

    /**
     * Boolean SQL expression: is the player behind `$alias` (a `player` table alias) hidden from
     * the current viewer? NULL for a NULL row, exactly like the column, so LEFT JOINs behave as before.
     */
    public function sqlIsPrivate(string $alias): string
    {
        $ids = $this->revealedIds();

        if ($ids === []) {
            return "{$alias}.is_private";
        }

        return "({$alias}.is_private AND {$alias}.id NOT IN ({$this->inlined($ids)}))";
    }

    /**
     * The opposite, for WHERE clauses that drop private players from a personal list (a feed, the
     * viewer's favourites). Global rankings keep the bare `is_private = false` - nobody is ranked
     * differently for different viewers.
     */
    public function sqlIsPublic(string $alias): string
    {
        $ids = $this->revealedIds();

        if ($ids === []) {
            return "{$alias}.is_private = false";
        }

        return "({$alias}.is_private = false OR {$alias}.id IN ({$this->inlined($ids)}))";
    }

    /**
     * Public by the player's OWN setting, whoever is looking - for a row that names the player to somebody who may be
     * on their allow list but is told in a place nobody is revealed in (a push, the "Someone was faster than you" bell
     * row, docs/features/home-feed/phase-3-reactions-share.md): a private player is never named there, whatever their
     * allow list says. A named decision instead of a raw column read (PrivateProfileQueryCoverageTest).
     */
    public static function sqlPublicByOwnSetting(string $alias): string
    {
        return "{$alias}.is_private = false";
    }

    /**
     * May the player `$readerId` (an SQL uuid expression) open the result `$pst` (a `puzzle_solving_time` alias) - the
     * result detail's rule written out for an explicit reader, for a place with no session (a notification's
     * receivers, the bell rows of comments, docs/features/home-feed/phase-4-comments.md): an owner always; otherwise
     * not when the reader blocks its tracker (solo) or a member (pair/team); a solo result while its tracker is public
     * or has the reader on the allow list (no block either way); a pair/team while one member is not private to the
     * reader (a guest, a public member, or one whose allow list has the reader).
     */
    public static function sqlResultOpenTo(string $pst, string $readerId): string
    {
        $allowed = static fn (string $owner): string => <<<SQL
EXISTS (
                SELECT 1 FROM private_profile_viewer ppv
                WHERE ppv.owner_id = {$owner} AND ppv.viewer_id = {$readerId}
                    AND NOT EXISTS (
                        SELECT 1 FROM user_block ub
                        WHERE (ub.blocker_id = {$owner} AND ub.blocked_id = {$readerId})
                            OR (ub.blocker_id = {$readerId} AND ub.blocked_id = {$owner})
                    )
            )
SQL;
        $trackerAllowed = $allowed('rot.id');
        $memberAllowed = $allowed('rom.id');

        return <<<SQL
(
    {$pst}.player_id = {$readerId}
    OR ({$pst}.team IS NOT NULL AND ({$pst}.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', ({$readerId})::text)))
    OR ({$pst}.team IS NULL AND EXISTS (
        SELECT 1 FROM player rot
        WHERE rot.id = {$pst}.player_id
            AND NOT EXISTS (SELECT 1 FROM user_block ub WHERE ub.blocker_id = {$readerId} AND ub.blocked_id = rot.id)
            AND (rot.is_private = false OR {$trackerAllowed})
    ))
    OR ({$pst}.team IS NOT NULL
        AND NOT EXISTS (
            SELECT 1 FROM json_array_elements({$pst}.team -> 'puzzlers') AS rbm(player)
                INNER JOIN user_block ub ON ub.blocked_id = (rbm.player ->> 'player_id')::uuid AND ub.blocker_id = {$readerId}
        )
        AND EXISTS (
            SELECT 1 FROM json_array_elements({$pst}.team -> 'puzzlers') AS rm(player)
                LEFT JOIN player rom ON rom.id = (rm.player ->> 'player_id')::uuid
            WHERE rom.id IS NULL OR rom.is_private = false OR {$memberAllowed}
        )
    )
)
SQL;
    }

    /**
     * The subquery both profile lookups select for the viewer's own row. A block in either
     * direction outranks the allow list, whoever wrote either row and when.
     */
    public static function sqlRevealedIdsOf(string $viewerAlias): string
    {
        return <<<SQL
(
        SELECT json_agg(private_profile_viewer.owner_id)
        FROM private_profile_viewer
        WHERE private_profile_viewer.viewer_id = {$viewerAlias}.id
            AND private_profile_viewer.owner_id <> {$viewerAlias}.id
            AND NOT EXISTS (
                SELECT 1 FROM user_block
                WHERE (user_block.blocker_id = private_profile_viewer.owner_id AND user_block.blocked_id = {$viewerAlias}.id)
                    OR (user_block.blocker_id = {$viewerAlias}.id AND user_block.blocked_id = private_profile_viewer.owner_id)
            )
    )
SQL;
    }

    public function reset(): void
    {
        $this->resolved = false;
        $this->ids = [];
    }

    /**
     * @param list<string> $ids
     */
    private function inlined(array $ids): string
    {
        return implode(', ', array_map(static fn (string $id): string => "'{$id}'::uuid", $ids));
    }

    private function resolve(): void
    {
        if ($this->resolved === true) {
            return;
        }

        $this->resolved = true;

        $user = $this->security->getUser();

        if ($user instanceof ApiUser) {
            $ownerIds = $this->apiViewerRelations->revealedIds();
        } elseif ($user instanceof UserAccount) {
            $profile = ($this->retrieveLoggedUserProfile)()->getProfile();
            $ownerIds = $profile === null ? [] : $profile->revealedPrivatePlayerIds;
        } else {
            return;
        }

        foreach ($ownerIds as $ownerId) {
            // The ids are inlined into SQL by the fragments above, so nothing but a uuid gets through
            if (Uuid::isValid($ownerId) === false) {
                continue;
            }

            $this->ids[] = strtolower($ownerId);
        }
    }
}
