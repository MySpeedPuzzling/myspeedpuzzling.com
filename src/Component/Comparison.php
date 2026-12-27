<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CanNotRemoveYourselfFromComparison;
use Closure;
use SpeedPuzzling\Web\Exceptions\ComparisonLineUpFull;
use SpeedPuzzling\Web\Exceptions\ComparisonSubjectNotAvailable;
use SpeedPuzzling\Web\Exceptions\ComparisonSubjectNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\AddComparisonSubject;
use SpeedPuzzling\Web\Message\ChangeComparisonView;
use SpeedPuzzling\Web\Message\ClearComparisonLineUp;
use SpeedPuzzling\Web\Message\RemoveComparisonSubject;
use SpeedPuzzling\Web\Query\GetComparisonLineUp;
use SpeedPuzzling\Web\Query\GetComparisonPuzzles;
use SpeedPuzzling\Web\Query\GetComparisonResults;
use SpeedPuzzling\Web\Query\GetComparisonSubjects;
use SpeedPuzzling\Web\Results\ComparisonLineUpItem;
use SpeedPuzzling\Web\Results\ComparisonPuzzle;
use SpeedPuzzling\Web\Results\ComparisonResult;
use SpeedPuzzling\Web\Results\ComparisonSubject;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\PuzzleListInsights;
use SpeedPuzzling\Web\Services\ComparisonBuilder;
use SpeedPuzzling\Web\Services\ComparisonUndoOffer;
use SpeedPuzzling\Web\Services\PeopleWords;
use SpeedPuzzling\Web\Services\PuzzleFilterOptions;
use SpeedPuzzling\Web\Services\RequestedKeptRows;
use SpeedPuzzling\Web\Services\ResolvePuzzleListInsights;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ComparisonCriteria;
use SpeedPuzzling\Web\Value\ComparisonKind;
use SpeedPuzzling\Web\Value\ComparisonLimits;
use SpeedPuzzling\Web\Value\ComparisonPeriod;
use SpeedPuzzling\Web\Value\ComparisonShow;
use SpeedPuzzling\Web\Value\ComparisonSort;
use SpeedPuzzling\Web\Value\ComparisonSubjectRef;
use SpeedPuzzling\Web\Value\ComparisonTimes;
use SpeedPuzzling\Web\Value\ComparisonView;
use SpeedPuzzling\Web\Value\DifficultyTier;
use SpeedPuzzling\Web\Value\FilterPill;
use SpeedPuzzling\Web\Value\KeptRows;
use SpeedPuzzling\Web\Value\PiecesRange;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\UndoOffer;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveListener;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PreReRender;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\LiveComponent\Metadata\UrlMapping;
use Symfony\UX\TwigComponent\Attribute\PostMount;
use Twig\Environment;

/**
 * The compare page (docs/features/player-comparison.md): the viewer's persistent line-up of one kind (Solo, Pairs or
 * Teams) - or, with `with`, a shared comparison shown as a preview that writes nothing - its summary, filters and the
 * compared puzzles.
 *
 * The URL is the state: flat scalar props, normalized on every render by ComparisonCriteria (members-only values of a
 * free player are dropped) and reflected back, so the URL always says what is shown. Every render costs the same few
 * statements whatever the line-up: the line-up, its subjects (one statement for every kind), the aggregate, the shown
 * puzzles (+ list insights for members). Everything is computed once per request in load(); components are not shared
 * services, so nothing outlives the request.
 *
 * Actions never throw at the visitor: the domain exceptions of the line-up become a quiet inline notice (a full
 * line-up opens the swap prompt instead, for members too), anonymous `/_components` calls do nothing.
 *
 * "Show more" pages belong to one list ($pagedList): any request that lists the same puzzles keeps them, a different
 * list (filters, sort, kind, line-up) starts on its first page. Never reset the paging in a prop's onUpdated hook: Live
 * re-sends the value of every non-multiple <select data-model> after each render whenever its option value differs from
 * the prop ("" for a null period), so such a hook runs on every request - it used to undo each "Show more" (the
 * list never grew past its second page).
 */
#[AsLiveComponent]
final class Comparison
{
    use DefaultActionTrait;
    use ComponentToolsTrait;

    public const string TAB_PUZZLES = 'puzzles';

    public const string TAB_CHARTS = 'charts';

    /** The list of exactly two subjects: side-by-side rows (not a ComparisonView - there is no switch) */
    public const string PAIR_ROWS = 'pair';

    /** The subjects one shared link may carry, every kind together */
    public const int MAX_SHARED_REFS = 30;

    /** Solo, Pairs or Teams - which line-up is compared */
    #[LiveProp(url: true)]
    public null|string $kind = null;

    /** Null = the puzzles, in the remembered view; 'charts' = the members' charts */
    #[LiveProp(url: true)]
    public null|string $tab = null;

    #[LiveProp(writable: true, url: true)]
    public null|string $show = null;

    #[LiveProp(writable: true, url: true)]
    public null|string $times = null;

    /** Stays "custom" while a member has the days open and none is picked yet */
    #[LiveProp(writable: true, url: true)]
    public null|string $period = null;

    /** Custom range (members), Y-m-d - typing a date switches the period to the custom range */
    #[LiveProp(writable: true, url: true, onUpdated: 'onDateUpdated')]
    public null|string $from = null;

    #[LiveProp(writable: true, url: true, onUpdated: 'onDateUpdated')]
    public null|string $to = null;

    /** A PiecesRange param, the single source of truth for the two bounds below (like PuzzleSearch) */
    #[LiveProp(writable: true, url: true)]
    public null|string $pieces = null;

    #[LiveProp(writable: true, onUpdated: 'onPiecesBoundsUpdated')]
    public null|int $piecesMin = null;

    #[LiveProp(writable: true, onUpdated: 'onPiecesBoundsUpdated')]
    public null|int $piecesMax = null;

    /**
     * Manufacturer ids (members)
     *
     * @var list<string>
     */
    #[LiveProp(writable: true, url: true)]
    public array $brands = [];

    /**
     * Difficulty tiers (members) as strings, like the URL carries them; 0 = not rated yet
     *
     * @var list<string>
     */
    #[LiveProp(writable: true, url: true)]
    public array $difficulty = [];

