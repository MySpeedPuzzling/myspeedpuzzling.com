<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Doctrine\EstimatesLineUpPeopleDoctrineType;
use SpeedPuzzling\Web\Exceptions\CanNotFavoriteYourself;
use SpeedPuzzling\Web\Exceptions\CollectionCanNotBeDefault;
use SpeedPuzzling\Web\Exceptions\PlayerIsAlreadyInFavorites;
use SpeedPuzzling\Web\Exceptions\PlayerIsNotInFavorites;
use SpeedPuzzling\Web\Doctrine\SellSwapListSettingsDoctrineType;
use SpeedPuzzling\Web\Value\CollectionDisplayMode;
use SpeedPuzzling\Web\Exceptions\ListCanNotBeShared;
use SpeedPuzzling\Web\Value\CollectionColor;
use SpeedPuzzling\Web\Value\CollectionIcon;
use SpeedPuzzling\Web\Value\CollectionLook;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use SpeedPuzzling\Web\Value\ComparisonView;
use SpeedPuzzling\Web\Value\ContentDigestFrequency;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\EmailNotificationFrequency;
use SpeedPuzzling\Web\Value\EstimatesLineUpPeople;
use SpeedPuzzling\Web\Value\FeatureRequestEmails;
use SpeedPuzzling\Web\Value\LeaderboardChartView;
use SpeedPuzzling\Web\Value\LineUpKind;
use SpeedPuzzling\Web\Value\BirthYear;
use SpeedPuzzling\Web\Value\ClientDevice;
use SpeedPuzzling\Web\Value\MyDataColumns;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;
use SpeedPuzzling\Web\Value\SellSwapListSettings;
use SpeedPuzzling\Web\Value\StoreAccountToken;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;
use DateTimeImmutable;

#[Entity]
#[Index(columns: ['xp_total'])]
#[Index(columns: ['achievement_points'])]
#[Index(columns: ['karma'])]
class Player
{
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|Voucher $claimedDiscountVoucher = null;

