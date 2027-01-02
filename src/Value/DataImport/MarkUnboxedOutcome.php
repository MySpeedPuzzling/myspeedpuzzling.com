<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\DataImport;

/** What MarkImportedResultUnboxed answered - everything but Marked and WouldMark leaves the result as it is */
enum MarkUnboxedOutcome: string
{
    case Marked = 'marked';
    /** A dry run: it would be marked */
    case WouldMark = 'would_mark';
    case NotFound = 'not_found';
    case AlreadyUnboxed = 'already_unboxed';
    /** No row of an import made it */
    case NotOfAnImport = 'not_of_an_import';
    case RowDoesNotSayIt = 'row_does_not_say_it';
    /** Its puzzle, time, day or people are not what the import wrote: the player's own word counts since */
    case ChangedSince = 'changed_since';
}
