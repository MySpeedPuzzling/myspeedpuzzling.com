<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\DataImport;

enum RereadImportOutcome: string
{
    /** Nothing was made of it yet: its sheets are read again where they are */
    case InPlace = 'in_place';
    /** Something was made of it already: the same rows are read as a new import beside it */
    case AsNewImport = 'as_new_import';
    /** We would not read it better than we did - or another import of the same file is read well already */
    case NothingBetter = 'nothing_better';
    /** The player has as many open imports as anybody may have */
    case NoFreePlace = 'no_free_place';
    /** It is being read, was discarded, or its content was forgotten */
    case CanNotGoOn = 'can_not_go_on';
}
