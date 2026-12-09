<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantImport\Roster;

use SpeedPuzzling\Web\Exceptions\ParticipantFileUnreadable;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantFileReader;
use SpeedPuzzling\Web\Services\ParticipantImport\Roster\Format\RosterExportFormat;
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

    /** Rows read to recognise a file - the header row is among the first (ParticipantSheet finds it) */
    private const int HEADER_ROWS = 10;

    /**
     * Is this single upload a ticketing export beyond doubt (RosterExportFormat::recognisedAlone() - a tickets or orders
     * export by columns no participant list has, or a registration site's participant list by its own set of columns)? Then it goes through the roster join and its whitelist. Every other
     * single file keeps the participant import's own path exactly. Reads only the first rows of each sheet.
     */
    public function isRoster(UploadedFile $file): bool
    {
        try {
            $found = $this->recognisedSheet($file);
        } catch (ParticipantFileUnreadable) {
            return false;
        }

        return $found !== null && $found['format']->recognisedAlone($found['headers']);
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
                // The recognised sheet (else the first) is read in full once - recognition read only its first rows
                $sheet = $this->readWhole($file, $this->recognisedSheet($file)['index'] ?? 0);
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
     * The first visible sheet a ticketing export format recognises by its headers.
     *
     * @return null|array{index: int, format: RosterExportFormat, headers: list<string>}
     * @throws ParticipantFileUnreadable
     */
    private function recognisedSheet(UploadedFile $file): null|array
    {
        $format = self::formatOf($file);
        // A CSV has one sheet - listing it would parse the whole file
        $indexes = $format === ParticipantFileFormat::Csv
            ? [0]
            : array_map(static fn ($info): int => $info->index, array_filter($this->reader->sheets($file->getPathname(), $format), static fn ($info): bool => !$info->hidden));

        foreach ($indexes as $index) {
            $headers = $this->reader->read($file->getPathname(), $format, $index, maxColumns: ParticipantFileReader::ROSTER_MAX_COLUMNS, maxRows: self::HEADER_ROWS)->headers;
            $recognised = $this->join->recognise(new ParticipantSheet($headers, []));

            if ($recognised !== null) {
                return ['index' => $index, 'format' => $recognised, 'headers' => $headers];
            }
        }

        return null;
    }

    /**
     * @throws ParticipantFileUnreadable
     */
    private function readWhole(UploadedFile $file, int $sheet): ParticipantSheet
    {
        return $this->reader->read($file->getPathname(), self::formatOf($file), $sheet, maxColumns: ParticipantFileReader::ROSTER_MAX_COLUMNS);
    }

    /**
     * @throws ParticipantFileUnreadable
     */
    private static function formatOf(UploadedFile $file): ParticipantFileFormat
    {
        return ParticipantFileFormat::fromFileName($file->getClientOriginalName()) ?? throw new ParticipantFileUnreadable('not a list');
    }
}
