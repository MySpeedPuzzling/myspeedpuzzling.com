<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component;

use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CompetitionNotEligibleForMarketplace;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Query\GetEventsWithSellersGoing;
use SpeedPuzzling\Web\Query\GetMarketplaceEvents;
use SpeedPuzzling\Web\Query\GetMarketplaceListings;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Results\EventWithSellersGoing;
use SpeedPuzzling\Web\Results\MarketplaceEvent;
use SpeedPuzzling\Web\Results\MarketplaceListingsCount;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Results\MarketplaceListingItem;
use SpeedPuzzling\Web\Services\Insights\ResolveListEstimates;
use SpeedPuzzling\Web\Results\LineUpEstimates;
use SpeedPuzzling\Web\Results\PersonalEstimates;
use SpeedPuzzling\Web\Services\RequestedKeptRows;
use SpeedPuzzling\Web\Services\ResolveDifficultyTiers;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\DifficultyFilter;
use SpeedPuzzling\Web\Value\DifficultyTier;
use SpeedPuzzling\Web\Value\FilterPill;
use SpeedPuzzling\Web\Value\KeptRows;
use SpeedPuzzling\Web\Value\ListingType;
use SpeedPuzzling\Web\Value\PiecesRange;
use SpeedPuzzling\Web\Value\PuzzleCondition;
use SpeedPuzzling\Web\Value\RememberedFilters;
use SpeedPuzzling\Web\Value\ShowAll;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PreReRender;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\TwigComponent\Attribute\PostMount;

#[AsLiveComponent]
final class MarketplaceListing
{
    use DefaultActionTrait;
    use RemembersFilters;

    public const int PER_PAGE = 21;

    #[LiveProp(writable: true, url: true)]
    public string $search = '';

    #[LiveProp(writable: true, url: true)]
    public string $manufacturer = '';

    /** One artist's puzzles (docs/features/artists/README.md "Filters") - an artist id, '' = any */
    #[LiveProp(writable: true, url: true)]
    public string $artist = '';

    #[LiveProp(writable: true, url: true)]
    public null|int $piecesMin = null;

    #[LiveProp(writable: true, url: true)]
    public null|int $piecesMax = null;

    /**
     * The piece-count chip (a PiecesRange param) - only a way to set the two
     * bounds above, which stay the source of truth (and the URL).
     */
    #[LiveProp(writable: true, onUpdated: 'onPiecesUpdated')]
    public null|string $pieces = null;

    #[LiveProp(writable: true, url: true)]
    public string $listingType = '';

    #[LiveProp(writable: true, url: true)]
    public null|float $priceMin = null;

    #[LiveProp(writable: true, url: true)]
    public null|float $priceMax = null;

    #[LiveProp(writable: true, url: true)]
    public string $condition = '';

    #[LiveProp(writable: true, url: true)]
    public bool $shipToMyCountry = false;

    #[LiveProp(writable: true, url: true)]
    public string $sellerCountry = '';

    #[LiveProp(writable: true, url: true)]
    public string $sort = 'newest';

    #[LiveProp(writable: true, url: true)]
    public bool $myOffers = false;

    /** Only puzzles on the signed-in player's wishlist (docs/features/wishlist-availability.md) - ignored for guests */
    #[LiveProp(writable: true, url: true)]
    public bool $onMyWishlist = false;

    /**
     * Difficulty chips (members): tier values as strings, "0" = not rated yet (Value\DifficultyFilter)
     *
     * @var list<string>
     */
    #[LiveProp(writable: true, url: true)]
    public array $difficulty = [];

    /**
     * "Pick up at an event" (docs/features/marketplace/11-events.md): a marketplace event's competition id - the
     * going sellers' listings only, bringing first, shipping filters off. Anything that is not a marketplace event
     * counts as no event (getChosenEvent()).
     */
    #[LiveProp(writable: true, url: true)]
    public string $event = '';

    /** With an event: only the listings the sellers are bringing */
    #[LiveProp(writable: true, url: true)]
    public bool $onlyBringing = false;

    #[LiveProp(writable: true)]
    public string $puzzleId = '';

    #[LiveProp(writable: true)]
    public int $page = 1;

    #[LiveProp]
    public string $filterHash = '';

    /**
     * The overview the page controller already loaded for puzzleId - saves reloading it for the
     * first render. Not a LiveProp: re-renders load it (once) themselves.
     */
    public null|PuzzleOverview $puzzleOverview = null;

    /** @var null|array<MarketplaceListingItem> */
    private null|array $cachedItems = null;

    private null|MarketplaceListingsCount $cachedCounts = null;

    /** @var null|list<array{artist_id: string, artist_name: string, listing_count: int}> */
    private null|array $cachedArtists = null;

    /** @var null|array<array{manufacturer_id: string, manufacturer_name: string, manufacturer_logo: null|string, listing_count: int}> */
    private null|array $cachedManufacturers = null;

