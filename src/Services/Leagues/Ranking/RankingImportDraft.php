<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking;

use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Exceptions\ParticipantFileUnreadable;
use SpeedPuzzling\Web\Exceptions\StashedParticipantImportNotFound;
use SpeedPuzzling\Web\Results\League\Ranking\RankingImportPreview;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportStash;
use SpeedPuzzling\Web\Value\League\Ranking\RankingImportField;
use SpeedPuzzling\Web\Value\League\Ranking\RankingReading;
use SpeedPuzzling\Web\Value\ParticipantFileOptions;
use SpeedPuzzling\Web\Value\ParticipantFileSheetInfo;

/**
 * An uploaded list of points between its upload and "Add these points": the kept file with the organiser's choices of how
 * it is read (ParticipantImportStash, the scope of the league), as its preview.
 */
readonly final class RankingImportDraft
{
    public function __construct(
        private ParticipantImportStash $stash,
        private RankingImportPreviewer $previewer,
    ) {
    }

    /**
     * @return null|array{file_name: string, import_id: string, sheets: list<ParticipantFileSheetInfo>, sheet: int, preview: null|RankingImportPreview} null =
     *     gone or added already; no preview = the file could not be read
     */
    public function of(League $league, string $token): null|array
    {
        $scope = ParticipantImportStash::leagueScope($league->id->toString());
        $stashed = $this->stash->describe($token, $scope);
        $choices = $this->stash->choices($token, $scope);

        if ($stashed === null || $stashed->appliedAt !== null || !is_string($choices['importId'] ?? null)) {
            return null;
        }

        $sheet = is_int($choices['sheet'] ?? null) ? $choices['sheet'] : null;
        $sheets = [];
        $preview = null;

        try {
            $sheets = $this->stash->sheets($token, $scope);
            $sheet = $sheet !== null && isset($sheets[$sheet]) ? $sheet : $this->sheetWithPoints($token, $scope, count($sheets));
            $preview = $this->previewer->preview(
                $league,
                $this->stash->sheet($token, $scope, $sheet, new ParticipantFileOptions()),
                $stashed->fileName,
                self::columns($choices['columns'] ?? null),
                new RankingReading(
                    is_bool($choices['dayFirst'] ?? null) ? $choices['dayFirst'] : null,
                    RankingReading::separator($choices['separator'] ?? null),
                    ($choices['surnameFirst'] ?? null) === true,
                ),
                is_string($choices['replaces'] ?? null) ? $choices['replaces'] : null,
            );
        } catch (ParticipantFileUnreadable) {
            // The page says so
        } catch (StashedParticipantImportNotFound) {
            return null;
        }

        return [
            'file_name' => $stashed->fileName,
            'import_id' => $choices['importId'],
            'sheets' => $sheets,
            'sheet' => $sheet ?? 0,
            'preview' => $preview,
        ];
    }

    /**
     * The organiser's corrections: only what was posted changes - the questions on top of the preview are forms of their own.
     *
     * @param array<mixed> $posted
     *
     * @throws StashedParticipantImportNotFound
     */
    public function choose(League $league, string $token, array $posted): void
    {
        $scope = ParticipantImportStash::leagueScope($league->id->toString());
        $choices = $this->stash->choices($token, $scope);

        if (isset($posted['columns'])) {
            $choices['columns'] = self::columns($posted['columns']);
        }

        if (is_numeric($posted['sheet'] ?? null) && $posted['sheet'] !== ($posted['sheet_was'] ?? null)) {
            $choices['sheet'] = max(0, (int) $posted['sheet']);
            // Another sheet has columns of its own
            $choices['columns'] = null;
        }

        if (isset($posted['day_first'])) {
            $choices['dayFirst'] = match ($posted['day_first']) {
                '1' => true,
                '0' => false,
                default => null,
            };
        }

        if (isset($posted['separator'])) {
            $choices['separator'] = RankingReading::separator($posted['separator']);
        }

        if (isset($posted['surname_first'])) {
            $choices['surnameFirst'] = $posted['surname_first'] === '1';
        }

        if (is_string($posted['replaces'] ?? null)) {
            $choices['replaces'] = $posted['replaces'];
        }

        $this->stash->saveChoices($token, $scope, $choices);
    }

    /**
     * A workbook may start with a cover sheet or last year's notes: the first one with all the needed columns, else the first.
     *
     * @throws StashedParticipantImportNotFound
     */
    private function sheetWithPoints(string $token, string $scope, int $sheets): int
    {
        for ($sheet = 0; $sheets > 1 && $sheet < $sheets; $sheet++) {
            try {
                if (RankingImportReader::missing(RankingImportReader::columns($this->stash->sheet($token, $scope, $sheet, new ParticipantFileOptions())->headers)) === []) {
                    return $sheet;
                }
            } catch (ParticipantFileUnreadable) {
                // An empty sheet
            }
        }

        return 0;
    }

    /**
     * @return null|array<string, int>
     */
    private static function columns(mixed $chosen): null|array
    {
        if (!is_array($chosen)) {
            return null;
        }

        $columns = [];

        foreach (RankingImportField::cases() as $field) {
            $column = $chosen[$field->value] ?? null;

            if (is_numeric($column) && (int) $column >= 0) {
                $columns[$field->value] = (int) $column;
            }
        }

        return $columns;
    }
}
