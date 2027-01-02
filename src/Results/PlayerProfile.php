<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use Nette\Utils\Json;
use Nette\Utils\JsonException;
use SpeedPuzzling\Web\Value\BounceType;
use SpeedPuzzling\Web\Value\CollectionColor;
use SpeedPuzzling\Web\Value\CollectionIcon;
use SpeedPuzzling\Web\Value\CollectionLook;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use SpeedPuzzling\Web\Value\ComparisonView;
use SpeedPuzzling\Web\Value\ContentDigestFrequency;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\EmailNotificationFrequency;
use SpeedPuzzling\Web\Value\EmailBounceReason;
use SpeedPuzzling\Web\Value\EmailSuppressionSource;
use SpeedPuzzling\Web\Value\FeatureRequestEmails;
use SpeedPuzzling\Web\Value\FreeTrial;
use SpeedPuzzling\Web\Value\LeaderboardChartView;
use SpeedPuzzling\Web\Value\LevelTable;
use SpeedPuzzling\Web\Value\LineUp;
use SpeedPuzzling\Web\Value\LineUpKind;
use SpeedPuzzling\Web\Value\LineUpMember;
use SpeedPuzzling\Web\Value\MailProviderName;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\SellSwapListSettings;
use SpeedPuzzling\Web\Value\SkillTier;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;

/**
 * @phpstan-type PlayerProfileRow array{
 *     player_id: string,
 *     user_id: null|string,
 *     player_name: null|string,
 *     email: null|string,
 *     country: null|string,
 *     city: null|string,
 *     code: string,
 *     favorite_players: string,
 *     hidden_player_ids?: null|string,
 *     avatar: null|string,
 *     bio: null|string,
 *     facebook: null|string,
 *     instagram: null|string,
 *     twitch: null|string,
 *     stripe_customer_id: null|string,
 *     locale: null|string,
 *     has_active_stripe_subscription: bool,
 *     membership_ends_at: null|string,
 *     is_admin: bool,
 *     is_private: bool,
 *     is_private_profile?: bool,
 *     revealed_private_player_ids?: null|string,
 *     puzzle_collection_visibility: string,
 *     collection_icon?: null|string,
 *     collection_color?: null|string,
 *     unsolved_puzzles_visibility: string,
 *     wish_list_visibility: string,
 *     lend_borrow_list_visibility: string,
 *     solved_puzzles_visibility: string,
 *     sell_swap_list_settings: null|string,
 *     allow_direct_messages: bool,
 *     allow_stopwatch_invitations: bool,
 *     email_notifications_enabled: bool,
 *     email_notification_frequency: string,
 *     newsletter_enabled: bool,
 *     result_emails_enabled: bool,
 *     partner_finder_emails?: bool,
 *     borrow_request_emails?: bool,
 *     listing_request_emails?: bool,
 *     import_emails?: bool,
 *     feature_request_emails: string,
 *     rating_count: int|string,
 *     average_rating: null|string,
 *     streak_opted_out: bool,
 *     content_digest_frequency: string,
 *     experience_system_opted_out: bool,
 *     ranking_opted_out: bool,
 *     time_predictions_opted_out: bool,
 *     fair_use_policy_accepted_at: null|string,
 *     referral_program_joined_at: null|string,
 *     referral_program_suspended: bool,
 *     moderator_since: null|string,
 *     karma?: int,
 *     karma_opted_out?: bool,
 *     achievements_opted_out?: bool,
 *     comments_opted_out?: bool,
 *     reactions_opted_out?: bool,
 *     registered_at?: null|string,
 *     has_membership_row?: bool,
 *     free_trial_ends_at?: null|string,
 *     modal_impressions?: null|string,
 *     leaderboard_chart_view?: null|string,
 *     comparison_view?: null|string,
 *     comparison_line_up?: null|string,
 *     estimates_line_up?: null|string,
 *     estimate_card_tab?: null|string,
 *     estimate_card_tab_chosen_at?: null|string,
 *     has_line_ups?: bool,
 *     has_solving_time?: bool,
 *     xp_total?: int|string,
 *     level?: int|string,
 *     achievement_points?: int|string,
 *     msp_rating_rank?: null|int|string,
 *     msp_rating_rank_before?: null|int|string,
 *     skill_tier?: null|int|string,
 *     skill_percentile?: null|float|string,
 *     email_undeliverable?: bool,
 *     email_undeliverable_sub_type?: null|string,
 *     email_undeliverable_diagnostic?: null|string,
 *     email_undeliverable_source?: null|string,
 *     email_undeliverable_reason?: null|string,
 *     email_undeliverable_since?: null|string,
 *     email_unverified?: bool,
 *     email_confirmation_due?: null|bool,
 *     email_confirmation_sent_at?: null|string,
 *     email_confirmation_bounce_type?: null|string,
 *     email_confirmation_bounce_reason?: null|string,
 *     email_confirmation_bounced_after_delivery?: null|bool,
 *     timezone?: null|string,
 *     birth_year?: null|int|string,
 *     default_collection_id?: null|string,
 *     show_new_result_photos?: bool,
 *     show_partners_photos_on_profile?: bool,
 *     has_hidden_results?: bool,
 *     artist_pages?: null|string,
 *     has_profile_galleries?: bool,
 *  }
 */