    // visiblePuzzleId() asks the database - once per render (the component is created anew for every render; a
    // re-render resets it in preReRender(), as the puzzle filter may have changed)
    private bool $visiblePuzzleIdResolved = false;

    private null|string $visiblePuzzleId = null;

    /** @var null|list<EventWithSellersGoing> */
    private null|array $cachedEventChoices = null;

    private bool $chosenEventResolved = false;

    private null|MarketplaceEvent $chosenEvent = null;

    private bool $filteredPuzzleOverviewLoaded = false;

    private null|PuzzleOverview $filteredPuzzleOverview = null;

    /** @var null|array<string, DifficultyTier> */
    private null|array $cachedDifficultyTiers = null;

    private bool $difficultyTiersResolved = false;

    private null|PersonalEstimates|LineUpEstimates $cachedEstimates = null;

    private bool $estimatesResolved = false;

    /** The rows of one answer of marketplace_offers. The page itself shows them all from the first: `page` */
    private int $offset = 0;

    private null|int $limit = null;

    public function __construct(
        readonly private GetMarketplaceListings $getMarketplaceListings,
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private UrlGeneratorInterface $urlGenerator,
        readonly private TranslatorInterface $translator,
        readonly private ResolveDifficultyTiers $resolveDifficultyTiers,
        readonly private GetEventsWithSellersGoing $getEventsWithSellersGoing,
        readonly private GetMarketplaceEvents $getMarketplaceEvents,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private ResolveListEstimates $resolveListEstimates,
        readonly private RequestedKeptRows $requestedKeptRows,
    ) {
    }

    public function onPiecesUpdated(): void
    {
        $range = PiecesRange::parse($this->pieces);
        $this->piecesMin = $range?->minPieces;
        $this->piecesMax = $range?->maxPieces;
    }

    // Before normalizePieces(), which then checks them. Back's request has the size of the list that was left instead
    #[PostMount(priority: 10)]
    public function openAsLastTime(): void
    {
        $this->fromTheRequest = $this->requestedKeptRows->remembered('marketplace');
        $this->takeFiltersFromLastTime();
    }

    #[PostMount]
    public function normalizePieces(): void
    {
        $range = PiecesRange::fromBounds($this->piecesMin, $this->piecesMax);
        $this->piecesMin = $range?->minPieces;
        $this->piecesMax = $range?->maxPieces;
        $this->pieces = $range?->toParam();
        // Comes from the URL as well
        $this->difficulty = DifficultyFilter::normalize($this->difficulty);
        $this->event = strtolower(trim($this->event));

        // Comes from the URL as well: an artist the select does not offer (no published listing names it, unknown, a
        // secret puzzle's) is no filter - the select could not show it, and the browser would pick another artist
        $this->artist = strtolower(trim($this->artist));

        if ($this->artist !== '' && in_array($this->artist, array_column($this->getArtists(), 'artist_id'), true) === false) {
            $this->artist = '';
        }

        // The same for a brand without a published listing and for words the choices do not know. "Sell / Swap" is no
        // choice any more: Sell and Swap both find it, so an old address with it shows every offer
        if ($this->manufacturer !== '' && in_array($this->manufacturer, array_column($this->getManufacturers(), 'manufacturer_id'), true) === false) {
            $this->manufacturer = '';
        }

        if (in_array($this->getListingTypeEnum(), [null, ListingType::Both], true)) {
            $this->listingType = '';
        }

        if ($this->getConditionEnum() === null) {
            $this->condition = '';
        }

        if ($this->sellerCountry !== '' && CountryCode::fromCode($this->sellerCountry) === null) {
            $this->sellerCountry = '';
        }

        // Members only, dropped before anything reads them
        if ($this->isMember() === false) {
            $this->difficulty = [];
        } else {
            // No filter of members: "Manage my offers" shows them all, the unpublished ones too
            $this->myOffers = false;
        }

        // Sorting by difficulty is members-only, like the difficulty filter
        if (in_array($this->sort, GetMarketplaceListings::DIFFICULTY_SORTS, true) && $this->isMember() === false) {
            $this->sort = 'newest';
        }
    }

    // Back: as many rows as were shown, of the same list only. After normalizePieces(): the filters are in the list's key
    #[PostMount(priority: -10)]
    public function openAsItWasLeft(): void
    {
        $kept = $this->requestedKeptRows->of('marketplace');
        // From the start: `page` grows in the browser, and the first render after that may be of another list
        $this->filterHash = $this->computeFilterHash();

        if ($kept !== null && $kept->list === $this->filterHash) {
            $this->page = max(1, (int) ceil($kept->rows / self::PER_PAGE));
            $this->openedList = $kept->asLastTime ? $kept->list : '';
        }

        $this->sayWhetherItIsAsLastTime();
    }

    /**
     * What Back asks for again, null while nothing more was shown and no line about last time stands there (assets/kept_rows.js)
     */
    public function getKeptRows(): null|string
    {
        return $this->page > 1 || $this->isAsLastTime() ? $this->rowsToKeep() : null;
    }