    /**
     * The collection every collection picker preselects for this member (docs/features/collections/default-collection.md);
     * null = the system collection. Read side checks it against the request's choices (a lapsed membership, a puzzle
     * already in it), never trusts the foreign key alone.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|Collection $defaultCollection = null;
    /**
     * @var array<string>
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSON, options: ['default' => '[]'])]
    private array $favoritePlayers = [];

    /**
     * Which app or kind of web device the account was created on (docs/features/activity-analytics.md) - analytics only,
     * never shown. Null for accounts from before it was recorded and those not made by a person signing up.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 16, nullable: true, enumType: ClientDevice::class)]
    public null|ClientDevice $registeredFrom = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|string $country = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|string $city = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|string $avatar = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|string $facebook = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|string $instagram = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|string $twitch = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::TEXT, nullable: true)]
    public null|string $bio = null;

    /**
     * @deprecated Dead since announcement modals moved to player_modal_impression
     * (docs/features/announcement-modals.md). Nothing reads or writes it; the column stays mapped for one
     * release only, because the blue-green deploy keeps the previous build - which still selects it -
     * serving while this one migrates. Drop the property and the column in the next release.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => '0'])]
    public bool $modalDisplayed = false;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => '0'])]
    public bool $isAdmin = false;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => '0'])]
    public bool $isPrivate = false;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|string $stripeCustomerId = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|string $locale = null;

    /**
     * The player's IANA time zone (docs/features/player-timezone.md) - detected by the browser at sign-up or chosen in
     * the profile settings; null = not known yet. Only ever a value TimezoneIdentifier lists. Private data: never on
     * public pages nor in API v1.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 64, nullable: true)]
    public null|string $timezone = null;

    /**
     * The player's year of birth (docs/features/player-birth-year.md) - optional, chosen in the profile settings, null =
     * not given. Only ever a year BirthYear allows. Private: never shown nor shared; it exists only to place the player
     * into an age group (future filters and statistics), and only GetPlayerProfile::byUserId() - the owner's own row -
     * selects it. Never on public pages, in API v1 or in the sandbox copy, and our code never logs it (an error report of
     * a failed Edit profile request may hold the submitted form, like every other field).
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::SMALLINT, nullable: true)]
    public null|int $birthYear = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, enumType: CollectionVisibility::class, options: ['default' => 'private'])]
    public CollectionVisibility $puzzleCollectionVisibility = CollectionVisibility::Private;

    /**
     * The main collection's look - null = the look of "My puzzles" (CollectionLook::ofMainCollection())
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, nullable: true, enumType: CollectionIcon::class)]
    public null|CollectionIcon $collectionIcon = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, nullable: true, enumType: CollectionColor::class)]
    public null|CollectionColor $collectionColor = null;

    /**
     * The main collection's place among the player's collections, null = nothing was ever ordered (CollectionOrder)
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::INTEGER, nullable: true)]
    public null|int $mainCollectionPosition = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, enumType: CollectionVisibility::class, options: ['default' => 'private'])]
    public CollectionVisibility $unsolvedPuzzlesVisibility = CollectionVisibility::Private;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, enumType: CollectionVisibility::class, options: ['default' => 'private'])]
    public CollectionVisibility $wishListVisibility = CollectionVisibility::Private;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: SellSwapListSettingsDoctrineType::NAME, nullable: true)]
    public null|SellSwapListSettings $sellSwapListSettings = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, enumType: CollectionVisibility::class, options: ['default' => 'private'])]
    public CollectionVisibility $lendBorrowListVisibility = CollectionVisibility::Private;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, enumType: CollectionVisibility::class, options: ['default' => 'private'])]
    public CollectionVisibility $solvedPuzzlesVisibility = CollectionVisibility::Private;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => true])]
    public bool $allowDirectMessages = true;

    // "Others can start a stopwatch with me" (docs/features/stopwatch.md "The invitation"): rules the message, not the list
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => true])]
    public bool $allowStopwatchInvitations = true;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::INTEGER, options: ['default' => 0])]
    public int $ratingCount = 0;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DECIMAL, precision: 3, scale: 2, nullable: true)]
    public null|string $averageRating = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => false])]
    public bool $messagingMuted = false;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $messagingMutedUntil = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => false])]
    public bool $marketplaceBanned = false;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => true])]
    public bool $emailNotificationsEnabled = true;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, enumType: EmailNotificationFrequency::class, options: ['default' => '24_hours'])]
    public EmailNotificationFrequency $emailNotificationFrequency = EmailNotificationFrequency::TwentyFourHours;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => true])]
    public bool $newsletterEnabled = true;

    // The "Your results" e-mail about results saved twice (docs/features/duplicate-results.md) - neither the
    // newsletter nor the chat digest, so only this switch decides it
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => true])]
    public bool $resultEmailsEnabled = true;

    // E-mails when a feature request is completed or declined (docs/features/feature-requests.md)
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, enumType: FeatureRequestEmails::class, options: ['default' => 'upvoted'])]
    public FeatureRequestEmails $featureRequestEmails = FeatureRequestEmails::Upvoted;

    // The e-mail naming who sent "I'd like to puzzle with you" (docs/features/partner-finder.md) - the in-app
    // notification is sent either way
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => true])]
    public bool $partnerFinderEmails = true;

    // The e-mail naming who asks to borrow puzzles from the player's collection (docs/features/wishlist-availability.md)
    // - the in-app notification is sent either way
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => true])]
    public bool $borrowRequestEmails = true;

    // The e-mail naming who asks for puzzles of the player's sell/swap list (docs/features/marketplace/12-listing-requests.md)
    // - the in-app notification is sent either way
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => true])]
    public bool $listingRequestEmails = true;

    // The e-mail saying an "Add" of the player's spreadsheet import is done (docs/features/data-import/adding.md) - the
    // in-app notification is sent either way
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => true])]
    public bool $importEmails = true;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, enumType: ContentDigestFrequency::class, options: ['default' => 'weekly'])]
    public ContentDigestFrequency $contentDigestFrequency = ContentDigestFrequency::Weekly;

    /**
     * "Show new photos to others" (Edit profile, docs/features/result-photos.md): only pre-sets the "Show to others"
     * switch of the add/edit form - never read when a page shows photos (no result_media row = private)
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => false])]
    public bool $showNewResultPhotos = false;

    /**
     * "Show my partners' photos on my profile" (Settings → Privacy, docs/features/result-photos.md): off = every pair/team
     * result somebody else added is left out of this player's profile photos and photo link for everybody outside the
     * result, as if each were hidden with the eye (ProfileHiddenResultPhotos). Those rows stay as they are.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => true])]
    public bool $showPartnersPhotosOnProfile = true;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => false])]
    public bool $streakOptedOut = false;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => false])]
    public bool $rankingOptedOut = false;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => false])]
    public bool $timePredictionsOptedOut = false;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, enumType: CollectionDisplayMode::class, options: ['default' => 'off'])]
    public CollectionDisplayMode $collectionDisplayMode = CollectionDisplayMode::Off;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, enumType: LeaderboardChartView::class, options: ['default' => 'distribution'])]
    public LeaderboardChartView $leaderboardChartView = LeaderboardChartView::Distribution;

    // How a comparison of 3+ subjects lists its puzzles (docs/features/player-comparison.md)
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, enumType: ComparisonView::class, options: ['default' => 'table'])]
    public ComparisonView $comparisonView = ComparisonView::Table;

    // "Estimates for" (docs/features/pair-team-predictions/README.md D4): the pair/team whose time estimates the lists
    // show; null = Solo. Always a team the player is in (ChangeEstimatesLineUpHandler); a team removed = Solo again
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|PuzzlingTeam $estimatesLineUpTeam = null;

    // The same choice for people who have never solved together ("Choose people…"); either this or the team is set, never both
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: EstimatesLineUpPeopleDoctrineType::NAME, nullable: true)]
    public null|EstimatesLineUpPeople $estimatesLineUpPeople = null;

    // The tab the puzzle page's estimate card opens on (docs/features/pair-team-predictions/README.md "Which tab opens");
    // null = never chosen
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, length: 8, nullable: true, enumType: LineUpKind::class)]
    public null|LineUpKind $estimateCardTab = null;

    // When it was chosen: a link that asks for a tab gives way to a choice made after it (EstimateCardRequest::isOver())
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $estimateCardTabChosenAt = null;

    /**
     * The columns the player switched off in "My data", per tab (Value\MyDataColumns, docs/features/my-data.md);
     * null = never chose any.
     *
     * @var null|array<string, list<string>>
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    public null|array $myDataColumns = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|DateTimeImmutable $fairUsePolicyAcceptedAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $referralProgramJoinedAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => false])]
    public bool $referralProgramSuspended = false;

    /**
     * Community moderator: reviews puzzle change and merge requests without being
     * an admin (PuzzleModerationVoter). Null = not a moderator; the date is when
     * an admin granted the role (docs/features/community-moderators.md)
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $moderatorSince = null;

    /**
     * Two of the player's claims of imported event results were removed as wrong (somebody of the team, the organizer
     * or an admin said "not on our team") - no more claims until an admin clears it
     * (docs/features/event-results-import/README.md "Gates")
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $eventClaimsBlockedAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::INTEGER, options: ['default' => 0])]
    public int $xpTotal = 0;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::SMALLINT, options: ['default' => 1])]
    public int $level = 1;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => false])]
    public bool $experienceSystemOptedOut = false;

    /**
     * Denormalized Achievement Points — SUM of BadgeTier::points() over every earned
     * badge row. Maintained (and self-healed on each evaluation) by BadgeEvaluator,
     * the only badge write path; AP never decreases by design.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::INTEGER, options: ['default' => 0])]
    public int $achievementPoints = 0;

    /**
     * Denormalized karma (docs/features/karma.md) - a cache of KarmaDerivation, written only by KarmaRecalculator's
     * set-based UPDATE (never through this entity). Admins stay at 0.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::INTEGER, options: ['default' => 0])]
    public int $karma = 0;

    /**
     * "Hide my karma" (docs/features/karma.md): no chip, left out of the karma list - the contributions still count
     * and the total is still kept, so switching it back shows everything again
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => false])]
    public bool $karmaOptedOut = false;

    /**
     * "Hide my achievements" (docs/features/opt-out.md): no achievements anywhere for anybody, owner included - not on
     * the Achievement Points list nor the lists of who earned one. The tiers still count and are kept, so switching it
     * back shows everything again
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => false])]
    public bool $achievementsOptedOut = false;

    /**
     * "Hide comments" (docs/features/home-feed/phase-4-comments.md "The opt-out rules"): no comments UI anywhere for
     * this player, no bell row or push about them, and their own results take no new comments from others. Nothing is
     * deleted - switching it back restores everything
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => false])]
    public bool $commentsOptedOut = false;

    /**
     * "Hide applause" (docs/features/home-feed/phase-4-comments.md "The opt-out rules"): the same for applause - never
     * "Someone was faster than you" nor the story Share (D-faster)
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => false])]
    public bool $reactionsOptedOut = false;

    /**
     * The account token of in-app store purchases (StoreAccountToken, H §10.1): a UUIDv5 of the player id, stored so the
     * stores' notifications go token → player by this unique index. Filled by EnsureStoreAccountToken on first use,
     * never by a backfill.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: UuidType::NAME, unique: true, nullable: true)]
    public null|UuidInterface $storeAccountToken = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(unique: true)]
        public string $code,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(unique: true, nullable: true)]
        public null|string $userId,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(nullable: true)]
        public null|string $name,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public \DateTimeImmutable $registeredAt,
    ) {
    }

    /**
     * Idempotent: the token is derived from the id, so it never changes once set.
     */
    public function ensureStoreAccountToken(): UuidInterface
    {
        return $this->storeAccountToken ??= StoreAccountToken::forPlayer($this->id);
    }

