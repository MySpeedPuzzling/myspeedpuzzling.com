<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueRankingImport;
use SpeedPuzzling\Web\Entity\LeagueRankingPoint;
use SpeedPuzzling\Web\Entity\LeagueRankingTakenOut;
use SpeedPuzzling\Web\Query\GetPlayerIdsOfCodes;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use SpeedPuzzling\Web\Results\League\Ranking\RankingImportPreview;
use SpeedPuzzling\Web\Results\League\Ranking\RankingImportRow;
use SpeedPuzzling\Web\Results\League\Ranking\RankingImportWho;
use SpeedPuzzling\Web\Results\League\Ranking\RankingListLikeThis;
use SpeedPuzzling\Web\Results\League\Ranking\RankingPairFound;
use SpeedPuzzling\Web\Value\League\Ranking\RankingImportField;
use SpeedPuzzling\Web\Value\League\Ranking\RankingImportedLine;
use SpeedPuzzling\Web\Value\League\Ranking\RankingKnownLine;
use SpeedPuzzling\Web\Value\League\Ranking\RankingReading;
use SpeedPuzzling\Web\Value\ParticipantSheet;

/**
 * What a list of points would do to a ranking (docs/features/leagues/ranking.md "Import"), by the same comparison with the
 * list it replaces (RankingListComparison) and the same rule of who is who (RankingDryRun) the import itself goes by.
 * Reads only.
 */
