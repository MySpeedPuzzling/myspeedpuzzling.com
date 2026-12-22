<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\DataImport;

/**
 * What came of the photo a row of an import links to (docs/features/data-import/photos.md). Null on the row = not tried.
 */
enum ImportRowPhoto: string
{
    /** Being fetched right now - found by a later turn, that turn never ended: it is given up (Failed), not tried for ever */
    case Trying = 'trying';
    case Added = 'added';
    /** There is a photo already - the player's own choice stays */
    case HasPhoto = 'has_photo';
    /** The link is dead, or what it leads to is no picture we take */
    case Gone = 'gone';
    /** Did not work this time - the player can ask again */
    case Failed = 'failed';
}
