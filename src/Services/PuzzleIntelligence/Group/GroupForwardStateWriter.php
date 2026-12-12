<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence\Group;

use Doctrine\DBAL\Connection;

/**
 * Stores the forward path's state of one fit (GroupForwardState - group_prediction_team_state, _member_state,
 * _puzzle_state, docs/features/puzzle-intelligence/README.md "Pair and team predictions: the forward path"). A genuine
 * bulk operation (CLAUDE.md "The write model works with PHP objects" - the exception): every pair/team and member with
 * a predictable result (10.9k + 3.7k rows on a dev copy, + 10.7k puzzles with H3 on) moves every day, because the
 * residuals are relative to the day's refit - so the version's rows are replaced whole, multi-row inserts of BATCH
 * rows, never loaded as entities. Runs in the daily job's transaction (the Messenger handler's) together with the fit
 * row, so a reader sees yesterday's fit with yesterday's state until it commits, then both new ones - never a mix.
 * DELETE, not TRUNCATE: TRUNCATE would lock the request-time readers out until the job commits.
 */
readonly final class GroupForwardStateWriter
{
    public const int BATCH = 1000;

    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @return array{teams: int, members: int, puzzles: int}
     */
    public function write(GroupResultSet $set, GroupForwardState $state, int $modelVersion): array
    {
        foreach (['group_prediction_team_state', 'group_prediction_member_state', 'group_prediction_puzzle_state'] as $table) {
            $this->connection->executeStatement("DELETE FROM {$table} WHERE model_version = ?", [$modelVersion]);
        }

        $teams = [];

        foreach ($state->teams as $team => [$weights, $sum, $last, $results]) {
            $teams[] = [$modelVersion, $set->teamIds[$team], $results, self::exact($weights), self::exact($sum), self::moment($last)];
        }

        $members = [];

        foreach ($state->members as $player => [$results, $sum, $knownResults, $knownSum]) {
            $members[] = [$modelVersion, $set->playerIds[$player], $results, self::exact($sum), $knownResults, self::exact($knownSum)];
        }

        $puzzles = [];

        foreach ($state->puzzles as $puzzle => [$weight, $sum, $last]) {
            $puzzles[] = [$modelVersion, $set->puzzleIds[$puzzle], self::exact($weight), self::exact($sum), self::moment($last)];
        }

        $this->insert('group_prediction_team_state', ['model_version', 'team_id', 'results', 'weight_sum', 'residual_sum', 'last_solved_at'], $teams);
        $this->insert('group_prediction_member_state', ['model_version', 'player_id', 'results', 'residual_sum', 'known_results', 'known_residual_sum'], $members);
        $this->insert('group_prediction_puzzle_state', ['model_version', 'puzzle_id', 'weight_sum', 'residual_sum', 'last_solved_at'], $puzzles);

        return ['teams' => count($teams), 'members' => count($members), 'puzzles' => count($puzzles)];
    }

    /**
     * Every bit of the double (a bound PHP float would be cut to `precision` digits): the forward path reads back exactly
     * what the replay holds
     */
    private static function exact(float $value): string
    {
        return sprintf('%.17g', $value);
    }

    /**
     * Epoch seconds of a solve (whole seconds - timestamp(0) columns) as the timestamp it came from
     */
    private static function moment(float $epoch): string
    {
        return gmdate('Y-m-d H:i:s', (int) round($epoch));
    }

    /**
     * @param list<string> $columns
     * @param list<list<int|string>> $rows
     */
    private function insert(string $table, array $columns, array $rows): void
    {
        $tuple = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';

        foreach (array_chunk($rows, self::BATCH) as $chunk) {
            $this->connection->executeStatement(
                sprintf('INSERT INTO %s (%s) VALUES %s', $table, implode(', ', $columns), implode(', ', array_fill(0, count($chunk), $tuple))),
                array_merge(...$chunk),
            );
        }
    }
}
