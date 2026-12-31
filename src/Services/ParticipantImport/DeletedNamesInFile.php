<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantImport;

use SpeedPuzzling\Web\Services\DeletedNames\DeletedNameKey;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\SiteSnapshot;
use SpeedPuzzling\Web\Value\ParticipantImportRows;

/**
 * The organiser's list still holds a name that was deleted for good (hidden-names.md "Deleting a name"): before anything
 * is planned, the name in the file becomes what stands in its place on the site. So the row finds the person it is, and
 * neither they nor a pair or team named after them get the name back.
 */
readonly final class DeletedNamesInFile
{
    public function __construct(
        private DeletedNameKey $deletedNameKey,
    ) {
    }

    public function replaced(ParticipantImportRows $rows, SiteSnapshot $site): ParticipantImportRows
    {
        // Active people come first in the snapshot: they win over a removed row of the same name
        $deleted = [];
        foreach ($site->participants as $participant) {
            $key = $participant['deletedNameKey'] ?? null;

            if ($key !== null) {
                $deleted[$key] ??= $participant['name'];
            }
        }

        if ($deleted === []) {
            return $rows;
        }

        $changed = [];
        foreach ($rows->rows as $row) {
            foreach ($deleted as $key => $standsInItsPlace) {
                $name = $this->deletedNameKey->finder($key);
                $row = $row->withNames(static fn (string $text): string => $name->replacedIn($text, $standsInItsPlace));
            }

            $changed[] = $row;
        }

        return $rows->withRows($changed);
    }
}
