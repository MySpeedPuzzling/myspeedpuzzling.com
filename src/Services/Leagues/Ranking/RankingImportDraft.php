<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking;

use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Exceptions\ParticipantFileUnreadable;
use SpeedPuzzling\Web\Exceptions\StashedParticipantImportNotFound;
use SpeedPuzzling\Web\Results\League\Ranking\RankingImportPreview;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportStash;
use SpeedPuzzling\Web\Value\League\Ranking\RankingImportField;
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

        $sheet = is_int($choices['sheet'] ?? null) ? $choices['sheet'] : 0;
        $sheets = [];
        $preview = null;

        try {
            $sheets = $this->stash->sheets($token, $scope);
            $preview = $this->previewer->preview(
                $league,
                $this->stash->sheet($token, $scope, isset($sheets[$sheet]) ? $sheet : 0, new ParticipantFileOptions()),
                $stashed->fileName,
                self::columns($choices['columns'] ?? null),
                is_bool($choices['dayFirst'] ?? null) ? $choices['dayFirst'] : null,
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
            'sheet' => isset($sheets[$sheet]) ? $sheet : 0,
            'preview' => $preview,
        ];
    }

    /**
     * @param array<mixed> $posted the fields of the preview's form
     *
     * @throws StashedParticipantImportNotFound
     */
    public function choose(League $league, string $token, array $posted): void
    {
        $scope = ParticipantImportStash::leagueScope($league->id->toString());
        $choices = $this->stash->choices($token, $scope);
        $sheet = is_numeric($posted['sheet'] ?? null) ? max(0, (int) $posted['sheet']) : 0;
        $sheetChanged = $sheet !== ($choices['sheet'] ?? 0);
        $choices['sheet'] = $sheet;
        $choices['dayFirst'] = match ($posted['day_first'] ?? null) {
            '1' => true,
            '0' => false,
            default => null,
        };
        $choices['replaces'] = is_string($posted['replaces'] ?? null) ? $posted['replaces'] : null;
        // Another sheet has columns of its own
        $choices['columns'] = $sheetChanged ? null : self::columns($posted['columns'] ?? null);
        $this->stash->saveChoices($token, $scope, $choices);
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
