<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueRankingImport;
use SpeedPuzzling\Web\Entity\LeagueRankingPoint;
use SpeedPuzzling\Web\Query\GetPlayerIdsOfCodes;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use SpeedPuzzling\Web\Results\League\Ranking\RankingImportPreview;
use SpeedPuzzling\Web\Results\League\Ranking\RankingImportRow;
use SpeedPuzzling\Web\Results\League\Ranking\RankingImportWho;
use SpeedPuzzling\Web\Value\League\Ranking\RankingImportField;
use SpeedPuzzling\Web\Value\ParticipantSheet;
use SpeedPuzzling\Web\Value\SearchText;

/**
 * What a list of points would do to a ranking (docs/features/leagues/ranking.md "Import"), by the same rule of who is who
 * (RankingDryRun) the import itself goes by. Reads only.
 */
readonly final class RankingImportPreviewer
{
    public function __construct(
        private LeagueRankingRepository $repository,
        private RankingDryRun $dryRun,
        private GetPlayerIdsOfCodes $getPlayerIdsOfCodes,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param null|array<string, int> $columns as the organiser set them, null = by the headings
     * @param null|bool $dayFirst as the organiser said, null = by the file
     * @param null|string $replaces an import's id, '' = none, null = the one of the same file name
     */
    public function preview(League $league, ParticipantSheet $sheet, string $fileName, null|array $columns, null|bool $dayFirst, null|string $replaces): RankingImportPreview
    {
        $columns ??= RankingImportReader::columns($sheet->headers);
        $told = RankingImportReader::dayFirst($sheet, $columns);
        $dayFirstUsed = $dayFirst ?? $told ?? true;
        $rows = array_diff(array_column(array_filter(RankingImportField::cases(), static fn (RankingImportField $field): bool => $field->isRequired()), 'value'), array_keys($columns)) === []
            ? RankingImportReader::read($sheet, $columns, $dayFirstUsed, $this->clock->now())
            : [];
        $points = $this->repository->points($league);
        $imports = $this->repository->imports($league);
        $replaced = self::replaced($imports, $fileName, $replaces);
        $playerIds = $this->getPlayerIdsOfCodes->of(array_values(array_filter(array_map(static fn (RankingImportRow $row): null|string => $row->line?->code, $rows))));
        $rows = array_map(static fn (RankingImportRow $row): RankingImportRow => $row->line?->code === null || isset($playerIds[$row->line->code])
            ? $row
            : new RankingImportRow($row->number, $row->line, $row->problems, [...$row->ignored, RankingImportField::Code->value => $row->line->code]), $rows);
        $kept = array_values(array_filter($points, static fn (LeagueRankingPoint $point): bool => $replaced === null || $point->import !== $replaced));

        return new RankingImportPreview(
            $sheet,
            $columns,
            $dayFirst ?? $told,
            $dayFirstUsed,
            $rows,
            $this->who($league, $kept, $rows, $playerIds),
            $imports,
            $replaced,
            count($points) - count($kept),
            self::countedAlready($kept, $rows),
        );
    }

    /**
     * @param list<LeagueRankingPoint> $kept
     * @param list<RankingImportRow> $rows
     * @param array<string, string> $playerIds
     *
     * @return array<int, RankingImportWho>
     */
    private function who(League $league, array $kept, array $rows, array $playerIds): array
    {
        $new = [];

        foreach ($rows as $row) {
            if ($row->line !== null) {
                $new[$row->number] = $row->line->evidence($row->line->code !== null ? $playerIds[$row->line->code] ?? null : null);
            }
        }

        $answer = $this->dryRun->of($league, $kept, $new);
        $who = [];

        foreach ($answer->who as $number => $of) {
            $who[(int) $number] = new RankingImportWho($answer->names[$of->wait !== null ? $of->likelyPersonId ?? '' : $answer->personIds[$number]] ?? null, $of->isNew(), $of->match, $of->wait);
        }

        ksort($who);

        return $who;
    }

    /**
     * @param list<LeagueRankingImport> $imports
     */
    private static function replaced(array $imports, string $fileName, null|string $replaces): null|LeagueRankingImport
    {
        foreach ($imports as $import) {
            if ($replaces !== null ? $import->id->toString() === strtolower($replaces) : mb_strtolower($import->fileName) === mb_strtolower($fileName)) {
                return $import;
            }
        }

        return null;
    }

    /**
     * An event of the file whose results make points here too would count twice: the same name of the event within a day.
     *
     * @param list<LeagueRankingPoint> $kept
     * @param list<RankingImportRow> $rows
     *
     * @return list<string>
     */
    private static function countedAlready(array $kept, array $rows): array
    {
        $counted = [];

        foreach ($kept as $point) {
            if ($point->round !== null) {
                $counted[SearchText::fold($point->round->competition->name)][$point->day->format('Y-m-d')] = $point->day;
            }
        }

        $events = [];

        foreach ($rows as $row) {
            if ($row->line === null) {
                continue;
            }

            foreach ($counted[SearchText::fold($row->line->eventName)] ?? [] as $day) {
                if (abs((int) $day->diff(new \DateTimeImmutable($row->line->day))->format('%r%a')) <= 1) {
                    $events[$row->line->eventName] = true;
                }
            }
        }

        return array_map(strval(...), array_keys($events));
    }
}
