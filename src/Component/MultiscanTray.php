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
use SpeedPuzzling\Web\Query\FindPuzzlesByBrandCodeInEan;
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
use SpeedPuzzling\Web\Results\MultiscanEligibilityReport;
use SpeedPuzzling\Web\Results\MultiscanRow;
use SpeedPuzzling\Web\Results\PlayerIdentification;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Results\UserPuzzleStatuses;
use SpeedPuzzling\Web\Services\BrowserImageSummary;
use SpeedPuzzling\Web\Services\LendBorrowParticipantParser;
use SpeedPuzzling\Web\Services\MultiscanEligibility;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Services\SecretPuzzleRefusalMessage;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\CollectionOrder;
use SpeedPuzzling\Web\Value\ScanSurface;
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
     * @var list<array{key: string, ean: string, puzzleId: null|string, state: string, candidateIds: list<string>}>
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
        readonly private FindPuzzlesByBrandCodeInEan $findPuzzlesByBrandCodeInEan,
        readonly private EanScanMissRecorder $eanScanMissRecorder,
        readonly private ClockInterface $clock,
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
     * A tray rendered before rows had keys (one row per code then) keeps working: the code is its key.
     */
    #[PostHydrate]
    public function keyLegacyRows(): void
    {
        /** @var list<array{key?: string, ean: string, puzzleId: null|string, state: string, candidateIds: list<string>}> $rows */
        $rows = $this->rows;

        $this->rows = array_map(
            static fn (array $row): array => ['key' => $row['key'] ?? $row['ean']] + $row,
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
        $this->keepDoneKeysAndSheetInStep();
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
            if ($row['state'] !== 'resolved') {
                $this->notify('duplicate', $code->digits, null, $row['key']);
                return;
            }
        }

        // Only a code several puzzles share can have another row
        if ($inTray !== [] && array_merge(...array_column($inTray, 'candidateIds')) === []) {
            $this->notify('duplicate', $code->digits, $this->rowName($code), $inTray[0]['key']);
            return;
        }

        // A full tray takes another row only in place of one an Apply took - dropped once the scan surely adds a row
        if (count($this->rows) >= self::MAX_ROWS && $this->roomCanBeMade() === false) {
            $this->notify('full', $code->digits, null);
            return;
        }

        $candidates = $this->getMultiscanCandidates->forEan($code);
        $candidateIds = count($candidates) > 1
            ? array_map(static fn (PuzzleOverview $c): string => $c->puzzleId, $candidates)
            : [];

        if ($inTray !== []) {
            // A code several puzzles share (a multipack) scanned again: the next row takes a puzzle
            // the tray does not hold yet - a duplicate only once every one of them is in
            $candidates = array_values(array_filter($candidates, fn (PuzzleOverview $c): bool => !$this->hasPuzzle($c->puzzleId)));

            if ($candidates === []) {
                $this->notify('duplicate', $code->digits, $this->rowName($code), $inTray[0]['key']);
                return;
            }
        } elseif ($candidates === []) {
            // A missed scan (docs/features/barcode-scanner/scan-misses.md)
            $this->eanScanMissRecorder->record($code->digits, ScanSurface::Multiscan);
            $this->makeRoom();
            $key = $this->newRowKey();
            $this->rows[] = ['key' => $key, 'ean' => $code->digits, 'puzzleId' => null, 'state' => 'unknown', 'candidateIds' => []];
            $this->notify('unknown', $code->digits, null, $key);
            $this->openResolveSheet($code);
            return;
        }

        $picked = count($candidates) === 1 ? $candidates[0] : $this->autoPick($candidates);

        if ($picked === null) {
            $this->makeRoom();
            $key = $this->newRowKey();
            $this->rows[] = [
                'key' => $key,
                'ean' => $code->digits,
                'puzzleId' => null,
                'state' => 'ambiguous',
                'candidateIds' => $candidateIds,
            ];
            $this->notify('ambiguous', $code->digits, null, $key);
            return;
        }

        $this->addResolvedRow($code, $picked->puzzleId, $picked->puzzleName, $candidateIds);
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

        if ($this->hasPuzzle($puzzleId, exceptRow: $row)) {
            // Taken by another row meanwhile: this row goes when it has nothing else to offer
            if ($this->offeredCandidateIds($this->rows[$index]) === []) {
                $this->remove($row);
            }

            $this->notify('duplicate', $ean, null);
            return;
        }

        $this->resolveRowTo($row, $puzzleId);
        $this->notify('chosen', $ean, null, $row);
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

        // A resolved row goes back to the chooser when the code has several candidates
        // that no other row holds (its own pick stays among them)
        $candidates = $code !== null ? $this->getMultiscanCandidates->forEan($code) : [];
        $reopened = [
            'key' => $row,
            'ean' => $ean,
            'puzzleId' => null,
            'state' => 'ambiguous',
            'candidateIds' => array_map(static fn (PuzzleOverview $c): string => $c->puzzleId, $candidates),
        ];

        if (count($candidates) > 1 && count($this->offeredCandidateIds($reopened)) > 1) {
            $this->replaceRow($row, $reopened);
            return;
        }

        // The code's only match (or the only one left) is not the box in hand: find the right puzzle, or add it
        $puzzleId = $this->rows[$index]['puzzleId'];

        if ($code !== null && $puzzleId !== null) {
            $this->openResolveSheet($code, $row, [$puzzleId]);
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
            $this->openResolveSheet($code, $row, $this->rows[$index]['candidateIds']);
        }
    }

    #[LiveAction]
    public function remove(#[LiveArg] string $row): void
    {
        $this->clearTransient();
        $index = $this->rowIndex($row);

        if ($index === null) {
            return;
        }

        $sheetRow = $this->resolvingRowKey();
        $this->rows = array_values(array_filter($this->rows, static fn (array $r): bool => $r['key'] !== $row));
        $this->doneKeys = array_values(array_diff($this->doneKeys, [$row]));

        if ($sheetRow === $row) {
            $this->closeResolveSheet();
        }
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
        $done = $this->doneKeys;

        foreach ($done as $key) {
            $this->remove($key);
        }

        $this->doneKeys = [];
    }

    public function doneCount(): int
    {
        return count($this->doneKeys);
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

        /** @var array<string, list<PuzzleOverview>> $candidatesByCode */
        $candidatesByCode = [];
        $ownPicks = $this->restorablePicksOutsideCandidates($data['rows'], $candidatesByCode, $profile->playerId);

        foreach ($data['rows'] as $saved) {
            if (count($this->rows) >= self::MAX_ROWS) {
                break;
            }

            if (!is_array($saved) || !is_string($saved['ean'] ?? null)) {
                continue;
            }

            $code = Ean::tryFrom($saved['ean']);

            if ($code === null) {
                continue;
            }

            $candidates = $candidatesByCode[$code->digits] ??= $this->getMultiscanCandidates->forEan($code);
            $candidateIds = array_map(static fn (PuzzleOverview $c): string => $c->puzzleId, $candidates);
            $sharedIds = count($candidates) > 1 ? $candidateIds : [];
            $savedId = is_string($saved['puzzleId'] ?? null) ? $saved['puzzleId'] : null;
            $savedPick = $savedId !== null && in_array($savedId, $candidateIds, true) && !$this->hasPuzzle($savedId)
                ? $savedId
                : null;
            $key = $this->newRowKey();

            if ($savedPick === null && $savedId !== null && isset($ownPicks[$savedId]) && !$this->hasPuzzle($savedId)) {
                // Linked through "Not this puzzle?" or waiting for a moderator: the player's pick, not one of the code's
                $this->rows[] = ['key' => $key, 'ean' => $code->digits, 'puzzleId' => $savedId, 'state' => 'resolved', 'candidateIds' => []];
            } elseif ($this->rowsOf($code) !== []) {
                // Another row of a code several puzzles share comes back only with its own pick
                if ($savedPick === null) {
                    continue;
                }

                $this->rows[] = ['key' => $key, 'ean' => $code->digits, 'puzzleId' => $savedPick, 'state' => 'resolved', 'candidateIds' => $sharedIds];
            } else {
                $pickedId = $savedPick ?? (count($candidates) === 1 ? $candidates[0]->puzzleId : null);

                $this->rows[] = match (true) {
                    $pickedId !== null => ['key' => $key, 'ean' => $code->digits, 'puzzleId' => $pickedId, 'state' => 'resolved', 'candidateIds' => $sharedIds],
                    $candidates === [] => ['key' => $key, 'ean' => $code->digits, 'puzzleId' => null, 'state' => 'unknown', 'candidateIds' => []],
                    default => ['key' => $key, 'ean' => $code->digits, 'puzzleId' => null, 'state' => 'ambiguous', 'candidateIds' => $candidateIds],
                };
            }

            // Taken by an Apply before the reload - still makes room in a full tray
            $restored = $this->rows[count($this->rows) - 1];

            if (($saved['done'] ?? false) === true && $restored['key'] === $key && $restored['puzzleId'] !== null && $restored['puzzleId'] === $savedId) {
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

            $candidates = $this->getMultiscanCandidates->forEan($code);

            if (count($candidates) === 1 && !$this->hasPuzzle($candidates[0]->puzzleId)) {
                $this->resolveRowTo($row['key'], $candidates[0]->puzzleId);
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
                    SolveDate::todayOf($this->clock->now(), $profile->timezone),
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

        if ($this->hasPuzzle($puzzleId, exceptRow: $key)) {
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

        $this->resolveRowTo($key, $puzzleId, keepCandidates: !$shared);
        $this->notify('linked', $ean, null, $key);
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
                $this->resolveRowTo($key, $puzzleId->toString());
                $this->notify('created', $ean->digits, $name, $key);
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
                $this->replaceRow($key, [
                    'key' => $key,
                    'ean' => $ean->digits,
                    'puzzleId' => null,
                    'state' => 'ambiguous',
                    'candidateIds' => array_map(static fn (PuzzleOverview $c): string => $c->puzzleId, $candidates),
                ]);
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

        $rows = [];

        foreach ($this->rows as $row) {
            $puzzle = $row['puzzleId'] !== null ? ($puzzles[$row['puzzleId']] ?? null) : null;

            if ($row['state'] === 'resolved' && $puzzle === null) {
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

            [$chip, $chipParams] = $puzzle !== null ? $this->chipFor($puzzle->puzzleId, $statuses) : [null, []];
            $eligible = $puzzle !== null && $report->isEligible($puzzle->puzzleId);
            $reason = $puzzle !== null ? $report->reasonFor($puzzle->puzzleId) : null;
            $reasonParams = $puzzle !== null && isset($report->counterpartyNames[$puzzle->puzzleId])
                ? ['%name%' => $report->counterpartyNames[$puzzle->puzzleId]]
                : [];

            if ($reason === 'already_lent' && $reasonParams === []) {
                $reason = 'already_lent_unnamed';
            }

            $state = in_array($row['state'], ['resolved', 'ambiguous'], true) ? $row['state'] : 'unknown';
            $held = $puzzle !== null ? ($statuses->puzzleCollections[$puzzle->puzzleId] ?? []) : [];
            $collectionRef = static fn (string $id): array => ['id' => $id, 'name' => $id === Collection::SYSTEM_ID ? null : ($held[$id] ?? null)];
            $moveFrom = $puzzle !== null && $eligible && isset($report->sources[$puzzle->puzzleId]) ? $collectionRef($report->sources[$puzzle->puzzleId]) : null;
            $sourceOptions = $puzzle !== null ? array_map($collectionRef, $report->sourceOptions[$puzzle->puzzleId] ?? []) : [];

            $rows[] = new MultiscanRow($row['key'], $row['ean'], $state, $puzzle, $candidates, $chip, $chipParams, $eligible, $reason, $reasonParams, $moveFrom, $sourceOptions);
        }

        return $this->hydratedRows = $rows;
    }

    /**
     * @return list<MultiscanRow>
     */
    public function actionableRows(): array
    {
        return array_values(array_filter($this->trayRows(), static fn (MultiscanRow $row): bool => $row->state !== 'unknown'));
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
     * "Is it this one?" (docs/features/barcode-scanner/missed-scan-suggestions.md): puzzles of the code's brand without
     * an EAN whose brand code the scanned code carries - linked with the same `link` action as a search result.
     *
     * @return list<PuzzleOverview>
     */
    public function resolveSuggestions(): array
    {
        if ($this->resolvingEan === null) {
            return [];
        }

        return array_values(array_filter(
            $this->findPuzzlesByBrandCodeInEan->byScannedCode($this->resolvingEan),
            fn (PuzzleOverview $p): bool => !in_array($p->puzzleId, $this->rejectedIds, true),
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
            return ['borrowed', ['%name%' => $statuses->borrowedFromNames[$puzzleId] ?? '']];
        }

        if (in_array($puzzleId, $statuses->collection, true)) {
            return ['in_library', []];
        }

        if (in_array($puzzleId, $statuses->wishlist, true)) {
            return ['on_wishlist', []];
        }

        return ['not_in_library', []];
    }

    /**
     * Several candidates: exactly one of them already in my library / lend list wins silently.
     *
     * @param list<PuzzleOverview> $candidates
     */
    private function autoPick(array $candidates): null|PuzzleOverview
    {
        $statuses = $this->statuses();
        $mine = [];

        foreach ($candidates as $candidate) {
            $id = $candidate->puzzleId;

            if (
                in_array($id, $statuses->collection, true)
                || isset($statuses->lentPuzzleIds[$id])
                || isset($statuses->borrowedPuzzleIds[$id])
            ) {
                $mine[] = $candidate;
            }
        }

        return count($mine) === 1 ? $mine[0] : null;
    }

    /**
     * @param list<string> $candidateIds every puzzle of the code when several share it
     */
    private function addResolvedRow(Ean $code, string $puzzleId, string $puzzleName, array $candidateIds): void
    {
        if ($this->hasPuzzle($puzzleId)) {
            $this->notify('duplicate', $code->digits, $puzzleName);
            return;
        }

        $this->makeRoom();
        $key = $this->newRowKey();
        $this->rows[] = ['key' => $key, 'ean' => $code->digits, 'puzzleId' => $puzzleId, 'state' => 'resolved', 'candidateIds' => $candidateIds];
        $this->notify('found', $code->digits, $puzzleName, $key);
    }

    /**
     * Resolves the row (or appends one, when it is gone meanwhile); a row of a shared code keeps its candidates.
     */
    /**
     * @param bool $keepCandidates false = the puzzle came from "Not this puzzle?": the code's puzzles are not this box
     */
    private function resolveRowTo(string $key, string $puzzleId, bool $keepCandidates = true): void
    {
        $index = $this->rowIndex($key);
        $ean = $index !== null ? $this->rows[$index]['ean'] : (string) $this->resolvingEan;
        $candidateIds = $index !== null && $keepCandidates ? $this->rows[$index]['candidateIds'] : [];

        $this->replaceRow($key, ['key' => $key, 'ean' => $ean, 'puzzleId' => $puzzleId, 'state' => 'resolved', 'candidateIds' => $candidateIds]);
    }

    /**
     * @param array{key: string, ean: string, puzzleId: null|string, state: string, candidateIds: list<string>} $replacement
     */
    private function replaceRow(string $key, array $replacement): void
    {
        $rows = [];
        $found = false;

        foreach ($this->rows as $row) {
            if ($row['key'] === $key) {
                // Another puzzle (or none) than the one an Apply took: not done any more
                if ($replacement['puzzleId'] === null || $replacement['puzzleId'] !== $row['puzzleId'] || $replacement['state'] !== 'resolved') {
                    $this->doneKeys = array_values(array_diff($this->doneKeys, [$key]));
                }

                $rows[] = $replacement;
                $found = true;
            } else {
                $rows[] = $row;
            }
        }

        if ($found === false) {
            $rows[] = $replacement;
        }

        $this->rows = $rows;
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

            if ($stored['state'] === 'resolved' && $stored['puzzleId'] !== null && $row->puzzle === null) {
                $vanished[$stored['key']] = $stored['puzzleId'];
            }
        }

        if ($vanished === []) {
            return;
        }

        $currentIds = $this->getCurrentPuzzleIds->of(array_values($vanished));

        foreach ($vanished as $key => $puzzleId) {
            $survivorId = $currentIds[strtolower($puzzleId)] ?? null;

            if ($survivorId !== null && $this->hasPuzzle($survivorId, $key)) {
                $this->rows = array_values(array_filter($this->rows, static fn (array $r): bool => $r['key'] !== $key));
                continue;
            }

            $index = $this->rowIndex($key);
            assert($index !== null);
            $row = $this->rows[$index];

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
     * @return list<array{key: string, ean: string, puzzleId: null|string, state: string, candidateIds: list<string>}>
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
     * @param array<string, list<PuzzleOverview>> $candidatesByCode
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
            $candidates = $candidatesByCode[$code->digits] ??= $this->getMultiscanCandidates->forEan($code);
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
     * The puzzles "Not this puzzle?" ruled out, for the sheet's text
     *
     * @return list<PuzzleOverview>
     */
    public function rejectedPuzzles(): array
    {
        return $this->rejectedIds === [] ? [] : array_values($this->getPuzzleOverview->byIds($this->rejectedIds));
    }

    private function roomCanBeMade(): bool
    {
        $this->keepDoneKeysAndSheetInStep();
        $sheetRow = $this->resolvingRowKey();

        foreach ($this->doneKeys as $key) {
            if ($key !== $sheetRow) {
                return true;
            }
        }

        return false;
    }

    /** Right before a scan adds a row to a full tray */
    private function makeRoom(): void
    {
        if (count($this->rows) >= self::MAX_ROWS) {
            $this->dropOldestDoneRow();
        }
    }

    /**
     * A full tray makes room: the oldest row an Apply took goes (never the one the sheet works on).
     */
    private function dropOldestDoneRow(): bool
    {
        $this->keepDoneKeysAndSheetInStep();
        $sheetRow = $this->resolvingRowKey();

        foreach ($this->rows as $row) {
            if (in_array($row['key'], $this->doneKeys, true) && $row['key'] !== $sheetRow) {
                $this->rows = array_values(array_filter($this->rows, static fn (array $r): bool => $r['key'] !== $row['key']));
                $this->doneKeys = array_values(array_diff($this->doneKeys, [$row['key']]));
                $this->hydratedRows = null;

                return true;
            }
        }

        return false;
    }

    private function newRowKey(): string
    {
        return 'r' . bin2hex(random_bytes(6));
    }

    /**
     * What an ambiguous row offers: the code's puzzles that no other row holds
     *
     * @param array{key: string, ean: string, puzzleId: null|string, state: string, candidateIds: list<string>} $row
     * @return list<string>
     */
    private function offeredCandidateIds(array $row): array
    {
        return array_values(array_filter(
            $row['candidateIds'],
            fn (string $candidateId): bool => !$this->hasPuzzle($candidateId, exceptRow: $row['key']),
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
            if ($row['state'] !== 'resolved' || $row['candidateIds'] === []) {
                continue;
            }

            foreach ($row['candidateIds'] as $candidateId) {
                if (!$this->hasPuzzle($candidateId)) {
                    $codes[$row['ean']] = true;
                    break;
                }
            }
        }

        // A code with a row still waiting for a decision is a plain duplicate
        foreach ($this->rows as $row) {
            if ($row['state'] !== 'resolved') {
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
                return $row->puzzle?->puzzleName;
            }
        }

        return null;
    }

    private function isFreeOrOwnPuzzleId(string $puzzleId, string $playerId): bool
    {
        $record = $this->getPuzzleRecord->byId($puzzleId);

        return $record === null || $record->addedById === $playerId;
    }

    private function hasPuzzle(string $puzzleId, null|string $exceptRow = null): bool
    {
        foreach ($this->rows as $row) {
            if ($row['puzzleId'] === $puzzleId && $row['key'] !== $exceptRow) {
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