    public function changeProfile(
        null|string $name,
        null|string $city,
        null|string $country,
        null|string $avatar,
        null|string $bio,
        null|string $facebook,
        null|string $instagram,
        null|string $twitch,
    ): void {
        $this->name = $name;
        $this->city = $city;
        $this->country = $country;
        $this->avatar = $avatar;
        $this->bio = $bio;
        $this->facebook = $facebook;
        $this->instagram = $instagram;
        $this->twitch = $twitch;
    }

    public function changeAvatar(string $avatar): void
    {
        $this->avatar = $avatar;
    }

    /**
     * @throws CanNotFavoriteYourself
     * @throws PlayerIsAlreadyInFavorites
     */
    public function addFavoritePlayer(Player $favoritePlayer): void
    {
        if ($favoritePlayer->id->equals($this->id)) {
            throw new CanNotFavoriteYourself();
        }

        if (in_array($favoritePlayer->id->toString(), $this->favoritePlayers, true)) {
            throw new PlayerIsAlreadyInFavorites();
        }

        $this->favoritePlayers[] = $favoritePlayer->id->toString();
    }

    /**
     * @throws PlayerIsNotInFavorites
     */
    public function removeFavoritePlayer(Player $favoritePlayer): void
    {
        $key = array_search($favoritePlayer->id->toString(), $this->favoritePlayers, true);

        if ($key === false) {
            throw new PlayerIsNotInFavorites();
        }

        unset($this->favoritePlayers[$key]);

        $this->favoritePlayers = array_values($this->favoritePlayers);
    }