    #[LiveProp(url: true)]
    public null|string $sort = null;

    /**
     * The highlighted pair (ComparisonSubjectRef strings) - set for 3+ subjects, where the pair picker shows it (top of
     * the charts, next to a lead/lag sort)
     */
    #[LiveProp(writable: true, url: new UrlMapping(as: 'a'))]
    public null|string $highlightA = null;

    #[LiveProp(writable: true, url: new UrlMapping(as: 'b'))]
    public null|string $highlightB = null;

    /** Preview of a shared comparison: comma separated refs - nothing is written until "Add to my line-up" */
    #[LiveProp(url: true)]
    public null|string $with = null;

    /** A ref the free line-up had no room for (the entry points redirect with it): the swap prompt */
    #[LiveProp(url: true)]
    public null|string $swap = null;

    /** "Show more" adds a page; never in the URL - paging is not shared */
    #[LiveProp]
    public int $limit = ComparisonCriteria::PAGE_SIZE;

    /** Which list the "Show more" pages belong to (listKey()) - another list starts on its first page */
    #[LiveProp]
    public string $pagedList = '';

    /** Table / Cards for 3+ subjects, remembered on the player (ChangeComparisonView) */
    #[LiveProp]
    public string $view = 'table';

    // --- Computed per request in load(), read by the templates ------------------------------------------------------

    public bool $signedIn = false;

    public bool $isMember = false;

    public bool $isPreview = false;

    public ComparisonKind $activeKind = ComparisonKind::Solo;

    /** @var array<string, int> kind value => subjects in that line-up */
    public array $kindCounts = ['solo' => 0, 'pairs' => 0, 'teams' => 0];

    /**
     * The line-up strip in line-up order: what is shown, the row to remove (null for the implicit "you" and in a
     * preview) and whether it may be removed.
     *
     * @var list<array{subject: ComparisonSubject, rowId: null|string, removable: bool}>
     */
    public array $chips = [];

    /** Subjects of a line-up over the free cap (a membership ended) that are not compared - the locked chip */
    public int $lockedCount = 0;

    /** "n / cap" */
    public int $lineUpCount = 0;

    /** Rows "Clear" removes: the shown line-up of the viewer, except their own Solo row - 0 hides "Clear" */
    public int $clearableCount = 0;

    public int $cap = ComparisonLimits::FREE;

    /**
     * The compared subjects, available only, in line-up order
     *
     * @var list<ComparisonSubject>
     */
    public array $compared = [];

    public null|ComparisonResult $result = null;

    public ComparisonCriteria $criteria;

    /** @var array<string, ComparisonPuzzle> */
    public array $puzzles = [];

    public null|PuzzleListInsights $insights = null;

    public null|ComparisonSubject $swapSubject = null;

    /**
     * Rows the swap prompt offers to make room
     *
     * @var list<array{rowId: string, subject: ComparisonSubject}>
     */
    public array $swapCandidates = [];

    /**
     * Refs already in the shown line-up - the add sheet does not offer them
     *
     * @var list<string>
     */
    public array $lineUpRefs = [];

    /**
     * Players the "someone at your speed" pick leaves out: the Solo line-up and the viewer
     *
     * @var list<string>
     */
    public array $excludedPlayerIds = [];

    /** Changes whenever the shown line-up changes - the add sheet closes on it */
    public string $lineUpRevision = '';

    /** Relative URL of exactly what is shown (props normalized) */
    public string $pageUrl = '';

    /** Absolute link to this comparison for somebody else: the shown subjects + filters */
    public string $shareUrl = '';

    /** A one-off message of the action that ran in this request (translation key + parameters) */
    public null|string $notice = null;

    /** @var array<string, int|string> */
    public array $noticeParameters = [];

    /** @var array<string, array{name: string, logo: null|string}> selected brand id => label */
    public array $selectedBrands = [];

    private bool $loaded = false;

    /** "Clear" was tapped, but somebody could not come back: this answer's button asks */
    private bool $undoRefused = false;

    private null|string $viewerId = null;

    /** @var array<string, ComparisonSubject> */
    private array $subjectsByRef = [];

