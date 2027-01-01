<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\DataImport;

use SpeedPuzzling\Web\Services\DataImport\Reading\HeaderMatcher;
use SpeedPuzzling\Web\Value\DataImportRowMeaning;
use SpeedPuzzling\Web\Value\DataImportSheetKind;
use SpeedPuzzling\Web\Value\StandardCustomField;

/**
 * The export of an app we know (docs/features/data-import/README.md "Reading a file", columns.md "Known exports"):
 * recognised by its headers, nothing to map. Each entry says which headers identify it, what every column is, which
 * column is the source's own row id, which words decide what a row is, and which tags mean something.
 *
 * Known: Puzzle Tracker's CSV (the old one and, since autumn 2026, the one with folders), and MySpeedPuzzling's own results export (docs/features/data-export.md) in the
 * formats the reader takes (.csv, .xlsx). Another app is one more entry here, added when a player sends its export.
 *
 * The ids are stored with a sheet's mapping - never rename one.
 */
final readonly class KnownExportLayout
{
    public const string PUZZLE_TRACKER = 'puzzle_tracker';
    /** Puzzle Tracker's export since autumn 2026: a "Folder" instead of a status, headers in the app's language */
    public const string PUZZLE_TRACKER_FOLDERS = 'puzzle_tracker_folders';
    public const string MYSPEEDPUZZLING_RESULTS = 'myspeedpuzzling_results';
    public const string MYSPEEDPUZZLING_PUZZLE_CHESS = 'myspeedpuzzling_puzzle_chess';

    /** Hashtags its players share */
    private const array PUZZLE_TRACKER_TAGS = [
        '/^#?0?1[-_ ]?(individual|solo)$/' => ImportWordMeaning::Solo,
        '/^#?0?2[-_ ]?(pair|duo)$/' => ImportWordMeaning::Pair,
        '/^#?0?3[-_ ]?team$/' => ImportWordMeaning::Team,
        '/^#x[-_ ]?(sold|returned|gifted)$/' => ImportWordMeaning::NotMine,
    ];

    /** A column of our own export that holds one of the player's fields: `custom:<key>`, `custom:own:<name>` */
    private const string OWN_FIELD_PREFIX = 'custom:';

    /**
     * @param list<list<string>> $identifying headers (as HeaderMatcher::words() makes them) that must all be there -
     *        each with its words in the languages the export is written in: one of them is enough
     * @param array<string, array{field?: ImportField, readyMade?: StandardCustomField, role?: ImportColumnRole, unit?: DurationUnit}> $columns
     *        header words => what the column is; listed with nothing = not imported on purpose. A header that is not
     *        listed is one we do not know: the player is asked what it is (column())
     * @param array<string, ImportWordMeaning> $statusWords folded word of the status column => what the row is
     * @param array<string, ImportWordMeaning> $tagPatterns a regular expression over a folded tag => what it means
     * @param list<string> $pictureHosts the hosts a picture of the export may be fetched from (stage 7)
     */
    private function __construct(
        public string $id,
        public array $identifying,
        public array $columns,
        public DataImportSheetKind $kind,
        public DataImportRowMeaning $rowMeaning,
        public array $statusWords = [],
        public array $tagPatterns = [],
        public null|DateOrder $dateOrder = null,
        /** Texts carry the apostrophe our export puts in front of a formula sign (SpreadsheetSafeValue) */
        public bool $formulaGuarded = false,
        public array $pictureHosts = [],
        /** Every row of the export is a puzzle of the player, also one with nothing but a name */
        public bool $everyRowIsAPuzzle = false,
    ) {
    }

    /**
     * @return list<self>
     */
    public static function all(): array
    {
        return [self::puzzleTracker(), self::puzzleTrackerFolders(), self::mySpeedPuzzlingResults(), self::mySpeedPuzzlingPuzzleChess()];
    }

    public static function byId(string $id): null|self
    {
        foreach (self::all() as $layout) {
            if ($layout->id === $id) {
                return $layout;
            }
        }

        return null;
    }

    /**
     * The export a header row is of - null when it is nobody's we know.
     *
     * @param array<array-key, string> $headers as the sheet has them
     */
    public static function matching(array $headers): null|self
    {
        $words = array_map(self::headerWords(...), $headers);

        foreach (self::all() as $layout) {
            if (array_all($layout->identifying, static fn (array $header): bool => array_intersect($header, $words) !== [])) {
                return $layout;
            }
        }

        return null;
    }

    private static function headerWords(string $header): string
    {
        return HeaderMatcher::words(MisreadText::repaired($header));
    }

    /**
     * What a column of the export is - `unknown` for one that is not listed ("Please check 1 column": the player says
     * what it is, or skips it; RecordImportMappingsHandler tells us).
     */
    public function column(int $number, string $header): MappedColumn
    {
        $listed = $this->columns[self::headerWords($header)] ?? null;
        $ownField = $this->id === self::MYSPEEDPUZZLING_RESULTS && str_starts_with(trim($header), self::OWN_FIELD_PREFIX);

        if ($listed === null && $ownField === false) {
            // The app added or renamed a column (or the player typed one of their own): never dropped silently
            return new MappedColumn($number, $header, null, ColumnCertainty::Unknown, MappedColumn::BY_NOTHING);
        }

        $known = $listed ?? [];
        $readyMade = $known['readyMade'] ?? null;

        if ($ownField) {
            // `custom:price_paid` is a ready-made field by its key; `custom:own:<name>` is the player's own - a new
            // field, which the screen of the next stage offers
            $readyMade = StandardCustomField::tryFrom(substr(trim($header), strlen(self::OWN_FIELD_PREFIX)));
            // Only the ones offered: the Artist field's column is not imported (the artist is catalogue data now)
            $readyMade = $readyMade?->isOffered() === true ? $readyMade : null;
        }

        return new MappedColumn(
            $number,
            $header,
            $readyMade !== null ? ImportField::ReadyMadeField : ($known['field'] ?? null),
            ColumnCertainty::Certain,
            MappedColumn::BY_KNOWN_EXPORT,
            $readyMade,
            $known['role'] ?? null,
            unit: $known['unit'] ?? null,
        );
    }

    /**
     * The cells of a row as the export wrote them (a file opened with the wrong encoding - MisreadText).
     *
     * @param array<int, array<string, mixed>> $cells
     *
     * @return array<int, array<string, mixed>>
     */
    public function cells(array $cells): array
    {
        return $this->id === self::PUZZLE_TRACKER_FOLDERS ? MisreadText::repairedCells($cells) : $cells;
    }

    public function tagMeaning(string $foldedTag): null|ImportWordMeaning
    {
        foreach ($this->tagPatterns as $pattern => $meaning) {
            if (preg_match($pattern, $foldedTag) === 1) {
                return $meaning;
            }
        }

        return null;
    }

    /**
     * The official export of the app "Puzzle Tracker" (research.md "The fourth file"): one row per puzzle or solve,
     * a UUID per row, a status, times as `h:mm:ss` without leading zeros, dates as `dd.mm.yyyy`, the player's own
     * system in hashtags.
     */
    private static function puzzleTracker(): self
    {
        $custom = static fn (StandardCustomField $field): array => ['readyMade' => $field];

        return new self(
            self::PUZZLE_TRACKER,
            [['id'], ['name'], ['brand'], ['number of elements'], ['status'], ['time'], ['start date'], ['end date'], ['bar code'], ['tags']],
            [
                'id' => ['role' => ImportColumnRole::SourceRowId],
                'name' => ['field' => ImportField::PuzzleName],
                'brand' => ['field' => ImportField::Brand],
                'number of elements' => ['field' => ImportField::Pieces],
                'status' => ['field' => ImportField::Status],
                'time' => ['field' => ImportField::Time],
                // When the row was typed into the app - not when anything happened
                'creation date' => [],
                'start date' => $custom(StandardCustomField::StartedOn),
                'end date' => ['field' => ImportField::SolvedOn],
                'satisfaction' => $custom(StandardCustomField::HowILikedIt),
                'difficulty' => $custom(StandardCustomField::HowHardItFelt),
                'quality' => $custom(StandardCustomField::Quality),
                'price' => $custom(StandardCustomField::PricePaid),
                // "Sold for" is not a ready-made field yet (README "Ready-made fields")
                'sell price' => [],
                'missing pieces' => $custom(StandardCustomField::MissingPieces),
                'place of purchase' => $custom(StandardCustomField::BoughtFrom),
                // Not imported: the artist is catalogue data (docs/features/artists/README.md) - a private value
                // never silently becomes public, and the ready-made field is no longer offered (docs/TODO.md "Artists")
                'artist' => [],
                // Brand new / Second-hand
                'puzzle type' => $custom(StandardCustomField::Condition),
                'bar code' => ['field' => ImportField::Barcode],
                'tags' => $custom(StandardCustomField::MyTags),
                'notes' => $custom(StandardCustomField::PrivateNotes),
                'picture id' => [],
                'picture url' => ['role' => ImportColumnRole::PictureUrl],
            ],
            DataImportSheetKind::Results,
            DataImportRowMeaning::ByColumn,
            [
                // A completed puzzle is one the player has, unless a tag says it went (#xSOLD …)
                'completed' => ImportWordMeaning::Both,
                'waiting list' => ImportWordMeaning::Owned,
                'wish list' => ImportWordMeaning::WishList,
            ],
            self::PUZZLE_TRACKER_TAGS,
            DateOrder::DayMonthYear,
        );
    }

    /**
     * Puzzle Tracker's export since autumn 2026 (columns.md "Puzzle Tracker's folders"): the player picks which
     * columns it has, so it is known by its core alone, in any order. Three things differ from the one above:
     *
     * - **`Folder` says what a row is** - it is not a collection of the player's;
     * - **`ID` is the row's number in this very file**, not an identity: it is not imported (read as one, the next
     *   export would take another puzzle for this one);
     * - headers, folders and months are in **the language of the app**. Only words seen in real exports are here; in
     *   another language the folder is still found by its values (ColumnRecogniser::withStatusByValues()).
     *
     * "Abandoned" and a folder of the player's own have no meaning here on purpose: the player is asked, once per word.
     */
    private static function puzzleTrackerFolders(): self
    {
        $custom = static fn (StandardCustomField $field): array => ['readyMade' => $field];
        $name = ['name', 'namn', 'nev', 'nom'];
        $folder = ['folder', 'mapp', 'mappa', 'dossier'];
        $brand = ['brand', 'marke', 'marka', 'marque'];
        $pieces = ['piece count', 'bitantal', 'darabszam', 'nombre de pieces'];

        return new self(
            self::PUZZLE_TRACKER_FOLDERS,
            [['id'], $name, $folder, $brand, $pieces],
            [
                'id' => [],
                ...array_fill_keys($name, ['field' => ImportField::PuzzleName]),
                ...array_fill_keys($folder, ['field' => ImportField::Status]),
                ...array_fill_keys($brand, ['field' => ImportField::Brand]),
                ...array_fill_keys($pieces, ['field' => ImportField::Pieces]),
                ...array_fill_keys(['time', 'tid', 'ido', 'temps'], ['field' => ImportField::Time]),
                ...array_fill_keys(['start date', 'startdatum', 'kezdes datuma', 'date de debut'], $custom(StandardCustomField::StartedOn)),
                ...array_fill_keys(['end date', 'slutdatum', 'befejezes datuma', 'date de fin'], ['field' => ImportField::SolvedOn]),
                // Real exports have either header, for the same rooms and shelves
                ...array_fill_keys(['storage location', 'location'], $custom(StandardCustomField::WhereItIs)),
                ...array_fill_keys(['puzzle type', 'pusseltyp', 'puzzle tipus', 'type de puzzle'], $custom(StandardCustomField::Condition)),
                ...array_fill_keys(['satisfaction', 'tillfredsstallelse', 'elegedettseg'], $custom(StandardCustomField::HowILikedIt)),
                ...array_fill_keys(['difficulty', 'svarighetsgrad', 'nehezseg', 'difficulte'], $custom(StandardCustomField::HowHardItFelt)),
                ...array_fill_keys(['quality', 'kvalitet', 'minoseg', 'qualite'], $custom(StandardCustomField::Quality)),
                ...array_fill_keys(['tags', 'taggar', 'cimkek', 'etiquettes'], $custom(StandardCustomField::MyTags)),
                ...array_fill_keys(['photos', 'bilder', 'fotok'], ['role' => ImportColumnRole::PictureUrl]),
                ...array_fill_keys(['price', 'pris', 'ar', 'prix'], $custom(StandardCustomField::PricePaid)),
                ...array_fill_keys(['missing pieces', 'saknade bitar', 'hianyzo darabok', 'pieces manquantes'], $custom(StandardCustomField::MissingPieces)),
                ...array_fill_keys(['place of purchase', 'inkopsplats', 'vasarlas helye', 'lieu dachat'], $custom(StandardCustomField::BoughtFrom)),
                ...array_fill_keys(['notes', 'anteckningar', 'megjegyzesek'], $custom(StandardCustomField::PrivateNotes)),
                ...array_fill_keys(['barcode', 'streckkod', 'vonalkod', 'code barres'], ['field' => ImportField::Barcode]),
                // Not imported, for the same reasons as above: the price it was sold for, the artist - and the pieces
                // per minute, which are worked out
                ...array_fill_keys(['sell price', 'forsaljningspris', 'prix de vente'], []),
                ...array_fill_keys(['artist', 'konstnar', 'artiste'], []),
                'pieces per min ppm' => [],
                // Not columns of the app but fields a player made there ("create custom fields") - listed once seen in
                // a real file, when one meaning fits whoever made them. "Solve Type" is not here on purpose: it can hold
                // words that decide what a result is (speed, pair, competition), so the player is asked
                'unboxed relax' => ['field' => ImportField::SolvedWithoutBox],
                // Nothing of ours holds a shape; our own "Material" takes none of the words seen ("Wooden")
                'shape' => [],
                'material' => [],
            ],
            DataImportSheetKind::Results,
            DataImportRowMeaning::ByColumn,
            [
                ...array_fill_keys(['completed', 'fardig', 'befejezett', 'termine'], ImportWordMeaning::Both),
                ...array_fill_keys(['waiting list', 'vantelista', 'varolista', 'liste d\'attente'], ImportWordMeaning::Owned),
                ...array_fill_keys(['in progress', 'pagaende'], ImportWordMeaning::Owned),
                ...array_fill_keys(['wish list', 'kivansaglista'], ImportWordMeaning::WishList),
            ],
            [
                '/^#?(1[-_ ]?pers|individualspeed)$/' => ImportWordMeaning::Solo,
                '/^#?(2[-_ ]?pers|pairsspeed)$/' => ImportWordMeaning::Pair,
                '/^#?([3-8][-_ ]?pers|teamspeed)$/' => ImportWordMeaning::Team,
                ...self::PUZZLE_TRACKER_TAGS,
            ],
            DateOrder::DayMonthYear,
            everyRowIsAPuzzle: true,
        );
    }

    /**
     * The games of puzzle chess on the second sheet of our own .xlsx (ExportablePuzzleChessGame): nothing of them is imported. A
     * half's time is nobody's solving time, and by its name, brand and pieces alone the sheet would pass for puzzles they own.
     */
    private static function mySpeedPuzzlingPuzzleChess(): self
    {
        return new self(
            self::MYSPEEDPUZZLING_PUZZLE_CHESS,
            [['game id'], ['my side seconds'], ['other side seconds']],
            array_fill_keys(['game id', 'started at', 'ended at', 'puzzle id', 'puzzle name', 'brand name', 'pieces count', 'my side', 'other side', 'my side seconds', 'other side seconds', 'winner', 'result id'], []),
            DataImportSheetKind::NotPuzzles,
            DataImportRowMeaning::Result,
        );
    }

    /**
     * Our own results export (PuzzlerDataExporter, ExportableSolvingTime::toArray()): `result_id` is the row's
     * identity, `puzzle_id` the catalogue puzzle, the time is in seconds, and everything MySpeedPuzzling worked out
     * for the export is not read back.
     */
    private static function mySpeedPuzzlingResults(): self
    {
        $computed = ['field' => ImportField::Computed];

        return new self(
            self::MYSPEEDPUZZLING_RESULTS,
            [['result id'], ['puzzle id'], ['puzzle name'], ['pieces count'], ['seconds to solve'], ['finished at'], ['tracked at'], ['type']],
            [
                'result id' => ['role' => ImportColumnRole::SourceRowId],
                'puzzle id' => ['role' => ImportColumnRole::PuzzleId],
                'puzzle name' => ['field' => ImportField::PuzzleName],
                'brand name' => ['field' => ImportField::Brand],
                'pieces count' => ['field' => ImportField::Pieces],
                'seconds to solve' => ['field' => ImportField::Time, 'unit' => DurationUnit::Seconds],
                'time formatted' => $computed,
                'finished at' => ['field' => ImportField::SolvedOn],
                'tracked at' => [],
                'type' => ['field' => ImportField::SolvingType],
                'first attempt' => ['field' => ImportField::FirstTry],
                'unboxed' => ['field' => ImportField::SolvedWithoutBox],
                'players count' => $computed,
                'team members' => ['field' => ImportField::SolvedWith],
                'finished puzzle photo url' => [],
                // In our export this IS the result's public comment
                'comment' => ['field' => ImportField::PublicComment],
                'puzzle fastest time' => $computed,
                'puzzle fastest time formatted' => $computed,
                'puzzle average time' => $computed,
                'puzzle average time formatted' => $computed,
                'player rank' => $computed,
                'puzzle total solved' => $computed,
                'ppm' => $computed,
                'event id' => [],
                'event name' => [],
                'event series id' => [],
                'event series name' => [],
                'msp rating' => $computed,
                'msp rating reason' => $computed,
                'msp rating puzzle first try solvers' => $computed,
                // Not read back yet (docs/TODO.md): how exactly the day is known, and an unfinished result's numbers
                'date precision' => [],
                'pieces placed' => [],
                'finished later seconds' => [],
                'time limit seconds' => [],
                'kept going seconds' => [],
                'more photo urls' => [],
            ],
            DataImportSheetKind::Results,
            DataImportRowMeaning::Result,
            formulaGuarded: true,
        );
    }
}