    /**
     * @return array<string>
     */
    public function favoritePlayerIds(): array
    {
        return $this->favoritePlayers;
    }

    public function discardFavoritePlayerId(string $playerId): bool
    {
        $key = array_search($playerId, $this->favoritePlayers, true);

        if ($key === false) {
            return false;
        }

        unset($this->favoritePlayers[$key]);
        $this->favoritePlayers = array_values($this->favoritePlayers);

        return true;
    }

    public function updateStripeCustomerId(string $stripeCustomerId): void
    {
        $this->stripeCustomerId = $stripeCustomerId;
    }

    /**
     * "Add your country" (docs/features/players-page/README.md): the one-field way to the same column the edit-profile
     * form writes, so the player shows up on their country's pages and counts in the Country Cup.
     */
    public function changeCountry(CountryCode $country): void
    {
        $this->country = $country->name;
    }

    public function changeLocale(string $locale): void
    {
        $this->locale = $locale;
    }

    /**
     * The player's own choice (profile settings) - null clears it. Anything TimezoneIdentifier does not list is refused.
     */
    /**
     * Set once, by the sign-up itself (or the one-off backfill from the sign-in log) - never changed later.
     */
    public function registeredOn(ClientDevice $device): void
    {
        $this->registeredFrom ??= $device;
    }