    /**
     * The same after the next rows came, said by their own answer
     */
    public function rowsToKeep(): string
    {
        return new KeptRows($this->listNow(), $this->page * self::PER_PAGE, asLastTime: $this->isAsLastTime())->attribute('marketplace');
    }

    /**
     * Only the offers after the first $offset, of the list an address describes: "Show more" brings these and leaves the ones that
     * are shown alone (Controller\Marketplace\MarketplaceOffersController)
     *
     * @param array<mixed> $query as getNextOffersUrl() writes it, checked like any address
     *
     * @return bool false: the address is of another list than this viewer has now
     */
    public function openNextOffers(array $query): bool
    {
        $address = RememberedFilters::ofAddress($query);
        $this->takeFilters($address);
        $this->search = $address->text('search');
        $this->event = $address->text('event');
        $this->onlyBringing = $address->isOn('onlyBringing');
        $this->puzzleId = $address->text('puzzleId');
        $this->normalizePieces();

        $this->offset = min($address->wholeNumber('offset') ?? 0, $this->getResultCount());
        $this->limit = $address->isOn('all') && $this->getResultCount() <= ShowAll::UP_TO ? ShowAll::UP_TO : self::PER_PAGE;
        $isSameList = in_array($address->textOrNull('list'), [null, $this->nameOfTheList()], true);
        $shown = $isSameList ? $this->getShownCount() : $this->offset + $this->rowsAsked();
        $this->page = max(1, (int) ceil($shown / self::PER_PAGE));

        return $isSameList;
    }

