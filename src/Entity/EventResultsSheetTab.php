<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\EventResultsImport\EventTabProblem;
use SpeedPuzzling\Web\Value\EventResultsImport\EventTabStatus;

/**
 * One tab of an organizer's results sheet and what became of it (docs/features/event-results-import/README.md
 * "Tab outcomes"). Keyed by Google's gid, which survives a rename of the tab - and moved to the new key when the
 * organizer changes the spreadsheet and the event is matched in the new one (movedToKey()).
 */
#[Entity]
#[UniqueConstraint(columns: ['sheet_id', 'gid'])]
class EventResultsSheetTab
{
    // event_results_sheet_tab.gid
    public const int KEY_MAX_LENGTH = 20;

    // An item of the source's previous spreadsheet (setAsideForPreviousSheet()) - no format's key starts with "p"
    // followed by ":" or "~" (Sarah Does Puzzles' keys are gids, digits only)
    public const string PREVIOUS_SHEET_PREFIX = 'p:';
    // When "p:" + the key is too long or taken: "p~" + the last 18 hex digits of the item's id (UUIDv7: random)
    public const string PREVIOUS_SHEET_FALLBACK_PREFIX = 'p~';

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, enumType: EventTabStatus::class)]
    public EventTabStatus $status = EventTabStatus::Problem;

    /** @var list<array{code: string, detail: null|string, line: null|int}> */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSON, options: ['jsonb' => true])]
    public array $problems = [];

    // Of the parsed tab - unchanged means nothing to apply
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 40, nullable: true)]
    public null|string $contentHash = null;

    // The event made from this tab; null before the first import and after the event was deleted (detached)
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|Competition $competition = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $firstImportedAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $appliedAt = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public EventResultsSheet $sheet,
        // The format's stable key of the event (Sarah Does Puzzles: the tab's gid) - changed only by movedToKey() and
        // setAsideForPreviousSheet()
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 20)]
        public string $gid,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column]
        public string $title,
    ) {
    }

    /**
     * The organizer changed the source's spreadsheet and this event is in the new one under another key (a tab of
     * another sheet has another gid) - matched by its date and name (PreviousSheetEvents). The same event and its
     * results go on under the new key: an import never creates it a second time.
     */
    public function movedToKey(string $key): void
    {
        $this->gid = $key;
    }

    public function isFromPreviousSheet(): bool
    {
        return str_starts_with($this->gid, self::PREVIOUS_SHEET_PREFIX)
            || str_starts_with($this->gid, self::PREVIOUS_SHEET_FALLBACK_PREFIX);
    }

    /**
     * The organizer changed the source's spreadsheet (RecordResultsSourceSheetChange): the new sheet's keys belong to
     * other tabs - a brand-new spreadsheet's first tab is gid 0 again - so no stored item may keep a key the new sheet
     * can have. The item goes on under "p:" + its key; from now on only its date and name connect it to the new sheet
     * (PreviousSheetEvents). Set aside once: an item of an earlier sheet keeps its key (idempotent). "p:" + the key too
     * long or taken (an earlier sheet's item set aside under it) = "p~" + the item's id - never a key in use, so the
     * renames of one change never meet on the unique key, whatever order they are written in.
     *
     * @param array<array-key, true> $takenKeys every key stored for the source now, and the ones given out so far
     * @return string the key it is stored under
     */
    public function setAsideForPreviousSheet(array $takenKeys): string
    {
        if ($this->isFromPreviousSheet()) {
            return $this->gid;
        }

        $key = self::PREVIOUS_SHEET_PREFIX . $this->gid;

        if (strlen($key) > self::KEY_MAX_LENGTH || isset($takenKeys[$key])) {
            $key = self::PREVIOUS_SHEET_FALLBACK_PREFIX . substr(str_replace('-', '', $this->id->toString()), -(self::KEY_MAX_LENGTH - strlen(self::PREVIOUS_SHEET_FALLBACK_PREFIX)));
        }

        $this->gid = $key;

        return $key;
    }

    public function isDetached(): bool
    {
        return $this->firstImportedAt !== null && $this->competition === null;
    }

    /**
     * @param list<EventTabProblem> $problems
     * @return bool whether the status or the problems changed - only then is the organizer warned again
     */
    public function record(
        string $title,
        EventTabStatus $status,
        array $problems,
        string $contentHash,
        null|Competition $competition,
        DateTimeImmutable $at,
    ): bool {
        $problems = array_map(static fn (EventTabProblem $problem): array => $problem->toArray(), $problems);
        // jsonb gives the stored problems back with its own key order (code, line, detail) - compared key by key
        $changed = $status !== $this->status || self::sortedKeys($problems) !== self::sortedKeys($this->problems);

        $this->title = $title;
        $this->status = $status;
        $this->problems = $problems;
        $this->contentHash = $contentHash;
        $this->appliedAt = $at;

        if ($competition !== null) {
            $this->competition = $competition;
            $this->firstImportedAt ??= $at;
        }

        return $changed;
    }

    /**
     * A person's name was deleted for good (hidden-names.md "Deleting a name"): a problem says whose row it is, alone or
     * before what is wrong with it ("Jane Doe: 0:5x")
     *
     * @param \Closure(string): string $withoutName
     */
    public function deleteNameInProblems(\Closure $withoutName): void
    {
        $this->problems = array_map(static function (array $problem) use ($withoutName): array {
            $parts = explode(': ', $problem['detail'] ?? '', 2);
            $written = $withoutName($parts[0]);

            return $written === $parts[0] ? $problem : [...$problem, 'detail' => implode(': ', [$written, ...array_slice($parts, 1)])];
        }, $this->problems);
    }

    /**
     * @param array<mixed> $problems
     * @return list<array<mixed>>
     */
    private static function sortedKeys(array $problems): array
    {
        $sorted = [];

        foreach ($problems as $problem) {
            $problem = is_array($problem) ? $problem : [$problem];
            ksort($problem);
            $sorted[] = $problem;
        }

        return $sorted;
    }
}
