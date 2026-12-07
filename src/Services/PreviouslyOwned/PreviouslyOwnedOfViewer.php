<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PreviouslyOwned;

use SpeedPuzzling\Web\Query\GetCustomFields;
use SpeedPuzzling\Web\Query\GetPreviouslyOwnedPuzzles;
use SpeedPuzzling\Web\Query\GetPreviouslyOwnedPuzzleValues;
use SpeedPuzzling\Web\Results\OwnCustomValues;
use SpeedPuzzling\Web\Results\PreviouslyOwned\PreviouslyOwnedEntry;
use SpeedPuzzling\Web\Results\PreviouslyOwned\PreviouslyOwnedRow;
use SpeedPuzzling\Web\Services\CopyPhotos\CopyPhotoUrls;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;

/**
 * "Previously owned" of the signed-in player (docs/features/collections/home-collection/README.md "Selling and
 * swapping"): their list and the read-only sheet of one entry. **Takes no player id** - it resolves the signed-in
 * player itself, so the page can only ever show the viewer's own entries, values and photos (CustomValuesCoverageTest).
 *
 * The sheet: one statement for the entry, one for its values, one for the player's fields (only when the entry holds
 * a value), one for its photos (CopyPhotoUrls - only with the flag on and photos counted).
 */
readonly final class PreviouslyOwnedOfViewer
{
    public function __construct(
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private GetPreviouslyOwnedPuzzles $getPreviouslyOwnedPuzzles,
        private GetPreviouslyOwnedPuzzleValues $getPreviouslyOwnedPuzzleValues,
        private GetCustomFields $getCustomFields,
        private CopyPhotoUrls $copyPhotoUrls,
    ) {
    }

    /**
     * @return list<PreviouslyOwnedRow> newest first; empty for a guest
     */
    public function listOfSignedInViewer(): array
    {
        $viewerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

        return $viewerId === null ? [] : $this->getPreviouslyOwnedPuzzles->ofPlayer($viewerId);
    }

    /**
     * Null for a guest and for an entry that is not the viewer's (never told apart)
     */
    public function entryOfSignedInViewer(string $entryId): null|PreviouslyOwnedEntry
    {
        $viewerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

        if ($viewerId === null) {
            return null;
        }

        $row = $this->getPreviouslyOwnedPuzzles->oneOfPlayer($entryId, $viewerId);

        if ($row === null) {
            return null;
        }

        $values = $this->getPreviouslyOwnedPuzzleValues->forViewer($row->entryId, $viewerId);
        // Every field of theirs, archived ones too: the entry keeps what the item held, whatever happened to the field since
        $fields = $values->isEmpty() ? [] : $this->getCustomFields->ofPlayer($viewerId);

        return new PreviouslyOwnedEntry(
            row: $row,
            ownFieldValues: new OwnCustomValues($fields, $values->isEmpty() ? [] : [$row->entryId => $values]),
            photos: $row->photoCount > 0 ? $this->copyPhotoUrls->ofPreviouslyOwnedPuzzle($row->entryId) : [],
        );
    }
}
