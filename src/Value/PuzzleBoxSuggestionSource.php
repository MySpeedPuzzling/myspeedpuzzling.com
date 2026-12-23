<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What pointed to a box. Values are stored - never rename one.
 */
enum PuzzleBoxSuggestionSource: string
{
    // "Same box" on a puzzle's page
    case Player = 'player';
    // "No, different puzzles" in the duplicate report
    case DuplicateReport = 'duplicate_report';
    // The nightly job: a shared barcode and a name such as "2 of 4"
    case PuzzleNames = 'puzzle_names';
    // The nightly job: a shared barcode and "4 x 500" read from the photo of the box
    case BoxText = 'box_text';
    // The nightly job: a shared barcode, and every one of them has another barcode too
    case OtherBarcodes = 'other_barcodes';
    // Left out of a box a moderator confirmed - still two or more with the same question
    case LeftOut = 'left_out';
}
