<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantImport;

use SpeedPuzzling\Web\Services\DeletedNames\DeletedNameKey;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\SiteSnapshot;
use SpeedPuzzling\Web\Value\ParticipantImportRows;
use SpeedPuzzling\Web\Value\ParticipantNames\PersonalExternalId;

/**
 * The organiser's list still holds a name that was deleted for good (hidden-names.md "Deleting a name"): before anything
 * is planned, the name in the file becomes what stands in its place on the site. So the row finds the person it is, and
 * neither they nor a pair or team named after them get the name back. A row the ids say is somebody else of the same name is
 * left alone.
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
        $living = [];
        foreach ($site->participants as $participant) {
            $key = $participant['deletedNameKey'] ?? null;

            if ($key !== null) {
                $deleted[$key] ??= $participant['name'];
            } elseif ($participant['deletedAt'] === null) {
                $living[] = $participant;
            }
        }

        if ($deleted === []) {
            return $rows;
        }

        // Somebody else of the same name, by the ids the list and the site have of them
        $namesakes = [];
        foreach ($living as $participant) {
            $key = $this->deletedNameKey->of($participant['name']);

            if (isset($deleted[$key])) {
                $namesakes[$key]['id:' . $participant['id']] = true;

                if ($participant['externalId'] !== null) {
                    $namesakes[$key]['external:' . $participant['externalId']] = true;
                }
            }
        }

        $changed = [];
        foreach ($rows->rows as $row) {
            foreach ($deleted as $key => $standsInItsPlace) {
                if (isset($namesakes[$key]['id:' . strtolower($row->participantId ?? '')]) || isset($namesakes[$key]['external:' . $row->externalId])) {
                    continue;
                }

                $name = $this->deletedNameKey->finder($key);
                $written = $row->name;
                $row = $row->withNames(static fn (string $text): string => $name->replacedIn($text, $standsInItsPlace));

                if ($row->name !== $written && $row->externalId !== null && PersonalExternalId::saysWhoItIs($row->externalId, $written)) {
                    $row = $row->withoutExternalId();
                }
            }

            $changed[] = $row;
        }

        return $rows->withRows($changed);
    }
}