readonly final class RankingImportPreviewer
{
    // So much of a list is in the new one that they are one list; a file of the same name needs less to be it
    private const float SAME_LIST = 0.8;
    private const float SAME_LIST_AND_FILE_NAME = 0.5;

    public function __construct(
        private LeagueRankingRepository $repository,
        private RankingDryRun $dryRun,
        private RankingKnownLines $knownLines,
        private GetPlayerIdsOfCodes $getPlayerIdsOfCodes,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param null|array<string, int> $columns as the organiser set them, null = by the headings
     * @param RankingReading $said as the organiser said, null in it = by the file
     * @param null|string $replaces an import's id, '' = none, null = the one it looks like
     */
    public function preview(League $league, ParticipantSheet $sheet, string $fileName, null|array $columns, RankingReading $said, null|string $replaces): RankingImportPreview
    {
        $columns ??= RankingImportReader::columns($sheet->headers);
        $reading = new RankingReading(
            $said->dayFirst ?? RankingImportReader::dayFirst($sheet, $columns),
            $said->separator ?? RankingImportReader::separator($sheet, $columns),
            $said->surnameFirst,
        );
        $rows = RankingImportReader::missing($columns) === [] ? RankingImportReader::read($sheet, $columns, $reading, $this->clock->now()) : [];
        $playerIds = $this->getPlayerIdsOfCodes->of(array_values(array_filter(array_map(static fn (RankingImportRow $row): null|string => $row->line?->code, $rows))));
        $rows = array_map(static fn (RankingImportRow $row): RankingImportRow => $row->line?->code === null || isset($playerIds[$row->line->code])
            ? $row
            : new RankingImportRow($row->number, $row->line, $row->problems, [...$row->ignored, RankingImportField::Code->value => $row->line->code]), $rows);
        $lines = [];
        $takenOut = [];
        $takenOutPeople = [];
        $people = $this->repository->takenOut($league);

        foreach ($rows as $row) {
            if ($row->line === null) {
                continue;
            }

            $leftOutBy = array_find($people, static fn (LeagueRankingTakenOut $person): bool => $person->leavesOut($row->line));

            if ($leftOutBy !== null) {
                $takenOut[$row->number] = $row->line->name;
                $takenOutPeople[$leftOutBy->id->toString()] = $leftOutBy->name;
            } else {
                $lines[$row->number] = $row->line;
            }
        }

        $points = $this->repository->points($league);
        $imports = $this->repository->imports($league);
        $lists = array_map(static fn (LeagueRankingImport $import): RankingListLikeThis => self::compared($import, $points, $lines), $imports);
        $replaced = self::replaced($lists, $fileName, $replaces);
        $stored = [];
        $kept = [];

        foreach ($points as $point) {
            if ($replaced !== null && $point->import === $replaced->import) {
                $stored[] = $point;
            } else {
                $kept[] = $point;
            }
        }

        $diff = RankingListComparison::of($stored, $lines);
        $kept = [...$kept, ...array_values($diff->nameless)];
        $known = $this->knownLines->known($kept, $this->knownLines->evidence($kept));
        $from = [];
        $corrected = 0;

        foreach ($kept as $point) {
            if ($point->import !== null) {
                $from[$point->id->toString()] = [$point->import->id->toString(), RankingKnownLines::listOrder($point)];
            }
        }

        foreach ($diff->lines as $number => $line) {
            $playerId = $line->code !== null ? $playerIds[$line->code] ?? null : null;
            $point = $diff->points[$number] ?? null;
            $pointId = $point?->id->toString() ?? '';
            $known['r' . $number] = new RankingKnownLine($line->evidence($playerId), $point?->person?->id->toString(), $point?->matchedBy, isset($diff->renamed[$pointId]), isset($diff->moved[$pointId]), $point?->person !== null ? $point->likelyPerson?->id->toString() : null);
            // A new list is newer than every other one; a list in place of an old one keeps the old one's place
            $from['r' . $number] = $replaced !== null ? [$replaced->import->id->toString(), $replaced->import->id->toString()] : ['new', '~'];
            $corrected += $point !== null && $point->says($line, $playerId) === false ? 1 : 0;
        }

        $answer = $this->dryRun->of($league, $known, $from);
        $who = [];

        foreach (array_keys($diff->lines) as $number) {
            $key = 'r' . $number;
            $of = $answer->settled->who[$key] ?? null;
            $personId = $of?->wait !== null ? $of->likelyPersonId : $answer->settled->personIds[$key] ?? null;
            $who[$number] = new RankingImportWho($answer->names[$personId ?? ''] ?? null, $of !== null && $of->isNew(), $of?->wait);
        }

        foreach ($diff->nameless as $number => $point) {
            $who[$number] = new RankingImportWho($point->name, false, null);
        }

        $events = [];

        foreach ([...$diff->lines, ...array_intersect_key($lines, $diff->nameless)] as $line) {
            $events[$line->eventKey()] = true;
        }

        return new RankingImportPreview(
            $sheet,
            $columns,
            $reading,
            $rows,
            $lines,
            $who,
            $lists,
            $replaced,
            $diff,
            $corrected,
            count($answer->settled->newPeople),
            array_values(array_filter($answer->doubles->pairs, static fn (RankingPairFound $pair): bool => isset($events[$pair->broughtKey]) || isset($events[$pair->otherKey]))),
            $takenOut,
            LeagueRankingImport::keyOf($imports),
            $takenOutPeople,
        );
    }

    /**
     * @param list<LeagueRankingPoint> $points
     * @param array<int, RankingImportedLine> $lines
     */
    private static function compared(LeagueRankingImport $import, array $points, array $lines): RankingListLikeThis
    {
        $rows = array_count_values(array_map(static fn (RankingImportedLine $line): string => $line->nameKey . '|' . $line->eventKey(), $lines));
        $all = 0;
        $again = 0;

        foreach ($points as $point) {
            if ($point->import !== $import) {
                continue;
            }

            $all++;
            $key = $point->nameKey . '|' . $point->importedEventKey();

            if (($rows[$key] ?? 0) > 0) {
                $rows[$key]--;
                $again++;
            }
        }

        return new RankingListLikeThis($import, $all, $again);
    }

    /**
     * @param list<RankingListLikeThis> $lists
     */
    private static function replaced(array $lists, string $fileName, null|string $replaces): null|RankingListLikeThis
    {
        if ($replaces !== null) {
            return array_find($lists, static fn (RankingListLikeThis $list): bool => $list->import->id->toString() === strtolower($replaces));
        }

        usort($lists, static fn (RankingListLikeThis $a, RankingListLikeThis $b): int => $b->share() <=> $a->share());

        return array_find($lists, static fn (RankingListLikeThis $list): bool => $list->share() >= (mb_strtolower($list->import->fileName) === mb_strtolower($fileName) ? self::SAME_LIST_AND_FILE_NAME : self::SAME_LIST));
    }
}