    public function changeTimezone(null|string $timezone): void
    {
        if ($timezone !== null && TimezoneIdentifier::isListed($timezone) === false) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a listed time zone.', $timezone));
        }

        $this->timezone = $timezone;
    }

    /**
     * @param null|int $birthYear null removes it (the player withdraws the consent the year was given with)
     */
    public function changeBirthYear(null|int $birthYear, DateTimeImmutable $now): void
    {
        if ($birthYear !== null && BirthYear::isAllowed($birthYear, $now) === false) {
            throw new \InvalidArgumentException(sprintf('%d is not an allowed year of birth.', $birthYear));
        }

        $this->birthYear = $birthYear;
    }

    /**
     * What a browser detected: only fills an empty value, never overwrites what the player chose.
     *
     * @return bool whether the value was filled
     */
    public function fillDetectedTimezone(string $timezone): bool
    {
        if ($this->timezone !== null) {
            return false;
        }

        $this->changeTimezone($timezone);

        return true;
    }

    public function changeCode(string $code): void
    {
        $this->code = strtolower($code);
    }

    public function changeProfileVisibility(bool $isPrivate): void
    {
        $this->isPrivate = $isPrivate;
    }

    public function acceptFairUsePolicy(DateTimeImmutable $now): void
    {
        $this->fairUsePolicyAcceptedAt = $now;
    }

    public function hasFairUsePolicyAccepted(): bool
    {
        return $this->fairUsePolicyAcceptedAt !== null;
    }

    public function changePuzzleCollectionVisibility(CollectionVisibility $visibility): void
    {
        $this->puzzleCollectionVisibility = $visibility;
    }

    public function placeMainCollection(int $position): void
    {
        $this->mainCollectionPosition = $position;
    }

    public function changeMainCollectionLook(null|CollectionIcon $icon, null|CollectionColor $color): void
    {
        [$this->collectionIcon, $this->collectionColor] = CollectionLook::stored(CollectionType::Owned, $icon, $color);
    }

    /**
     * @throws ListCanNotBeShared
     */
    public function changeUnsolvedPuzzlesVisibility(CollectionVisibility $visibility): void
    {
        self::refuseShared($visibility);
        $this->unsolvedPuzzlesVisibility = $visibility;
    }

    /**
     * @throws ListCanNotBeShared
     */
    public function changeWishListVisibility(CollectionVisibility $visibility): void
    {
        self::refuseShared($visibility);
        $this->wishListVisibility = $visibility;
    }

    public function changeSellSwapListSettings(SellSwapListSettings $settings): void
    {
        $this->sellSwapListSettings = $settings;
    }

    /**
     * @throws ListCanNotBeShared
     */
    public function changeLendBorrowListVisibility(CollectionVisibility $visibility): void
    {
        self::refuseShared($visibility);
        $this->lendBorrowListVisibility = $visibility;
    }

    /**
     * @throws ListCanNotBeShared
     */
    public function changeSolvedPuzzlesVisibility(CollectionVisibility $visibility): void
    {
        self::refuseShared($visibility);
        $this->solvedPuzzlesVisibility = $visibility;
    }

    /**
     * The four lists keep public / private - "Only people I choose" is for collections only (the column holds the
     * same enum, so the refusal lives here).
     */
    private static function refuseShared(CollectionVisibility $visibility): void
    {
        if ($visibility === CollectionVisibility::Shared) {
            throw new ListCanNotBeShared();
        }
    }

    public function claimDiscountVoucher(Voucher $voucher): void
    {
        $this->claimedDiscountVoucher = $voucher;
    }

    public function clearClaimedDiscountVoucher(): void
    {
        $this->claimedDiscountVoucher = null;
    }

    public function changeAllowDirectMessages(bool $allow): void
    {
        $this->allowDirectMessages = $allow;
    }

    public function changeAllowStopwatchInvitations(bool $allow): void
    {
        $this->allowStopwatchInvitations = $allow;
    }

    public function updateRatingStats(int $count, null|string $average): void
    {
        $this->ratingCount = $count;
        $this->averageRating = $average;
    }

    public function muteMessaging(DateTimeImmutable $until): void
    {
        $this->messagingMuted = true;
        $this->messagingMutedUntil = $until;
    }

    public function unmuteMessaging(): void
    {
        $this->messagingMuted = false;
        $this->messagingMutedUntil = null;
    }

    public function banFromMarketplace(): void
    {
        $this->marketplaceBanned = true;
    }

    public function liftMarketplaceBan(): void
    {
        $this->marketplaceBanned = false;
    }

    public function changeEmailNotificationsEnabled(bool $enabled): void
    {
        $this->emailNotificationsEnabled = $enabled;
    }

    public function changeEmailNotificationFrequency(EmailNotificationFrequency $frequency): void
    {
        $this->emailNotificationFrequency = $frequency;
    }

    public function changeNewsletterEnabled(bool $enabled): void
    {
        $this->newsletterEnabled = $enabled;
    }

    public function changeResultEmailsEnabled(bool $enabled): void
    {
        $this->resultEmailsEnabled = $enabled;
    }

    public function changeFeatureRequestEmails(FeatureRequestEmails $featureRequestEmails): void
    {
        $this->featureRequestEmails = $featureRequestEmails;
    }

    public function changePartnerFinderEmails(bool $enabled): void
    {
        $this->partnerFinderEmails = $enabled;
    }

    public function changeBorrowRequestEmails(bool $enabled): void
    {
        $this->borrowRequestEmails = $enabled;
    }

    public function changeListingRequestEmails(bool $enabled): void
    {
        $this->listingRequestEmails = $enabled;
    }

    public function changeImportEmails(bool $enabled): void
    {
        $this->importEmails = $enabled;
    }

    public function changeContentDigestFrequency(ContentDigestFrequency $frequency): void
    {
        $this->contentDigestFrequency = $frequency;
    }

    public function changeShowNewResultPhotos(bool $show): void
    {
        $this->showNewResultPhotos = $show;
    }

    public function changeShowPartnersPhotosOnProfile(bool $show): void
    {
        $this->showPartnersPhotosOnProfile = $show;
    }

    public function changeStreakOptedOut(bool $optedOut): void
    {
        $this->streakOptedOut = $optedOut;
    }

    public function changeRankingOptedOut(bool $optedOut): void
    {
        $this->rankingOptedOut = $optedOut;
    }

    public function changeTimePredictionsOptedOut(bool $optedOut): void
    {
        $this->timePredictionsOptedOut = $optedOut;
    }

    /**
     * null = back to the system collection
     *
     * @throws CollectionCanNotBeDefault a list of puzzles the player does not (necessarily) have - the default is where
     *                                   new puzzles go
     */
    public function changeDefaultCollection(null|Collection $collection): void
    {
        if (OwnedCollectionItem::in($collection?->type, $collection?->organization !== null) === false) {
            throw new CollectionCanNotBeDefault();
        }

        $this->defaultCollection = $collection;
    }

    /**
     * The collection is going away, or stops counting as owned (Collection::changeType()): the pickers fall back to the
     * system collection
     */
    public function forgetDefaultCollection(Collection $collection): void
    {
        if ($this->defaultCollection !== null && $this->defaultCollection->id->equals($collection->id)) {
            $this->defaultCollection = null;
        }
    }

    public function changeCollectionDisplayMode(CollectionDisplayMode $mode): void
    {
        $this->collectionDisplayMode = $mode;
    }

    /**
     * The puzzle page's card follows the latest choice: Solo chosen here is its Solo tab, a pair/team is the tab of that
     * line-up (read from it, so a removed or blocked one counts as not chosen)
     */
    public function changeEstimatesLineUp(null|PuzzlingTeam $team, DateTimeImmutable $now): void
    {
        $this->estimatesLineUpTeam = $team;
        $this->estimatesLineUpPeople = null;
        $this->estimateCardTab = $team === null ? LineUpKind::Solo : null;
        $this->estimateCardTabChosenAt = $now;
    }

    /**
     * People who have never solved together ("Choose people…") - instead of a team, never next to one
     */
    public function chooseEstimatesLineUpPeople(EstimatesLineUpPeople $people, DateTimeImmutable $now): void
    {
        $this->changeEstimatesLineUp(null, $now);
        $this->estimatesLineUpPeople = $people;
        $this->estimateCardTab = null;
    }

    public function changeEstimateCardTab(LineUpKind $tab, DateTimeImmutable $now): void
    {
        $this->estimateCardTab = $tab;
        $this->estimateCardTabChosenAt = $now;
    }

    public function changeLeaderboardChartView(LeaderboardChartView $view): void
    {
        $this->leaderboardChartView = $view;
    }

    public function changeComparisonView(ComparisonView $view): void
    {
        $this->comparisonView = $view;
    }

    public function changeMyDataColumns(MyDataColumns $columns): void
    {
        $this->myDataColumns = $columns->toStored();
    }

    public function changeExperienceSystemOptedOut(bool $optedOut): void
    {
        $this->experienceSystemOptedOut = $optedOut;
    }

    public function changeKarmaOptedOut(bool $optedOut): void
    {
        $this->karmaOptedOut = $optedOut;
    }

    public function changeAchievementsOptedOut(bool $optedOut): void
    {
        $this->achievementsOptedOut = $optedOut;
    }

    public function changeCommentsOptedOut(bool $optedOut): void
    {
        $this->commentsOptedOut = $optedOut;
    }

    public function changeReactionsOptedOut(bool $optedOut): void
    {
        $this->reactionsOptedOut = $optedOut;
    }

    /**
     * Called exclusively by the XP ledger — xpTotal must always equal the sum of the
     * player's xp_entry amounts, and level must match LevelTable::levelForXp(xpTotal).
     */
    public function updateExperience(int $xpTotal, int $level): void
    {
        $this->xpTotal = $xpTotal;
        $this->level = $level;
    }

    /**
     * Called exclusively by BadgeEvaluator with the absolute recomputed total —
     * setting (not incrementing) makes every evaluation run self-healing.
     */
    public function updateAchievementPoints(int $achievementPoints): void
    {
        $this->achievementPoints = $achievementPoints;
    }

    public function joinReferralProgram(DateTimeImmutable $now): void
    {
        $this->referralProgramJoinedAt = $now;
        $this->referralProgramSuspended = false;
    }

    public function isInReferralProgram(): bool
    {
        return $this->referralProgramJoinedAt !== null && !$this->referralProgramSuspended;
    }

    public function suspendFromReferralProgram(): void
    {
        $this->referralProgramSuspended = true;
    }

    public function unsuspendFromReferralProgram(): void
    {
        $this->referralProgramSuspended = false;
    }

    public function grantModeratorRole(DateTimeImmutable $now): void
    {
        // Granting twice keeps the original date
        $this->moderatorSince ??= $now;
    }

    public function blockEventClaims(DateTimeImmutable $now): void
    {
        $this->eventClaimsBlockedAt ??= $now;
    }

    public function unblockEventClaims(): void
    {
        $this->eventClaimsBlockedAt = null;
    }

    public function revokeModeratorRole(): void
    {
        $this->moderatorSince = null;
    }

    public function isModerator(): bool
    {
        return $this->moderatorSince !== null;
    }

    public function isMessagingMuted(DateTimeImmutable $now): bool
    {
        if (!$this->messagingMuted) {
            return false;
        }

        if ($this->messagingMutedUntil !== null && $this->messagingMutedUntil < $now) {
            return false;
        }

        return true;
    }
}
