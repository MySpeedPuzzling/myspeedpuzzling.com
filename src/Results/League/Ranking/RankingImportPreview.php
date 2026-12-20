<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingImportReader;
use SpeedPuzzling\Web\Value\League\Ranking\RankingImportField;
use SpeedPuzzling\Web\Value\League\Ranking\RankingImportedLine;
use SpeedPuzzling\Web\Value\League\Ranking\RankingReading;
use SpeedPuzzling\Web\Value\ParticipantSheet;

/**
 * What an organiser's list of points would do to the ranking (RankingImportPreviewer), before anything is written.
 */
readonly final class RankingImportPreview
{
    /**
     * @param array<string, int> $columns field => column, as guessed or as the organiser set them
     * @param RankingReading $reading what the organiser said, else what the file tells; null in it = neither, so they are asked
     * @param list<RankingImportRow> $rows
     * @param array<int, RankingImportedLine> $lines row number => what would be added or is there already
     * @param array<int, RankingImportWho> $who row number => whose the line will be
     * @param list<RankingListLikeThis> $lists the ones already there
     * @param null|RankingListLikeThis $replaces the one it goes in place of
     * @param RankingListDiff $diff against the lines of `$replaces`
     * @param int $corrected lines that are there already and say something else now
     * @param int $newPeople who are not in the ranking yet
     * @param list<RankingPairFound> $twice events of the list that are in the ranking from somewhere else too
     * @param array<int, string> $takenOut row number => somebody whose points the organiser removed for good
     * @param string $seenLists LeagueRankingImport::keyOf() of what this preview is about
     * @param array<string, string> $takenOutPeople LeagueRankingTakenOut id => name, of those `$takenOut` leaves out
     */
    public function __construct(
        public ParticipantSheet $sheet,
        public array $columns,
        public RankingReading $reading,
        public array $rows,
        public array $lines,
        public array $who,
        public array $lists,
        public null|RankingListLikeThis $replaces,
        public RankingListDiff $diff,
        public int $corrected,
        public int $newPeople,
        public array $twice,
        public array $takenOut,
        public string $seenLists,
        public array $takenOutPeople = [],
    ) {
    }

    /**
     * @return list<RankingImportField>
     */
    public function missingColumns(): array
    {
        return RankingImportReader::missing($this->columns);
    }

    /**
     * @return list<RankingImportRow>
     */
    public function refused(): array
    {
        return array_values(array_filter($this->rows, static fn (RankingImportRow $row): bool => $row->line === null));
    }

    /**
     * @return list<RankingImportRow>
     */
    public function waiting(): array
    {
        return array_values(array_filter($this->rows, fn (RankingImportRow $row): bool => ($this->who[$row->number]->wait ?? null) !== null));
    }

    /**
     * @return list<RankingImportRow> lines that count without a value that could not be used
     */
    public function incomplete(): array
    {
        return array_values(array_filter($this->rows, static fn (RankingImportRow $row): bool => $row->line !== null && $row->ignored !== []));
    }

    /**
     * Nothing is added before the organiser says what "1,234" is: the points of the whole list hang on it.
     */
    public function canBeApplied(): bool
    {
        return $this->reading->separator !== null && $this->lines !== [];
    }

    /**
     * @return list<string>
     */
    public function takenOutNames(): array
    {
        return array_values(array_unique($this->takenOut));
    }

    public function newLines(): int
    {
        return count($this->lines) - count($this->diff->points);
    }

    public function unchanged(): int
    {
        return count($this->diff->points) - $this->corrected;
    }
}