readonly final class PlayerProfile
{
    /**
     * A fresh sign-up has the link in their inbox and the welcome page asking for it - the banner comes only after
     */
    public const int EMAIL_VERIFICATION_REMINDER_AFTER_DAYS = 2;

    public function __construct(
        public string $playerId,
        public null|string $userId,
        public null|string $playerName,
        public null|string $email,
        public null|string $country,
        public null|string $city,
        public string $code,
        /** @var array<string> */
        public array $favoritePlayers,
        public null|string $avatar,
        public null|string $bio,
        public null|string $facebook,
        public null|string $instagram,
        public null|string $twitch,
        public null|string $stripeCustomerId,
        public null|string $locale,
        public null|DateTimeImmutable $membershipEndsAt,
        public bool $activeMembership,
        public CollectionVisibility $puzzleCollectionVisibility,
        public CollectionVisibility $unsolvedPuzzlesVisibility,
        public CollectionVisibility $wishListVisibility,
        public CollectionVisibility $lendBorrowListVisibility,
        public CollectionVisibility $solvedPuzzlesVisibility,
        public null|SellSwapListSettings $sellSwapListSettings = null,
        public bool $isAdmin = false,
        public bool $isPrivate = false,
        public null|CountryCode $countryCode = null,
        public bool $allowDirectMessages = true,
        public bool $allowStopwatchInvitations = true,
        public bool $emailNotificationsEnabled = true,
        public EmailNotificationFrequency $emailNotificationFrequency = EmailNotificationFrequency::TwentyFourHours,
        public bool $newsletterEnabled = true,
        public bool $resultEmailsEnabled = true,
        public FeatureRequestEmails $featureRequestEmails = FeatureRequestEmails::Upvoted,
        public ContentDigestFrequency $contentDigestFrequency = ContentDigestFrequency::Weekly,
        public bool $experienceSystemOptedOut = false,
        public int $ratingCount = 0,
        public null|float $averageRating = null,
        public bool $streakOptedOut = false,
        public bool $rankingOptedOut = false,
        public bool $timePredictionsOptedOut = false,
        public bool $fairUsePolicyAccepted = false,
        public null|DateTimeImmutable $referralProgramJoinedAt = null,
        public bool $referralProgramSuspended = false,
        public bool $isModerator = false,
        /**
         * Players this one must not be shown (docs/features/player-blocklist.md), admin-imposed
         * blocks included - for HiddenPlayers only, never for display. Filled for the signed-in
         * player's own profile (GetPlayerProfile::byUserId()) and empty otherwise.
         *
         * @var list<string>
         */
        public array $hiddenPlayerIds = [],
        /**
         * The player's own setting, whoever is looking. `$isPrivate` answers "hidden from this
         * viewer" and is what nearly everything wants; this is for reporting the setting itself.
         */
        public bool $isPrivateProfile = false,
        /**
         * The viewer's own profile only: private players whose allow list names this player
         * (docs/features/private-profile-allow-list.md). Read through PrivateProfileAccess, never directly.
         *
         * @var list<string>
         */
        public array $revealedPrivatePlayerIds = [],
        /** Of somebody else only when they are not private (GetPlayerProfile::byId()) */
        public null|DateTimeImmutable $registeredAt = null,
        /**
         * The three below are filled for the signed-in player's own profile only (GetPlayerProfile::byUserId()).
         *
         * No membership row at all - never subscribed, never claimed a voucher, never was granted one, never
         * had a trial. The one eligibility rule of the free trial (docs/features/free-trial/README.md).
         */
        public bool $freeTrialAvailable = false,
        /**
         * Set while the free trial is what the membership runs on - not once the player subscribed.
         */
        public null|DateTimeImmutable $freeTrialEndsAt = null,
        /**
         * Announcement modals this player was already shown, by AnnouncementModal value
         * (docs/features/announcement-modals.md). Read through ResolveAnnouncementModal.
         *
         * @var array<string, DateTimeImmutable>
         */
        public array $modalImpressions = [],
        /**
         * When the account becomes old enough for the trial (FreeTrial::MINIMUM_ACCOUNT_AGE_DAYS) -
         * null once it is, so "still waiting" and "from when" are one value.
         */
        public null|DateTimeImmutable $freeTrialOldEnoughAt = null,
        /**
         * The chart above puzzle leaderboards (docs/features/puzzle-leaderboard-chart.md) - the signed-in player's own
         * profile only, everybody else's says Distribution.
         */
        public LeaderboardChartView $leaderboardChartView = LeaderboardChartView::Distribution,
        /**
         * The signed-in player's own profile only (docs/features/player-comparison.md): how a comparison of 3+
         * subjects lists its puzzles, and their line-ups - everybody else's profile says Table and an empty line-up.
         */
        public ComparisonView $comparisonView = ComparisonView::Table,
        public ComparisonLineUp $comparisonLineUp = new ComparisonLineUp(),
        /**
         * The signed-in player's own profile only: "Estimates for" (docs/features/pair-team-predictions/README.md D4) -
         * null = Solo (also when the stored team has a member blocked either way, or no longer has the player), and
         * whether they belong to any pair/team at all (the lists' "Estimates for" control and sheet need one).
         */
        public null|LineUp $estimatesLineUp = null,
        public bool $hasLineUps = false,
        /** The signed-in player's own profile only: the tab they chose on the puzzle page's estimate card (null = never) */
        public null|LineUpKind $estimateCardTab = null,
        public null|DateTimeImmutable $estimateCardTabChosenAt = null,
        /**
         * The signed-in player's own profile only: they logged at least one counted (not suspicious) solving time - the
         * audience of the XP launch announcement modal (XpLaunchRevealRule). One index probe on the viewer's own row.
         */
        public bool $hasSolvingTime = false,
        /** Accepted contributions to the puzzle database (docs/features/karma.md) - public, 0 for admins */
        public int $karma = 0,
        /** "Hide my karma": no chip for anybody, not on the karma list (the owner's history still shows it) */
        public bool $karmaOptedOut = false,
        /** "Hide my achievements": no achievements anywhere for anybody, owner included (docs/features/opt-out.md) */
        public bool $achievementsOptedOut = false,
        /** "Hide comments" / "Hide applause" (docs/features/home-feed/phase-4-comments.md "The opt-out rules") */
        public bool $commentsOptedOut = false,
        public bool $reactionsOptedOut = false,
        /**
         * Progression on the row itself (docs/features/xp-levels/launch-2026-10.md): the header ring, the navbar avatar
         * ring and the achievements showcase read them - no query of their own. Denormalised player columns.
         */
        public int $xpTotal = 0,
        public int $level = 1,
        public int $achievementPoints = 0,
        /**
         * GetPlayerProfile::byId() only: the player's place on the MSP Rating ladder (PlayerHeader::TIER_PIECES_COUNT
         * pieces) - the same number as the profile's rating card (GetPlayerRatingRanking::sqlRankOf()); null when not
         * on the ladder (unrated, private, opted out of rankings). Public, like the ladder.
         */
        public null|int $mspRatingRank = null,
        // The place on the stored day the ladder's movement compares with (GetPlayerRatingRanking::sqlPlaceOnStoredDayOf())
        public null|int $mspRatingRankBefore = null,
        /**
         * GetPlayerProfile::byId() only: the skill tier at PlayerHeader::TIER_PIECES_COUNT pieces. Members-only data -
         * shown through PlayerStanding and the player card's rules, never on its own.
         */
        public null|SkillTier $skillTier = null,
        // With the tier, members-only like it: 87.6 = faster than 87.6 % of the players, the same number as PlayerSkillResult's
        public null|float $skillPercentile = null,
        /**
         * The signed-in player's own profile only: their address hard-bounced or is blocked by hand (email_suppression)
         * - the banner asks for a working one (docs/features/mass-mailing/README.md)
         */
        public null|EmailUndeliverable $emailUndeliverable = null,
        /**
         * The signed-in player's own profile only: the account e-mail is still not verified
         * EMAIL_VERIFICATION_REMINDER_AFTER_DAYS after registering (or after changing it), or our e-mail to it did not
         * arrive - the banner offers a new code. Never together with $emailUndeliverable: a new one would bounce too
         */
        public bool $emailVerificationReminder = false,
        /**
         * The signed-in player's own profile only: how far confirming the address is (docs/features/email-confirmation.md),
         * null once it is confirmed
         */
        public null|EmailConfirmation $emailConfirmation = null,
        /**
         * The signed-in player's own profile only (docs/features/player-timezone.md): their IANA time zone, null while
         * not known. Private - GetPlayerProfile::byId() takes it out of its row, so it reaches no public page nor API.
         */
        public null|string $timezone = null,
        /**
         * The signed-in player's own profile only (docs/features/player-birth-year.md): their year of birth, null while
         * not given. Private like the time zone - byId() never selects it, so it reaches no public page nor API.
         */
        public null|int $birthYear = null,
        /**
         * The signed-in player's own profile only, like the time zone: the collection the pickers preselect, null = the
         * system collection. Read through CollectionPreselection, never trusted alone (docs/features/collections/default-collection.md)
         */
        public null|string $defaultCollectionId = null,
        /**
         * The signed-in player's own profile only: "Show new photos to others" (Edit profile) - pre-sets the "Show to
         * others" switch of a new result's photos (docs/features/result-photos.md)
         */
        public bool $showNewResultPhotos = false,
        /**
         * The signed-in player's own profile only: "Show my partners' photos on my profile" (Settings → Privacy,
         * docs/features/result-photos.md). What others are shown is decided by GetSharedResultPhotos, never from here
         */
        public bool $showPartnersPhotosOnProfile = true,
        // The signed-in player's own profile only: a hidden result of theirs - or one they are in - waits to be shown
        // (docs/features/hidden-results.md)
        public bool $hasHiddenResults = false,
        // "Partner finder e-mails" (player.partner_finder_emails, docs/features/partner-finder.md D6)
        public bool $partnerFinderEmails = true,
        // "Borrow request e-mails" (player.borrow_request_emails, docs/features/wishlist-availability.md)
        public bool $borrowRequestEmails = true,
        // "Sell/swap request e-mails" (player.listing_request_emails, docs/features/marketplace/12-listing-requests.md)
        public bool $listingRequestEmails = true,
        // "Import e-mails" (player.import_emails, docs/features/data-import/adding.md)
        public bool $importEmails = true,
        /**
         * GetPlayerProfile::byId() only: the artist pages the player looks after (docs/features/artists/README.md
         * "P6") - the header's "Artist" link, shown only where the profile is not hidden from the viewer.
         *
         * @var list<MaintainedArtistPage>
         */
        public array $artistPages = [],
        /**
         * GetPlayerProfile::byId() only: the profile shows the viewer a galleries row (docs/features/galleries.md §6.3) -
         * an album "On my profile", or "Chosen people" naming the viewer, not hidden by moderators, while the profile is
         * unmasked for them and no block stands between the two; for the owner any of theirs on the profile. Only then
         * is the row read (GetPlayerGalleries::onProfile()).
         */
        public bool $hasProfileGalleries = false,
        // The main collection's look (CollectionLook::ofMainCollection())
        public null|CollectionIcon $collectionIcon = null,
        public null|CollectionColor $collectionColor = null,
    ) {
    }

    /**
     * Fraction (0.0–1.0) toward the next level, 1.0 at the top level - the XP ring's arc.
     */
    /**
     * The account's e-mail notice stands above the page (_account_notices.html.twig): the page's tips and offers wait
     */
    public function emailNeedsAttention(): bool
    {
        return $this->emailUndeliverable !== null || $this->emailVerificationReminder;
    }

    public function showsLendBorrowListTo(null|string $viewerId): bool
    {
        return $this->playerId === $viewerId || $this->lendBorrowListVisibility === CollectionVisibility::Public;
    }

    public function mainCollectionLook(): CollectionLook
    {
        return CollectionLook::ofMainCollection($this->collectionIcon, $this->collectionColor);
    }

    public function levelProgress(): float
    {
        return LevelTable::progressToNext($this->xpTotal) ?? 1.0;
    }

    public function isMaxLevel(): bool
    {
        return $this->level >= LevelTable::MAX_LEVEL;
    }

    /**
     * XP still missing to the next level; null at the top level.
     */
    public function xpToNextLevel(): null|int
    {
        if ($this->isMaxLevel()) {
            return null;
        }

        return LevelTable::xpForLevel($this->level + 1) - $this->xpTotal;
    }

    /**
     * Who says whether an e-mail to this player arrives: "Gmail says this address does not exist"
     */
    public function emailProviderName(): string
    {
        return MailProviderName::of($this->email ?? '');
    }

    /**
     * Never had a membership, the account is old enough AND a new one has confirmed its address - the trial can be started
     * right now.
     */
    public function canStartFreeTrial(): bool
    {
        return $this->isOfferedFreeTrial() && $this->freeTrialWaitsForConfirmedEmail() === false;
    }

    /**
     * The trial is theirs to have, now or right after confirming the address: what a lock or a button may promise.
     */
    public function isOfferedFreeTrial(): bool
    {
        return $this->freeTrialAvailable && $this->freeTrialOldEnoughAt === null;
    }

    /**
     * Only an account registered since the rule (docs/features/free-trial/README.md D9), never an older one.
     */
    public function freeTrialWaitsForConfirmedEmail(): bool
    {
        return $this->isOfferedFreeTrial() && $this->emailConfirmation?->due === true;
    }

    /**
     * @param PlayerProfileRow $row
     */
    public static function fromDatabaseRow(array $row, DateTimeImmutable $now): self
    {
        try {
            /** @var array<string> $favoritePlayers */
            $favoritePlayers = Json::decode($row['favorite_players'], true);
        } catch (JsonException) {
            $favoritePlayers = [];
        }

        $revealedPrivatePlayerIds = [];

        if (is_string($row['revealed_private_player_ids'] ?? null)) {
            $decodedRevealed = Json::decode($row['revealed_private_player_ids'], true);

            if (is_array($decodedRevealed)) {
                $revealedPrivatePlayerIds = array_values(array_filter($decodedRevealed, is_string(...)));
            }
        }

        $hiddenPlayerIds = [];

        try {
            $decoded = Json::decode($row['hidden_player_ids'] ?? '[]', true);

            if (is_array($decoded)) {
                $hiddenPlayerIds = array_values(array_filter($decoded, is_string(...)));
            }
        } catch (JsonException) {
        }

        $modalImpressions = [];

        try {
            $decodedImpressions = Json::decode($row['modal_impressions'] ?? '{}', true);

            if (is_array($decodedImpressions)) {
                foreach ($decodedImpressions as $modal => $displayedAt) {
                    if (is_string($modal) && is_string($displayedAt)) {
                        $modalImpressions[$modal] = new DateTimeImmutable($displayedAt);
                    }
                }
            }
        } catch (JsonException) {
        }

        $countryCode = CountryCode::fromCode($row['country']);

        $membershipEndsAt = null;
        $hasMembership = false;

        if ($row['has_active_stripe_subscription']) {
            $hasMembership = true;
        }

        if ($row['membership_ends_at'] !== null) {
            $membershipEndsAt = new DateTimeImmutable($row['membership_ends_at']);

            if ($membershipEndsAt > $now) {
                $hasMembership = true;
            }
        }

        // Once the player subscribes, the rest of the trial becomes a Stripe trial of that subscription
        $freeTrialEndsAt = null;

        if (isset($row['free_trial_ends_at']) && $row['has_active_stripe_subscription'] === false) {
            $trialEndsAt = new DateTimeImmutable($row['free_trial_ends_at']);

            if ($trialEndsAt > $now) {
                $freeTrialEndsAt = $trialEndsAt;
            }
        }

        $emailUndeliverable = ($row['email_undeliverable'] ?? false) === true
            ? new EmailUndeliverable(
                $row['email_undeliverable_sub_type'] ?? null,
                $row['email_undeliverable_diagnostic'] ?? null,
                EmailSuppressionSource::tryFrom($row['email_undeliverable_source'] ?? '') ?? EmailSuppressionSource::HardBounce,
                $row['email_undeliverable_reason'] ?? null,
                isset($row['email_undeliverable_since']) ? new DateTimeImmutable($row['email_undeliverable_since']) : null,
            )
            : null;

        $emailConfirmation = ($row['email_unverified'] ?? false) === true && $row['email'] !== null
            ? EmailConfirmation::of(
                email: $row['email'],
                due: ($row['email_confirmation_due'] ?? false) === true,
                sentAt: isset($row['email_confirmation_sent_at']) ? new DateTimeImmutable($row['email_confirmation_sent_at']) : null,
                undeliverable: $emailUndeliverable,
                bounce: EmailBounceReason::ofAuditLog(
                    BounceType::tryFrom($row['email_confirmation_bounce_type'] ?? ''),
                    $row['email_confirmation_bounce_reason'] ?? null,
                    afterDelivery: ($row['email_confirmation_bounced_after_delivery'] ?? false) === true,
                ),
                now: $now,
            )
            : null;

        $emailVerificationReminder = $emailUndeliverable === null
            && $emailConfirmation !== null
            && (
                // It did not arrive: said at once, with the reason
                $emailConfirmation->notAccepted()
                || (
                    isset($row['registered_at'])
                    && new DateTimeImmutable($row['registered_at'])->modify('+' . self::EMAIL_VERIFICATION_REMINDER_AFTER_DAYS . ' days') <= $now
                )
            );

        $freeTrialOldEnoughAt = null;

        if (isset($row['registered_at'])) {
            $oldEnoughAt = FreeTrial::unlocksAt(new DateTimeImmutable($row['registered_at']));

            if ($oldEnoughAt > $now) {
                $freeTrialOldEnoughAt = $oldEnoughAt;
            }
        }

        $sellSwapListSettings = null;
        if ($row['sell_swap_list_settings'] !== null) {
            try {
                /** @var array{description?: null|string, currency?: null|string, custom_currency?: null|string, shipping_info?: null|string, contact_info?: null|string, shipping_countries?: string[], shipping_cost?: null|string} $settingsData */
                $settingsData = Json::decode($row['sell_swap_list_settings'], true);
                $sellSwapListSettings = new SellSwapListSettings(
                    description: $settingsData['description'] ?? null,
                    currency: $settingsData['currency'] ?? null,
                    customCurrency: $settingsData['custom_currency'] ?? null,
                    shippingInfo: $settingsData['shipping_info'] ?? null,
                    contactInfo: $settingsData['contact_info'] ?? null,
                    shippingCountries: $settingsData['shipping_countries'] ?? [],
                    shippingCost: $settingsData['shipping_cost'] ?? null,
                );
            } catch (JsonException) {
                // Invalid JSON, keep null
            }
        }

        return new self(
            playerId: $row['player_id'],
            userId: $row['user_id'],
            playerName: $row['player_name'],
            email: $row['email'],
            country: $row['country'],
            city: $row['city'],
            code: $row['code'],
            favoritePlayers: $favoritePlayers,
            avatar: $row['avatar'],
            bio: $row['bio'],
            facebook: $row['facebook'],
            instagram: $row['instagram'],
            twitch: $row['twitch'],
            stripeCustomerId: $row['stripe_customer_id'],
            locale: $row['locale'],
            membershipEndsAt: $membershipEndsAt,
            activeMembership: $hasMembership,
            puzzleCollectionVisibility: CollectionVisibility::from($row['puzzle_collection_visibility']),
            unsolvedPuzzlesVisibility: CollectionVisibility::from($row['unsolved_puzzles_visibility']),
            wishListVisibility: CollectionVisibility::from($row['wish_list_visibility']),
            lendBorrowListVisibility: CollectionVisibility::from($row['lend_borrow_list_visibility']),
            solvedPuzzlesVisibility: CollectionVisibility::from($row['solved_puzzles_visibility']),
            collectionIcon: CollectionIcon::tryFrom($row['collection_icon'] ?? ''),
            collectionColor: CollectionColor::tryFrom($row['collection_color'] ?? ''),
            sellSwapListSettings: $sellSwapListSettings,
            isAdmin: $row['is_admin'],
            isPrivate: $row['is_private'],
            countryCode: $countryCode,
            allowDirectMessages: (bool) $row['allow_direct_messages'],
            allowStopwatchInvitations: (bool) $row['allow_stopwatch_invitations'],
            emailNotificationsEnabled: (bool) $row['email_notifications_enabled'],
            emailNotificationFrequency: EmailNotificationFrequency::from($row['email_notification_frequency']),
            newsletterEnabled: (bool) $row['newsletter_enabled'],
            resultEmailsEnabled: (bool) $row['result_emails_enabled'],
            partnerFinderEmails: (bool) ($row['partner_finder_emails'] ?? true),
            borrowRequestEmails: (bool) ($row['borrow_request_emails'] ?? true),
            listingRequestEmails: (bool) ($row['listing_request_emails'] ?? true),
            importEmails: (bool) ($row['import_emails'] ?? true),
            featureRequestEmails: FeatureRequestEmails::from($row['feature_request_emails']),
            ratingCount: (int) $row['rating_count'],
            averageRating: $row['average_rating'] !== null ? (float) $row['average_rating'] : null,
            streakOptedOut: (bool) $row['streak_opted_out'],
            contentDigestFrequency: ContentDigestFrequency::from($row['content_digest_frequency']),
            experienceSystemOptedOut: (bool) $row['experience_system_opted_out'],
            rankingOptedOut: (bool) $row['ranking_opted_out'],
            timePredictionsOptedOut: (bool) $row['time_predictions_opted_out'],
            fairUsePolicyAccepted: $row['fair_use_policy_accepted_at'] !== null,
            referralProgramJoinedAt: $row['referral_program_joined_at'] !== null
                ? new DateTimeImmutable($row['referral_program_joined_at'])
                : null,
            referralProgramSuspended: (bool) $row['referral_program_suspended'],
            isModerator: $row['moderator_since'] !== null,
            hiddenPlayerIds: $hiddenPlayerIds,
            isPrivateProfile: $row['is_private_profile'] ?? $row['is_private'],
            revealedPrivatePlayerIds: $revealedPrivatePlayerIds,
            registeredAt: isset($row['registered_at']) ? new DateTimeImmutable($row['registered_at']) : null,
            freeTrialAvailable: ($row['has_membership_row'] ?? true) === false,
            freeTrialEndsAt: $freeTrialEndsAt,
            modalImpressions: $modalImpressions,
            freeTrialOldEnoughAt: $freeTrialOldEnoughAt,
            leaderboardChartView: LeaderboardChartView::tryFrom($row['leaderboard_chart_view'] ?? '') ?? LeaderboardChartView::Distribution,
            comparisonView: ComparisonView::tryFrom($row['comparison_view'] ?? '') ?? ComparisonView::Table,
            comparisonLineUp: self::comparisonLineUpFromJson(
                $row['comparison_line_up'] ?? null,
                $hiddenPlayerIds,
                $revealedPrivatePlayerIds,
            ),
            estimatesLineUp: self::estimatesLineUpFromJson(
                $row['estimates_line_up'] ?? null,
                $row['player_id'],
                $revealedPrivatePlayerIds,
            ),
            hasLineUps: $row['has_line_ups'] ?? false,
            estimateCardTab: LineUpKind::tryFrom($row['estimate_card_tab'] ?? ''),
            estimateCardTabChosenAt: isset($row['estimate_card_tab_chosen_at']) ? new DateTimeImmutable($row['estimate_card_tab_chosen_at']) : null,
            hasSolvingTime: $row['has_solving_time'] ?? false,
            karma: (int) ($row['karma'] ?? 0),
            karmaOptedOut: (bool) ($row['karma_opted_out'] ?? false),
            achievementsOptedOut: (bool) ($row['achievements_opted_out'] ?? false),
            commentsOptedOut: (bool) ($row['comments_opted_out'] ?? false),
            reactionsOptedOut: (bool) ($row['reactions_opted_out'] ?? false),
            xpTotal: (int) ($row['xp_total'] ?? 0),
            level: (int) ($row['level'] ?? 1),
            achievementPoints: (int) ($row['achievement_points'] ?? 0),
            mspRatingRank: isset($row['msp_rating_rank']) ? (int) $row['msp_rating_rank'] : null,
            mspRatingRankBefore: isset($row['msp_rating_rank_before']) ? (int) $row['msp_rating_rank_before'] : null,
            skillTier: isset($row['skill_tier']) ? SkillTier::tryFrom((int) $row['skill_tier']) : null,
            skillPercentile: isset($row['skill_percentile']) ? (float) $row['skill_percentile'] : null,
            emailUndeliverable: $emailUndeliverable,
            emailVerificationReminder: $emailVerificationReminder,
            emailConfirmation: $emailConfirmation,
            // As it can be printed (a stored zone may be newer than ICU, or an old name by now); one nothing is known of stays
            timezone: TimezoneIdentifier::normalize($row['timezone'] ?? null) ?? $row['timezone'] ?? null,
            birthYear: isset($row['birth_year']) ? (int) $row['birth_year'] : null,
            defaultCollectionId: $row['default_collection_id'] ?? null,
            showNewResultPhotos: (bool) ($row['show_new_result_photos'] ?? false),
            showPartnersPhotosOnProfile: (bool) ($row['show_partners_photos_on_profile'] ?? true),
            hasHiddenResults: (bool) ($row['has_hidden_results'] ?? false),
            artistPages: MaintainedArtistPage::listFromJson($row['artist_pages'] ?? null),
            hasProfileGalleries: ($row['has_profile_galleries'] ?? false) === true,
        );
    }

    /**
     * A recent subject the viewer may not see - one they blocked, or private and not revealed to them - keeps its
     * place in the launcher as a generic icon, never with a name or a face. Being blocked BY somebody changes nothing
     * (docs/features/player-blocklist.md).
     *
     * @param list<string> $hiddenPlayerIds
     * @param list<string> $revealedPrivatePlayerIds
     */
    private static function comparisonLineUpFromJson(null|string $json, array $hiddenPlayerIds, array $revealedPrivatePlayerIds): ComparisonLineUp
    {
        if ($json === null) {
            return new ComparisonLineUp();
        }

        try {
            $decoded = Json::decode($json, true);
        } catch (JsonException) {
            return new ComparisonLineUp();
        }

        if (is_array($decoded) === false) {
            return new ComparisonLineUp();
        }

        $items = [];
        /** @var array<int, ComparisonLineUpRecentSubject> $recent */
        $recent = [];

        /**
         * @var array{
         *     id: string,
         *     subject_player_id: null|string,
         *     subject_team_id: null|string,
         *     team_size: null|int,
         *     added_at: string,
         *     is_self: bool,
         *     recent: null|int,
         *     subject: null|array{name: null|string, code: string, avatar: null|string, country: null|string, is_private: bool},
         * } $entry
         */
        foreach ($decoded as $entry) {
            $item = ComparisonLineUpItem::fromDatabaseRow($entry);
            $items[] = $item;

            if ($entry['recent'] === null || $item->isSelf) {
                continue;
            }

            $subject = $entry['subject'];

            if ($item->ref->isPlayer() === false || $subject === null) {
                $recent[$entry['recent']] = new ComparisonLineUpRecentSubject($item->ref, $item->kind);
                continue;
            }

            $playerId = $item->ref->id;
            $masked = in_array($playerId, $hiddenPlayerIds, true)
                || ($subject['is_private'] && in_array($playerId, $revealedPrivatePlayerIds, true) === false);

            $recent[$entry['recent']] = $masked
                ? new ComparisonLineUpRecentSubject($item->ref, $item->kind, isMasked: true)
                : new ComparisonLineUpRecentSubject(
                    ref: $item->ref,
                    kind: $item->kind,
                    name: PlayerDisplayName::of($subject['name'], $subject['code']),
                    avatar: $subject['avatar'],
                    countryCode: CountryCode::fromCode($subject['country']),
                );
        }

        ksort($recent);

        return new ComparisonLineUp($items, array_values($recent));
    }

    /**
     * The stored "Estimates for" line-up as the lists show it: a private member the viewer may not see is masked (code
     * only, no id); a member blocked either way or a team the player left = Solo (null). Chosen people who have not solved
     * together yet (no `team_id`): every one of them still there and visible to the viewer, else Solo.
     *
     * @param list<string> $revealedPrivatePlayerIds
     */
    private static function estimatesLineUpFromJson(null|string $json, string $playerId, array $revealedPrivatePlayerIds): null|LineUp
    {
        if ($json === null) {
            return null;
        }

        try {
            $decoded = Json::decode($json, true);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($decoded) || ($decoded['is_member'] ?? false) !== true || ($decoded['blocked'] ?? true) !== false) {
            return null;
        }

        $teamId = is_string($decoded['team_id'] ?? null) ? $decoded['team_id'] : null;

        $playerIds = [$playerId];
        $guests = 0;
        $members = [];

        foreach (is_array($decoded['members'] ?? null) ? $decoded['members'] : [] as $member) {
            if (!is_array($member)) {
                continue;
            }

            $memberId = is_string($member['player_id'] ?? null) ? $member['player_id'] : null;

            if ($memberId === null) {
                $guests++;
                $members[] = LineUpMember::guest(is_string($member['guest_name'] ?? null) ? $member['guest_name'] : '');

                continue;
            }

            $playerIds[] = $memberId;
            $code = is_string($member['code'] ?? null) ? $member['code'] : '';
            $masked = ($member['is_private'] ?? true) !== false && in_array($memberId, $revealedPrivatePlayerIds, true) === false;

            // Somebody private to the viewer and nothing solved together yet: no line-up, as in GetViewerLineUps (D7)
            if ($masked && is_string($decoded['last_together_at'] ?? null) === false) {
                return null;
            }

            $members[] = $masked
                ? LineUpMember::masked($code)
                : LineUpMember::player($memberId, $code, is_string($member['name'] ?? null) ? $member['name'] : null, is_string($member['avatar'] ?? null) ? $member['avatar'] : null, CountryCode::fromCode(is_string($member['country'] ?? null) ? $member['country'] : null));
        }

        if ($members === [] || ($teamId === null && count($members) !== ($decoded['people_count'] ?? null))) {
            return null;
        }

        return LineUp::create(
            teamId: $teamId,
            playerIds: $playerIds,
            guestCount: $guests,
            name: is_string($decoded['name'] ?? null) ? $decoded['name'] : null,
            members: $members,
            resultsTogether: is_int($decoded['times_count'] ?? null) ? $decoded['times_count'] : 0,
            lastTogetherAt: is_string($decoded['last_together_at'] ?? null) ? new DateTimeImmutable($decoded['last_together_at']) : null,
        );
    }

    public function isInReferralProgram(): bool
    {
        return $this->referralProgramJoinedAt !== null && !$this->referralProgramSuspended;
    }
}
