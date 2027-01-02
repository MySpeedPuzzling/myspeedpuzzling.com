<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Closure;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Component\PlayerHeader;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\SendEmailVerificationLink;
use SpeedPuzzling\Web\Results\ComparisonLineUp;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\Gallery\GalleryAccess;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\GallerySource;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use SpeedPuzzling\Web\Value\MailboxFullRule;
use SpeedPuzzling\Web\Value\MspRatingTimeline;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * @phpstan-import-type PlayerProfileRow from PlayerProfile
 */
readonly final class GetPlayerProfile
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
        private GetPlayerRatingRanking $getPlayerRatingRanking,
        private GetPlayerTimezone $getPlayerTimezone,
        /**
         * A closure, not the service: GalleryAccess -> RetrieveLoggedUserProfile -> this class
         *
         * @var Closure(): GalleryAccess
         */
        #[AutowireServiceClosure(GalleryAccess::class)]
        private Closure $galleryAccess,
    ) {
    }

    /**
     * A player the viewer has blocked (or was blocked from seeing) does not exist for them: every
     * profile page, sub-page and API resource resolves its subject here, so they all answer the
     * same 404 a deleted player gets - see docs/features/player-blocklist.md.
     *
     * @throws PlayerNotFound
     */
    public function byId(string $playerId): PlayerProfile
    {
        if (Uuid::isValid($playerId) === false || $this->hiddenPlayers->isHidden($playerId)) {
            throw new PlayerNotFound();
        }

        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('player');
        $mspRatingRank = $this->getPlayerRatingRanking->sqlRankOf('header_elo');
        $headerPieces = PlayerHeader::TIER_PIECES_COUNT;
        // The chip's 7-day move (docs/features/msp-rating-history.md): the place on the stored day the ladder compares with
        $moveSince = MspRatingTimeline::moveReferenceDay($this->clock->now(), GetPlayerRatingRanking::MOVE_DAYS);
        $mspRatingRankBefore = $moveSince !== null
            ? $this->getPlayerRatingRanking->sqlPlaceOnStoredDayOf('player.id', (string) $headerPieces, ':mspMoveSince', ':mspMoveNotBefore')
            : 'NULL';
        // The header's "Artist" link (docs/features/artists/README.md "P6") - its template shows it only where the
        // profile is not hidden from the viewer
        $artistPages = GetArtistMaintainers::sqlPagesOf('player.id');
        $hasProfileGalleries = $this->sqlHasProfileGalleries($isPrivate);

        $query = <<<SQL
SELECT
    player.id AS player_id,
    name AS player_name,
    player.user_id,
    user_account.email,
    country,
    city,
    code,
    favorite_players,
    avatar,
    bio,
    facebook,
    instagram,
    twitch,
    stripe_customer_id,
    locale,
    is_admin,
    {$isPrivate} AS is_private,
    player.is_private AS is_private_profile,
    puzzle_collection_visibility,
    player.collection_icon,
    player.collection_color,
    unsolved_puzzles_visibility,
    wish_list_visibility,
    lend_borrow_list_visibility,
    solved_puzzles_visibility,
    sell_swap_list_settings,
    allow_direct_messages,
    allow_stopwatch_invitations,
    email_notifications_enabled,
    email_notification_frequency,
    newsletter_enabled,
    result_emails_enabled,
    partner_finder_emails,
    borrow_request_emails,
    listing_request_emails,
    import_emails,
    feature_request_emails,
    rating_count,
    average_rating,
    streak_opted_out,
    content_digest_frequency,
    experience_system_opted_out,
    ranking_opted_out,
    time_predictions_opted_out,
    fair_use_policy_accepted_at,
    referral_program_joined_at,
    referral_program_suspended,
    moderator_since,
    player.karma,
    player.karma_opted_out,
    -- "here since 2024" on their profile: nobody reads it of a private player
    CASE WHEN player.is_private THEN NULL ELSE player.registered_at END AS registered_at,
    player.achievements_opted_out,
    player.comments_opted_out,
    player.reactions_opted_out,
    (membership.ends_at IS NULL AND membership.billing_period_ends_at IS NOT NULL) AS has_active_stripe_subscription,
    GREATEST(
        COALESCE(membership.ends_at, membership.billing_period_ends_at, '1970-01-01'::timestamp),
        COALESCE(membership.granted_until, '1970-01-01'::timestamp)
    ) AS membership_ends_at,
    player.xp_total,
    player.level,
    player.achievement_points,
    -- The header's chips (docs/features/player-header.md) ride on this row: the MSP Rating place only while the player
    -- is on the ladder, the skill tier and the player's own share for PlayerStanding (members-only, its rules decide who sees it)
    CASE WHEN player.is_private = false AND player.ranking_opted_out = false AND header_elo.id IS NOT NULL
        THEN {$mspRatingRank}
    END AS msp_rating_rank,
    CASE WHEN player.is_private = false AND player.ranking_opted_out = false AND header_elo.id IS NOT NULL
        THEN {$mspRatingRankBefore}
    END AS msp_rating_rank_before,
    header_skill.skill_tier,
    header_skill.skill_percentile,
    {$artistPages} AS artist_pages,
    {$hasProfileGalleries} AS has_profile_galleries,
    -- Private: for GetPlayerTimezone alone, taken out of the row below
    player.timezone
FROM player
LEFT JOIN user_account ON user_account.user_id = player.user_id
LEFT JOIN membership ON membership.player_id = player.id
LEFT JOIN player_elo header_elo ON header_elo.player_id = player.id AND header_elo.pieces_count = {$headerPieces}
LEFT JOIN player_skill header_skill ON header_skill.player_id = player.id AND header_skill.pieces_count = {$headerPieces}
WHERE player.id = :playerId
SQL;

        /**
         * @var false|PlayerProfileRow $row
         */
        $row = $this->database
            ->executeQuery($query, array_filter([
                'playerId' => $playerId,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
                'mspMoveSince' => $moveSince?->format('Y-m-d'),
                'mspMoveNotBefore' => $moveSince !== null ? MspRatingTimeline::moveNotBefore($moveSince, GetPlayerRatingRanking::MOVE_DAYS)->format('Y-m-d') : null,
            ], static fn (null|string $value): bool => $value !== null))
            ->fetchAssociative();

        if (is_array($row) === false) {
            throw new PlayerNotFound();
        }

        // Their clock for the page's counting (docs/features/player-timezone.md) without a statement of its own. Never in the
        // profile itself: this one reaches public pages and the API
        $this->getPlayerTimezone->remember($playerId, $row['timezone'] ?? null, $row['country']);
        unset($row['timezone']);

        return PlayerProfile::fromDatabaseRow($row, $this->clock->now());
    }

    /**
     * The profile's galleries row (docs/features/galleries.md §6.3, 5.1): folded into this statement - the `artistPages`
     * precedent - so a profile without one pays no statement for it. The viewer is inlined (a validated uuid, as
     * PrivateProfileAccess does): the statement's parameters drop nulls.
     */
    private function sqlHasProfileGalleries(string $isPrivate): string
    {
        $viewerId = ($this->galleryAccess)()->viewerId();
        $viewer = $viewerId !== null && Uuid::isValid($viewerId) ? "'{$viewerId}'::uuid" : 'NULL::uuid';
        $album = GallerySource::Album->value;
        $profile = GalleryVisibility::Profile->value;
        $chosen = GalleryVisibility::Chosen->value;

        return <<<SQL
CASE
        WHEN player.id = {$viewer} THEN EXISTS (
            SELECT 1 FROM gallery profile_gallery
            WHERE profile_gallery.owner_id = player.id
                AND profile_gallery.source = '{$album}'
                AND profile_gallery.visibility IN ('{$profile}', '{$chosen}')
                AND profile_gallery.hidden_by_moderators_at IS NULL
        )
        WHEN {$isPrivate} THEN false
        WHEN EXISTS (
            SELECT 1 FROM user_block
            WHERE (user_block.blocker_id = player.id AND user_block.blocked_id = {$viewer})
                OR (user_block.blocker_id = {$viewer} AND user_block.blocked_id = player.id)
        ) THEN false
        ELSE EXISTS (
            SELECT 1 FROM gallery profile_gallery
            WHERE profile_gallery.owner_id = player.id
                AND profile_gallery.source = '{$album}'
                AND profile_gallery.hidden_by_moderators_at IS NULL
                AND (
                    profile_gallery.visibility = '{$profile}'
                    OR (profile_gallery.visibility = '{$chosen}' AND EXISTS (
                        SELECT 1 FROM gallery_viewer WHERE gallery_viewer.gallery_id = profile_gallery.id AND gallery_viewer.viewer_id = {$viewer}
                    ))
                )
        )
    END
SQL;
    }

    /**
     * @throws PlayerNotFound
     */
    public function byUserId(string $userId): PlayerProfile
    {
        $revealedIds = PrivateProfileAccess::sqlRevealedIdsOf('player');
        $comparisonLineUp = self::sqlComparisonLineUpOf('player');
        $estimatesLineUp = self::sqlEstimatesLineUpOf('player');
        // A counted solve: not suspicious, not an unfinished result (CountsAsSolve)
        $ownTimeCountsAsSolve = CountsAsSolve::condition('own_time');
        $suppressionInEffect = MailboxFullRule::sqlInEffect('email_suppression');

        $query = <<<SQL
SELECT
    player.id AS player_id,
    name AS player_name,
    player.user_id,
    user_account.email,
    country,
    city,
    code,
    favorite_players,
    avatar,
    bio,
    facebook,
    instagram,
    twitch,
    stripe_customer_id,
    locale,
    is_admin,
    is_private,
    {$revealedIds} AS revealed_private_player_ids,
    puzzle_collection_visibility,
    player.collection_icon,
    player.collection_color,
    unsolved_puzzles_visibility,
    wish_list_visibility,
    lend_borrow_list_visibility,
    solved_puzzles_visibility,
    sell_swap_list_settings,
    allow_direct_messages,
    allow_stopwatch_invitations,
    email_notifications_enabled,
    email_notification_frequency,
    newsletter_enabled,
    result_emails_enabled,
    partner_finder_emails,
    borrow_request_emails,
    listing_request_emails,
    import_emails,
    feature_request_emails,
    rating_count,
    average_rating,
    streak_opted_out,
    content_digest_frequency,
    experience_system_opted_out,
    ranking_opted_out,
    time_predictions_opted_out,
    fair_use_policy_accepted_at,
    referral_program_joined_at,
    referral_program_suspended,
    moderator_since,
    player.karma,
    player.karma_opted_out,
    player.achievements_opted_out,
    player.comments_opted_out,
    player.reactions_opted_out,
    (SELECT json_agg(user_block.blocked_id) FROM user_block WHERE user_block.blocker_id = player.id) AS hidden_player_ids,
    player.registered_at,
    (membership.id IS NOT NULL) AS has_membership_row,
    membership.trial_ends_at AS free_trial_ends_at,
    (SELECT json_object_agg(impression.modal, impression.displayed_at) FROM player_modal_impression impression WHERE impression.player_id = player.id) AS modal_impressions,
    EXISTS (SELECT 1 FROM puzzle_solving_time own_time WHERE own_time.player_id = player.id AND own_time.suspicious = false AND {$ownTimeCountsAsSolve}) AS has_solving_time,
    player.leaderboard_chart_view,
    player.comparison_view,
    player.estimate_card_tab,
    player.estimate_card_tab_chosen_at,
    {$comparisonLineUp} AS comparison_line_up,
    (membership.ends_at IS NULL AND membership.billing_period_ends_at IS NOT NULL) AS has_active_stripe_subscription,
    GREATEST(
        COALESCE(membership.ends_at, membership.billing_period_ends_at, '1970-01-01'::timestamp),
        COALESCE(membership.granted_until, '1970-01-01'::timestamp)
    ) AS membership_ends_at,
    player.xp_total,
    player.level,
    player.achievement_points,
    -- The address hard-bounced or is blocked by hand (docs/features/mass-mailing/README.md): the banner asking for a working one
    email_suppression.id IS NOT NULL AS email_undeliverable,
    email_suppression.bounce_sub_type AS email_undeliverable_sub_type,
    email_suppression.diagnostic_code AS email_undeliverable_diagnostic,
    email_suppression.source AS email_undeliverable_source,
    email_suppression.reason AS email_undeliverable_reason,
    email_suppression.suppressed_at AS email_undeliverable_since,
    -- The address was never confirmed: how far it is, and what became of the newest confirmation e-mail
    -- (docs/features/email-confirmation.md)
    (user_account.id IS NOT NULL AND user_account.email_verified_at IS NULL) AS email_unverified,
    user_account.email_confirmation_due,
    user_account.email_confirmation_sent_at,
    confirmation_mail.bounce_type AS email_confirmation_bounce_type,
    confirmation_mail.bounce_reason AS email_confirmation_bounce_reason,
    (confirmation_mail.delivered_at <= confirmation_mail.bounced_at) AS email_confirmation_bounced_after_delivery,
    -- Private (docs/features/player-timezone.md): the owner's own row only, byId() never puts it into the profile
    player.timezone,
    -- Private (docs/features/player-birth-year.md): the owner's own row only, like the time zone - byId() never selects it
    player.birth_year,
    -- The owner's own row only, like the time zone: what the collection pickers preselect (CollectionPreselection)
    player.default_collection_id,
    -- The owner's own row only: pre-sets the "Show to others" switch of the add form (docs/features/result-photos.md)
    player.show_new_result_photos,
    -- The owner's own row only: what their own photo row says about their partners' photos (docs/features/result-photos.md)
    player.show_partners_photos_on_profile,
    -- The owner's own row only: their "Hidden for now" block is loaded only when there is something in it
    -- (docs/features/hidden-results.md; hidden_result stays tiny, so no index of its own)
    EXISTS (
        SELECT 1 FROM hidden_result
        WHERE hidden_result.player_id = player.id
            OR hidden_result.member_player_ids @> jsonb_build_array(player.id::text)
    ) AS has_hidden_results,
    -- The owner's own row only: "Estimates for" (docs/features/pair-team-predictions/README.md D4) - the lists then
    -- read the line-up's estimates instead of the solo ones without a statement more
    {$estimatesLineUp} AS estimates_line_up,
    -- Chosen people count as one: whoever has them stored always has the way back to "Just me"
    (player.estimates_line_up_people IS NOT NULL OR EXISTS (SELECT 1 FROM puzzling_team_member own_line_up WHERE own_line_up.player_id = player.id)) AS has_line_ups
FROM player
LEFT JOIN user_account ON user_account.user_id = player.user_id
LEFT JOIN membership ON membership.player_id = player.id
LEFT JOIN email_suppression ON email_suppression.email = user_account.email AND {$suppressionInEffect}
-- Read only while the address is to be confirmed: for everybody else the first condition ends it before any row
LEFT JOIN LATERAL (
    SELECT email_audit_log.bounce_type, email_audit_log.bounce_reason, email_audit_log.delivered_at, email_audit_log.bounced_at
    FROM email_audit_log
    WHERE user_account.email_verified_at IS NULL
        AND email_audit_log.recipient_email = user_account.email
        AND email_audit_log.email_type = :confirmationEmailType
        AND email_audit_log.sent_at >= (user_account.email_confirmation_sent_at AT TIME ZONE 'UTC')
    ORDER BY email_audit_log.sent_at DESC
    LIMIT 1
) confirmation_mail ON true
WHERE player.user_id = :userId
SQL;

        /**
         * @var false|PlayerProfileRow $row
         */
        $row = $this->database
            ->executeQuery($query, [
                'userId' => $userId,
                'confirmationEmailType' => SendEmailVerificationLink::EMAIL_TYPE,
                MailboxFullRule::NOW_PARAMETER => $this->clock->now()->format('Y-m-d H:i:s'),
            ])
            ->fetchAssociative();

        if (is_array($row) === false) {
            throw new PlayerNotFound();
        }

        return PlayerProfile::fromDatabaseRow($row, $this->clock->now());
    }

    /**
     * The viewer's "Estimates for" line-up (docs/features/pair-team-predictions/README.md D4) for their own profile row:
     * the team, its results together and its other members with what the lists' control shows. Masking happens in
     * PlayerProfile against the revealed ids of this same row; `blocked` (a member blocked either way), `is_member` and
     * no result yet (`last_together_at`) with a masked member make the reader fall back to Solo - whatever was stored.
     *
     * People chosen who had never solved together (EstimatesLineUpPeople): the team they became once they did, found by its
     * key; until then the same JSON without a team. Somebody of them gone (`people_count`), blocked or private to the viewer
     * = Solo, by the same rules.
     */
    private static function sqlEstimatesLineUpOf(string $viewerAlias): string
    {
        // The printed "N together" (ResultsTogether) - the same number as the puzzle page's line-ups
        $resultsTogether = ResultsTogether::condition('together');

        return <<<SQL
CASE WHEN {$viewerAlias}.estimates_line_up_team_id IS NULL AND {$viewerAlias}.estimates_line_up_people IS NULL THEN NULL ELSE COALESCE((
        SELECT json_build_object(
            'team_id', line_up_team.id,
            'name', line_up_team.name,
            'times_count', (SELECT COUNT(*) FROM puzzle_solving_time together WHERE together.puzzling_team_id = line_up_team.id AND {$resultsTogether}),
            'last_together_at', (SELECT MAX(COALESCE(together.finished_at, together.tracked_at)) FROM puzzle_solving_time together WHERE together.puzzling_team_id = line_up_team.id),
            'is_member', EXISTS (SELECT 1 FROM puzzling_team_member me WHERE me.team_id = line_up_team.id AND me.player_id = {$viewerAlias}.id),
            'blocked', EXISTS (
                SELECT 1
                FROM puzzling_team_member other
                INNER JOIN user_block block ON (block.blocker_id = {$viewerAlias}.id AND block.blocked_id = other.player_id)
                    OR (block.blocked_id = {$viewerAlias}.id AND block.blocker_id = other.player_id)
                WHERE other.team_id = line_up_team.id
            ),
            'members', (
                SELECT json_agg(json_build_object(
                    'player_id', member.player_id,
                    'guest_name', member.guest_name,
                    'code', member_player.code,
                    'name', member_player.name,
                    'avatar', member_player.avatar,
                    'country', member_player.country,
                    'is_private', member_player.is_private
                ) ORDER BY member.position)
                FROM puzzling_team_member member
                LEFT JOIN player member_player ON member_player.id = member.player_id
                WHERE member.team_id = line_up_team.id AND member.player_id IS DISTINCT FROM {$viewerAlias}.id
            )
        )
        FROM puzzling_team line_up_team
        WHERE line_up_team.id = COALESCE({$viewerAlias}.estimates_line_up_team_id, (
            SELECT solved.id
            FROM puzzling_team solved
            WHERE solved.composition_key = CAST({$viewerAlias}.estimates_line_up_people ->> 'team_key' AS char(40))
                AND EXISTS (SELECT 1 FROM puzzle_solving_time together WHERE together.puzzling_team_id = solved.id)
        ))
    ), CASE WHEN {$viewerAlias}.estimates_line_up_people IS NULL THEN NULL ELSE (
        SELECT json_build_object(
            'people_count', jsonb_array_length({$viewerAlias}.estimates_line_up_people -> 'player_ids'),
            'is_member', true,
            'blocked', COALESCE(BOOL_OR(EXISTS (
                SELECT 1
                FROM user_block block
                WHERE (block.blocker_id = {$viewerAlias}.id AND block.blocked_id = chosen.id)
                    OR (block.blocked_id = {$viewerAlias}.id AND block.blocker_id = chosen.id)
            )), false),
            'members', json_agg(json_build_object(
                'player_id', chosen.id,
                'code', chosen.code,
                'name', chosen.name,
                'avatar', chosen.avatar,
                'country', chosen.country,
                'is_private', chosen.is_private
            ) ORDER BY LOWER(COALESCE(chosen.name, chosen.code)), chosen.id)
        )
        FROM player chosen
        WHERE chosen.id IN (SELECT CAST(jsonb_array_elements_text({$viewerAlias}.estimates_line_up_people -> 'player_ids') AS uuid))
    ) END) END
SQL;
    }

    /**
     * The viewer's comparison line-ups (docs/features/player-comparison.md) for their own profile row - the launcher,
     * the profile/team buttons and the comparison's kind switch then cost no query. Every row as a ref; the newest
     * subjects other than the viewer (`recent` = 1, 2, 3) also with what a mini avatar needs - masking happens in
     * PlayerProfile, against the hidden and revealed ids of this same row.
     */
    private static function sqlComparisonLineUpOf(string $viewerAlias): string
    {
        $recentLimit = ComparisonLineUp::RECENT_LIMIT;

        return <<<SQL
(
        SELECT json_agg(json_build_object(
            'id', line_up.id,
            'subject_player_id', line_up.subject_player_id,
            'subject_team_id', line_up.subject_team_id,
            'team_size', line_up.team_size,
            'added_at', line_up.added_at,
            'is_self', line_up.is_self,
            'recent', CASE WHEN line_up.is_self = false AND line_up.recent_rank <= {$recentLimit} THEN line_up.recent_rank END,
            'subject', CASE WHEN subject.id IS NOT NULL THEN json_build_object(
                'name', subject.name,
                'code', subject.code,
                'avatar', subject.avatar,
                'country', subject.country,
                'is_private', subject.is_private
            ) END
        ) ORDER BY line_up.added_at, line_up.id)
        FROM (
            SELECT
                comparison_subject.id,
                comparison_subject.subject_player_id,
                comparison_subject.subject_team_id,
                team.size AS team_size,
                comparison_subject.added_at,
                COALESCE(comparison_subject.subject_player_id = comparison_subject.player_id, false) AS is_self,
                ROW_NUMBER() OVER (
                    PARTITION BY comparison_subject.subject_player_id IS NOT DISTINCT FROM comparison_subject.player_id
                    ORDER BY comparison_subject.added_at DESC, comparison_subject.id DESC
                ) AS recent_rank
            FROM comparison_subject
            LEFT JOIN puzzling_team team ON team.id = comparison_subject.subject_team_id
            WHERE comparison_subject.player_id = {$viewerAlias}.id
        ) line_up
        LEFT JOIN player subject ON subject.id = line_up.subject_player_id
            AND line_up.is_self = false
            AND line_up.recent_rank <= {$recentLimit}
    )
SQL;
    }
}