    /** @var array<string, string> */
    private array $labels = [];

    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly GetComparisonLineUp $getComparisonLineUp,
        private readonly GetComparisonSubjects $getComparisonSubjects,
        private readonly GetComparisonResults $getComparisonResults,
        private readonly GetComparisonPuzzles $getComparisonPuzzles,
        private readonly ComparisonBuilder $comparisonBuilder,
        private readonly ResolvePuzzleListInsights $resolvePuzzleListInsights,
        private readonly PuzzleFilterOptions $puzzleFilterOptions,
        private readonly MessageBusInterface $messageBus,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly TranslatorInterface $translator,
        private readonly RequestedKeptRows $requestedKeptRows,
        private readonly PeopleWords $peopleWords,
        private readonly ComparisonUndoOffer $comparisonUndoOffer,
        private readonly Environment $twig,
    ) {
        $this->criteria = ComparisonCriteria::fromUserInput(0, false);
    }

    #[PostMount]
    public function initialize(): void
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile !== null) {
            $this->view = $profile->comparisonView->value;
        }

        // Back: as many rows as were shown. Another list (load()) starts from its first page
        $kept = $this->requestedKeptRows->of('comparison');

        if ($kept !== null) {
            $this->pagedList = $kept->list;
            $this->limit = max(ComparisonCriteria::PAGE_SIZE, $kept->rows);
        }

        $this->load();
    }

    /**
     * What Back asks for again, null while nothing more was shown (assets/kept_rows.js)
     */
    public function getKeptRows(): null|string
    {
        return $this->limit > ComparisonCriteria::PAGE_SIZE ? new KeptRows($this->pagedList, $this->limit)->attribute('comparison') : null;
    }

    #[PreReRender]
    public function prepare(): void
    {
        if ($this->loaded === false) {
            $this->load();
        }
    }

    // --- Prop hooks --------------------------------------------------------------------------------------------------

    public function onDateUpdated(): void
    {
        if ($this->from !== null || $this->to !== null) {
            $this->period = ComparisonPeriod::Custom->value;
        }
    }

    public function onPiecesBoundsUpdated(): void
    {
        $this->pieces = PiecesRange::fromBounds($this->piecesMin, $this->piecesMax)?->toParam();
    }

    // --- Actions -----------------------------------------------------------------------------------------------------

    #[LiveAction]
    public function changeKind(#[LiveArg] string $kind): void
    {
        $value = ComparisonKind::tryFrom($kind);

        if ($value === null) {
            return;
        }

        $this->kind = $value->value;
        $this->highlightA = null;
        $this->highlightB = null;
        $this->swap = null;
    }

    #[LiveAction]
    public function changeTab(#[LiveArg] string $tab): void
    {
        $this->tab = $tab === self::TAB_CHARTS ? self::TAB_CHARTS : null;
    }

    /**
     * Table or Cards of 3+ subjects (from the charts too) - remembered on the player for every comparison
     */
    #[LiveAction]
    public function changeView(#[LiveArg] string $view): void
    {
        $value = ComparisonView::tryFrom($view);

        if ($value === null) {
            return;
        }

        // The same puzzles either way - the "Show more" pages stay
        $this->tab = null;
        $this->view = $value->value;
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile !== null && $profile->comparisonView !== $value) {
            $this->messageBus->dispatch(new ChangeComparisonView($profile->playerId, $value));
        }
    }

    /**
     * "Show all puzzles" of the empty state - one tap, never a silent switch
     */
    #[LiveAction]
    public function showAll(): void
    {
        $this->show = ComparisonShow::All->value;
    }

    /**
     * The × of a pill, `value` where several can be chosen
     */
    #[LiveAction]
    public function removeFilter(#[LiveArg] string $filter, #[LiveArg] null|string $value = null): void
    {
        $without = static fn (array $chosen): array => array_values(array_filter($chosen, static fn (mixed $one): bool => $one !== $value));

        match ($filter) {
            'show' => $this->show = null,
            'times' => $this->times = null,
            'pieces' => $this->pieces = null,
            'difficulty' => $this->difficulty = $without($this->difficulty),
            'brand' => $this->brands = $without($this->brands),
            default => null,
        };
    }

    /**
     * "Clear all": the period and the order stay
     */
    #[LiveAction]
    public function clearFilters(): void
    {
        $this->show = null;
        $this->times = null;
        $this->pieces = null;
        $this->difficulty = [];
        $this->brands = [];
    }

    #[LiveAction]
    public function chooseSort(#[LiveArg] string $value): void
    {
        $this->sort = ComparisonSort::tryFrom($value)?->value;
    }

    #[LiveAction]
    public function showMore(): void
    {
        $this->limit = min(ComparisonCriteria::MAX_LIMIT, $this->limit + ComparisonCriteria::PAGE_SIZE);
    }

    // Offered only for a list that fits (_show_more.html.twig); showAll() is the filter "everything, shared or not"
    #[LiveAction]
    public function showAllRows(): void
    {
        $this->limit = ComparisonCriteria::MAX_LIMIT;
    }

    /**
     * Puts a player or pair/team into the viewer's line-up (the add sheet). A line-up at its cap opens the swap prompt
     * for it - for members too, never a dead end; with `replaceRowId` (the prompt's answer) that row makes room.
     */
    #[LiveAction]
    public function add(#[LiveArg] string $ref, #[LiveArg] null|string $replaceRowId = null): void
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $subjectRef = ComparisonSubjectRef::tryFromString($ref);

        if ($profile === null || $subjectRef === null) {
            return;
        }

        if ($replaceRowId !== null && Uuid::isValid($replaceRowId) === false) {
            $replaceRowId = null;
        }

        $outcome = $this->dispatchAdd($profile->playerId, $subjectRef, $replaceRowId);

        if ($outcome === 'full') {
            // Never a dead end: offer the swap, like the entry points do (`?swap=`)
            $this->swap = $subjectRef->toString();

            return;
        }

        $this->swap = null;
        $this->setOutcomeNotice($outcome);
    }

    /**
     * The "someone at your speed" pick (ComparisonSimilarSpeed emits it up)
     */
    #[LiveListener('comparisonAddSubject')]
    public function addSubject(#[LiveArg] string $ref): void
    {
        $this->add($ref);
    }

    #[LiveAction]
    public function remove(#[LiveArg] string $rowId): void
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null || Uuid::isValid($rowId) === false) {
            return;
        }

        [$item, $lineUp] = $this->lineUpOf($profile->playerId, static fn (ComparisonLineUpItem $item): bool => $item->rowId === strtolower($rowId));

        try {
            $this->messageBus->dispatch(new RemoveComparisonSubject($profile->playerId, $rowId));

            if ($item !== []) {
                $this->say(
                    $this->peopleWords->leftComparison($this->nameInRow($profile->playerId, $item[0]->ref)),
                    $this->comparisonUndoOffer->of($profile->playerId, $item, $lineUp, returnUrl: null, onComparePage: true),
                );
            }
        } catch (CanNotRemoveYourselfFromComparison) {
            $this->notice = 'comparison.notice.cannot_remove_self';
        } catch (ComparisonSubjectNotFound) {
            // Already gone (another tab) - the re-render shows the line-up as it is
        }
    }

    #[LiveAction]
    public function dismissSwap(): void
    {
        $this->swap = null;
    }

    /**
     * Throws the shown line-up away (the active kind) - in Solo you stay, with nobody to compare with. At once, with Undo; the button
     * asks first when somebody could not come back (isClearAsking())
     */
    #[LiveAction]
    public function clear(#[LiveArg] bool $asked = false): void
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $kind = ComparisonKind::tryFrom((string) $this->kind);

        // A shared comparison is not the viewer's line-up - there is nothing of theirs to clear
        if ($profile === null || $kind === null || $this->with !== null) {
            return;
        }

        [$leaving, $lineUp] = $this->lineUpOf($profile->playerId, static fn (ComparisonLineUpItem $item): bool => $item->kind === $kind && ($kind !== ComparisonKind::Solo || $item->isSelf === false));

        if ($leaving === []) {
            return;
        }

        $undo = $this->comparisonUndoOffer->of($profile->playerId, $leaving, $lineUp, returnUrl: null, onComparePage: true);

        if ($undo === null && $asked === false) {
            // Somebody left the site or went private since the page was drawn: the button that is drawn now asks
            $this->notice = 'comparison.notice.changed_since';
            $this->undoRefused = true;

            return;
        }

        try {
            $this->messageBus->dispatch(new ClearComparisonLineUp($profile->playerId, $kind));
            $this->say($this->peopleWords->comparisonCleared(), $undo);
            $this->swap = null;
            $this->highlightA = null;
            $this->highlightB = null;
        } catch (PlayerNotFound) {
            $this->notice = 'comparison.notice.clear_failed';
        }
    }

    /**
     * "Add to my line-up" of a shared comparison: the shown subjects go in, in their order, until the line-up is full.
     */
    #[LiveAction]
    public function addPreview(): void
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            return;
        }

        // Only who is shown - the comparison itself is built once, for the render after the adds
        $this->loadSubjects();
        $this->loaded = false;

        if ($this->isPreview === false) {
            return;
        }

        $existing = [];

        foreach ($this->getComparisonLineUp->forPlayer($profile->playerId) as $item) {
            $existing[$item->ref->toString()] = true;
        }

        $added = 0;
        $full = false;
        $swapCandidate = null;

        foreach ($this->compared as $subject) {
            $key = $subject->ref->toString();

            // You come with the first Solo subject; whoever is in already stays where they are
            if ($subject->isViewer || isset($existing[$key])) {
                continue;
            }

            $outcome = $this->dispatchAdd($profile->playerId, $subject->ref, null);

            if ($outcome === 'added') {
                $added++;

                continue;
            }

            if ($outcome === 'full') {
                $full = true;
                $swapCandidate = $key;

                break;
            }

            if ($outcome === 'already_added') {
                // A double submit: the transaction is gone, so is this run
                break;
            }
        }

        $this->kind = $this->activeKind->value;
        $this->with = null;
        $this->highlightA = null;
        $this->highlightB = null;

        if ($full) {
            $this->swap = $swapCandidate;
        }

        $this->notice = match (true) {
            $full && $added > 0 => 'comparison.notice.preview_added_full',
            $full => 'comparison.notice.preview_full',
            $added > 0 => 'comparison.notice.preview_added',
            default => 'comparison.notice.preview_nothing_new',
        };
        $this->noticeParameters = ['%count%' => $added];
    }

    // --- Template helpers --------------------------------------------------------------------------------------------

    /**
     * "Clear" asks only when Undo could not bring everybody back (docs/features/undo.md)
     */
    public function isClearAsking(): bool
    {
        return $this->undoRefused
            || $this->lineUpCount > $this->cap
            || array_any($this->chips, static fn (array $chip): bool => $chip['subject']->isAvailable === false);
    }

    public function labelOf(ComparisonSubjectRef $ref): string
    {
        return $this->labels[$ref->toString()] ?? $this->translator->trans('comparison.unavailable');
    }

    public function subjectOf(ComparisonSubjectRef $ref): null|ComparisonSubject
    {
        return $this->subjectsByRef[$ref->toString()] ?? null;
    }

    /**
     * 'a' (coral) / 'b' (indigo) for the highlighted pair, null for everybody else. With 3+ subjects only where the pair
     * is in play (the pair picker is shown) - elsewhere two coloured rings would mark people for no reason.
     */
    public function roleOf(ComparisonSubjectRef $ref): null|string
    {
        // Nobody is highlighted while there is nothing to compare
        if ($this->result === null || count($this->result->subjects) < 2) {
            return null;
        }

        if (count($this->result->subjects) >= 3 && $this->getPairPickerPlace() === null) {
            return null;
        }

        if ($this->result->highlightA?->equals($ref) === true) {
            return 'a';
        }

        if ($this->result->highlightB?->equals($ref) === true) {
            return 'b';
        }

        return null;
    }

    public function isSelf(ComparisonSubjectRef $ref): bool
    {
        return $this->result?->self?->equals($ref) === true;
    }

    public function isCharts(): bool
    {
        return $this->tab === self::TAB_CHARTS;
    }

    /**
     * The remembered view (Table or Cards) for 3+ subjects; 'pair' for exactly two - their side-by-side rows, no switch
     */
    public function getListView(): string
    {
        if ($this->result === null || count($this->result->subjects) <= 2) {
            return self::PAIR_ROWS;
        }

        return $this->view;
    }

    /**
     * The pair picker belongs to what follows the pair (3+ subjects; with two there is nothing to pick): the members'
     * charts, and the lead/lag sort of the list
     */
    public function getPairPickerPlace(): null|string
    {
        if ($this->result === null || count($this->result->subjects) < 3) {
            return null;
        }

        if ($this->isCharts()) {
            return $this->isMember ? self::TAB_CHARTS : null;
        }

        return $this->criteria->sort->needsHighlightPair() ? self::TAB_PUZZLES : null;
    }

    /**
     * The filters as pills: what is chosen, then what can be. The period and the order are none
     *
     * @return list<FilterPill>
     */
    public function getFilterPills(): array
    {
        $criteria = $this->criteria;
        /** @var array<string, list<FilterPill>> $chosen */
        $chosen = [];

        if ($criteria->isDefaultShow() === false) {
            $chosen['show'][] = FilterPill::chosen('show', 'compare', $this->showLabel($criteria->show));
        }

        if ($criteria->times !== ComparisonTimes::Best) {
            $chosen['times'][] = FilterPill::chosen('times', 'first', $criteria->times->label());
        }

        if ($criteria->pieces->toParam() !== '') {
            $chosen['pieces'][] = FilterPill::chosen('pieces', 'pieces', 'puzzle_search.chips.pieces', ['%pieces%' => $criteria->pieces->label()]);
        }

        foreach ($criteria->difficultyTiers as $tier) {
            $chosen['difficulty'][] = FilterPill::difficulty(DifficultyTier::tryFrom($tier));
        }

        foreach ($this->selectedBrands as $brandId => $brand) {
            // Named with how many puzzles it has, for the picker; a brand of an old link has only its id
            $known = $brand['name'] !== $brandId;
            $chosen['brand'][] = FilterPill::chosen('brand', 'brand', $known ? (string) preg_replace('/ \(\d+\)$/', '', $brand['name']) : 'forms.brand', isName: $known, value: $brandId);
        }

        $offered = [
            FilterPill::opens('show', 'compare', 'comparison.filters.show'),
            FilterPill::opens('pieces', 'pieces', 'puzzle_search.filters.pieces'),
        ];

        if ($this->isMember) {
            $offered[] = FilterPill::opens('times', 'first', 'comparison.filters.times');
            $offered[] = FilterPill::opens('difficulty', 'difficulty', 'puzzle_intelligence.difficulty.filter_label');
            $offered[] = FilterPill::opens('brand', 'brand', 'forms.brand');
        }

        return [
            ...array_merge(...array_values($chosen)),
            ...array_values(array_filter($offered, static fn (FilterPill $pill): bool => isset($chosen[$pill->key]) === false)),
        ];
    }

    /**
     * Which puzzles a comparison of this many can list, the usual choice under the empty value
     *
     * @return array<string, string>
     */
    public function getShowOptions(): array
    {
        $subjectCount = count($this->compared);
        $options = [];

        foreach (ComparisonShow::cases() as $show) {
            if ($show !== ComparisonShow::TwoPlus || $subjectCount >= 3) {
                $options[$show === ComparisonShow::defaultFor($subjectCount) ? '' : $show->value] = $this->showLabel($show);
            }
        }

        return $options;
    }

    /**
     * "Which try", the fastest under the empty value
     *
     * @return array<string, string>
     */
    public function getTimesOptions(): array
    {
        $options = [];

        foreach (ComparisonTimes::cases() as $times) {
            $options[$times === ComparisonTimes::Best ? '' : $times->value] = $times->label();
        }

        return $options;
    }

    /**
     * "Everyone" of two is "both". With a try picked solving a puzzle is not enough, it needs that try from them
     */
    public function showLabel(ComparisonShow $show): string
    {
        $ofTries = $show !== ComparisonShow::All && $this->criteria->times !== ComparisonTimes::Best;

        return 'comparison.show.' . ($ofTries ? 'tries_' : '') . ($show === ComparisonShow::Everyone && count($this->compared) === 2 ? 'both' : $show->value);
    }

    /**
     * Every puzzle is asked for and still nothing is listed: a filter is the reason. Before that the empty list offers
     * all the puzzles first
     */
    public function isNothingFits(): bool
    {
        return $this->result?->isEmpty() === true
            && $this->criteria->show === ComparisonShow::All
            && array_any($this->getFilterPills(), static fn (FilterPill $pill): bool => $pill->isOn && $pill->key !== 'show');
    }

    /**
     * @return list<array{value: int, tier: null|DifficultyTier}>
     */
    public function getDifficultyOptions(): array
    {
        $options = array_map(
            static fn (DifficultyTier $tier): array => ['value' => $tier->value, 'tier' => $tier],
            DifficultyTier::cases(),
        );
        $options[] = ['value' => ComparisonCriteria::UNRATED_DIFFICULTY, 'tier' => null];

        return $options;
    }

    // --- Loading -----------------------------------------------------------------------------------------------------

    private function load(): void
    {
        $this->loaded = true;
        $profile = $this->loadSubjects();

        if ($profile !== null) {
            $this->loadComparison($profile);
        }
    }

    /**
     * Who is shown - the viewer's line-up of the active kind or the shared preview - without comparing them yet
     */
    private function loadSubjects(): null|PlayerProfile
    {
        $this->resetComputed();
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            return null;
        }

        $this->signedIn = true;
        $this->viewerId = $profile->playerId;
        $this->isMember = $profile->activeMembership;
        $this->cap = ComparisonLimits::forMembership($this->isMember);
        $this->tab = $this->tab === self::TAB_CHARTS ? self::TAB_CHARTS : null;
        $this->view = (ComparisonView::tryFrom($this->view) ?? ComparisonView::Table)->value;

        $viewerRef = ComparisonSubjectRef::player($profile->playerId);
        $withRefs = $this->with !== null ? ComparisonSubjectRef::listFromString($this->with, self::MAX_SHARED_REFS) : [];

        if ($withRefs === [] || $this->loadPreview($withRefs, $viewerRef) === false) {
            $this->with = null;
            $this->loadLineUp($viewerRef);
        }

        return $profile;
    }

    /**
     * A shared link: exactly those subjects, as this viewer may see them, within this viewer's cap - nothing written.
     *
     * @param list<ComparisonSubjectRef> $withRefs
     * @return bool false when nothing of it is available to this viewer (the own line-up is shown instead)
     */
    private function loadPreview(array $withRefs, ComparisonSubjectRef $viewerRef): bool
    {
        $this->rememberSubjects($this->getComparisonSubjects->byRefs([...$withRefs, $viewerRef], $this->viewerId));

        $available = [];

        foreach ($withRefs as $ref) {
            $subject = $this->subjectsByRef[$ref->toString()] ?? null;

            if ($subject !== null && $subject->isAvailable && $subject->kind !== null) {
                $available[] = $subject;
            }
        }

        if ($available === []) {
            return false;
        }

        $this->isPreview = true;
        $this->swap = null;
        // Normalized: what this viewer may not see does not stay in the URL either
        $this->with = implode(',', array_map(static fn (ComparisonSubject $subject): string => $subject->ref->toString(), $available));

        foreach ($available as $subject) {
            assert($subject->kind !== null);
            $this->kindCounts[$subject->kind->value]++;
        }

        $kind = ComparisonKind::tryFrom((string) $this->kind);

        if ($kind === null || $this->kindCounts[$kind->value] === 0) {
            $kind = $available[0]->kind;
            assert($kind !== null);
        }

        $this->activeKind = $kind;
        $ofKind = array_values(array_filter($available, static fn (ComparisonSubject $subject): bool => $subject->kind === $kind));

        if ($this->isMember === false && $kind === ComparisonKind::Solo) {
            // Free Solo is "you + 1 other", whoever shared it
            $viewer = $this->subjectsByRef[$viewerRef->toString()] ?? null;
            $others = array_values(array_filter($ofKind, static fn (ComparisonSubject $subject): bool => $subject->isViewer === false));
            $shown = array_values(array_filter([$viewer, $others[0] ?? null]));
            $this->lockedCount = max(0, count($others) - 1);
        } else {
            $shown = array_slice($ofKind, 0, $this->cap);
            $this->lockedCount = count($ofKind) - count($shown);
        }

        foreach ($shown as $subject) {
            $this->chips[] = ['subject' => $subject, 'rowId' => null, 'removable' => false];
        }

        $this->compared = $shown;
        $this->lineUpCount = count($shown);

        return true;
    }

    /**
     * The viewer's own line-up of the active kind, as they may see it today
     */
    private function loadLineUp(ComparisonSubjectRef $viewerRef): void
    {
        $items = $this->getComparisonLineUp->forPlayer((string) $this->viewerId);
        $swapRef = $this->swap !== null ? ComparisonSubjectRef::tryFromString($this->swap) : null;

        $refs = array_map(static fn (ComparisonLineUpItem $item): ComparisonSubjectRef => $item->ref, $items);
        $refs[] = $viewerRef;

        if ($swapRef !== null) {
            $refs[] = $swapRef;
        }

        // Every kind in one statement - the kind switch, the strip and the swap prompt
        $this->rememberSubjects($this->getComparisonSubjects->byRefs($refs, $this->viewerId));

        $newestKind = null;
        $itemsByKind = ['solo' => [], 'pairs' => [], 'teams' => []];

        foreach ($items as $item) {
            $itemsByKind[$item->kind->value][] = $item;
            $newestKind = $item->kind;
        }

        foreach ($itemsByKind as $kindValue => $kindItems) {
            $this->kindCounts[$kindValue] = count($kindItems);
        }

        // You are in Solo from the start - stored with the first one you add
        if ($this->kindCounts['solo'] === 0) {
            $this->kindCounts['solo'] = 1;
        }

        $this->swapSubject = $this->resolveSwapSubject($swapRef, $items);
        $kind = $this->swapSubject->kind
            ?? ComparisonKind::tryFrom((string) $this->kind)
            ?? $newestKind
            ?? ComparisonKind::Solo;
        $this->activeKind = $kind;

        /** @var list<ComparisonLineUpItem> $kindItems */
        $kindItems = $itemsByKind[$kind->value];

        if ($this->swapSubject !== null) {
            foreach ($kindItems as $item) {
                // Members may swap out anybody, themselves included; without a membership you stay in your Solo line-up
                if ($item->isSelf && $this->isMember === false) {
                    continue;
                }

                $this->swapCandidates[] = ['rowId' => $item->rowId, 'subject' => $this->subjectFor($item->ref, $kind)];
            }
        }

        foreach ($kindItems as $item) {
            // In Solo you stay - clearing it means nobody to compare with
            if ($kind !== ComparisonKind::Solo || $item->isSelf === false) {
                $this->clearableCount++;
            }
        }

        if ($kind === ComparisonKind::Solo && $kindItems === []) {
            $viewer = $this->subjectFor($viewerRef, $kind);
            $this->chips[] = ['subject' => $viewer, 'rowId' => null, 'removable' => false];
            $this->compared = [$viewer];
            $this->lineUpCount = 1;
            $this->lineUpRefs = [$viewerRef->toString()];
            $this->excludedPlayerIds = [$viewerRef->id];
            $this->lineUpRevision = md5($viewerRef->toString());

            return;
        }

        $comparedKeys = $this->comparedRows($kindItems, $kind);

        foreach ($kindItems as $item) {
            $subject = $this->subjectFor($item->ref, $kind);
            $key = $item->ref->toString();

            if ($subject->isAvailable && isset($comparedKeys[$key]) === false) {
                // Over the free cap: in the locked chip, not compared, not shown
                continue;
            }

            $this->chips[] = [
                'subject' => $subject,
                'rowId' => $item->rowId,
                'removable' => $item->isSelf === false || $this->isMember,
            ];

            if ($subject->isAvailable) {
                $this->compared[] = $subject;
                $this->lineUpRefs[] = $key;
            }
        }

        $this->lockedCount = count(array_filter(
            $kindItems,
            fn (ComparisonLineUpItem $item): bool => $this->subjectFor($item->ref, $kind)->isAvailable && isset($comparedKeys[$item->ref->toString()]) === false,
        ));
        $this->lineUpCount = count($kindItems);

        foreach ($itemsByKind['solo'] as $item) {
            if ($this->subjectFor($item->ref, ComparisonKind::Solo)->isAvailable) {
                $this->excludedPlayerIds[] = $item->ref->id;
            }
        }

        if (in_array($viewerRef->id, $this->excludedPlayerIds, true) === false) {
            $this->excludedPlayerIds[] = $viewerRef->id;
        }

        $this->lineUpRevision = md5(implode(',', array_map(static fn (ComparisonLineUpItem $item): string => $item->rowId, $kindItems)));
    }

    /**
     * Which available rows are compared: all of them, unless a free line-up holds more than the cap (a membership
     * ended) - then Solo compares you + the most recently added other, Pairs/Teams the most recent two.
     *
     * @param list<ComparisonLineUpItem> $kindItems
     * @return array<string, true> ref strings
     */
    private function comparedRows(array $kindItems, ComparisonKind $kind): array
    {
        $available = array_values(array_filter(
            $kindItems,
            fn (ComparisonLineUpItem $item): bool => $this->subjectFor($item->ref, $kind)->isAvailable,
        ));

        $keys = [];

        if ($this->isMember || count($available) <= $this->cap) {
            foreach ($available as $item) {
                $keys[$item->ref->toString()] = true;
            }

            return $keys;
        }

        $room = $this->cap;

        foreach ($available as $item) {
            if ($item->isSelf) {
                $keys[$item->ref->toString()] = true;
                $room--;
            }
        }

        foreach (array_reverse($available) as $item) {
            if ($room <= 0) {
                break;
            }

            if ($item->isSelf === false) {
                $keys[$item->ref->toString()] = true;
                $room--;
            }
        }

        return $keys;
    }

    /**
     * @param list<ComparisonLineUpItem> $items
     */
    private function resolveSwapSubject(null|ComparisonSubjectRef $swapRef, array $items): null|ComparisonSubject
    {
        if ($swapRef === null) {
            $this->swap = null;

            return null;
        }

        $subject = $this->subjectsByRef[$swapRef->toString()] ?? null;
        $alreadyIn = array_filter($items, static fn (ComparisonLineUpItem $item): bool => $item->ref->equals($swapRef)) !== [];

        if ($subject === null || $subject->isAvailable === false || $subject->kind === null || $alreadyIn || $subject->isViewer) {
            $this->swap = null;

            return null;
        }

        $this->swap = $swapRef->toString();

        return $subject;
    }

    private function loadComparison(PlayerProfile $profile): void
    {
        $refs = array_map(static fn (ComparisonSubject $subject): ComparisonSubjectRef => $subject->ref, $this->compared);

        $this->criteria = $this->criteriaFor(count($refs), $this->limit);
        $listKey = $this->listKey($refs);

        // Another list than the one "Show more" grew starts on its first page; the same list keeps its pages
        if ($this->pagedList !== '' && $this->pagedList !== $listKey && $this->criteria->limit !== ComparisonCriteria::PAGE_SIZE) {
            $this->criteria = $this->criteriaFor(count($refs), ComparisonCriteria::PAGE_SIZE);
        }

        $this->pagedList = $listKey;

        $withNames = $this->criteria->needsPuzzleNames() || ($this->isCharts() && $this->isMember);
        $rows = count($refs) >= 2
            ? $this->getComparisonResults->forSubjects($this->activeKind, $refs, $this->criteria, $withNames, withDifficulty: $this->isCharts() && $this->isMember)
            : [];

        $result = $this->comparisonBuilder->build($this->compared, $rows, $this->criteria);
        $this->result = $result;
        $this->reflectCriteria();

        if ($this->isCharts() === false && $result->pagePuzzleIds !== []) {
            $this->puzzles = $this->getComparisonPuzzles->byIds($result->pagePuzzleIds);

            if ($this->isMember) {
                $this->insights = $this->resolvePuzzleListInsights->forViewer($profile, $result->pagePuzzleIds);
            }
        }

        if ($this->criteria->brandIds !== []) {
            $this->selectedBrands = $this->brandLabels($this->criteria->brandIds);
        }

        $this->pageUrl = $this->urlGenerator->generate('comparison', $this->urlParameters(forShare: false));
        $this->shareUrl = $this->urlGenerator->generate('comparison', $this->urlParameters(forShare: true), UrlGeneratorInterface::ABSOLUTE_URL);
    }

    private function criteriaFor(int $subjectCount, int $limit): ComparisonCriteria
    {
        return ComparisonCriteria::fromUserInput(
            subjectCount: $subjectCount,
            isMember: $this->isMember,
            show: $this->show,
            times: $this->times,
            period: $this->period,
            from: $this->from,
            to: $this->to,
            pieces: $this->pieces,
            brands: $this->brands,
            difficulty: $this->difficulty,
            sort: $this->sort,
            highlightA: $this->highlightA,
            highlightB: $this->highlightB,
            offset: 0,
            limit: $limit,
        );
    }

    /**
     * What decides which puzzles are listed, in which order: the kind, the compared subjects and the applied filters.
     * Normalized values only, so whatever spelling a request carries for "no sort" ("" or null) is the same list. The
     * highlighted pair is left out: picking another pair re-orders a lead/lag list, the shown pages may stay.
     *
     * @param list<ComparisonSubjectRef> $refs
     */
    private function listKey(array $refs): string
    {
        $parameters = $this->criteria->toQueryParameters();
        unset($parameters['highlightA'], $parameters['highlightB']);

        return md5((string) json_encode([
            $this->activeKind->value,
            array_map(static fn (ComparisonSubjectRef $ref): string => $ref->toString(), $refs),
            $parameters,
        ]));
    }

    /**
     * Writes the applied values back into the props - only what differs from the defaults, so the URL stays short
     */
    private function reflectCriteria(): void
    {
        $parameters = $this->criteria->toQueryParameters();

        $this->kind = $this->activeKind->value;
        $this->show = self::stringParameter($parameters, 'show');
        $this->times = self::stringParameter($parameters, 'times');
        $this->period = self::stringParameter($parameters, 'period')
            ?? ($this->isMember && $this->period === ComparisonPeriod::Custom->value ? $this->period : null);
        $this->from = self::stringParameter($parameters, 'from');
        $this->to = self::stringParameter($parameters, 'to');
        $this->pieces = self::stringParameter($parameters, 'pieces');
        $this->piecesMin = $this->criteria->pieces->minPieces;
        $this->piecesMax = $this->criteria->pieces->maxPieces;
        $this->brands = $this->criteria->brandIds;
        $this->difficulty = array_map(strval(...), $this->criteria->difficultyTiers);
        $this->sort = self::stringParameter($parameters, 'sort');
        $this->limit = $this->criteria->limit;

        // The picker shows the pair for 3+ subjects; with two there is nothing to pick
        $result = $this->result;
        assert($result !== null);
        $pickable = count($result->subjects) >= 3;
        $this->highlightA = $pickable ? $result->highlightA?->toString() : null;
        $this->highlightB = $pickable ? $result->highlightB?->toString() : null;
    }

    /**
     * @return array<string, string|list<string>>
     */
    private function urlParameters(bool $forShare): array
    {
        $parameters = ['kind' => $this->activeKind->value];

        if ($forShare) {
            $parameters['with'] = implode(',', array_map(static fn (ComparisonSubject $subject): string => $subject->ref->toString(), $this->compared));
        } elseif ($this->with !== null) {
            $parameters['with'] = $this->with;
        }

        if ($this->tab !== null) {
            $parameters['tab'] = $this->tab;
        }

        $criteria = $this->criteria->toQueryParameters();
        // The highlighted pair as the props hold it (picked for 3+ subjects only), under its short URL names
        unset($criteria['highlightA'], $criteria['highlightB']);
        $parameters = [...$parameters, ...$criteria];

        if ($this->highlightA !== null) {
            $parameters['a'] = $this->highlightA;
        }

        if ($this->highlightB !== null) {
            $parameters['b'] = $this->highlightB;
        }

        if ($forShare === false && $this->swap !== null) {
            $parameters['swap'] = $this->swap;
        }

        return $parameters;
    }

    /**
     * @param list<ComparisonSubject> $subjects
     */
    private function rememberSubjects(array $subjects): void
    {
        foreach ($subjects as $subject) {
            $key = $subject->ref->toString();
            $this->subjectsByRef[$key] = $subject;
            $this->labels[$key] = $this->label($subject);
        }
    }

    private function subjectFor(ComparisonSubjectRef $ref, ComparisonKind $kind): ComparisonSubject
    {
        return $this->subjectsByRef[$ref->toString()] ?? ComparisonSubject::unavailable($ref, $kind);
    }

    private function label(ComparisonSubject $subject): string
    {
        if ($subject->isAvailable === false) {
            return $this->translator->trans('comparison.unavailable');
        }

        if ($subject->isTeam() === false) {
            if ($subject->isViewer) {
                return $this->translator->trans('comparison.you');
            }

            return PlayerDisplayName::of($subject->playerName, (string) $subject->playerCode);
        }

        if ($subject->teamName !== null && trim($subject->teamName) !== '') {
            return $subject->teamName;
        }

        $names = [];

        foreach ($subject->members as $member) {
            $names[] = match (true) {
                $member->playerId !== null && $member->playerId === $this->viewerId => $this->translator->trans('comparison.you'),
                $member->isPrivate => $this->translator->trans('secret_puzzler_name'),
                default => $member->playerName ?? $member->guestName ?? PlayerDisplayName::of(null, (string) $member->playerCode),
            };
        }

        return implode($subject->teamSize === 2 ? ' & ' : ', ', $names);
    }

    /**
     * @param list<string> $brandIds
     * @return array<string, array{name: string, logo: null|string}>
     */
    private function brandLabels(array $brandIds): array
    {
        $wanted = array_flip($brandIds);
        $labels = [];

        foreach ($this->puzzleFilterOptions->all()['manufacturers'] as $option) {
            if (isset($wanted[$option['value']])) {
                $labels[$option['value']] = ['name' => $option['text'], 'logo' => $option['logo'] ?? null];
            }
        }

        foreach ($brandIds as $brandId) {
            $labels[$brandId] ??= ['name' => $brandId, 'logo' => null];
        }

        return $labels;
    }

    /**
     * @return 'added'|'already_added'|'full'|'not_available'|'not_found'|'self'
     */
    private function dispatchAdd(string $playerId, ComparisonSubjectRef $ref, null|string $replaceRowId): string
    {
        try {
            $this->messageBus->dispatch(new AddComparisonSubject($playerId, $ref->toString(), $replaceRowId));

            return 'added';
        } catch (ComparisonLineUpFull) {
            return 'full';
        } catch (ComparisonSubjectNotAvailable) {
            return 'not_available';
        } catch (ComparisonSubjectNotFound) {
            return 'not_found';
        } catch (CanNotRemoveYourselfFromComparison) {
            return 'self';
        } catch (HandlerFailedException $exception) {
            // Adds of one owner wait for each other (SerializedByLock), so a double tap finds it there; only a team merge
            // repointing a row to this pair/team at the same moment can still hit the unique constraint - it is there
            if ($exception->getWrappedExceptions(UniqueConstraintViolationException::class, true) !== []) {
                return 'already_added';
            }

            throw $exception;
        }
    }

    /**
     * Those of the player's line-ups that are meant, and how many their line-up has altogether.
     *
     * @param Closure(ComparisonLineUpItem): bool $isMeant all of one kind
     * @return array{list<ComparisonLineUpItem>, int}
     */
    private function lineUpOf(string $playerId, Closure $isMeant): array
    {
        $items = $this->getComparisonLineUp->forPlayer($playerId);
        $meant = array_values(array_filter($items, $isMeant));

        return [$meant, count(array_filter($items, static fn (ComparisonLineUpItem $item): bool => $meant !== [] && $item->kind === $meant[0]->kind))];
    }

    /**
     * As the chip says it; null = the player themselves, somebody they may not see any more, or a pair or team without a name of
     * its own ("You & Anna is no longer …"): the message names nobody.
     */
    private function nameInRow(string $playerId, ComparisonSubjectRef $ref): null|string
    {
        $subject = $this->getComparisonSubjects->byRefs([$ref], $playerId)[0] ?? null;

        return $subject === null || $subject->isAvailable === false || $subject->isViewer || ($subject->isTeam() && trim((string) $subject->teamName) === '')
            ? null
            : $this->label($subject);
    }

    private function say(string $message, null|UndoOffer $undo): void
    {
        $this->dispatchBrowserEvent('toast:show', [
            'html' => $this->twig->render('_undo_message.html.twig', ['message' => $message, 'undo' => $undo]),
        ]);
    }

    private function setOutcomeNotice(string $outcome): void
    {
        $this->notice = match ($outcome) {
            'not_available' => 'comparison.notice.not_available',
            'not_found' => 'comparison.notice.not_found',
            'self' => 'comparison.notice.cannot_remove_self',
            default => null,
        };
    }

    private function resetComputed(): void
    {
        $this->signedIn = false;
        $this->isPreview = false;
        $this->kindCounts = ['solo' => 0, 'pairs' => 0, 'teams' => 0];
        $this->chips = [];
        $this->lockedCount = 0;
        $this->lineUpCount = 0;
        $this->clearableCount = 0;
        $this->compared = [];
        $this->result = null;
        $this->puzzles = [];
        $this->insights = null;
        $this->swapSubject = null;
        $this->swapCandidates = [];
        $this->lineUpRefs = [];
        $this->excludedPlayerIds = [];
        $this->lineUpRevision = '';
        $this->selectedBrands = [];
        $this->subjectsByRef = [];
        $this->labels = [];
    }

    /**
     * @param array<string, string|list<string>> $parameters
     */
    private static function stringParameter(array $parameters, string $key): null|string
    {
        $value = $parameters[$key] ?? null;

        return is_string($value) ? $value : null;
    }
}
