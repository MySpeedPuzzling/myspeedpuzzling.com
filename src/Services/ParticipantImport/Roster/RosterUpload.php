<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantImport\Roster;

use SpeedPuzzling\Web\Exceptions\ParticipantFileUnreadable;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantFileReader;
use SpeedPuzzling\Web\Value\ParticipantFileFormat;
use SpeedPuzzling\Web\Value\ParticipantSheet;
use SpeedPuzzling\Web\Value\Roster\RosterFile;
use SpeedPuzzling\Web\Value\Roster\RosterTable;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Reads the uploaded files of a roster - in the request, from their temporary files: nothing of an export is stored,
 * only the joined table (ParticipantImportStash::keepRoster()). A workbook's sheet is the first visible one a ticketing
 * export format recognises.
 */
readonly final class RosterUpload
{
    public function __construct(
        private ParticipantFileReader $reader,
        private RosterJoin $join,
    ) {
    }

    /**
     * Is this single upload a ticketing export? Then it goes through the roster join (and its whitelist) too - never
     * stashed as it is.
     */
    public function isRoster(UploadedFile $file): bool
    {
        try {
            return $this->recognisedSheet($file) !== null;
        } catch (ParticipantFileUnreadable) {
            return false;
        }
    }

    /**
     * @param list<UploadedFile> $files
     */
    public function join(array $files): RosterTable
    {
        if (count($files) > RosterJoin::MAX_FILES) {
            return new RosterTable(errors: [new TranslatableMessage('league_roster.join.too_many_files', ['%max%' => RosterJoin::MAX_FILES])]);
        }

        $read = [];

        foreach ($files as $file) {
            $name = mb_substr($file->getClientOriginalName(), 0, 100);

            try {
                $sheet = $this->recognisedSheet($file) ?? $this->firstSheet($file);
            } catch (ParticipantFileUnreadable $e) {
                return new RosterTable(errors: [new TranslatableMessage('league_roster.join.unreadable', [
                    '%file%' => $name,
                    '%reason%' => new TranslatableMessage($e->translationKey, $e->translationParameters),
                ])]);
            }

            $read[] = new RosterFile($name, $sheet);
        }

        return $this->join->join($read);
    }

    /**
     * @throws ParticipantFileUnreadable
     */
    private function recognisedSheet(UploadedFile $file): null|ParticipantSheet
    {
        $format = ParticipantFileFormat::fromFileName($file->getClientOriginalName()) ?? throw new ParticipantFileUnreadable('not a list');

        foreach ($this->reader->sheets($file->getPathname(), $format) as $info) {
            if ($info->hidden) {
                continue;
            }

            $sheet = $this->reader->read($file->getPathname(), $format, $info->index, maxColumns: ParticipantFileReader::ROSTER_MAX_COLUMNS);

            if ($this->join->recognise($sheet) !== null) {
                return $sheet;
            }
        }

        return null;
    }

    /**
     * @throws ParticipantFileUnreadable
     */
    private function firstSheet(UploadedFile $file): ParticipantSheet
    {
        $format = ParticipantFileFormat::fromFileName($file->getClientOriginalName()) ?? throw new ParticipantFileUnreadable('not a list');

        return $this->reader->read($file->getPathname(), $format, 0, maxColumns: ParticipantFileReader::ROSTER_MAX_COLUMNS);
    }
}
