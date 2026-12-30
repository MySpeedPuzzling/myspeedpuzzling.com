<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Exceptions\CannotLendToSelf;
use SpeedPuzzling\Web\Exceptions\CollectionAlreadyExists;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\EanAlreadyAssigned;
use SpeedPuzzling\Web\Exceptions\InvalidEan;
use SpeedPuzzling\Web\Exceptions\InvalidSolveDate;
use SpeedPuzzling\Web\Exceptions\ManufacturerNotFound;
use SpeedPuzzling\Web\Exceptions\MultiscanBatchRejected;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Exceptions\TooManyPuzzlesToMarkSolved;
use SpeedPuzzling\Web\Message\AddPuzzle;
use SpeedPuzzling\Web\Message\AddPuzzlesToCollection;
use SpeedPuzzling\Web\Message\MoveScannedPuzzlesToCollection;
use SpeedPuzzling\Web\Message\RemovePuzzlesFromCollection;
use SpeedPuzzling\Web\Message\AddPuzzlesToWishList;
use SpeedPuzzling\Web\Message\BorrowPuzzlesFromPlayer;
use SpeedPuzzling\Web\Message\CreateCollection;
use SpeedPuzzling\Web\Message\LendPuzzlesToPlayer;
use SpeedPuzzling\Web\Message\LinkEanToPuzzle;
use SpeedPuzzling\Web\Message\MarkPuzzlesSolved;
use SpeedPuzzling\Web\Message\ReturnLentPuzzles;
use SpeedPuzzling\Web\Query\FindPuzzlesByExactEan;
use SpeedPuzzling\Web\Query\GetCurrentPuzzleIds;
use SpeedPuzzling\Web\Query\GetFavoritePlayers;
use SpeedPuzzling\Web\Query\GetLendBorrowCounterparties;
use SpeedPuzzling\Web\Query\GetManufacturers;
use SpeedPuzzling\Web\Query\GetMultiscanCandidates;
use SpeedPuzzling\Web\Query\GetPlayerCollections;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\GetPuzzleRecord;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Query\SearchPuzzle;
use SpeedPuzzling\Web\Results\CollectionOverview;
use SpeedPuzzling\Web\Results\LendBorrowCounterparty;
use SpeedPuzzling\Web\Results\MissedScanSuggestion;
use SpeedPuzzling\Web\Results\MultiscanEligibilityReport;
use SpeedPuzzling\Web\Results\MultiscanRow;
use SpeedPuzzling\Web\Results\PlayerIdentification;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Results\UserPuzzleStatuses;
use SpeedPuzzling\Web\Services\BrowserImageSummary;
use SpeedPuzzling\Web\Services\LendBorrowParticipantParser;
use SpeedPuzzling\Web\Services\MissedScanSuggestions;
use SpeedPuzzling\Web\Services\MultiscanEligibility;
use SpeedPuzzling\Web\Services\RemovalWords;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Services\SecretPuzzleRefusalMessage;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\CollectionOrder;
use SpeedPuzzling\Web\Value\ScanSurface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\PuzzleBox;
use SpeedPuzzling\Web\Message\SuggestPuzzleBox;
use SpeedPuzzling\Web\Query\GetPuzzleBoxes;
use SpeedPuzzling\Web\Query\GetScannedBarcodeMeaning;
use SpeedPuzzling\Web\Results\MultiscanEntry;
use SpeedPuzzling\Web\Results\PuzzleBoxView;
use SpeedPuzzling\Web\Results\ScannedBarcodeMeaning;
use SpeedPuzzling\Web\Results\ScannedEanLookup;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use SpeedPuzzling\Web\Services\Barcode\EanScanMissRecorder;
use SpeedPuzzling\Web\Value\CollectionPreselection;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use SpeedPuzzling\Web\Value\Ean;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\MultiscanAction;
use SpeedPuzzling\Web\Value\PiecesRange;
use SpeedPuzzling\Web\Value\PuzzleBoxPhoto;
use SpeedPuzzling\Web\Value\PuzzleSearchCriteria;
use SpeedPuzzling\Web\Value\SolveDate;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use SpeedPuzzling\Web\Services\PhotoStash\PhotoStash;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PostHydrate;
use Symfony\UX\LiveComponent\Attribute\PreReRender;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The multiscan tray: rows scanned from boxes, one batch action, the "not
 * found" resolve sheet. The camera lives outside this component
 * (templates/multiscan/_scanner.html.twig) and talks to it through the
 * `multiscan` Stimulus bridge. docs/features/multiscan/README.md
 *
 * @phpstan-type TrayRow array{
 *     key: string,
 *     ean: string,
 *     puzzleId: null|string,
 *     state: string,
 *     candidateIds: list<string>,
 *     boxId: null|string,
 *     boxIds: list<string>,
 *     undecided: bool,
 *     foundIds: list<string>,
 * }
 *
 * What the code of a row can mean besides the row's own puzzle or box; foundIds = the scan's puzzles inside those boxes
 * @phpstan-type Offer array{candidateIds: list<string>, boxIds: list<string>, undecided: bool, foundIds: list<string>}
 */
#[AsLiveComponent]
final class MultiscanTray
{
    use DefaultActionTrait;

    public const int MAX_ROWS = 50;

    /** Move's target not chosen yet - never the system collection (whose marker is Collection::SYSTEM_ID) */
    public const string NO_TARGET = '';

    /** What Move's eligibility compares against while no target is chosen: no collection is it */
    private const string ANY_OTHER_COLLECTION = '__any_other_collection__';
    private const int SEARCH_LIMIT = 8;

    /**
     * One row per scanned box. A code several puzzles share (a multipack) can have one row per puzzle,
     * so rows are addressed by `key`. `candidateIds` = every puzzle of a shared code (ambiguous rows
     * offer those no other row holds), empty for a code of one puzzle or none.
     *
     * A box with several puzzles is one row per puzzle too, all with its `boxId` and shown as one entry; a puzzle
     * unticked in it stays as `left_out` (never taken by an action, never put back by the camera reading the code
     * again). `boxIds` = the boxes the code offers besides, `undecided` = nobody said yet whether the code's puzzles
     * come in one box (docs/features/multi-box/README.md).
     *
     * @var list<TrayRow>
     */
    #[LiveProp]
    public array $rows = [];

    /**
     * The action the player picked, '' = none picked yet: then the tray suggests one from the scanned puzzles and the
     * page it was opened from (suggestedAction()), recomputed after every scan.
     */
    #[LiveProp(writable: true, onUpdated: 'onActionUpdated')]
    public string $action = '';

    /** The collection whose page the scan was started from ('' = none): Add's target, Move's tie-breaker, Remove's "from" */
    #[LiveProp]
    public string $context = '';

    /** What the page the scan was started from is about: 'wishlist', 'return' or '' */
    #[LiveProp]
    public string $hint = '';

    /**
     * Move: puzzleId => the collection the player picked for a puzzle several collections hold
     *
     * @var array<string, string>
     */
    #[LiveProp]
    public array $moveSources = [];

    #[LiveProp]
    public bool $actionSheetOpen = false;

    /**
     * Keys of the rows an Apply took (applied or already there). They stay in the pile ("add to library, then lend
     * them"), but a full tray makes room by dropping the oldest of them, and "Clear done" removes them.
     *
     * @var list<string>
     */
    #[LiveProp]
    public array $doneKeys = [];

    /** "Clear all" asks before it empties the tray */
    #[LiveProp]
    public bool $confirmingClear = false;

    /** Apply found puzzles it cannot take: the sheet naming them, with "Skip and continue" / "Cancel" */
    #[LiveProp]
    public bool $confirmingSkips = false;

    #[LiveProp]
    public bool $notesOpen = false;

    /**
     * The collection the puzzles go into (Add, Move): an id, Collection::SYSTEM_ID, a typed new name - or
     * self::NO_TARGET while Move waits for the player to choose (Move never inherits Add's target).
     */
    #[LiveProp(writable: true, onUpdated: 'onCollectionUpdated')]
    public string $collectionId = Collection::SYSTEM_ID;

    /** The player chose the target collection themselves (picked or typed), not a preset or default */
    #[LiveProp]
    public bool $collectionPicked = false;

    /**
     * The collection "Move to collection" / "Remove from collection" take the puzzles out of: an id or the system
     * collection's marker; '' = not picked, then the collection holding most of the scanned puzzles is used
     * (effectiveSourceCollectionId()).
     */
    #[LiveProp(writable: true)]
    public string $sourceCollectionId = '';

    #[LiveProp(writable: true)]
    public string $person = '';

    #[LiveProp(writable: true)]
    public string $notes = '';

    /**
     * Mark as solved: the one "When?" of the batch - a year, then optionally its month and day; all empty = no date
     * (SolveDate, docs/features/collections/bulk-actions.md "Mark as solved")
     */
    #[LiveProp(writable: true)]
    public string $solvedYear = '';

    #[LiveProp(writable: true)]
    public string $solvedMonth = '';

    #[LiveProp(writable: true)]
    public string $solvedDay = '';

    /**
     * What just happened to the last scan, for the bridge (feedback + toast); cleared on the next action.
     * `row` is the key of the row it concerns, when there is one.
     *
     * @var null|array{type: string, ean: string, name: null|string, row: null|string}
     */
    #[LiveProp]
    public null|array $notice = null;

    /** Bumped with every new notice so the bridge reacts to each one exactly once (re-renders keep the notice) */
    #[LiveProp]
    public int $noticeSeq = 0;

    /**
     * @var null|array{action: string, puzzleIds: list<string>, person: null|string, names: array<string, string>, alreadyThere?: int}
     */
    #[LiveProp]
    public null|array $recap = null;

    #[LiveProp]
    public null|string $error = null;

    /** @var array<string, string> */
    #[LiveProp]
    public array $errorParams = [];

    // --- resolve sheet ("not found") ---

    #[LiveProp]
    public null|string $resolvingEan = null;

    /**
     * The row the resolve sheet works on. Null = the unknown row of `resolvingEan` (sheets opened before this existed).
     */
    #[LiveProp]
    public null|string $resolvingRow = null;

    /**
     * "Not this puzzle?": the puzzles the player said the box is not, all carrying the code. Non-empty = the sheet
     * finds the right puzzle for a code the catalogue already has (docs/features/multiscan/README.md §6).
     *
     * @var list<string>
     */
    #[LiveProp]
    public array $rejectedIds = [];

    #[LiveProp(writable: true)]
    public string $resolveQuery = '';

    #[LiveProp]
    public null|string $resolveBrandId = null;

    #[LiveProp]
    public null|string $resolveBrandName = null;

    #[LiveProp]
    public bool $quickAddOpen = false;

    #[LiveProp(writable: true)]
    public string $newName = '';

    #[LiveProp(writable: true)]
    public string $newPiecesCount = '';

    #[LiveProp(writable: true)]
    public string $newBrand = '';

    #[LiveProp(writable: true)]
    public string $newBrandName = '';

    #[LiveProp]
    public null|string $resolveError = null;

    /**
     * Id of the puzzle quick-add will create, fixed when the sheet opens: a retry after a
     * lost response finds the puzzle it already created instead of adding it twice.
     */
    #[LiveProp]
    public null|string $quickAddId = null;

    /** @var null|list<MultiscanRow> */
    private null|array $hydratedRows = null;

    /** @var null|array<string, PuzzleOverview> */
    private null|array $recapPuzzles = null;

    /** @var null|list<CollectionOverview> */
    private null|array $collections = null;