    /**
     * What the address says is not the whole list: some filters are only for somebody signed in, or for members
     */
    private function nameOfTheList(): string
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        return substr(hash('sha256', serialize([$this->whatTheAddressSays(), $this->puzzleId, $viewer?->playerId, $viewer?->activeMembership])), 0, 12);
    }

    public function getShownCount(): int
    {
        return $this->offset + count($this->getItems());
    }

    public function getNextOffersUrl(bool $all = false): string
    {
        return $this->urlGenerator->generate('marketplace_offers', [
            ...$this->whatTheAddressSays(),
            ...($this->puzzleId !== '' ? ['puzzleId' => $this->puzzleId] : []),
            'list' => $this->nameOfTheList(),
            'offset' => $this->getShownCount(),
            ...($all ? ['all' => 1] : []),
        ]);
    }

    private function takeFiltersFromLastTime(): void
    {
        $kept = $this->takeWhatWasRemembered();

        if ($kept !== null) {
            $this->takeFilters($kept);
        }
    }

    private function takeFilters(RememberedFilters $kept): void
    {
        $this->manufacturer = $kept->text('manufacturer');
        $this->artist = $kept->text('artist');
        $this->piecesMin = $kept->wholeNumber('piecesMin');
        $this->piecesMax = $kept->wholeNumber('piecesMax');
        $this->listingType = $kept->text('listingType');
        $this->priceMin = $kept->number('priceMin');
        $this->priceMax = $kept->number('priceMax');
        $this->condition = $kept->text('condition');
        $this->shipToMyCountry = $kept->isOn('shipToMyCountry');
        $this->sellerCountry = $kept->text('sellerCountry');
        $this->sort = $kept->textOrNull('sort') ?? 'newest';
        $this->myOffers = $kept->isOn('myOffers');
        $this->onMyWishlist = $kept->isOn('onMyWishlist');
        $this->difficulty = $kept->texts('difficulty');
    }

    private function rememberedAs(): string
    {
        return 'marketplace';
    }

    // The offers of one puzzle are another page: whole, and nothing chosen there is kept
    private function rememberedFor(): null|string
    {
        return $this->puzzleId === '' ? $this->retrieveLoggedUserProfile->getProfile()?->playerId : null;
    }

    private function listNow(): string
    {
        return $this->computeFilterHash();
    }

    private function isSearched(): bool
    {
        return trim($this->search) !== '';
    }

    /**
     * Not the event: it is for one trip. Nor an order that a search alone has
     *
     * @return array<string, mixed>
     */
    private function filtersToRemember(): array
    {
        $filters = $this->filtersInTheAddress();

        if ($this->sort === 'relevance') {
            unset($filters['sort']);
        }

        return $filters;
    }

    #[PreReRender]
    public function preReRender(): void
    {
        $this->takeFiltersFromLastTime();
        $this->normalizePieces();
        $this->cachedItems = null;
        $this->cachedCounts = null;
        $this->visiblePuzzleIdResolved = false;
        $this->visiblePuzzleId = null;
        $this->chosenEventResolved = false;
        $this->chosenEvent = null;
        $this->filteredPuzzleOverviewLoaded = false;
        $this->filteredPuzzleOverview = null;
        $this->cachedDifficultyTiers = null;
        $this->difficultyTiersResolved = false;
        $this->cachedEstimates = null;
        $this->estimatesResolved = false;

        $currentHash = $this->computeFilterHash();

        if ($this->filterHash !== '' && $this->filterHash !== $currentHash) {
            $this->page = 1;
        }

        $this->filterHash = $currentHash;
        $this->sayWhetherItIsAsLastTime();
    }

    /**
     * @return array<MarketplaceListingItem>
     */
    public function getItems(): array
    {
        if ($this->cachedItems !== null) {
            return $this->cachedItems;
        }

        $this->cachedItems = $this->getMarketplaceListings->search(
            searchTerm: $this->search !== '' ? $this->search : null,
            manufacturerId: $this->manufacturer !== '' ? $this->manufacturer : null,
            piecesMin: $this->piecesMin,
            piecesMax: $this->piecesMax,
            listingType: $this->getListingTypeEnum(),
            priceMin: $this->priceMin,
            priceMax: $this->priceMax,
            condition: $this->getConditionEnum(),
            shipsToCountry: $this->getShipsToCountry(),
            sellerCountry: $this->getSellerCountry(),
            sellerId: $this->getMyOffersSellerId(),
            puzzleId: $this->visiblePuzzleId(),
            wishlistPlayerId: $this->getMyWishlistPlayerId(),
            sort: $this->sort,
            limit: $this->rowsAsked(),
            offset: $this->offset,
            difficultyTiers: $this->getDifficultyFilter(),
            event: $this->getChosenEvent()?->competitionId,
            onlyBringing: $this->onlyBringing,
            viewerId: $this->retrieveLoggedUserProfile->getProfile()?->playerId,
            artistId: $this->artist !== '' ? $this->artist : null,
        );

        return $this->cachedItems;
    }

    public function getResultCount(): int
    {
        return $this->getCounts()->total;
    }

    /**
     * The count - and with an event both parts of the list (bringing / to ask), from the same statement.
     */
    public function getCounts(): MarketplaceListingsCount
    {
        if ($this->cachedCounts !== null) {
            return $this->cachedCounts;
        }

        $this->cachedCounts = $this->getMarketplaceListings->countParts(
            searchTerm: $this->search !== '' ? $this->search : null,
            manufacturerId: $this->manufacturer !== '' ? $this->manufacturer : null,
            piecesMin: $this->piecesMin,
            piecesMax: $this->piecesMax,
            listingType: $this->getListingTypeEnum(),
            priceMin: $this->priceMin,
            priceMax: $this->priceMax,
            condition: $this->getConditionEnum(),
            shipsToCountry: $this->getShipsToCountry(),
            sellerCountry: $this->getSellerCountry(),
            sellerId: $this->getMyOffersSellerId(),
            puzzleId: $this->visiblePuzzleId(),
            wishlistPlayerId: $this->getMyWishlistPlayerId(),
            difficultyTiers: $this->getDifficultyFilter(),
            event: $this->getChosenEvent()?->competitionId,
            onlyBringing: $this->onlyBringing,
            artistId: $this->artist !== '' ? $this->artist : null,
        );

        return $this->cachedCounts;
    }

    /**
     * The select's options: upcoming marketplace events sellers with published listings are going to (cached for
     * every visitor, GetEventsWithSellersGoing).
     *
     * @return list<EventWithSellersGoing>
     */
    public function getEventChoices(): array
    {
        if ($this->cachedEventChoices === null) {
            $this->cachedEventChoices = $this->getEventsWithSellersGoing->all();
        }

        return $this->cachedEventChoices;
    }

    /**
     * The chosen marketplace event, or null - for no event and for anything that is not a marketplace event
     * (an online or past event, a typo): the marketplace then ignores it. Found among the select's options; only an
     * event missing there (the cached options are up to 10 minutes old) costs a lookup.
     */
    public function getChosenEvent(): null|MarketplaceEvent
    {
        if ($this->chosenEventResolved === false) {
            $this->chosenEvent = $this->resolveChosenEvent();
            $this->chosenEventResolved = true;
        }

        return $this->chosenEvent;
    }

    private function resolveChosenEvent(): null|MarketplaceEvent
    {
        if ($this->event === '' || Uuid::isValid($this->event) === false) {
            return null;
        }

        foreach ($this->getEventChoices() as $choice) {
            if ($choice->event->competitionId === $this->event) {
                return $choice->event;
            }
        }

        try {
            return $this->getMarketplaceEvents->byId($this->event);
        } catch (CompetitionNotEligibleForMarketplace) {
            return null;
        }
    }

    /**
     * The filters above the list, each a pill (docs/design-system/filters.md)
     *
     * @return list<FilterPill>
     */
    public function getFilterPills(): array
    {
        $isLoggedIn = $this->retrieveLoggedUserProfile->getProfile() !== null;
        $atEvent = $this->getChosenEvent() !== null;

        $offered = [
            // The player's own first: at the end of the row nobody on a phone sees them
            $isLoggedIn ? new FilterPill('wishlist', 'wish', 'marketplace.filter.on_my_wishlist', $this->onMyWishlist) : null,
            $atEvent || $this->getUserCountry() === null ? null : new FilterPill('ship', 'ship', 'marketplace.filter.ship_to_my_country', $this->shipToMyCountry),
            FilterPill::opens('pieces', 'pieces', 'marketplace.filter.pieces'),
            FilterPill::opens('brand', 'brand', 'marketplace.filter.brand'),
            FilterPill::opens('price', 'price', 'marketplace.filter.price'),
            FilterPill::opens('condition', 'condition', 'marketplace.filter.condition'),
            $atEvent ? null : FilterPill::opens('country', 'country', 'marketplace.filter.country'),
            FilterPill::opens('offer', 'swap', 'marketplace.filter.offer'),
            $this->getArtists() === [] ? null : FilterPill::opens('artist', 'artist', 'artists.filter.label'),
            $this->isMember() ? FilterPill::opens('difficulty', 'difficulty', 'puzzle_intelligence.difficulty.filter_label') : null,
            $atEvent || $this->getEventChoices() !== [] ? FilterPill::opens('event', 'event', 'filters.event') : null,
            $isLoggedIn && $this->isMember() === false ? new FilterPill('mine', 'offer', 'marketplace.my_offers', $this->myOffers) : null,
        ];

        $pills = [];

        foreach ($offered as $pill) {
            if ($pill === null) {
                continue;
            }

            $chosen = $pill->opens ? $this->chosenPills($pill) : [];
            array_push($pills, ...($chosen === [] ? [$pill] : $chosen));
        }

        return $pills;
    }

    /**
     * What is chosen in one filter - several pills only for the difficulty
     *
     * @return list<FilterPill>
     */
    private function chosenPills(FilterPill $pill): array
    {
        $chosen = static fn (string $label, bool $isName = false): array => [
            FilterPill::chosen($pill->key, $pill->icon, $label, isName: $isName),
        ];

        return match ($pill->key) {
            'pieces' => $this->pieces === null ? [] : [
                FilterPill::chosen($pill->key, $pill->icon, 'puzzle_search.chips.pieces', ['%pieces%' => PiecesRange::parse($this->pieces)?->label() ?? $this->pieces]),
            ],
            'brand' => $this->manufacturer === '' ? [] : $chosen(array_column($this->getManufacturers(), 'manufacturer_name', 'manufacturer_id')[$this->manufacturer] ?? $this->manufacturer, true),
            'artist' => $this->artist === '' ? [] : $chosen(array_column($this->getArtists(), 'artist_name', 'artist_id')[$this->artist] ?? $this->artist, true),
            'price' => $this->pricePill($pill),
            'condition' => $this->condition === '' ? [] : $chosen('marketplace.condition.' . $this->condition),
            'offer' => $this->listingType === '' ? [] : $chosen('marketplace.listing_type.' . $this->listingType),
            'country' => $this->sellerCountry === '' ? [] : [
                FilterPill::chosen($pill->key, $pill->icon, CountryCode::fromCode($this->sellerCountry)?->localizedName($this->translator->getLocale()) ?? $this->sellerCountry, isName: true, flag: $this->sellerCountry),
            ],
            'event' => $this->getChosenEvent() === null ? [] : $chosen($this->getChosenEvent()->shortName, true),
            'difficulty' => array_map(
                static fn (string $value): FilterPill => FilterPill::difficulty(DifficultyTier::tryFrom((int) $value)),
                $this->difficulty,
            ),
            default => [],
        };
    }

    /**
     * @return list<FilterPill>
     */
    private function pricePill(FilterPill $pill): array
    {
        $words = static fn (float $price): string => fmod($price, 1.0) === 0.0 ? (string) (int) $price : number_format($price, 2, '.', '');

        return match (true) {
            $this->priceMin !== null && $this->priceMax !== null => [FilterPill::chosen($pill->key, $pill->icon, 'marketplace.filter.price_between', ['%min%' => $words($this->priceMin), '%max%' => $words($this->priceMax)])],
            $this->priceMin !== null => [FilterPill::chosen($pill->key, $pill->icon, 'marketplace.filter.price_from', ['%min%' => $words($this->priceMin)])],
            $this->priceMax !== null => [FilterPill::chosen($pill->key, $pill->icon, 'marketplace.filter.price_to', ['%max%' => $words($this->priceMax)])],
            default => [],
        };
    }

    /**
     * How many filters are on - the empty place words itself by it, like the puzzle search's
     *
     * @return list<FilterPill>
     */
    public function getActiveFilters(): array
    {
        return array_values(array_filter($this->getFilterPills(), static fn (FilterPill $pill): bool => $pill->isOn));
    }

    /**
     * A yes or no pill
     */
    #[LiveAction]
    public function toggleFilter(#[LiveArg] string $filter): void
    {
        match ($filter) {
            'ship' => $this->shipToMyCountry = $this->shipToMyCountry === false,
            'wishlist' => $this->onMyWishlist = $this->onMyWishlist === false,
            'mine' => $this->myOffers = $this->myOffers === false,
            default => null,
        };
    }

    /**
     * The × of a chosen pill - `value` names the one difficulty of several
     */
    #[LiveAction]
    public function removeFilter(#[LiveArg] string $filter, #[LiveArg] null|string $value = null): void
    {
        switch ($filter) {
            case 'pieces':
                $this->pieces = null;
                $this->piecesMin = null;
                $this->piecesMax = null;
                break;
            case 'brand':
                $this->manufacturer = '';
                break;
            case 'artist':
                $this->artist = '';
                break;
            case 'price':
                $this->priceMin = null;
                $this->priceMax = null;
                break;
            case 'condition':
                $this->condition = '';
                break;
            case 'country':
                $this->sellerCountry = '';
                break;
            case 'offer':
                $this->listingType = '';
                break;
            case 'event':
                $this->clearEvent();
                break;
            case 'difficulty':
                $this->difficulty = array_values(array_filter(
                    $this->difficulty,
                    static fn (string $level): bool => $level !== $value,
                ));
                break;
        }
    }

    /**
     * "Clear all" - every filter, never the typed search, the sort or the one puzzle the page is about
     */
    #[LiveAction]
    public function clearFilters(): void
    {
        foreach (['pieces', 'brand', 'artist', 'price', 'condition', 'country', 'offer', 'event'] as $filter) {
            $this->removeFilter($filter);
        }

        $this->difficulty = [];
        $this->shipToMyCountry = false;
        $this->onMyWishlist = false;
        $this->myOffers = false;
    }

    #[LiveAction]
    public function changeSort(#[LiveArg] string $sort): void
    {
        // The members-only ones are dropped again in normalizePieces()
        $this->sort = $sort;
    }

    /**
     * @return array<string, string> value: translation key
     */
    public function getSortOptions(): array
    {
        $options = [
            'newest' => 'marketplace.sort.newest',
            'price_asc' => 'marketplace.sort.price_asc',
            'price_desc' => 'marketplace.sort.price_desc',
            'name_asc' => 'marketplace.sort.name_asc',
            'name_desc' => 'marketplace.sort.name_desc',
        ];

        if ($this->isMember()) {
            $options['easiest'] = 'sorting.easiest';
            $options['hardest'] = 'sorting.hardest';
        }

        if ($this->search !== '') {
            $options['relevance'] = 'marketplace.sort.relevance';
        }

        return $options;
    }

    #[LiveAction]
    public function clearEvent(): void
    {
        $this->event = '';
        $this->onlyBringing = false;
    }

    /**
     * @return array<array{manufacturer_id: string, manufacturer_name: string, manufacturer_logo: null|string, listing_count: int}>
     */
    public function getManufacturers(): array
    {
        // Asked by the normalisation, the pills and the template - once per render
        return $this->cachedManufacturers ??= $this->getMarketplaceListings->getManufacturersWithActiveListings();
    }

    /**
     * The artist select's options: artists of puzzles with a published listing (GetMarketplaceListings)
     *
     * @return list<array{artist_id: string, artist_name: string, listing_count: int}>
     */
    public function getArtists(): array
    {
        // Asked by the normalisation and the template - once per render
        return $this->cachedArtists ??= $this->getMarketplaceListings->getArtistsWithActiveListings();
    }

    /**
     * Difficulty tier of the listed puzzles for the cards' image corner - members only, null for everyone else.
     *
     * @return null|array<string, DifficultyTier>
     */
    public function getDifficultyTiers(): null|array
    {
        if ($this->difficultyTiersResolved === false) {
            $this->cachedDifficultyTiers = $this->resolveDifficultyTiers->forViewer(
                $this->retrieveLoggedUserProfile->getProfile(),
                $this->puzzlesOfferedAlone(),
            );
            $this->difficultyTiersResolved = true;
        }

        return $this->cachedDifficultyTiers;
    }

    /**
     * The viewer's own time on each listed puzzle (docs/features/insights/estimates.md) - null while Insights are hidden
     * from them, one statement for the page otherwise (ResolveListEstimates).
     */
    public function getEstimates(): null|PersonalEstimates|LineUpEstimates
    {
        if ($this->estimatesResolved === false) {
            $this->cachedEstimates = $this->resolveListEstimates->forViewer(
                $this->retrieveLoggedUserProfile->getProfile(),
                $this->puzzlesOfferedAlone(),
            );
            $this->estimatesResolved = true;
        }

        return $this->cachedEstimates;
    }

    /**
     * A whole box says neither a difficulty nor a time, and its first puzzle can be a hidden one
     *
     * @return list<string>
     */
    private function puzzlesOfferedAlone(): array
    {
        $alone = array_filter($this->getItems(), static fn (MarketplaceListingItem $item): bool => $item->box === null);

        return array_values(array_map(static fn (MarketplaceListingItem $item): string => $item->puzzleId, $alone));
    }

    /**
     * @return list<array{value: string, tier: null|DifficultyTier}>
     */
    public function getDifficultyOptions(): array
    {
        return DifficultyFilter::options();
    }

    private function isMember(): bool
    {
        return $this->retrieveLoggedUserProfile->getProfile()?->activeMembership === true;
    }

    /**
     * The difficulty filter is members-only: for anybody else a difficulty in the URL is ignored.
     *
     * @return list<int>
     */
    private function getDifficultyFilter(): array
    {
        if ($this->difficulty === [] || $this->isMember() === false) {
            return [];
        }

        return DifficultyFilter::toInts(DifficultyFilter::normalize($this->difficulty));
    }

    public function hasMoreItems(): bool
    {
        return ($this->offset + $this->rowsAsked()) < $this->getResultCount();
    }

    private function rowsAsked(): int
    {
        return $this->limit ?? $this->page * self::PER_PAGE;
    }

    // These two: only a tab opened before the offers came one page at a time still asks for them (docs/TODO.md)
    #[LiveAction]
    public function loadMore(): void
    {
        $this->page++;
    }

    #[LiveAction]
    public function showAllRows(): void
    {
        $this->page = max($this->page, (int) ceil(ShowAll::UP_TO / self::PER_PAGE));
    }

    public function getUserCountry(): null|string
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile !== null && $profile->country !== null) {
            return $profile->country;
        }

        return null;
    }

    public function getPuzzleName(): null|string
    {
        return $this->getFilteredPuzzleOverview()?->puzzleName;
    }

    public function getPuzzleImage(): null|string
    {
        return $this->getFilteredPuzzleOverview()?->puzzleImage;
    }

    public function getPuzzleImageRatio(): null|float
    {
        return $this->getFilteredPuzzleOverview()?->puzzleImageRatio;
    }

    /**
     * The template reads name, image and image ratio - one lookup for all three.
     */
    private function getFilteredPuzzleOverview(): null|PuzzleOverview
    {
        if ($this->filteredPuzzleOverviewLoaded === false) {
            $this->filteredPuzzleOverview = $this->loadFilteredPuzzleOverview();
            $this->filteredPuzzleOverviewLoaded = true;
        }

        return $this->filteredPuzzleOverview;
    }

    /**
     * The puzzle filter - a writable prop, so a secret competition puzzle's id is no filter for anybody but its
     * organisers (SecretPuzzleAccess): neither its name nor its listings come out before the reveal.
     */
    private function visiblePuzzleId(): null|string
    {
        if ($this->visiblePuzzleIdResolved) {
            return $this->visiblePuzzleId;
        }

        $this->visiblePuzzleIdResolved = true;
        $this->visiblePuzzleId = $this->puzzleId !== ''
            && Uuid::isValid($this->puzzleId)
            && $this->secretPuzzleAccess->isHiddenFromViewer($this->puzzleId) === false
                ? $this->puzzleId
                : null;

        return $this->visiblePuzzleId;
    }

    private function loadFilteredPuzzleOverview(): null|PuzzleOverview
    {
        if ($this->visiblePuzzleId() === null) {
            return null;
        }

        if ($this->puzzleOverview !== null && $this->puzzleOverview->puzzleId === $this->puzzleId) {
            return $this->puzzleOverview;
        }

        try {
            return $this->getPuzzleOverview->byId($this->puzzleId);
        } catch (PuzzleNotFound) {
            return null;
        }
    }

    /**
     * Shipping filters are off while an event is chosen - a hand-over in person.
     */
    private function getShipsToCountry(): null|string
    {
        if ($this->shipToMyCountry === false || $this->getChosenEvent() !== null) {
            return null;
        }

        return $this->getUserCountry();
    }

    private function getSellerCountry(): null|string
    {
        if ($this->sellerCountry === '' || $this->getChosenEvent() !== null) {
            return null;
        }

        return $this->sellerCountry;
    }

    private function getMyWishlistPlayerId(): null|string
    {
        if ($this->onMyWishlist === false) {
            return null;
        }

        return $this->retrieveLoggedUserProfile->getProfile()?->playerId;
    }

    private function getMyOffersSellerId(): null|string
    {
        if ($this->myOffers === false) {
            return null;
        }

        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            return null;
        }

        return $profile->playerId;
    }

    public function getReturnUrl(): string
    {
        $params = $this->whatTheAddressSays();

        if ($this->puzzleId !== '') {
            return $this->urlGenerator->generate('marketplace_puzzle', array_merge(['puzzleId' => $this->puzzleId], $params));
        }

        return $this->urlGenerator->generate('marketplace', $params);
    }

    /**
     * @return array<string, mixed>
     */
    private function whatTheAddressSays(): array
    {
        $params = $this->filtersInTheAddress();

        if ($this->search !== '') {
            $params = ['search' => $this->search] + $params;
        }

        if ($this->event !== '') {
            $params['event'] = $this->event;

            if ($this->onlyBringing) {
                $params['onlyBringing'] = '1';
            }
        }

        return $params;
    }

    /**
     * Without the search and the event
     *
     * @return array<string, mixed>
     */
    private function filtersInTheAddress(): array
    {
        $params = [];

        if ($this->manufacturer !== '') {
            $params['manufacturer'] = $this->manufacturer;
        }

        if ($this->artist !== '') {
            $params['artist'] = $this->artist;
        }

        if ($this->piecesMin !== null) {
            $params['piecesMin'] = $this->piecesMin;
        }

        if ($this->piecesMax !== null) {
            $params['piecesMax'] = $this->piecesMax;
        }

        if ($this->listingType !== '') {
            $params['listingType'] = $this->listingType;
        }

        if ($this->priceMin !== null) {
            $params['priceMin'] = $this->priceMin;
        }

        if ($this->priceMax !== null) {
            $params['priceMax'] = $this->priceMax;
        }

        if ($this->condition !== '') {
            $params['condition'] = $this->condition;
        }

        if ($this->shipToMyCountry) {
            $params['shipToMyCountry'] = '1';
        }

        if ($this->sellerCountry !== '') {
            $params['sellerCountry'] = $this->sellerCountry;
        }

        if ($this->sort !== 'newest') {
            $params['sort'] = $this->sort;
        }

        if ($this->myOffers) {
            $params['myOffers'] = '1';
        }

        if ($this->onMyWishlist) {
            $params['onMyWishlist'] = '1';
        }

        if ($this->difficulty !== []) {
            $params['difficulty'] = $this->difficulty;
        }

        return $params;
    }

    private function getListingTypeEnum(): null|ListingType
    {
        if ($this->listingType === '') {
            return null;
        }

        return ListingType::tryFrom($this->listingType);
    }

    private function getConditionEnum(): null|PuzzleCondition
    {
        if ($this->condition === '') {
            return null;
        }

        return PuzzleCondition::tryFrom($this->condition);
    }

    private function computeFilterHash(): string
    {
        return md5(serialize([
            $this->search, $this->manufacturer, $this->artist, $this->piecesMin, $this->piecesMax,
            $this->listingType, $this->priceMin, $this->priceMax, $this->condition,
            $this->shipToMyCountry, $this->sellerCountry, $this->sort, $this->myOffers, $this->onMyWishlist, $this->puzzleId,
            $this->difficulty, $this->event, $this->onlyBringing,
        ]));
    }

    /**
     * @return array<string, array<string, string>>
     */
    public function getCountryChoicesGroupedByRegion(): array
    {
        $centralEurope = [
            CountryCode::cz, CountryCode::sk, CountryCode::pl, CountryCode::hu,
            CountryCode::at, CountryCode::si, CountryCode::ch, CountryCode::li,
        ];

        $westernEurope = [
            CountryCode::de, CountryCode::fr, CountryCode::nl, CountryCode::be,
            CountryCode::lu, CountryCode::ie, CountryCode::gb, CountryCode::mc,
        ];

        $southernEurope = [
            CountryCode::es, CountryCode::pt, CountryCode::it, CountryCode::gr,
            CountryCode::hr, CountryCode::ba, CountryCode::rs, CountryCode::me,
            CountryCode::mk, CountryCode::al, CountryCode::mt, CountryCode::cy,
        ];

        $northernEurope = [
            CountryCode::se, CountryCode::no, CountryCode::dk, CountryCode::fi,
            CountryCode::is, CountryCode::ee, CountryCode::lv, CountryCode::lt,
        ];

        $easternEurope = [
            CountryCode::ro, CountryCode::bg, CountryCode::ua, CountryCode::md,
            CountryCode::by,
        ];

        $northAmerica = [
            CountryCode::us, CountryCode::ca, CountryCode::mx,
        ];

        $groups = [
            $this->translator->trans('sell_swap_list.settings.region.central_europe') => $centralEurope,
            $this->translator->trans('sell_swap_list.settings.region.western_europe') => $westernEurope,
            $this->translator->trans('sell_swap_list.settings.region.southern_europe') => $southernEurope,
            $this->translator->trans('sell_swap_list.settings.region.northern_europe') => $northernEurope,
            $this->translator->trans('sell_swap_list.settings.region.eastern_europe') => $easternEurope,
            $this->translator->trans('sell_swap_list.settings.region.north_america') => $northAmerica,
        ];

        $names = CountryCode::choices($this->translator->getLocale());
        $restOfWorld = $names;
        $choices = [];

        foreach ($groups as $groupName => $countries) {
            foreach ($countries as $country) {
                $choices[$groupName][$country->name] = $names[$country->name];
                unset($restOfWorld[$country->name]);
            }
        }

        $choices[$this->translator->trans('sell_swap_list.settings.region.rest_of_world')] = $restOfWorld;

        return $choices;
    }
}
