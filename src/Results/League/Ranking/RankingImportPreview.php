<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

use SpeedPuzzling\Web\Entity\LeagueRankingImport;
use SpeedPuzzling\Web\Value\League\Ranking\RankingImportedLine;
use SpeedPuzzling\Web\Value\League\Ranking\RankingImportField;
use SpeedPuzzling\Web\Value\ParticipantSheet;

/**
 * What an organiser's list of points would do to the ranking (RankingImportPreviewer), before anything is written.
 */
readonly final class RankingImportPreview
{
    /**
     * @param array<string, int> $columns field => column, as guessed or as the organiser set them
     * @param null|bool $dayFirst null = the file has no day that tells, so the organiser is asked
     * @param list<RankingImportRow> $rows
     * @param array<int, RankingImportWho> $who row number => whose the line will be
     * @param list<LeagueRankingImport> $imports the ones already there
     * @param null|LeagueRankingImport $replaces whose lines go first
     * @param int $linesReplaced
     * @param list<string> $countedAlready events of the file whose results make points here already
     */
    public function __construct(
        public ParticipantSheet $sheet,
        public array $columns,
        public null|bool $dayFirst,
        public bool $dayFirstUsed,
        public array $rows,
        public array $who,
        public array $imports,
        public null|LeagueRankingImport $replaces,
        public int $linesReplaced,
        public array $countedAlready,
    ) {
    }

    /**
     * @return list<RankingImportField>
     */
    public function missingColumns(): array
    {
        return array_values(array_filter(RankingImportField::cases(), fn (RankingImportField $field): bool => $field->isRequired() && !isset($this->columns[$field->value])));
    }

    /**
     * @return list<RankingImportedLine>
     */
    public function lines(): array
    {
        $lines = [];

        foreach ($this->rows as $row) {
            if ($row->line !== null) {
                $lines[] = $row->line;
            }
        }

        return $lines;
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
     * @return int people who are not in the ranking yet
     */
    public function newPeople(): int
    {
        return count(array_filter($this->who, static fn (RankingImportWho $who): bool => $who->isNew));
    }
}