    /** @var null|array{asked: string, views: array<string, PuzzleBoxView>} */
    private null|array $boxes = null;

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetMultiscanCandidates $getMultiscanCandidates,
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        readonly private GetPlayerCollections $getPlayerCollections,
        readonly private GetManufacturers $getManufacturers,
        readonly private GetLendBorrowCounterparties $getLendBorrowCounterparties,
        readonly private GetFavoritePlayers $getFavoritePlayers,
        readonly private SearchPuzzle $searchPuzzle,
        readonly private FindPuzzlesByExactEan $findPuzzlesByExactEan,
        readonly private MultiscanEligibility $eligibility,
        readonly private LendBorrowParticipantParser $participantParser,
        readonly private MessageBusInterface $messageBus,
        readonly private ValidatorInterface $validator,
        readonly private GetPuzzleRecord $getPuzzleRecord,
        readonly private SecretPuzzleRefusalMessage $secretPuzzleRefusalMessage,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private GetCurrentPuzzleIds $getCurrentPuzzleIds,
        readonly private PhotoStash $photoStash,
        readonly private MissedScanSuggestions $missedScanSuggestions,
        readonly private EanScanMissRecorder $eanScanMissRecorder,
        readonly private ClockInterface $clock,
        readonly private GetScannedBarcodeMeaning $getScannedBarcodeMeaning,
        readonly private GetPuzzleBoxes $getPuzzleBoxes,
        readonly private LoggerInterface $logger,
        readonly private RemovalWords $removalWords,
    ) {
    }

    /**
     * The entry points pass the page only as context (`?context=` a collection, `?hint=` wishlist / return); an
     * explicit `?action=` of an older link counts as an action the player picked.
     */
    public function mount(
        null|string $presetAction = null,
        null|string $presetCollectionId = null,
        null|string $presetSourceCollectionId = null,
        null|string $context = null,
        null|string $hint = null,
    ): void {
        $action = $presetAction !== null ? MultiscanAction::tryFrom($presetAction) : null;

        if ($action !== null) {
            $this->action = $action->value;
        }

        if ($hint === 'wishlist' || $hint === 'return') {
            $this->hint = $hint;
        }

        // An older "Scan to move or remove" link names the collection the puzzles leave: that is the context too
        $context ??= $presetSourceCollectionId;

        if ($context !== null && $this->collectionBelongsToPlayer($context)) {
            $this->context = $context;
        }

        if ($presetCollectionId !== null && $this->collectionBelongsToPlayer($presetCollectionId)) {
            $this->collectionId = $presetCollectionId;
            // A link naming the target on purpose (?collection=) - unless it is the page's own collection (Move empties that)
            $this->collectionPicked = $presetCollectionId !== $this->context;
        } elseif ($this->context !== '' && $presetSourceCollectionId === null) {
            // Scanning from a collection's page: what is added goes there
            $this->collectionId = $this->context;
        } elseif ($this->currentAction() !== MultiscanAction::MoveToCollection && ($profile = $this->retrieveLoggedUserProfile->getProfile()) !== null) {
            // No preset: the member's default collection (CollectionPreselection) - a restored tray (restoreState)
            // still puts its own collection over this one. Not as a Move target: an older "Scan to move" link of the
            // default collection's page would start with the target = the source
            $default = CollectionPreselection::defaultOf($profile);

            if ($this->collectionBelongsToPlayer($default)) {
                $this->collectionId = $default;
            }
        }

        if ($presetSourceCollectionId !== null && $this->collectionBelongsToPlayer($presetSourceCollectionId)) {
            $this->sourceCollectionId = $presetSourceCollectionId;
        }

        $this->alignTargetWithAction();
    }

    public function onCollectionUpdated(): void
    {
        $this->collectionPicked = true;
    }

    /**
     * Move never inherits a target: from a collection's page it almost always means moving out of it, and a guessed
     * target invites a wrong move. When the action is Move and the target is the page's collection or was never
     * chosen by the player, it is emptied (the picker asks "Choose a collection", Apply waits). Back on Add, an
     * emptied target gets Add's default again: the page's collection, else the member's default.
     */
    private function alignTargetWithAction(): void
    {
        $action = $this->effectiveAction();

        if ($action === MultiscanAction::MoveToCollection) {
            if (!$this->collectionPicked || ($this->context !== '' && $this->collectionId === $this->context)) {
                $this->collectionId = self::NO_TARGET;
                $this->collectionPicked = false;
            }

            return;
        }

        if ($action === MultiscanAction::AddToLibrary && $this->collectionId === self::NO_TARGET) {
            $this->collectionId = $this->addDefaultCollectionId();
        }
    }

    private function addDefaultCollectionId(): string
    {
        if ($this->contextCollectionId() !== null) {
            return $this->context;
        }

        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $default = $profile !== null ? CollectionPreselection::defaultOf($profile) : Collection::SYSTEM_ID;

        return $this->collectionBelongsToPlayer($default) ? $default : Collection::SYSTEM_ID;
    }

    /**
     * The target Move is checked against - also for the action menu's counts while another action is current. A target
     * Move would not keep (alignTargetWithAction) counts as none chosen: every puzzle in some collection can go.
     */
    private function moveTargetForReport(): null|string
    {
        $keeps = $this->effectiveAction() === MultiscanAction::MoveToCollection
            ? trim($this->collectionId) !== self::NO_TARGET
            : $this->collectionPicked && !($this->context !== '' && $this->collectionId === $this->context);

        if (!$keeps) {
            return self::ANY_OTHER_COLLECTION;
        }

        return self::nullForSystem($this->collectionId);
    }

    /**
     * The latest year "When?" of Mark as solved offers - already the new one on a far-east New Year's morning
     */
    public function getLatestSolveYear(): int
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        return (int) SolveDate::latestDayOf($this->clock->now(), $profile?->timezone, $profile?->country)->format('Y');
    }

    /** Move without a chosen target: Apply waits, the bar says so */
    public function needsMoveTarget(): bool
    {
        return $this->effectiveAction() === MultiscanAction::MoveToCollection && trim($this->collectionId) === self::NO_TARGET;
    }

    /**
     * Picking an action closes the action sheet. Remove pins the collection the scanned puzzles leave as "from", so
     * the select shows what its model holds (a select showing another value than its prop is re-sent by Live with
     * every request).
     */
    public function onActionUpdated(): void
    {
        $this->actionSheetOpen = false;
        $this->confirmingSkips = false;
        $this->alignTargetWithAction();

        if ($this->sourceCollectionId === '' && $this->pickedAction()?->needsSourceCollection() === true) {
            $this->sourceCollectionId = $this->effectiveSourceCollectionId() ?? '';
        }
    }

    /**
     * A tray rendered before rows had keys (one row per code then) or boxes keeps working: the code is its key.
     */
    #[PostHydrate]
    public function keyLegacyRows(): void
    {
        /** @var list<array{key?: string, ean: string, puzzleId: null|string, state: string, candidateIds: list<string>, boxId?: null|string, boxIds?: list<string>, undecided?: bool, foundIds?: list<string>}> $rows */
        $rows = $this->rows;

        $this->rows = array_map(
            static fn (array $row): array => ['key' => $row['key'] ?? $row['ean']] + $row + ['boxId' => null, 'boxIds' => [], 'undecided' => false, 'foundIds' => []],
            $rows,
        );
    }

    /**
     * A puzzle merged away since it was scanned becomes the puzzle it was merged into; one deleted without a merge
     * becomes an unknown code, never sent to an action. Costs nothing while every row's puzzle exists - the rows are
     * hydrated for the template anyway.
     */
    #[PreReRender]
    public function followMergedPuzzles(): void
    {
        $this->replaceVanishedPuzzles();
        $this->letGoOfDissolvedBoxes();
        $this->keepDoneKeysAndSheetInStep();
    }

    /**
     * A moderator took the box apart since it was scanned: its ticked puzzles stay as ordinary rows.
     */
    private function letGoOfDissolvedBoxes(): void
    {
        $boxes = $this->boxes();
        $rows = [];
        $changed = false;

        foreach ($this->rows as $row) {
            if ($row['boxId'] !== null && isset($boxes[$row['boxId']]) === false) {
                $changed = true;

                if ($row['state'] === 'left_out') {
                    continue;
                }

                $row['boxId'] = null;
            }

            $rows[] = $row;
        }

        if ($changed) {
            $this->rows = $rows;
            $this->hydratedRows = null;
        }
    }

    /**
     * A done row is one an Apply took and that still holds that puzzle: rows taken out, turned unknown or back into a
     * chooser are no longer done. A sheet whose row is gone closes.
     */
    private function keepDoneKeysAndSheetInStep(): void
    {
        $resolved = [];

        foreach ($this->rows as $row) {
            if ($row['state'] === 'resolved' && $row['puzzleId'] !== null) {
                $resolved[$row['key']] = true;
            }
        }

        $this->doneKeys = array_values(array_filter($this->doneKeys, static fn (string $key): bool => isset($resolved[$key])));

        if ($this->resolvingRow !== null && $this->rowIndex($this->resolvingRow) === null) {
            $this->closeResolveSheet();
        }
    }

    // ------------------------------------------------------------------ scanning

    #[LiveAction]
    public function scan(#[LiveArg] string $ean): void
    {
        $this->clearTransient();
        $this->requireMember();

        $code = Ean::tryFrom($ean);

        if ($code === null) {
            $this->notify('invalid', $ean, null);
            return;
        }

        $inTray = $this->rowsOf($code);

        // Scanned again while its row still waits for a decision: nothing new to add
        foreach ($inTray as $row) {
            if ($row['state'] === 'ambiguous' || $row['state'] === 'unknown') {
                $this->notify('duplicate', $code->digits, null, $row['key']);
                return;
            }
        }

        // Only a code that means several things can have another row
        if ($inTray !== [] && array_merge(...array_column($inTray, 'candidateIds'), ...array_column($inTray, 'boxIds')) === []) {
            $this->notify('duplicate', $code->digits, $this->rowName($code), $this->entryKey($inTray[0]['key']));
            return;
        }

        $lookup = $this->getMultiscanCandidates->lookup($code);
        $meaning = $this->meaningOf($code, $lookup);

        if ($lookup->puzzles === [] && $meaning->boxes === []) {
            // A full tray takes another row only in place of one an Apply took
            if (!$this->makeRoomFor(1)) {
                $this->notify('full', $code->digits, null);
                return;
            }

            // A missed scan (docs/features/barcode-scanner/scan-misses.md)
            $this->eanScanMissRecorder->record($code->digits, ScanSurface::Multiscan);
            $key = $this->newRowKey();
            $this->rows[] = self::row($key, $code->digits, 'unknown');
            $this->notify('unknown', $code->digits, null, $key);
            $this->openResolveSheet($code);
            return;
        }

        // Each box is one thing to have, and so is each puzzle in none of them. Scanned again, the code offers what
        // the tray does not hold yet and the player did not take out - a duplicate only once nothing is left
        $offer = $this->offerOf($meaning);

        if ($inTray !== []) {
            $offer = self::narrowed($offer, array_merge(...array_column($inTray, 'candidateIds'), ...array_column($inTray, 'boxIds')));
        }

        $boxes = array_values(array_filter($meaning->boxes, fn (PuzzleBoxView $box): bool => !$this->hasBox($box->boxId) && ($inTray === [] || in_array($box->boxId, $offer['boxIds'], true))));
        $singles = $inTray === []
            ? $meaning->singles
            : array_values(array_filter($meaning->singles, fn (PuzzleOverview $c): bool => !$this->hasPuzzle($c->puzzleId) && in_array($c->puzzleId, $offer['candidateIds'], true)));

        if ($boxes === [] && $singles === []) {
            $first = $inTray[0]['key'] ?? $this->keyOfBox($meaning->boxes[0]->boxId ?? '');
            $this->notify('duplicate', $code->digits, $this->rowName($code), $first !== null ? $this->entryKey($first) : null);
            return;
        }

        // A whole box never joins by itself a puzzle picked from the same code before
        if (count($boxes) + count($singles) === 1 && ($boxes === [] || $inTray === [])) {
            if ($boxes !== []) {
                $this->addBox($code, $boxes[0], $offer);
            } else {
                $this->addResolvedRow($code, $singles[0]->puzzleId, $singles[0]->puzzleName, $offer);
            }

            return;
        }

        if (!$this->makeRoomFor(1)) {
            $this->notify('full', $code->digits, null);
            return;
        }

        // Never picked silently, not even the one already in the library: the others may be in the same box
        $key = $this->newRowKey();
        $this->rows[] = self::chooser($key, $code->digits, $offer);
        $this->notify('ambiguous', $code->digits, null, $key);
    }

    /**
     * "This box" of a code that means more than one thing: all its puzzles come in, ticked.
     */
    #[LiveAction]
    public function chooseBox(#[LiveArg] string $row, #[LiveArg] string $boxId): void
    {
        $this->clearTransient();
        $this->requireMember();
        $index = $this->rowIndex($row);

        if ($index === null || $this->rows[$index]['state'] !== 'ambiguous' || !in_array($boxId, $this->rows[$index]['boxIds'], true)) {
            return;
        }

        $chosen = $this->rows[$index];
        $code = Ean::tryFrom($chosen['ean']);
        $box = $this->boxes()[$boxId] ?? null;

        if ($code === null || $box === null) {
            return;
        }

        if ($this->hasBox($boxId)) {
            $this->notify('duplicate', $chosen['ean'], $box->name, $this->keyOfBox($boxId));
            return;
        }

        $this->addBox($code, $box, ['candidateIds' => $chosen['candidateIds'], 'boxIds' => $chosen['boxIds'], 'undecided' => false, 'foundIds' => $chosen['foundIds']], replaces: $row);
    }

    /**
     * "They are all in my box": every puzzle of a code nobody has answered about yet comes in, and the answer goes to
     * the moderators as a suggestion. The tray never waits for it nor fails with it.
     */
    #[LiveAction]
    public function allInMyBox(#[LiveArg] string $row): void
    {
        $this->clearTransient();
        $profile = $this->requireMember();
        $index = $this->rowIndex($row);

        if ($index === null || $this->rows[$index]['state'] !== 'ambiguous' || $this->rows[$index]['undecided'] === false) {
            return;
        }

        $asked = $this->rows[$index];
        $offered = $this->offeredCandidateIds($asked);

        if ($offered === []) {
            return;
        }

        // One that waits unticked in another box is ticked there
        $unticked = array_values(array_filter(array_map($this->untickedRowOf(...), $offered)));
        $offered = array_values(array_filter($offered, fn (string $puzzleId): bool => $this->untickedRowOf($puzzleId) === null));

        if (!$this->makeRoomFor(count($offered) - 1, [$row])) {
            $this->notify('full', $asked['ean'], null);
            return;
        }

        $new = [];

        foreach ($offered as $position => $puzzleId) {
            $new[] = self::row($position === 0 ? $row : $this->newRowKey(), $asked['ean'], 'resolved', $puzzleId, $asked['candidateIds']);
        }

        $this->replaceEntry($row, $new);

        foreach ($unticked as $key) {
            $this->tickRow($key);
        }
        $told = true;

        try {
            $this->messageBus->dispatch(new SuggestPuzzleBox($profile->playerId, $asked['candidateIds']));
        } catch (HttpExceptionInterface $refusal) {
            // Answered meanwhile, or one of them is secret: the player's answer adds nothing
            $this->logger->info('A box of scanned puzzles was not suggested', ['exception' => $refusal]);
            $told = false;
        } catch (\Throwable $exception) {
            $this->logger->warning('A box of scanned puzzles could not be suggested', ['ean' => $asked['ean'], 'exception' => $exception]);
            $told = false;
        }

        $this->notify($told ? 'suggested' : 'found', $asked['ean'], null, $new !== [] || $unticked === [] ? $row : $this->entryKey($unticked[0]));
    }

    /**
     * Unticks one puzzle of a box ("missing from my copy"), or ticks it again.
     */
    #[LiveAction]
    public function tick(#[LiveArg] string $row): void
    {
        $this->clearTransient();
        $index = $this->rowIndex($row);

        if ($index === null || $this->rows[$index]['boxId'] === null) {
            return;
        }

        $this->tickRow($row, $this->rows[$index]['state'] === 'left_out');
    }

    private function tickRow(string $key, bool $ticked = true): void
    {
        $this->rows = array_map(
            static fn (array $row): array => $row['key'] === $key ? array_replace($row, ['state' => $ticked ? 'resolved' : 'left_out']) : $row,
            $this->rows,
        );
        $this->hydratedRows = null;
        $this->doneKeys = array_values(array_diff($this->doneKeys, [$key]));
    }

    /**
     * The row where the puzzle waits unticked in its box. Whoever adds the puzzle in another way ticks it there - it is
     * never in the tray twice.
     */
    private function untickedRowOf(string $puzzleId): null|string
    {
        foreach ($this->rows as $row) {
            if ($row['puzzleId'] === $puzzleId && $row['state'] === 'left_out') {
                return $row['key'];
            }
        }

        return null;
    }

    #[LiveAction]
    public function choose(#[LiveArg] string $row, #[LiveArg] string $puzzleId): void
    {
        $this->clearTransient();
        $this->requireMember();

        $index = $this->rowIndex($row);

        if ($index === null || !in_array($puzzleId, $this->rows[$index]['candidateIds'], true)) {
            return;
        }

        $ean = $this->rows[$index]['ean'];

        if ($this->holdsPuzzle($puzzleId, $row)) {
            // Taken by another row meanwhile: this row goes when it has nothing else to offer
            if ($this->offeredCandidateIds($this->rows[$index]) === [] && $this->rows[$index]['boxIds'] === []) {
                $this->remove($row);
            }

            $this->notify('duplicate', $ean, null);
            return;
        }

        $this->notify('chosen', $ean, null, $this->resolveRowTo($row, $puzzleId));
    }

    #[LiveAction]
    public function reopen(#[LiveArg] string $row): void
    {
        $this->clearTransient();
        $index = $this->rowIndex($row);

        if ($index === null) {
            return;
        }

        $ean = $this->rows[$index]['ean'];
        $code = Ean::tryFrom($ean);

        if ($this->rows[$index]['state'] === 'unknown') {
            if ($code !== null) {
                $this->openResolveSheet($code);
            }

            return;
        }

        // A resolved row (or box) goes back to the chooser when the code means several things that no other row
        // holds (its own pick stays among them)
        $lookup = $code !== null ? $this->getMultiscanCandidates->lookup($code) : new ScannedEanLookup([]);
        $candidates = $lookup->puzzles;
        $meaning = $code !== null ? $this->meaningOf($code, $lookup) : new ScannedBarcodeMeaning([], []);
        $own = $this->rows[$index];
        $entry = $this->entryKeys($row);
        $singles = array_filter($meaning->singles, fn (PuzzleOverview $c): bool => !$this->holdsPuzzle($c->puzzleId, ...$entry));
        $boxes = array_filter($meaning->boxes, fn (PuzzleBoxView $box): bool => $box->boxId === $own['boxId'] || !$this->hasBox($box->boxId));
        $otherBoxes = array_filter($boxes, static fn (PuzzleBoxView $box): bool => $box->boxId !== $own['boxId']);

        if (count($singles) + count($boxes) > 1 || $otherBoxes !== []) {
            $this->replaceRow($row, self::chooser($row, $ean, $this->offerOf($meaning)));
            return;
        }

        // The code's only match (or the only one left) is not the box in hand: find the right puzzle, or add it
        if ($code !== null && $own['boxId'] !== null) {
            $this->openResolveSheet($code, $row, [...$this->puzzleIdsOfBox($own['boxId']), ...array_map(static fn (PuzzleOverview $c): string => $c->puzzleId, $candidates)]);
        } elseif ($code !== null && $own['puzzleId'] !== null) {
            $this->openResolveSheet($code, $row, [$own['puzzleId']]);
        }
    }

    /**
     * "None of these" under the puzzles a shared code offers: the box is another puzzle carrying the same code.
     */
    #[LiveAction]
    public function noneOfThese(#[LiveArg] string $row): void
    {
        $this->clearTransient();
        $index = $this->rowIndex($row);

        if ($index === null || $this->rows[$index]['state'] !== 'ambiguous') {
            return;
        }

        $code = Ean::tryFrom($this->rows[$index]['ean']);

        if ($code !== null) {
            $offeredBoxes = array_intersect_key($this->boxes(), array_flip($this->rows[$index]['boxIds']));
            $this->openResolveSheet($code, $row, [
                ...$this->rows[$index]['candidateIds'],
                ...array_merge(...array_map(static fn (PuzzleBoxView $box): array => $box->puzzleIds(), array_values($offeredBoxes))),
            ]);
        }
    }

    /**
     * Takes the row out - all of a box, when it is one of a box.
     */
    #[LiveAction]
    public function remove(#[LiveArg] string $row): void
    {
        $this->clearTransient();
        $index = $this->rowIndex($row);

        if ($index === null) {
            return;
        }

        $sheetRow = $this->resolvingRowKey();
        $entry = $this->entryKeys($row);
        $takenOut = array_filter($this->rows, static fn (array $r): bool => in_array($r['key'], $entry, true));
        $this->replaceEntry($row, []);
        $this->doneKeys = array_values(array_diff($this->doneKeys, $entry));
        $this->offerNoMore($takenOut);

        if (in_array($sheetRow, $entry, true)) {
            $this->closeResolveSheet();
        }
    }

    /**
     * Taken out is "not in my box": the next read of the code never brings it back while other rows of it are there
     * ("Not this one?" on those still offers everything).
     *
     * @param array<TrayRow> $takenOut
     */
    private function offerNoMore(array $takenOut): void
    {
        $codes = array_column($takenOut, 'ean');
        $gone = [];

        foreach ($takenOut as $row) {
            array_push($gone, ...array_filter([$row['puzzleId'], $row['boxId']]), ...($row['state'] === 'ambiguous' ? [...$row['candidateIds'], ...$row['boxIds']] : []));
        }

        $this->rows = array_map(static fn (array $row): array => !in_array($row['ean'], $codes, true) || $row['state'] === 'ambiguous' ? $row : array_replace($row, [
            'candidateIds' => array_values(array_diff($row['candidateIds'], $gone)),
            'boxIds' => array_values(array_diff($row['boxIds'], $gone)),
        ]), $this->rows);
        $this->hydratedRows = null;
    }

    #[LiveAction]
    public function askClear(): void
    {
        $this->clearTransient();
        $this->confirmingClear = true;
    }

    #[LiveAction]
    public function cancelClear(): void
    {
        $this->confirmingClear = false;
    }

    #[LiveAction]
    public function clear(): void
    {
        $this->clearTransient();
        $this->rows = [];
        $this->doneKeys = [];
        $this->recap = null;
        $this->moveSources = [];
        $this->closeResolveSheet();
    }

    /**
     * Removes the rows an Apply took; what still waits for an action (or a decision) stays.
     */
    #[LiveAction]
    public function clearDone(): void
    {
        $this->clearTransient();
        $this->keepDoneKeysAndSheetInStep();

        foreach ($this->finishedEntries(evenWithTheSheetOpen: true) as $entry) {
            $this->remove($entry[0]);
        }
    }

    /** What "Clear done" would take: a box counts once nothing ticked in it is left to do */
    public function doneCount(): int
    {
        return count(array_intersect($this->doneKeys, array_merge(...$this->finishedEntries(evenWithTheSheetOpen: true))));
    }

    /**
     * Puts back a tray the browser kept for this tab (multiscan controller, sessionStorage) after
     * the page was reloaded - on phones opening the camera can make the browser drop the page.
     * Every code is looked up again, like a fresh scan: nothing from the browser is trusted beyond
     * "these codes, and this puzzle where it was picked among several".
     */
    #[LiveAction]
    public function restore(#[LiveArg] string $state): void
    {
        $this->clearTransient();
        $profile = $this->requireMember();

        if ($this->rows !== []) {
            return;
        }

        $data = json_decode($state, true);

        if (!is_array($data) || !is_array($data['rows'] ?? null)) {
            return;
        }

        /** @var array<string, ScannedEanLookup> $candidatesByCode */
        $candidatesByCode = [];
        $ownPicks = $this->restorablePicksOutsideCandidates($data['rows'], $candidatesByCode, $profile->playerId);
        $savedBoxes = $this->restorableBoxes($data['rows']);
        /** @var array<string, ScannedBarcodeMeaning> $meaningByCode */
        $meaningByCode = [];

        foreach ($data['rows'] as $saved) {
            // Only one big box may go over the limit (makeRoomFor())
            if (count($this->rows) >= self::MAX_ROWS && (!is_array($saved) || !is_string($saved['box'] ?? null) || $saved['box'] !== $this->rows[0]['boxId'] || count($this->rows) >= PuzzleBox::MAX_PUZZLES)) {
                break;
            }

            if (!is_array($saved) || !is_string($saved['ean'] ?? null)) {
                continue;
            }

            $code = Ean::tryFrom($saved['ean']);

            if ($code === null) {
                continue;
            }

            // Unticked in a box that is no more: the same as when a box is taken apart (letGoOfDissolvedBoxes())
            if (($saved['leftOut'] ?? false) === true && (!is_string($saved['box'] ?? null) || !isset($savedBoxes[$saved['box']]))) {
                continue;
            }

            $lookup = $candidatesByCode[$code->digits] ??= $this->getMultiscanCandidates->lookup($code);
            $candidates = $lookup->puzzles;
            $candidateIds = array_map(static fn (PuzzleOverview $c): string => $c->puzzleId, $candidates);
            $savedId = is_string($saved['puzzleId'] ?? null) ? $saved['puzzleId'] : null;
            $savedPick = $savedId !== null && in_array($savedId, $candidateIds, true) && !$this->hasPuzzle($savedId)
                ? $savedId
                : null;
            $key = $this->newRowKey();
            $savedBox = is_string($saved['box'] ?? null) ? ($savedBoxes[$saved['box']] ?? null) : null;
            // One candidate that was picked needs no asking what else the code means
            $offer = $savedPick !== null && count($candidates) === 1 && $savedBox === null
                ? ['candidateIds' => [], 'boxIds' => [], 'undecided' => false, 'foundIds' => []]
                : $this->offerOf($meaningByCode[$code->digits] ??= $this->meaningOf($code, $lookup));
            // What was taken out before the reload stays out (offerNoMore())
            $left = is_array($saved['offers'] ?? null) ? self::narrowed($offer, array_filter($saved['offers'], is_string(...))) : $offer;

            if ($savedBox !== null && $savedId !== null && $savedBox->numberOf($savedId) !== null && !$this->hasPuzzle($savedId)) {
                $this->rows[] = self::row(
                    $key,
                    $code->digits,
                    ($saved['leftOut'] ?? false) === true ? 'left_out' : 'resolved',
                    $savedId,
                    $left['candidateIds'],
                    array_values(array_diff($left['boxIds'], [$savedBox->boxId])),
                    $savedBox->boxId,
                );
            } elseif ($savedPick === null && $savedId !== null && isset($ownPicks[$savedId]) && !$this->hasPuzzle($savedId)) {
                // Linked through "Not this puzzle?" or waiting for a moderator: the player's pick, not one of the code's
                $this->rows[] = self::row($key, $code->digits, 'resolved', $savedId);
            } elseif ($this->rowsOf($code) !== []) {
                // Another row of a code several puzzles share comes back only with its own pick
                if ($savedPick === null) {
                    continue;
                }

                $this->rows[] = self::row($key, $code->digits, 'resolved', $savedPick, $left['candidateIds'], $left['boxIds']);
            } else {
                $pickedId = $savedPick ?? (count($candidates) === 1 && $offer['boxIds'] === [] ? $candidates[0]->puzzleId : null);

                $this->rows[] = match (true) {
                    $pickedId !== null => self::row($key, $code->digits, 'resolved', $pickedId, $left['candidateIds'], $left['boxIds']),
                    $candidates === [] && $offer['boxIds'] === [] => self::row($key, $code->digits, 'unknown'),
                    default => self::chooser($key, $code->digits, $offer),
                };
            }

            // Taken by an Apply before the reload - still makes room in a full tray
            $restored = $this->rows[count($this->rows) - 1];

            if (($saved['done'] ?? false) === true && $restored['key'] === $key && $restored['state'] === 'resolved' && $restored['puzzleId'] !== null && $restored['puzzleId'] === $savedId) {
                $this->doneKeys[] = $key;
            }
        }

        if (is_string($data['action'] ?? null) && MultiscanAction::tryFrom($data['action']) !== null) {
            $this->action = $data['action'];
        }

        if (is_string($data['collectionId'] ?? null) && ($data['collectionId'] === Collection::SYSTEM_ID || $this->collectionBelongsToPlayer($data['collectionId']))) {
            $this->collectionId = $data['collectionId'];
            // Only a target the player chose stays one for Move; a restored default is still a default
            $this->collectionPicked = ($data['collectionPicked'] ?? false) === true;
        }

        $this->alignTargetWithAction();

        // A quick-add that was being filled in comes back with what was typed (the photo is retaken)
        $sheet = $data['sheet'] ?? null;

        $sheetCode = is_array($sheet) && is_string($sheet['ean'] ?? null) ? Ean::tryFrom($sheet['ean']) : null;

        $sheetRow = is_array($sheet) && $sheetCode !== null ? $this->restoredSheetRow($sheet, $sheetCode) : null;

        if (is_array($sheet) && $sheetCode !== null && $sheetRow !== null) {
            $this->openResolveSheet($sheetCode, $sheetRow['key'], $sheetRow['rejected']);
            $this->quickAddOpen = ($sheet['quickAddOpen'] ?? false) === true;
            $this->newName = is_string($sheet['name'] ?? null) ? mb_substr($sheet['name'], 0, 255) : '';
            $this->newPiecesCount = is_string($sheet['pieces'] ?? null) ? mb_substr($sheet['pieces'], 0, 6) : '';
            $this->newBrandName = is_string($sheet['brandName'] ?? null) ? mb_substr($sheet['brandName'], 0, 100) : '';

            // A brand id or a typed new brand's name (the picker holds both); older trays kept a typed one apart
            if (is_string($sheet['brand'] ?? null) && trim($sheet['brand']) !== '') {
                $this->newBrand = mb_substr(trim($sheet['brand']), 0, 100);
            }

            // Same puzzle id as before the reload: a create that did go through is found, not repeated. The id comes
            // from the browser - taken only while no puzzle has it or the puzzle is this player's own creation, never
            // somebody else's (a secret one would show in the tray)
            if (
                is_string($sheet['quickAddId'] ?? null)
                && Uuid::isValid($sheet['quickAddId'])
                && $this->isFreeOrOwnPuzzleId($sheet['quickAddId'], $profile->playerId)
            ) {
                $this->quickAddId = $sheet['quickAddId'];
            }
        }

        if ($this->rows !== []) {
            $this->notify('restored', '', (string) count($this->rows));
        }
    }

    #[LiveAction]
    public function dismissRecap(): void
    {
        $this->recap = null;
    }

    #[LiveAction]
    public function dismissError(): void
    {
        $this->error = null;
        $this->errorParams = [];
    }

    /**
     * Unknown rows get a fresh lookup - the puzzle may have been added meanwhile
     * (the full add form in another tab, a link by somebody else).
     */
    #[LiveAction]
    public function recheckUnknown(): void
    {
        $this->clearTransient();
        $resolved = 0;

        foreach ($this->rows as $row) {
            if ($row['state'] !== 'unknown') {
                continue;
            }

            $code = Ean::tryFrom($row['ean']);

            if ($code === null) {
                continue;
            }

            $meaning = $this->meaningOf($code, $this->getMultiscanCandidates->lookup($code));
            $puzzle = $meaning->thePuzzle();
            $box = $meaning->theBox();
            $found = false;

            if ($puzzle !== null && !$this->holdsPuzzle($puzzle->puzzleId)) {
                $this->resolveRowTo($row['key'], $puzzle->puzzleId);
                $found = true;
            } elseif ($box !== null && !$this->hasBox($box->boxId)) {
                $found = $this->addBox($code, $box, $this->offerOf($meaning), replaces: $row['key']);
            }

            if ($found) {
                $resolved++;

                if ($this->resolvingEan === $row['ean']) {
                    $this->closeResolveSheet();
                }
            }
        }

        if ($resolved > 0) {
            $this->notify('rechecked', '', (string) $resolved);
        }
    }

    // ------------------------------------------------------------------ applying

    #[LiveAction]
    public function apply(): void
    {
        $this->applyAction(skipBlocked: false);
    }

    /** "Skip N and continue" of the sheet naming the puzzles the action cannot take */
    #[LiveAction]
    public function applySkippingBlocked(): void
    {
        $this->applyAction(skipBlocked: true);
    }

    #[LiveAction]
    public function cancelSkips(): void
    {
        $this->confirmingSkips = false;
    }

    #[LiveAction]
    public function toggleActionSheet(): void
    {
        $this->clearTransient();
        $this->actionSheetOpen = !$this->actionSheetOpen;
    }

    #[LiveAction]
    public function openNotes(): void
    {
        $this->notesOpen = true;
    }

    /**
     * Move: the collection a puzzle held by several collections leaves - asked on its row.
     */
    #[LiveAction]
    public function pickSource(#[LiveArg] string $puzzleId, #[LiveArg] string $collectionId): void
    {
        $this->clearTransient();
        $this->requireMember();

        if (!in_array($puzzleId, $this->resolvedPuzzleIds(), true)) {
            return;
        }

        if (!isset($this->statuses()->puzzleCollections[$puzzleId][$collectionId])) {
            return;
        }

        $this->moveSources[$puzzleId] = $collectionId;
    }

    private function applyAction(bool $skipBlocked): void
    {
        $this->clearTransient();
        $profile = $this->requireMember();

        $action = $this->effectiveAction();
        $this->replaceVanishedPuzzles();

        if ($action === null) {
            $this->actionSheetOpen = true;
            return;
        }

        $report = $this->report();

        if ($report->eligible === []) {
            $this->error = 'multiscan.error.nothing_to_apply';
            return;
        }

        if ($this->needsMoveTarget()) {
            $this->error = 'multiscan.error.move_target_required';
            return;
        }

        if ($action->needsPerson() && trim($this->person) === '') {
            $this->error = 'multiscan.error.person_required';
            return;
        }

        // Puzzles left out for a reason the player should see: asked first, "already there" ones are skipped quietly
        if ($report->blocked() !== [] && !$skipBlocked) {
            $this->confirmingSkips = true;
            return;
        }

        $collectionId = $this->collectionId === Collection::SYSTEM_ID ? null : trim($this->collectionId);

        if ($collectionId === '') {
            $collectionId = null;
        }

        $personName = null;
        $sourceCollectionId = $action->needsSourceCollection() ? $this->effectiveSourceCollectionId() : null;
        $solveDate = null;

        if ($action->needsSolveDate()) {
            try {
                // The month and day selects are off until the part before them is picked: what they still hold
                // then is not shown as chosen, so it is not taken either
                $year = trim($this->solvedYear);
                $month = $year === '' ? '' : trim($this->solvedMonth);
                $solveDate = SolveDate::fromParts(
                    $year,
                    $month,
                    $month === '' ? '' : $this->solvedDay,
                    SolveDate::latestDayOf($this->clock->now(), $profile->timezone, $profile->country),
                );
            } catch (InvalidSolveDate $invalid) {
                $this->error = 'mark_solved.when.error.' . $invalid->reason;
                return;
            }
        }

        if ($action->needsSourceCollection() && $sourceCollectionId === null) {
            $this->error = 'multiscan.error.collection_not_found';
            return;
        }

        try {
            if ($action->needsTargetCollection() && $collectionId !== null && !$this->collectionBelongsToPlayer($collectionId)) {
                if (Uuid::isValid($collectionId)) {
                    $this->error = 'multiscan.error.collection_not_found';
                    return;
                }

                // Not an id: a name typed into the picker - create the collection like the add form does
                $collectionId = $this->createCollection($profile->playerId, mb_substr($collectionId, 0, 100));
                $this->collectionId = $collectionId;
                $this->collections = null;
            }

            $participant = null;

            if ($action->needsPerson()) {
                $participant = $this->participantParser->parse($this->person, $profile->playerId);
                $personName = $participant->displayName;
            }

            $notes = trim($this->notes) === '' ? null : trim($this->notes);

            $message = match ($action) {
                MultiscanAction::AddToLibrary => new AddPuzzlesToCollection($profile->playerId, $report->eligible, $collectionId),
                MultiscanAction::MoveToCollection => new MoveScannedPuzzlesToCollection(
                    $profile->playerId,
                    array_map(self::nullForSystem(...), array_intersect_key($report->sources, array_flip($report->eligible))),
                    $collectionId,
                ),
                MultiscanAction::RemoveFromCollection => new RemovePuzzlesFromCollection($profile->playerId, $report->eligible, self::nullForSystem($sourceCollectionId)),
                MultiscanAction::AddToWishlist => new AddPuzzlesToWishList($profile->playerId, $report->eligible),
                MultiscanAction::Lend => new LendPuzzlesToPlayer($profile->playerId, $report->eligible, $participant?->playerId, $participant?->playerName, $notes),
                MultiscanAction::Borrow => new BorrowPuzzlesFromPlayer($profile->playerId, $report->eligible, $participant?->playerId, $participant?->playerName, $notes),
                MultiscanAction::Return => new ReturnLentPuzzles($profile->playerId, $report->eligible),
                MultiscanAction::MarkSolved => new MarkPuzzlesSolved($profile->playerId, $report->eligible, $solveDate),
            };

            $this->messageBus->dispatch($message);
        } catch (HandlerFailedException $e) {
            $this->failWith($e->getPrevious() ?? $e);
            return;
        } catch (PlayerNotFound | CannotLendToSelf | PuzzleNotRevealedYet | CollectionNotFound $e) {
            // HTTP exceptions of the handler arrive unwrapped (UnwrapHttpExceptionMiddleware)
            $this->failWith($e);
            return;
        } catch (PuzzleNotFound $e) {
            $this->takeOutUnavailablePuzzles($e);
            return;
        }

        $names = [];

        foreach ($report->eligible as $puzzleId) {
            if (isset($report->counterpartyNames[$puzzleId])) {
                $names[$puzzleId] = $report->counterpartyNames[$puzzleId];
            }
        }

        if ($action === MultiscanAction::MoveToCollection) {
            $personName = $this->collectionLabel($collectionId ?? Collection::SYSTEM_ID);
        } elseif ($action === MultiscanAction::RemoveFromCollection && $sourceCollectionId !== null) {
            $personName = $this->collectionLabel($sourceCollectionId);
        }

        // The pile stays where it was taken from: an automatic source would now be the target of the move
        if ($sourceCollectionId !== null) {
            $this->sourceCollectionId = $sourceCollectionId;
        }

        // What was applied stays the action: the suggestion would now point elsewhere (the puzzles moved)
        $this->action = $action->value;

        $this->recap = [
            'action' => $action->value,
            'puzzleIds' => $report->eligible,
            'person' => $personName,
            'names' => $names,
            'alreadyThere' => count($report->alreadyDone()),
        ];

        // The pile stays: "add to library, then lend them" is the everyday sequence, so every
        // row keeps its place and only its chip changes; "Clear all" empties the tray. The rows are done now: a full
        // tray makes room by dropping the oldest of them, "Clear done" removes them
        $taken = [...$report->eligible, ...array_keys($report->alreadyDone())];

        foreach ($this->rows as $row) {
            if ($row['puzzleId'] !== null && in_array($row['puzzleId'], $taken, true) && !in_array($row['key'], $this->doneKeys, true)) {
                $this->doneKeys[] = $row['key'];
            }
        }

        $this->notes = '';
        $this->notesOpen = false;
        $this->getUserPuzzleStatuses->reset();
        $this->hydratedRows = null;
    }

    // ------------------------------------------------------------------ resolve sheet

    #[LiveAction]
    public function closeResolve(): void
    {
        $this->clearTransient();
        $this->closeResolveSheet();
    }

    #[LiveAction]
    public function toggleQuickAdd(): void
    {
        $this->resolveError = null;
        $this->quickAddOpen = !$this->quickAddOpen;

        // The name just searched for is the new puzzle's name - never typed twice
        if ($this->quickAddOpen && trim($this->newName) === '' && trim($this->resolveQuery) !== '') {
            $this->newName = mb_substr(trim($this->resolveQuery), 0, 255);
        }
    }

    #[LiveAction]
    public function link(#[LiveArg] string $puzzleId): void
    {
        $this->clearTransient();
        $profile = $this->requireMember();

        if ($this->resolvingEan === null || !Uuid::isValid($puzzleId) || in_array($puzzleId, $this->rejectedIds, true)) {
            return;
        }

        $ean = $this->resolvingEan;
        $key = $this->resolvingRowKey() ?? $this->newRowKey();
        $shared = $this->rejectedIds !== [];

        if ($this->holdsPuzzle($puzzleId, ...$this->entryKeys($key))) {
            $this->remove($key);
            $this->notify('duplicate', $ean, null);
            return;
        }

        try {
            $this->messageBus->dispatch(new LinkEanToPuzzle($puzzleId, $profile->playerId, $ean, alsoOnOtherPuzzles: $shared));
        } catch (HandlerFailedException $e) {
            $this->resolveError = match (true) {
                $e->getPrevious() instanceof EanAlreadyAssigned => 'multiscan.resolve.error.already_assigned',
                $e->getPrevious() instanceof InvalidEan => 'multiscan.resolve.error.invalid_ean',
                default => 'multiscan.resolve.error.link_failed',
            };
            return;
        } catch (PuzzleNotFound) {
            // An HTTP exception of the handler arrives unwrapped (UnwrapHttpExceptionMiddleware) - a puzzle kept secret
            $this->resolveError = 'multiscan.resolve.error.link_failed';
            return;
        }

        $this->notify('linked', $ean, null, $this->resolveRowTo($key, $puzzleId, keepCandidates: !$shared));
        $this->closeResolveSheet();
    }

    /**
     * @param string $photoToken the box photo, uploaded by the browser in the background (DirectPhotoUpload,
     *                           docs/features/photo-uploads/README.md) - used when no file comes with the request
     * @param string $photoMetadata what the browser read from the photo before it shrank it (JSON, BrowserImageSummary,
     *                              docs/features/upload-image-metadata.md) - else the one kept with the token
     */
    #[LiveAction]
    public function createPuzzle(Request $request, #[LiveArg] string $photoToken = '', #[LiveArg] string $photoMetadata = ''): void
    {
        $this->clearTransient();
        $profile = $this->requireMember();

        if ($this->resolvingEan === null) {
            return;
        }

        $ean = Ean::tryFrom($this->resolvingEan);
        $name = trim($this->newName);
        $pieces = (int) trim($this->newPiecesCount);
        $brand = $this->resolveBrandInput();

        // The rule of every form (EanList::invalidCodes()) - a code no form would store is not stored from here either
        if ($ean !== null && EanList::isAcceptedNewCode($this->resolvingEan) === false) {
            $this->resolveError = 'multiscan.resolve.error.invalid_ean';
            $this->quickAddOpen = true;
            return;
        }

        if ($ean === null || $name === '' || $pieces < 2 || $brand === '') {
            $this->resolveError = 'multiscan.resolve.error.fill_all';
            $this->quickAddOpen = true;
            return;
        }

        if ($profile->userId === null) {
            throw new PlayerNotFound();
        }

        $key = $this->resolvingRowKey() ?? $this->newRowKey();
        $puzzleId = $this->quickAddId !== null && Uuid::isValid($this->quickAddId)
            ? Uuid::fromString($this->quickAddId)
            : Uuid::uuid7();
        $existingRecord = $this->getPuzzleRecord->byId($puzzleId->toString());

        if ($existingRecord !== null) {
            // A retry after the answer got lost on the way: this player created it already - just use it
            if ($existingRecord->addedById === $profile->playerId) {
                $this->notify('created', $ean->digits, $name, $this->resolveRowTo($key, $puzzleId->toString()));
                $this->closeResolveSheet();
                return;
            }

            // Somebody else's puzzle has that id - never take it over, create a new one
            $puzzleId = Uuid::uuid7();
        }

        // Somebody registered the code meanwhile (or it is a hidden puzzle): never create a duplicate
        $existing = $this->findPuzzlesByExactEan->ids($ean);
        $shared = $this->rejectedIds !== [];

        if ($existing !== [] && $shared) {
            // "Not this puzzle?": the puzzles the player ruled out may carry the code - a new puzzle shares it. Any
            // other puzzle (one registered meanwhile, a hidden one) is handled as below
            $allCandidates = $this->getMultiscanCandidates->forEan($ean);
            $visibleIds = array_map(static fn (PuzzleOverview $c): string => $c->puzzleId, $allCandidates);
            $hiddenOwners = array_diff($existing, $visibleIds);
            $candidates = array_values(array_filter($allCandidates, fn (PuzzleOverview $c): bool => !in_array($c->puzzleId, $this->rejectedIds, true)));

            if ($hiddenOwners === [] && $candidates === []) {
                $existing = [];
            }
        }

        if ($existing !== []) {
            $candidates = array_values(array_filter(
                $this->getMultiscanCandidates->forEan($ean),
                fn (PuzzleOverview $c): bool => !in_array($c->puzzleId, $this->rejectedIds, true),
            ));

            if (count($candidates) === 1) {
                $this->resolveRowTo($key, $candidates[0]->puzzleId);
                $this->notify('rechecked', $ean->digits, '1');
                $this->closeResolveSheet();
            } elseif (count($candidates) > 1) {
                // Several visible puzzles carry it now: let the member pick, as a fresh scan would
                $this->replaceRow($key, self::row(
                    $key,
                    $ean->digits,
                    'ambiguous',
                    candidateIds: array_map(static fn (PuzzleOverview $c): string => $c->puzzleId, $candidates),
                ));
                $this->notify('ambiguous', $ean->digits, null, $key);
                $this->closeResolveSheet();
            } else {
                // Only a hidden puzzle carries it - answered like any other failure: "already assigned" would tell
                // that a secret box has this code
                $this->resolveError = 'multiscan.resolve.error.create_failed';
            }

            return;
        }

        // Same rule as the add form: no new puzzle without a photo of its box
        $photo = $request->files->get('photo');

        $browserMetadata = BrowserImageSummary::fromJson($photoMetadata);

        if (!$photo instanceof UploadedFile && $photoToken !== '') {
            $photo = $this->photoStash->restore($photoToken, $profile->playerId);
            $browserMetadata ??= $this->photoStash->browserMetadata($photoToken, $profile->playerId);
        }

        if (!$photo instanceof UploadedFile) {
            $this->resolveError = 'multiscan.resolve.error.photo_required';
            $this->quickAddOpen = true;
            return;
        }

        if (count($this->validator->validate($photo, PuzzleBoxPhoto::constraint())) > 0) {
            $this->resolveError = 'multiscan.resolve.error.photo_invalid';
            $this->quickAddOpen = true;
            return;
        }

        try {
            $this->messageBus->dispatch(new AddPuzzle(
                puzzleId: $puzzleId,
                userId: $profile->userId,
                puzzleName: $name,
                brand: $brand,
                piecesCount: $pieces,
                puzzlePhoto: $photo,
                eans: EanList::fromStored($ean->digits),
                brandCodes: BrandCodeList::fromStored(null),
                puzzlePhotoBrowserMetadata: $browserMetadata,
            ));
        } catch (ManufacturerNotFound) {
            // The picked brand is gone (merged or deleted since the sheet opened). Not wrapped:
            // UnwrapHttpExceptionMiddleware rethrows a handler's HTTP exception as it is
            $this->resolveError = 'multiscan.resolve.error.brand_not_found';
            $this->quickAddOpen = true;
            return;
        } catch (HandlerFailedException) {
            $this->resolveError = 'multiscan.resolve.error.create_failed';
            $this->quickAddOpen = true;
            return;
        }

        $this->resolveRowTo($key, $puzzleId->toString(), keepCandidates: !$shared);
        $this->notify('created', $ean->digits, $name, $key);
        $this->closeResolveSheet();
    }

    // ------------------------------------------------------------------ rendering helpers

    /**
     * The action the bar shows: the one picked, else the suggestion; Add to library when there is neither (only for
     * code that needs some action - the template asks effectiveAction()).
     */
    public function currentAction(): MultiscanAction
    {
        return $this->effectiveAction() ?? MultiscanAction::AddToLibrary;
    }

    public function pickedAction(): null|MultiscanAction
    {
        return MultiscanAction::tryFrom($this->action);
    }

    /** Null = nothing picked and no good guess: the bar says "Choose action", Apply stays off */
    public function effectiveAction(): null|MultiscanAction
    {
        return $this->pickedAction() ?? $this->suggestedAction();
    }

    public function isSuggestion(): bool
    {
        return $this->pickedAction() === null && $this->suggestedAction() !== null;
    }

    /**
     * What the scanned puzzles and the page the scan started from say should happen (docs/features/multiscan/README.md
     * "Suggested action"). Only ever preselects - nothing is applied without Apply.
     */
    public function suggestedAction(): null|MultiscanAction
    {
        if ($this->hint === 'return') {
            return MultiscanAction::Return;
        }

        if ($this->hint === 'wishlist') {
            return MultiscanAction::AddToWishlist;
        }

        $ids = array_values(array_unique($this->resolvedPuzzleIds()));

        if ($ids === []) {
            return null;
        }

        $statuses = $this->statuses();
        $lending = array_filter($ids, static fn (string $id): bool => isset($statuses->lentPuzzleIds[$id]) || isset($statuses->borrowedPuzzleIds[$id]));

        if (count($lending) === count($ids)) {
            return MultiscanAction::Return;
        }

        $context = $this->contextCollectionId();

        foreach ($ids as $puzzleId) {
            if (isset($statuses->borrowedPuzzleIds[$puzzleId])) {
                continue;
            }

            $missing = $context !== null
                ? !isset($statuses->puzzleCollections[$puzzleId][$context])
                : !in_array($puzzleId, $statuses->collection, true);

            if ($missing) {
                return MultiscanAction::AddToLibrary;
            }
        }

        return null;
    }

    /** The collection whose page the scan started from, while it is still the player's own */
    public function contextCollectionId(): null|string
    {
        return $this->context !== '' && $this->collectionBelongsToPlayer($this->context) ? $this->context : null;
    }

    /**
     * The action sheet: every action with how many scanned puzzles it fits, grouped all / some / none (in that
     * order, the sheet's order within a group); a "none" action carries the reason of its first skipped puzzle.
     *
     * @return list<array{action: MultiscanAction, count: int, group: string, reason: null|string, reasonParams: array<string, string>}>
     */
    public function actionMenu(): array
    {
        $ids = $this->resolvedPuzzleIds();
        $total = count(array_unique($ids));
        $statuses = $this->statuses();
        $entries = ['all' => [], 'some' => [], 'none' => []];

        foreach (MultiscanAction::cases() as $action) {
            $report = $this->reportFor($action, $ids, $statuses);
            $count = count($report->eligible);
            $group = match (true) {
                $total === 0 => 'all',
                $count === $total => 'all',
                $count > 0 => 'some',
                default => 'none',
            };
            $firstSkipped = array_key_first($report->skipped);
            $reason = $group === 'none' && $firstSkipped !== null ? $report->skipped[$firstSkipped] : null;
            $reasonParams = $firstSkipped !== null && isset($report->counterpartyNames[$firstSkipped]) ? ['%name%' => $report->counterpartyNames[$firstSkipped]] : [];

            if ($reason === 'already_lent' && $reasonParams === []) {
                $reason = 'already_lent_unnamed';
            }

            $entries[$group][] = ['action' => $action, 'count' => $count, 'group' => $group, 'reason' => $reason, 'reasonParams' => $reasonParams];
        }

        return [...$entries['all'], ...$entries['some'], ...$entries['none']];
    }

    public function scannedCount(): int
    {
        return count(array_unique($this->resolvedPuzzleIds()));
    }

    /**
     * Why nothing can be applied, for the bar: the first skipped puzzle's reason (null while something can be).
     *
     * @return null|array{reason: string, params: array<string, string>}
     */
    public function nothingEligibleReason(): null|array
    {
        if ($this->effectiveAction() === null) {
            return null;
        }

        $report = $this->report();

        if ($report->eligible !== [] || $report->skipped === []) {
            return null;
        }

        $puzzleId = (string) array_key_first($report->skipped);
        $reason = $report->skipped[$puzzleId];
        $params = isset($report->counterpartyNames[$puzzleId]) ? ['%name%' => $report->counterpartyNames[$puzzleId]] : [];

        return ['reason' => $reason === 'already_lent' && $params === [] ? 'already_lent_unnamed' : $reason, 'params' => $params];
    }

    /**
     * The confirm sheet: the scanned puzzles the action cannot take, with why.
     *
     * @return list<array{row: MultiscanRow, reason: string, params: array<string, string>}>
     */
    public function blockedRows(): array
    {
        $blocked = $this->report()->blocked();
        $rows = [];

        foreach ($this->trayRows() as $row) {
            if ($row->puzzle !== null && isset($blocked[$row->puzzle->puzzleId]) && $row->reason !== null) {
                $rows[] = ['row' => $row, 'reason' => $row->reason, 'params' => $row->reasonParams];
            }
        }

        return $rows;
    }

    /** Move / Add: the target's name for "A → B" and the bar; null = the system collection (translated by the template) */
    public function targetCollectionName(): null|string
    {
        if ($this->collectionId === Collection::SYSTEM_ID || trim($this->collectionId) === '') {
            return null;
        }

        $label = $this->collectionLabel($this->collectionId);

        // Not one of the player's collections: a name typed into the picker, created on Apply
        return $label === Collection::SYSTEM_ID ? $this->collectionId : $label;
    }

    /**
     * @return list<MultiscanAction>
     */
    public function actions(): array
    {
        return MultiscanAction::cases();
    }

    /**
     * @return list<MultiscanRow>
     */
    public function trayRows(): array
    {
        if ($this->hydratedRows !== null) {
            return $this->hydratedRows;
        }

        $ids = [];
        $offered = [];

        foreach ($this->rows as $row) {
            if ($row['puzzleId'] !== null) {
                $ids[] = $row['puzzleId'];
            }

            if ($row['state'] === 'ambiguous') {
                $offered[$row['key']] = $this->offeredCandidateIds($row);
                array_push($ids, ...$offered[$row['key']]);
            }
        }

        foreach ($this->recap['puzzleIds'] ?? [] as $puzzleId) {
            $ids[] = $puzzleId;
        }

        $puzzles = $this->getPuzzleOverview->byIds($ids);
        $this->recapPuzzles = $puzzles;
        $statuses = $this->statuses();
        $report = $this->report();
        $boxes = $this->boxes();

        $rows = [];

        foreach ($this->rows as $row) {
            $puzzle = $row['puzzleId'] !== null ? ($puzzles[$row['puzzleId']] ?? null) : null;

            if (in_array($row['state'], ['resolved', 'left_out'], true) && $puzzle === null) {
                // Deleted or merged away since it was scanned - shows as unknown, never crashes the tray
                $rows[] = new MultiscanRow($row['key'], $row['ean'], 'unknown', null, [], null, [], false, null, []);
                continue;
            }

            $candidates = [];

            foreach ($offered[$row['key']] ?? [] as $candidateId) {
                if (isset($puzzles[$candidateId])) {
                    $candidates[] = $puzzles[$candidateId];
                }
            }

            // The one the player has is first, and says so
            usort($candidates, static fn (PuzzleOverview $a, PuzzleOverview $b): int => self::isMine($b->puzzleId, $statuses) <=> self::isMine($a->puzzleId, $statuses));
            $offeredBoxes = $row['state'] === 'ambiguous'
                ? array_values(array_filter(array_intersect_key($boxes, array_flip($row['boxIds'])), fn (PuzzleBoxView $box): bool => !$this->hasBox($box->boxId)))
                : [];

            [$chip, $chipParams] = $puzzle !== null ? $this->chipFor($puzzle->puzzleId, $statuses) : [null, []];
            $eligible = $puzzle !== null && $report->isEligible($puzzle->puzzleId);
            $reason = $puzzle !== null ? $report->reasonFor($puzzle->puzzleId) : null;
            $reasonParams = $puzzle !== null && isset($report->counterpartyNames[$puzzle->puzzleId])
                ? ['%name%' => $report->counterpartyNames[$puzzle->puzzleId]]
                : [];

            if ($reason === 'already_lent' && $reasonParams === []) {
                $reason = 'already_lent_unnamed';
            }

            $state = in_array($row['state'], ['resolved', 'ambiguous', 'left_out'], true) ? $row['state'] : 'unknown';
            $held = $puzzle !== null ? ($statuses->puzzleCollections[$puzzle->puzzleId] ?? []) : [];
            $collectionRef = static fn (string $id): array => ['id' => $id, 'name' => $id === Collection::SYSTEM_ID ? null : ($held[$id] ?? null)];
            $moveFrom = $puzzle !== null && $eligible && isset($report->sources[$puzzle->puzzleId]) ? $collectionRef($report->sources[$puzzle->puzzleId]) : null;
            $sourceOptions = $puzzle !== null ? array_map($collectionRef, $report->sourceOptions[$puzzle->puzzleId] ?? []) : [];

            $rows[] = new MultiscanRow($row['key'], $row['ean'], $state, $puzzle, $candidates, $chip, $chipParams, $eligible, $reason, $reasonParams, $moveFrom, $sourceOptions, $row['boxId'], $offeredBoxes, $row['undecided']);
        }

        return $this->hydratedRows = $rows;
    }

    /**
     * @return list<MultiscanRow>
     */
    public function actionableRows(): array
    {
        return array_values(array_filter($this->trayRows(), static fn (MultiscanRow $row): bool => $row->state !== 'unknown' && $row->state !== 'left_out'));
    }

    /**
     * What the tray lists, oldest first: a row each, and a box as one entry holding its puzzles.
     *
     * @return list<MultiscanEntry>
     */
    public function entries(): array
    {
        $boxes = $this->boxes();
        $rowsOfBox = [];
        $entries = [];

        foreach ($this->trayRows() as $row) {
            if ($row->boxId !== null && $row->puzzle !== null) {
                $rowsOfBox[$row->boxId][] = $row;
            }
        }

        foreach ($this->trayRows() as $row) {
            $box = $row->boxId !== null ? ($boxes[$row->boxId] ?? null) : null;

            if ($box !== null) {
                if (isset($rowsOfBox[$box->boxId]) && $rowsOfBox[$box->boxId][0]->key === $row->key) {
                    $entries[] = new MultiscanEntry($row, $box, $rowsOfBox[$box->boxId]);
                }
            } elseif ($row->state === 'resolved' || $row->state === 'ambiguous') {
                $entries[] = new MultiscanEntry($row);
            }
        }

        return $entries;
    }

    /** For a chooser: "In your library" beside the one the player already has */
    public function hasInLibrary(string $puzzleId): bool
    {
        return self::isMine($puzzleId, $this->statuses());
    }

    /**
     * @return list<MultiscanRow>
     */
    public function unresolvedRows(): array
    {
        return array_values(array_filter($this->trayRows(), static fn (MultiscanRow $row): bool => $row->state === 'unknown'));
    }

    public function eligibleCount(): int
    {
        return count($this->report()->eligible);
    }

    /**
     * @return array<string, int> action slug => how many tray rows it applies to
     */
    public function actionCounts(): array
    {
        $counts = [];

        foreach ($this->actionMenu() as $entry) {
            $counts[$entry['action']->value] = $entry['count'];
        }

        return $counts;
    }

    /**
     * What "Return" asks when notes of loans are deleted with it, null = it runs at once
     */
    public function returnQuestion(): null|string
    {
        if ($this->effectiveAction() !== MultiscanAction::Return) {
            return null;
        }

        $returned = $this->report()->eligible;

        return $this->removalWords->returnedTogether($this->statuses()->loansWithNoteAmong($returned), count($returned));
    }

    /**
     * Return has two faces: puzzles coming back to me (I own them) and puzzles I give back (I hold them).
     */
    public function returnFace(): string
    {
        $statuses = $this->statuses();
        $owned = 0;
        $held = 0;

        foreach ($this->resolvedPuzzleIds() as $puzzleId) {
            if (isset($statuses->lentPuzzleIds[$puzzleId])) {
                $owned++;
            } elseif (isset($statuses->borrowedPuzzleIds[$puzzleId])) {
                $held++;
            }
        }

        return match (true) {
            $owned > 0 && $held > 0 => 'mixed',
            $held > 0 => 'give_back',
            default => 'returned',
        };
    }

    /**
     * @return list<PuzzleOverview>
     */
    public function recapPuzzles(): array
    {
        if ($this->recap === null) {
            return [];
        }

        $this->trayRows();
        $puzzles = [];

        foreach ($this->recap['puzzleIds'] as $puzzleId) {
            if (isset($this->recapPuzzles[$puzzleId])) {
                $puzzles[] = $this->recapPuzzles[$puzzleId];
            }
        }

        return $puzzles;
    }

    /**
     * The target picker's options in the library's order, null = the system collection
     *
     * @return list<null|CollectionOverview>
     */
    public function targetOptions(): array
    {
        return CollectionOrder::withMain($this->collectionOptions());
    }

    /**
     * @return list<CollectionOverview>
     */
    public function collectionOptions(): array
    {
        if ($this->collections !== null) {
            return $this->collections;
        }

        $profile = $this->retrieveLoggedUserProfile->getProfile();

        return $this->collections = $profile === null ? [] : array_values($this->getPlayerCollections->byPlayerId($profile->playerId));
    }

    /**
     * The quick-add brand picker's selected option - the only one rendered: the rest (every brand, most puzzles first,
     * with logos) is fetched once by the picker (MultiscanBrandOptionsController). A brand id, or a typed name that
     * becomes a new brand unless it is an existing brand's name (ManufacturerResolver).
     *
     * @return null|array{value: string, text: string, logo: null|string}
     */
    public function selectedBrand(): null|array
    {
        $brand = trim($this->newBrand);

        if ($brand === '') {
            return null;
        }

        if (!Uuid::isValid($brand)) {
            return ['value' => $brand, 'text' => $brand, 'logo' => null];
        }

        if ($brand === $this->resolveBrandId && $this->resolveBrandName !== null) {
            return ['value' => $brand, 'text' => $this->resolveBrandName, 'logo' => null];
        }

        $found = $this->getManufacturers->namesAndLogosByIds([$brand])[$brand] ?? null;

        return $found === null ? null : ['value' => $brand, 'text' => $found['name'], 'logo' => $found['logo']];
    }

    /**
     * @return list<PuzzleOverview>
     */
    public function resolveResults(): array
    {
        $query = trim($this->resolveQuery);

        if ($this->resolvingEan === null || mb_strlen($query) < 2) {
            return [];
        }

        try {
            $results = $this->searchPuzzle->byUserInput(
                // A code the catalogue has already says nothing about the brand of the box in hand
                brandId: $this->rejectedIds === [] ? $this->resolveBrandId : null,
                search: $query,
                pieces: PiecesRange::any(),
                tag: null,
                sortBy: PuzzleSearchCriteria::BEST_MATCH,
                limit: self::SEARCH_LIMIT,
            );
        } catch (ManufacturerNotFound) {
            return [];
        }

        return array_values(array_filter($results, fn (PuzzleOverview $p): bool => !in_array($p->puzzleId, $this->rejectedIds, true)));
    }

    /**
     * "Is it this one?" (docs/features/barcode-scanner/missed-scan-suggestions.md): puzzles another player picked for the
     * code, or of its brand without an EAN whose brand code it carries - linked with the same `link` action as a search
     * result.
     *
     * @return list<MissedScanSuggestion>
     */
    public function resolveSuggestions(): array
    {
        if ($this->resolvingEan === null) {
            return [];
        }

        return array_values(array_filter(
            $this->missedScanSuggestions->forCode($this->resolvingEan, $this->retrieveLoggedUserProfile->getProfile()?->playerId),
            fn (MissedScanSuggestion $s): bool => !in_array($s->puzzle->puzzleId, $this->rejectedIds, true),
        ));
    }

    public function likelyWrongBarcode(): bool
    {
        return $this->resolvingEan !== null && $this->resolveBrandId === null && strlen($this->resolvingEan) !== 13;
    }

    // ------------------------------------------------------------------ internals

    /**
     * @throws HandlerFailedException
     */
    private function createCollection(string $playerId, string $name): string
    {
        $newId = Uuid::uuid7()->toString();

        try {
            $this->messageBus->dispatch(new CreateCollection(
                collectionId: $newId,
                playerId: $playerId,
                name: $name,
                description: null,
                visibility: CollectionVisibility::Private,
            ));
        } catch (HandlerFailedException $e) {
            $previous = $e->getPrevious();

            if ($previous instanceof CollectionAlreadyExists) {
                return $previous->collectionId;
            }

            throw $e;
        }

        return $newId;
    }

    /**
     * People for the person picker, the most useful first: those I lent to (Lend) or borrowed
     * from (Borrow) most often, then the other direction, then favourites not already listed.
     *
     * @return array{recent: list<LendBorrowCounterparty>, favorites: list<PlayerIdentification>}
     */
    public function personSuggestions(): array
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            return ['recent' => [], 'favorites' => []];
        }

        $preferredRole = $this->currentAction() === MultiscanAction::Borrow ? 'borrow' : 'lend';
        $all = $this->getLendBorrowCounterparties->byPlayerId($profile->playerId);
        $recent = [];
        $seen = [];

        foreach ([$preferredRole, $preferredRole === 'lend' ? 'borrow' : 'lend'] as $role) {
            foreach ($all as $counterparty) {
                if ($counterparty->role === $role && !isset($seen[$counterparty->value])) {
                    $seen[$counterparty->value] = true;
                    $recent[] = $counterparty;
                }
            }
        }

        $favorites = [];

        foreach ($this->getFavoritePlayers->forPlayerId($profile->playerId) as $favorite) {
            if (!isset($seen['#' . $favorite->playerCode])) {
                $favorites[] = $favorite;
            }
        }

        return ['recent' => $recent, 'favorites' => $favorites];
    }

    /**
     * Quick-add brand: the picker's value - a brand id or a typed name (newBrandName = a typed name of a tray saved
     * before the picker could take one). AddPuzzleHandler turns a typed name
     * that is an existing brand (ignoring case and spacing, approved or not) into that brand
     * (ManufacturerResolver) - never a duplicate just because somebody typed "Ravensburger" again.
     */
    private function resolveBrandInput(): string
    {
        $typed = trim($this->newBrandName);

        return $typed !== '' ? $typed : trim($this->newBrand);
    }

    private function requireMember(): PlayerProfile
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            throw new PlayerNotFound();
        }

        if ($profile->activeMembership === false) {
            // Each live action is its own request: the page gate is not enough
            throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException('Multiscan is a members-only feature.');
        }

        return $profile;
    }

    private function statuses(): UserPuzzleStatuses
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        return $this->getUserPuzzleStatuses->byPlayerId($profile?->playerId);
    }

    private function report(): MultiscanEligibilityReport
    {
        $action = $this->effectiveAction();

        return $action === null ? MultiscanEligibilityReport::none() : $this->reportFor($action, $this->resolvedPuzzleIds(), $this->statuses());
    }

    /**
     * @param list<string> $puzzleIds
     */
    private function reportFor(MultiscanAction $action, array $puzzleIds, UserPuzzleStatuses $statuses): MultiscanEligibilityReport
    {
        return $this->eligibility->check(
            $action,
            $puzzleIds,
            $statuses,
            $action === MultiscanAction::MoveToCollection ? $this->moveTargetForReport() : self::nullForSystem($this->collectionId),
            // Remove: the one "from"; Move: the collection a puzzle held by several leaves when it is one of them
            $action === MultiscanAction::MoveToCollection ? $this->contextCollectionId() : $this->effectiveSourceCollectionId(),
            $this->moveSources,
        );
    }

    /**
     * The collection "Remove" takes the scanned puzzles out of: the one picked, otherwise the page's collection while
     * it holds some of them, otherwise the collection holding most of them (ties: the first in the picker's order) -
     * scanning a pile from one shelf needs no picking. Null while none of the scanned puzzles is in any collection.
     */
    public function effectiveSourceCollectionId(): null|string
    {
        if ($this->sourceCollectionId !== '' && $this->collectionBelongsToPlayer($this->sourceCollectionId)) {
            return $this->sourceCollectionId;
        }

        $best = null;
        $bestCount = 0;
        $context = $this->contextCollectionId();

        foreach ($this->sourceCollectionOptions() as $option) {
            if ($option['id'] === $context && $option['count'] > 0) {
                return $context;
            }
        }

        foreach ($this->sourceCollectionOptions() as $option) {
            if ($option['count'] > $bestCount) {
                $best = $option['id'];
                $bestCount = $option['count'];
            }
        }

        return $best;
    }

    /**
     * The "From collection" counts: the system collection and every own collection, each with how many of the
     * scanned puzzles it holds. The picker lists only those holding some (removeSourceOptions()).
     *
     * @return list<array{id: string, name: null|string, count: int}> name null = the system collection
     */
    public function sourceCollectionOptions(): array
    {
        $statuses = $this->statuses();
        $counts = [];

        foreach (array_unique($this->resolvedPuzzleIds()) as $puzzleId) {
            foreach (array_keys($statuses->puzzleCollections[$puzzleId] ?? []) as $collectionId) {
                $counts[$collectionId] = ($counts[$collectionId] ?? 0) + 1;
            }
        }

        $options = [];

        foreach (CollectionOrder::withMain($this->collectionOptions()) as $collection) {
            $id = $collection->collectionId ?? Collection::SYSTEM_ID;
            $options[] = ['id' => $id, 'name' => $collection?->name, 'count' => $counts[$id] ?? 0];
        }

        return $options;
    }

    /**
     * Remove's "from" picker: the collections holding scanned puzzles, and the one picked even when it holds none now.
     *
     * @return list<array{id: string, name: null|string, count: int}>
     */
    public function removeSourceOptions(): array
    {
        $selected = $this->effectiveSourceCollectionId();

        return array_values(array_filter(
            $this->sourceCollectionOptions(),
            static fn (array $option): bool => $option['count'] > 0 || $option['id'] === $selected,
        ));
    }

    /**
     * A collection's name for the recap; the system collection's marker is translated by the template.
     */
    private function collectionLabel(string $collectionId): string
    {
        foreach ($this->collectionOptions() as $collection) {
            if ($collection->collectionId === $collectionId) {
                return $collection->name;
            }
        }

        return Collection::SYSTEM_ID;
    }

    private static function nullForSystem(null|string $collectionId): null|string
    {
        return $collectionId === null || $collectionId === Collection::SYSTEM_ID || trim($collectionId) === '' ? null : $collectionId;
    }

    /**
     * @return list<string>
     */
    private function resolvedPuzzleIds(): array
    {
        $ids = [];

        foreach ($this->rows as $row) {
            if ($row['state'] === 'resolved' && $row['puzzleId'] !== null) {
                $ids[] = $row['puzzleId'];
            }
        }

        return $ids;
    }

    /**
     * @return array{null|string, array<string, string>}
     */
    private function chipFor(string $puzzleId, UserPuzzleStatuses $statuses): array
    {
        if (isset($statuses->lentPuzzleIds[$puzzleId])) {
            return isset($statuses->lentToNames[$puzzleId])
                ? ['lent', ['%name%' => $statuses->lentToNames[$puzzleId]]]
                : ['lent_unnamed', []];
        }

        if (isset($statuses->borrowedPuzzleIds[$puzzleId])) {
            // Nobody named: the label's own word ("Borrowed")
            return ['borrowed', isset($statuses->borrowedFromNames[$puzzleId]) ? ['%name%' => $statuses->borrowedFromNames[$puzzleId]] : []];
        }

        if (in_array($puzzleId, $statuses->collection, true)) {
            return ['in_library', []];
        }

        if (in_array($puzzleId, $statuses->wishlist, true)) {
            return ['on_wishlist', []];
        }

        return ['not_in_library', []];
    }

    private static function isMine(string $puzzleId, UserPuzzleStatuses $statuses): bool
    {
        return in_array($puzzleId, $statuses->collection, true)
            || isset($statuses->lentPuzzleIds[$puzzleId])
            || isset($statuses->borrowedPuzzleIds[$puzzleId]);
    }

    /**
     * @param Offer $offer what the code means besides
     */
    private function addResolvedRow(Ean $code, string $puzzleId, string $puzzleName, array $offer): void
    {
        $unticked = $this->untickedRowOf($puzzleId);

        if ($unticked !== null) {
            // Unticked in its box, and now its own barcode is in hand
            $this->tickRow($unticked);
            $this->notify('found', $code->digits, $puzzleName, $this->entryKey($unticked));
            return;
        }

        if ($this->hasPuzzle($puzzleId)) {
            $this->notify('duplicate', $code->digits, $puzzleName);
            return;
        }

        if (!$this->makeRoomFor(1)) {
            $this->notify('full', $code->digits, null);
            return;
        }

        $key = $this->newRowKey();
        $this->rows[] = self::row($key, $code->digits, 'resolved', $puzzleId, $offer['candidateIds'], $offer['boxIds']);
        $this->notify('found', $code->digits, $puzzleName, $key);
    }

    /**
     * The whole box comes in ticked. A puzzle of it scanned before by its own barcode moves into it, and so does one that
     * waits unticked in another box; one ticked in another box stays there (until that box goes - handOver()).
     *
     * @param Offer $offer what the code means besides
     * @param null|string $replaces the row (a chooser, an unknown code) it comes in place of
     */
    private function addBox(Ean $code, PuzzleBoxView $box, array $offer, null|string $replaces = null): bool
    {
        $inBox = $box->puzzleIds();
        $scannedBefore = [];
        $inAnotherBox = [];

        foreach ($this->rows as $row) {
            if ($row['puzzleId'] === null || !in_array($row['puzzleId'], $inBox, true)) {
                continue;
            }

            if ($row['boxId'] !== null && $row['state'] !== 'left_out') {
                $inAnotherBox[$row['key']] = $row['puzzleId'];
            } else {
                $scannedBefore[$row['puzzleId']] = $row['key'];
            }
        }

        if (array_diff($inBox, $inAnotherBox) === []) {
            $this->notify('duplicate', $code->digits, $box->name);
            return false;
        }

        $going = [...array_values($scannedBefore), ...($replaces !== null ? [$replaces] : [])];
        // The other box may be the one that makes room: its puzzle then comes in with this box
        $staying = array_diff_key($inAnotherBox, array_flip(array_merge(...$this->finishedEntries())));

        if (!$this->makeRoomFor(count($inBox) - count($staying) - count($going), $going)) {
            $this->notify('full', $code->digits, null);
            return false;
        }

        $inAnotherBox = array_intersect_key($inAnotherBox, array_flip(array_column($this->rows, 'key')));
        $puzzleIds = array_values(array_diff($inBox, $inAnotherBox));

        $otherBoxes = array_values(array_diff($offer['boxIds'], [$box->boxId]));
        $new = array_map(
            fn (string $puzzleId): array => self::row(
                $scannedBefore[$puzzleId] ?? $this->newRowKey(),
                $code->digits,
                'resolved',
                $puzzleId,
                $offer['candidateIds'],
                $otherBoxes,
                $box->boxId,
            ),
            $puzzleIds,
        );
        $rows = [];

        foreach ($this->rows as $row) {
            if ($row['key'] === $replaces) {
                array_push($rows, ...$new);
            } elseif (!in_array($row['key'], $going, true)) {
                $rows[] = $row;
            }
        }

        $this->rows = $replaces !== null ? $rows : [...$rows, ...$new];
        $this->hydratedRows = null;
        $this->notify('found', $code->digits, $box->name, $new[0]['key']);

        return true;
    }

    /**
     * Resolves the row (or appends one, when it is gone meanwhile); a row of a shared code keeps its candidates. A puzzle
     * that waits unticked in its box is ticked there instead.
     *
     * @param bool $keepCandidates false = the puzzle came from "Not this puzzle?": the code's puzzles are not this box
     * @return string the row to show: the one that holds the puzzle now
     */
    private function resolveRowTo(string $key, string $puzzleId, bool $keepCandidates = true): string
    {
        $unticked = $this->untickedRowOf($puzzleId);

        if ($unticked !== null && !in_array($unticked, $this->entryKeys($key), true)) {
            $this->replaceEntry($key, []);
            $this->tickRow($unticked);

            return $this->entryKey($unticked);
        }

        $index = $this->rowIndex($key);
        $ean = $index !== null ? $this->rows[$index]['ean'] : (string) $this->resolvingEan;
        $candidateIds = $index !== null && $keepCandidates ? $this->rows[$index]['candidateIds'] : [];

        $boxIds = $index !== null && $keepCandidates ? $this->rows[$index]['boxIds'] : [];

        $this->replaceRow($key, self::row($key, $ean, 'resolved', $puzzleId, $candidateIds, $boxIds));

        return $key;
    }

    /**
     * Another answer in place of the row - of the whole box, when it is one of a box.
     *
     * @param TrayRow $replacement
     */
    private function replaceRow(string $key, array $replacement): void
    {
        $index = $this->rowIndex($key);

        // Another puzzle (or none) than the one an Apply took: not done any more
        if (
            $index !== null
            && ($this->rows[$index]['boxId'] !== null || $replacement['state'] !== 'resolved' || $replacement['puzzleId'] !== $this->rows[$index]['puzzleId'])
        ) {
            $this->doneKeys = array_values(array_diff($this->doneKeys, $this->entryKeys($key)));
        }

        $this->replaceEntry($key, [$replacement]);
    }

    /**
     * @param list<TrayRow> $replacements appended when the row is gone meanwhile
     */
    private function replaceEntry(string $key, array $replacements): void
    {
        $entry = $this->entryKeys($key);
        $leaving = array_filter($this->rows, static fn (array $row): bool => in_array($row['key'], $entry, true));
        $rows = [];
        $placed = false;

        foreach ($this->rows as $row) {
            if (!in_array($row['key'], $entry, true)) {
                $rows[] = $row;
            } elseif ($placed === false) {
                array_push($rows, ...$replacements);
                $placed = true;
            }
        }

        $this->rows = $placed ? $rows : [...$rows, ...$replacements];
        $this->hydratedRows = null;
        $this->handOver($leaving);
    }

    /**
     * A puzzle that comes in two boxes of the tray is shown once, in the first of them: when that one goes, the other
     * gets it - never a box that is half there.
     *
     * @param array<TrayRow> $leaving
     */
    private function handOver(array $leaving): void
    {
        if (array_filter(array_column($leaving, 'boxId')) === [] || array_filter(array_column($this->rows, 'boxId')) === []) {
            return;
        }

        foreach ($leaving as $row) {
            if ($row['boxId'] === null || $row['puzzleId'] === null || $this->hasPuzzle($row['puzzleId'])) {
                continue;
            }

            foreach ($this->boxes() as $box) {
                $last = array_find_key(array_reverse($this->rows, true), static fn (array $r): bool => $r['boxId'] === $box->boxId);

                if ($last !== null && $box->boxId !== $row['boxId'] && in_array($row['puzzleId'], $box->puzzleIds(), true)) {
                    $rows = $this->rows;
                    array_splice($rows, $last + 1, 0, [array_replace($rows[$last], ['key' => $this->newRowKey(), 'puzzleId' => $row['puzzleId'], 'state' => $row['state']])]);
                    $this->rows = $rows;
                    $this->hydratedRows = null;
                    break;
                }
            }
        }
    }

    /**
     * @param null|string $rowKey the row it works on; null = the code's unknown row
     * @param list<string> $rejected "Not this puzzle?": the code's puzzles the box is not
     */
    private function openResolveSheet(Ean $code, null|string $rowKey = null, array $rejected = []): void
    {
        $this->resolvingEan = $code->digits;
        $this->resolvingRow = $rowKey;
        $this->rejectedIds = array_values(array_unique($rejected));
        $this->resolveQuery = '';
        $this->resolveError = null;
        $this->quickAddOpen = false;
        $this->quickAddId = Uuid::uuid7()->toString();
        $this->newName = '';
        $this->newPiecesCount = '';
        $this->newBrand = '';
        $this->newBrandName = '';
        $this->resolveBrandId = null;
        $this->resolveBrandName = null;

        $brands = $this->getManufacturers->allByEanPrefix($code->digits);

        // A brand guess is for a code nobody has - the puzzles ruled out carry their own brand anyway
        if (count($brands) === 1 && $rejected === []) {
            $this->resolveBrandId = $brands[0]['manufacturer_id'];
            $this->resolveBrandName = $brands[0]['manufacturer_name'];
            $this->newBrand = $brands[0]['manufacturer_id'];
        }
    }

    private function closeResolveSheet(): void
    {
        $this->resolvingEan = null;
        $this->resolvingRow = null;
        $this->rejectedIds = [];
        $this->quickAddId = null;
        $this->resolveQuery = '';
        $this->resolveError = null;
        $this->quickAddOpen = false;
        $this->resolveBrandId = null;
        $this->resolveBrandName = null;
    }

    private function notify(string $type, string $ean, null|string $name, null|string $row = null): void
    {
        $this->notice = ['type' => $type, 'ean' => $ean, 'name' => $name, 'row' => $row];
        $this->noticeSeq++;
    }

    private function clearTransient(): void
    {
        $this->confirmingSkips = false;
        $this->confirmingClear = false;
        $this->notice = null;
        $this->error = null;
        $this->errorParams = [];
        $this->hydratedRows = null;
    }

    /**
     * A puzzle of the batch became secret after it was scanned (a competition keeps it hidden from this player until
     * its reveal): "try again" would fail the same way, so it is taken out of the tray. Why it is no longer available
     * is not said - that would tell it is secret.
     */
    private function takeOutUnavailablePuzzles(PuzzleNotFound $e): void
    {
        $hidden = $this->secretPuzzleAccess->hiddenFromViewerAmong($this->resolvedPuzzleIds());
        $count = count($this->rows);

        $this->rows = array_values(array_filter(
            $this->rows,
            static fn (array $row): bool => $row['puzzleId'] === null || !isset($hidden[strtolower($row['puzzleId'])]),
        ));
        $this->hydratedRows = null;
        $takenOut = $count - count($this->rows);

        if ($takenOut > 0) {
            $this->error = 'multiscan.error.unavailable';
            $this->errorParams = ['%count%' => (string) $takenOut];
        } else {
            $this->failWith($e);
        }
    }

    /**
     * Rows whose puzzle no longer exists: the survivor of its merge takes its place (unless already in the tray),
     * a puzzle deleted without a merge leaves an unknown code.
     */
    private function replaceVanishedPuzzles(): void
    {
        $vanished = [];

        foreach ($this->trayRows() as $index => $row) {
            $stored = $this->rows[$index];

            if (in_array($stored['state'], ['resolved', 'left_out'], true) && $stored['puzzleId'] !== null && $row->puzzle === null) {
                $vanished[$stored['key']] = $stored['puzzleId'];
            }
        }

        if ($vanished === []) {
            return;
        }

        $currentIds = $this->getCurrentPuzzleIds->of(array_values($vanished));

        foreach ($vanished as $key => $puzzleId) {
            $survivorId = $currentIds[strtolower($puzzleId)] ?? null;

            $index = $this->rowIndex($key);
            assert($index !== null);
            $row = $this->rows[$index];

            // It lives on in a puzzle that waits unticked in its box
            $unticked = $survivorId !== null && $row['state'] === 'resolved' ? $this->untickedRowOf($survivorId) : null;

            if ($unticked !== null) {
                $this->rows = array_values(array_filter($this->rows, static fn (array $r): bool => $r['key'] !== $key));
                $this->tickRow($unticked);
                continue;
            }

            // In a box only its own puzzle changes; one deleted is simply no longer in the box
            if ($row['boxId'] !== null && $survivorId !== null && !$this->hasPuzzle($survivorId, $key)) {
                $rows = $this->rows;
                $rows[$index] = array_replace($row, ['puzzleId' => $survivorId]);
                $this->rows = $rows;
                continue;
            }

            if ($row['boxId'] !== null || ($survivorId !== null && $this->hasPuzzle($survivorId, $key))) {
                $this->rows = array_values(array_filter($this->rows, static fn (array $r): bool => $r['key'] !== $key));
                continue;
            }

            $this->replaceRow($key, $survivorId !== null
                ? array_replace($row, ['puzzleId' => $survivorId])
                : array_replace($row, ['puzzleId' => null, 'state' => 'unknown', 'candidateIds' => []]));
        }

        $this->hydratedRows = null;
    }

    private function failWith(\Throwable $e): void
    {
        [$this->error, $this->errorParams] = match (true) {
            $e instanceof MultiscanBatchRejected => ['multiscan.error.rejected', ['%reason%' => $e->reason]],
            $e instanceof CannotLendToSelf => ['multiscan.error.cannot_lend_to_self', []],
            $e instanceof PlayerNotFound => ['multiscan.error.player_not_found', []],
            $e instanceof CollectionNotFound => ['multiscan.error.collection_not_found', []],
            $e instanceof PuzzleNotRevealedYet => $this->secretPuzzleRefusalMessage->translation($e),
            $e instanceof TooManyPuzzlesToMarkSolved => ['mark_solved.too_many', ['%count%' => (string) $e->count, '%max%' => (string) MarkPuzzlesSolved::MAX_PUZZLES]],
            default => ['multiscan.error.failed', []],
        };
    }

    /**
     * Rows of this code - several when puzzles share it (a multipack)
     *
     * @return list<TrayRow>
     */
    private function rowsOf(Ean $code): array
    {
        $rows = [];

        foreach ($this->rows as $row) {
            $rowCode = Ean::tryFrom($row['ean']);

            if ($rowCode !== null && $rowCode->equals($code)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    private function rowIndex(string $key): null|int
    {
        foreach ($this->rows as $index => $row) {
            if ($row['key'] === $key) {
                return $index;
            }
        }

        return null;
    }

    private function unknownRowKey(string $ean): null|string
    {
        foreach ($this->rows as $row) {
            if ($row['ean'] === $ean && $row['state'] === 'unknown') {
                return $row['key'];
            }
        }

        return null;
    }

    /**
     * The row the resolve sheet works on (a code nobody has is in the tray once)
     */
    public function resolvingRowKey(): null|string
    {
        if ($this->resolvingEan === null) {
            return null;
        }

        return $this->resolvingRow ?? $this->unknownRowKey($this->resolvingEan);
    }

    /**
     * Restore: a saved pick that is none of its code's puzzles comes back only when it is a puzzle this player may see -
     * the id comes from the browser, so a secret puzzle never gets into the tray this way. Looks the codes up (kept in
     * $candidatesByCode for the restore) and asks about the picks outside them in two statements, whatever their number.
     *
     * @param array<mixed> $savedRows
     * @param array<string, ScannedEanLookup> $candidatesByCode
     * @return array<string, true>
     */
    private function restorablePicksOutsideCandidates(array $savedRows, array &$candidatesByCode, string $playerId): array
    {
        $ids = [];
        $looked = 0;

        foreach ($savedRows as $saved) {
            if ($looked >= self::MAX_ROWS) {
                break;
            }

            if (!is_array($saved) || !is_string($saved['ean'] ?? null)) {
                continue;
            }

            $code = Ean::tryFrom($saved['ean']);

            if ($code === null) {
                continue;
            }

            $looked++;
            $candidates = ($candidatesByCode[$code->digits] ??= $this->getMultiscanCandidates->lookup($code))->puzzles;
            $savedId = $saved['puzzleId'] ?? null;

            if (!is_string($savedId) || !Uuid::isValid($savedId)) {
                continue;
            }

            foreach ($candidates as $candidate) {
                if ($candidate->puzzleId === $savedId) {
                    continue 2;
                }
            }

            $ids[$savedId] = true;
        }

        if ($ids === []) {
            return [];
        }

        $found = array_keys($this->getPuzzleOverview->byIds(array_keys($ids)));
        $hidden = $this->secretPuzzleAccess->hiddenFromPlayerAmong($found, $playerId, alsoWhileImageHidden: true);
        $picks = [];

        foreach ($found as $puzzleId) {
            if (!isset($hidden[strtolower($puzzleId)])) {
                $picks[$puzzleId] = true;
            }
        }

        return $picks;
    }

    /**
     * The restored row a saved sheet worked on: the code's unknown row, or - "Not this puzzle?" - the row of the
     * puzzle it was opened for, with the ruled-out puzzles that still carry the code.
     *
     * @param array<mixed> $sheet
     * @return null|array{key: string, rejected: list<string>}
     */
    private function restoredSheetRow(array $sheet, Ean $code): null|array
    {
        $rejected = is_array($sheet['rejected'] ?? null) ? array_values(array_filter($sheet['rejected'], 'is_string')) : [];

        if ($rejected === []) {
            $key = $this->unknownRowKey($code->digits);

            return $key !== null ? ['key' => $key, 'rejected' => []] : null;
        }

        $codeIds = array_map(static fn (PuzzleOverview $c): string => $c->puzzleId, $this->getMultiscanCandidates->forEan($code));

        // The code may be printed on a box whose puzzles do not carry it in the catalogue
        foreach ($this->rowsOf($code) as $row) {
            foreach (array_intersect_key($this->boxes(), array_flip([...$row['boxIds'], ...($row['boxId'] !== null ? [$row['boxId']] : [])])) as $box) {
                $codeIds = [...$codeIds, ...$box->puzzleIds()];
            }
        }

        $rejected = array_values(array_intersect($rejected, $codeIds));
        $rowPuzzleId = is_string($sheet['rowPuzzleId'] ?? null) ? $sheet['rowPuzzleId'] : null;

        if ($rejected === []) {
            return null;
        }

        foreach ($this->rowsOf($code) as $row) {
            if ($row['puzzleId'] === $rowPuzzleId && $row['state'] !== 'unknown') {
                return ['key' => $row['key'], 'rejected' => $rejected];
            }
        }

        return null;
    }

    /**
     * Restored or not, a box is ruled out by its name - never by a list of its twenty-four puzzles.
     */
    public function rejectedBoxName(): null|string
    {
        $index = $this->resolvingRow !== null ? $this->rowIndex($this->resolvingRow) : null;
        $boxId = $index !== null ? $this->rows[$index]['boxId'] : null;

        return $boxId !== null ? ($this->boxes()[$boxId]->name ?? null) : null;
    }

    /**
     * The puzzles "Not this puzzle?" ruled out, for the sheet's text
     *
     * @return list<PuzzleOverview>
     */
    public function rejectedPuzzles(): array
    {
        return $this->rejectedIds === [] ? [] : array_values($this->getPuzzleOverview->byIds($this->rejectedIds));
    }

    /**
     * What an Apply took, oldest first - rows and whole boxes (nothing ticked in them is left to do). They make room in
     * a full tray and go with "Clear done".
     *
     * @return list<non-empty-list<string>> the keys of each entry
     */
    private function finishedEntries(bool $evenWithTheSheetOpen = false): array
    {
        $this->keepDoneKeysAndSheetInStep();
        $sheetRow = $evenWithTheSheetOpen ? null : $this->resolvingRowKey();
        $entries = [];

        foreach ($this->rows as $row) {
            $entries[$row['boxId'] ?? $row['key']][] = $row;
        }

        $finished = [];

        foreach ($entries as $rows) {
            $keys = array_column($rows, 'key');
            $toDo = array_filter($rows, fn (array $row): bool => $row['state'] !== 'left_out' && !in_array($row['key'], $this->doneKeys, true));

            if ($toDo === [] && array_intersect($keys, $this->doneKeys) !== [] && !in_array($sheetRow, $keys, true)) {
                $finished[] = $keys;
            }
        }

        return $finished;
    }

    /**
     * Right before rows are added: a full tray makes room, the oldest entry an Apply took goes first (never the one the
     * sheet works on). A box bigger than the tray comes in when nothing else is there.
     *
     * @param list<string> $going rows that the new ones replace
     */
    private function makeRoomFor(int $newRows, array $going = []): bool
    {
        $count = count($this->rows);
        $drop = [];

        foreach ($this->finishedEntries() as $entry) {
            if ($count - count($drop) + $newRows <= self::MAX_ROWS) {
                break;
            }

            if (array_intersect($entry, $going) === []) {
                array_push($drop, ...$entry);
            }
        }

        $staying = $count - count($drop);

        if ($staying + $newRows > self::MAX_ROWS && $staying > count($going)) {
            return false;
        }

        if ($drop !== []) {
            $this->rows = array_values(array_filter($this->rows, static fn (array $row): bool => !in_array($row['key'], $drop, true)));
            $this->doneKeys = array_values(array_diff($this->doneKeys, $drop));
            $this->hydratedRows = null;
        }

        return true;
    }

    /**
     * @param list<string> $candidateIds
     * @param list<string> $boxIds
     * @param list<string> $foundIds
     * @return TrayRow
     */
    private static function row(string $key, string $ean, string $state, null|string $puzzleId = null, array $candidateIds = [], array $boxIds = [], null|string $boxId = null, bool $undecided = false, array $foundIds = []): array
    {
        return [
            'key' => $key,
            'ean' => $ean,
            'puzzleId' => $puzzleId,
            'state' => $state,
            'candidateIds' => $candidateIds,
            'boxId' => $boxId,
            'boxIds' => $boxIds,
            'undecided' => $undecided,
            'foundIds' => $foundIds,
        ];
    }

    /**
     * @param Offer $offer
     * @return TrayRow
     */
    private static function chooser(string $key, string $ean, array $offer): array
    {
        return self::row($key, $ean, 'ambiguous', candidateIds: $offer['candidateIds'], boxIds: $offer['boxIds'], undecided: $offer['undecided'], foundIds: $offer['foundIds']);
    }

    /**
     * What a row of the code can be instead - nothing for a code that means one thing.
     *
     * @return Offer
     */
    private function offerOf(ScannedBarcodeMeaning $meaning): array
    {
        $isOneThing = count($meaning->boxes) + count($meaning->singles) === 1;
        $foundIds = $isOneThing ? [] : array_merge(...array_map(static fn (PuzzleBoxView $box): array => $box->puzzleIds(), $meaning->boxes));

        return [
            'candidateIds' => $isOneThing ? [] : array_map(static fn (PuzzleOverview $c): string => $c->puzzleId, $meaning->singles),
            'boxIds' => array_map(static fn (PuzzleBoxView $box): string => $box->boxId, $isOneThing && $meaning->singles !== [] ? [] : $meaning->boxes),
            'undecided' => $meaning->isUndecided(),
            'foundIds' => $foundIds,
        ];
    }

    /**
     * @param Offer $offer
     * @param array<string> $left puzzles and boxes
     * @return Offer
     */
    private static function narrowed(array $offer, array $left): array
    {
        return array_replace($offer, [
            'candidateIds' => array_values(array_intersect($offer['candidateIds'], $left)),
            'boxIds' => array_values(array_intersect($offer['boxIds'], $left)),
        ]);
    }

    private function meaningOf(Ean $code, ScannedEanLookup $lookup): ScannedBarcodeMeaning
    {
        $meaning = $this->getScannedBarcodeMeaning->of($lookup->correctedEan ?? $code->digits, $lookup->puzzles);

        // A box of which only "all as one picture" may be shown is that puzzle
        foreach ($meaning->boxes as $box) {
            if ($box->puzzles === []) {
                return new ScannedBarcodeMeaning([], $lookup->puzzles, $meaning->toldApart);
            }
        }

        return $meaning;
    }

    /**
     * The boxes the tray holds or offers, one statement a render and none without any.
     *
     * @return array<string, PuzzleBoxView>
     */
    private function boxes(): array
    {
        $boxIds = [];
        $puzzleIds = [];

        foreach ($this->rows as $row) {
            foreach ([...($row['boxId'] !== null ? [$row['boxId']] : []), ...$row['boxIds']] as $boxId) {
                $boxIds[$boxId] = true;
            }

            if ($row['boxId'] !== null && $row['puzzleId'] !== null) {
                $puzzleIds[$row['puzzleId']] = true;
            }

            // Not approved yet, but the scan found it - like the scan of the box alone
            foreach ($row['foundIds'] as $foundId) {
                $puzzleIds[$foundId] = true;
            }
        }

        if ($boxIds === []) {
            return [];
        }

        ksort($boxIds);
        ksort($puzzleIds);
        $asked = implode(' ', array_keys($boxIds)) . '|' . implode(' ', array_keys($puzzleIds));

        if ($this->boxes === null || $this->boxes['asked'] !== $asked) {
            $views = [];

            foreach ($this->getPuzzleBoxes->byIds(array_keys($boxIds), array_keys($puzzleIds)) as $box) {
                $views[$box->boxId] = $box;
            }

            $this->boxes = ['asked' => $asked, 'views' => $views];
        }

        return $this->boxes['views'];
    }

    /**
     * Restore: the boxes the saved rows say they are of. The ids come from the browser - a box shows nothing secret.
     *
     * @param array<mixed> $savedRows
     * @return array<string, PuzzleBoxView>
     */
    private function restorableBoxes(array $savedRows): array
    {
        $boxIds = [];
        $puzzleIds = [];

        foreach (array_slice($savedRows, 0, self::MAX_ROWS + PuzzleBox::MAX_PUZZLES) as $saved) {
            if (is_array($saved) && is_string($saved['box'] ?? null) && Uuid::isValid($saved['box'])) {
                $boxIds[$saved['box']] = true;

                if (is_string($saved['puzzleId'] ?? null) && Uuid::isValid($saved['puzzleId'])) {
                    $puzzleIds[$saved['puzzleId']] = true;
                }
            }
        }

        $boxes = [];

        foreach ($boxIds === [] ? [] : $this->getPuzzleBoxes->byIds(array_keys($boxIds), array_keys($puzzleIds)) as $box) {
            $boxes[$box->boxId] = $box;
        }

        return $boxes;
    }

    private function hasBox(string $boxId): bool
    {
        return $this->keyOfBox($boxId) !== null;
    }

    private function keyOfBox(string $boxId): null|string
    {
        foreach ($this->rows as $row) {
            if ($row['boxId'] === $boxId) {
                return $row['key'];
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function puzzleIdsOfBox(string $boxId): array
    {
        return array_values(array_filter(array_map(static fn (array $row): null|string => $row['boxId'] === $boxId ? $row['puzzleId'] : null, $this->rows)));
    }

    /**
     * The rows shown as one with this row: all of its box, else only itself.
     *
     * @return non-empty-list<string>
     */
    private function entryKeys(string $key): array
    {
        $index = $this->rowIndex($key);
        $boxId = $index !== null ? $this->rows[$index]['boxId'] : null;
        $keys = [];

        foreach ($this->rows as $row) {
            if ($boxId !== null && $row['boxId'] === $boxId) {
                $keys[] = $row['key'];
            }
        }

        return $keys === [] ? [$key] : $keys;
    }

    /** The key the entry's element on the page carries */
    private function entryKey(string $key): string
    {
        return $this->entryKeys($key)[0];
    }

    private function newRowKey(): string
    {
        return 'r' . bin2hex(random_bytes(6));
    }

    /**
     * What an ambiguous row offers: the code's puzzles that no other row holds (one unticked in its box is held by none)
     *
     * @param TrayRow $row
     * @return list<string>
     */
    private function offeredCandidateIds(array $row): array
    {
        return array_values(array_filter(
            $row['candidateIds'],
            fn (string $candidateId): bool => !$this->holdsPuzzle($candidateId, $row['key']),
        ));
    }

    /**
     * Codes in the tray that more of their puzzles can still join - scanning such a code again is no
     * duplicate, so the browser asks the server instead of answering "already in the tray" itself.
     *
     * @return list<string>
     */
    public function openSharedCodes(): array
    {
        $codes = [];

        foreach ($this->rows as $row) {
            if ($row['state'] !== 'resolved' && $row['state'] !== 'left_out') {
                continue;
            }

            $missingPuzzles = array_filter($row['candidateIds'], fn (string $candidateId): bool => !$this->hasPuzzle($candidateId));
            $missingBoxes = array_filter($row['boxIds'], fn (string $boxId): bool => !$this->hasBox($boxId));

            if ($missingPuzzles !== [] || $missingBoxes !== []) {
                $codes[$row['ean']] = true;
            }
        }

        // A code with a row still waiting for a decision is a plain duplicate
        foreach ($this->rows as $row) {
            if ($row['state'] === 'ambiguous' || $row['state'] === 'unknown') {
                unset($codes[$row['ean']]);
            }
        }

        return array_keys($codes);
    }

    private function rowName(Ean $code): null|string
    {
        // The render hydrates every row once anyway; reuse that instead of a second query
        foreach ($this->trayRows() as $row) {
            $rowCode = Ean::tryFrom($row->ean);

            if ($rowCode !== null && $rowCode->equals($code)) {
                return $row->boxId !== null ? ($this->boxes()[$row->boxId]->name ?? null) : $row->puzzle?->puzzleName;
            }
        }

        return null;
    }

    private function isFreeOrOwnPuzzleId(string $puzzleId, string $playerId): bool
    {
        $record = $this->getPuzzleRecord->byId($puzzleId);

        return $record === null || $record->addedById === $playerId;
    }

    /** Ticked, or a row of its own */
    private function holdsPuzzle(string $puzzleId, string ...$exceptRows): bool
    {
        $unticked = $this->untickedRowOf($puzzleId);

        return $this->hasPuzzle($puzzleId, ...$exceptRows, ...($unticked !== null ? [$unticked] : []));
    }

    /** In the tray in any way - also unticked in its box */
    private function hasPuzzle(string $puzzleId, string ...$exceptRows): bool
    {
        foreach ($this->rows as $row) {
            if ($row['puzzleId'] === $puzzleId && !in_array($row['key'], $exceptRows, true)) {
                return true;
            }
        }

        return false;
    }

    private function collectionBelongsToPlayer(string $collectionId): bool
    {
        if ($collectionId === Collection::SYSTEM_ID) {
            return true;
        }

        foreach ($this->collectionOptions() as $collection) {
            if ($collection->collectionId === $collectionId) {
                return true;
            }
        }

        return false;
    }
}
