<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\DataImport;

/**
 * What a sheet can ask the player before its rows are parsed (docs/features/data-import/columns.md "Questions") -
 * only what neither the values nor the header could settle. Stored with a sheet's mapping - never rename one.
 */
enum ImportQuestionType: string
{
    /** What a shape of the time column means: `17:36`, a bare `237`, a time cell `1:02` (DurationShape) */
    case DurationShape = 'duration_shape';
    /** `Jan 23`, `10/23`: a day of a month, or a month of a year */
    case ShortDates = 'short_dates';
    /** Day first or month first, when no value settles it */
    case DateOrder = 'date_order';
    /** Typed dates beside day-first text dates: were they turned around by the spreadsheet? */
    case TypedDates = 'typed_dates';
    /** The year of dates written without one, when the sheet's name does not say it - or says another */
    case Year = 'year';
    /**
     * The sheet's title says pair or team ("500 piece Pairs") and no column names the partners: are these pair
     * results? Never taken silently either way (docs/features/data-import/people.md "A sheet called Pairs")
     */
    case SheetSolvingType = 'sheet_solving_type';
    /**
     * Rows a known app calls solved ("Completed") that say no day: in which year was it - or only into the
     * collection? One answer for the sheet (README Q3); a single row can still be given its own day
     */
    case UndatedSolves = 'undated_solves';
    /**
     * "Did we read your columns right?" - a sheet whose columns (or kind) were guessed needs the player's eye before
     * anything is built on it (Services\DataImport\ImportCheckFirst, docs/features/data-import/columns.md "Check
     * first"). While it is asked **every** row of the sheet waits, without a puzzle or a key: nothing is matched and
     * nothing can be added. Any word of the player on the sheet's columns answers it
     */
    case CheckColumns = 'check_columns';
}
