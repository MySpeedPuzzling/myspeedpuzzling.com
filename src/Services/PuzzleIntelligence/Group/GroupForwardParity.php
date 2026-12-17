<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence\Group;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetLineUpEstimateInputs;
use SpeedPuzzling\Web\Repository\GroupPredictionFitRepository;
use SpeedPuzzling\Web\Value\GroupModelParameters;
use SpeedPuzzling\Web\Value\LineUp;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;

/**
 * Read-only checks of the pair/team forward path (`myspeedpuzzling:check-group-forward-parity`,
 * docs/features/puzzle-intelligence/README.md "Pair and team predictions: the forward path"):
 *
 * - parity(): "forward(now) for a result added now == the row the next daily run stores". For line-ups with a result in
 *   the last days and probe puzzles of each kind (own earlier time: the puzzles they solved; repeat: a puzzle a member
 *   solved alone; first try: a puzzle of another pair/team none of them has a time of), the same prediction twice with
 *   the stored fit - once with what the replay would feed a result appended now (GroupResultSetLoader's PaceTimeline and
 *   GroupDifficultyTimeline at now, the end state of the replay's own synergy loop, the set's own earlier times), once
 *   through the forward statement and the stored state (GroupForwardInputs). Both through predictRow(), so every
 *   difference is an input - each is attributed.
 * - population(): the most active pairs and the unsolved puzzles of their members' collections and wishlists - how many
 *   estimates come out rough, without a difficulty, missing; and the statement's time for 1 / 50 / 200 puzzles.
 */
readonly final class GroupForwardParity
{
    private const float DAY = 86400.0;
    private const float TOLERANCE = 1e-6;

    public function __construct(
        private GroupResultSetLoader $loader,
        private GroupPredictionFitRepository $fitRepository,
        private GroupForwardInputs $forwardInputs,
        private Connection $connection,
        private GroupPredictionModel $model = new GroupPredictionModel(),
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function parity(DateTimeImmutable $now, int $days, int $maxLineUps): array
    {
        $fit = $this->fitRepository->find(GroupPredictionModel::MODEL_VERSION) ?? throw new \RuntimeException('No fit of the shown version - run myspeedpuzzling:fit-group-prediction-model first');
        $parameters = $fit->parameters();
        [$set, $timeline, $difficulty] = $this->loader->loadWithLookups($now);

        if ($timeline === null || $difficulty === null) {
            throw new \RuntimeException('No pace history');
        }

        $state = $this->model->forwardState($set, $parameters);
        $at = (float) $now->getTimestamp();
        $count = $set->count();
        $from = $at - $days * self::DAY;

        // What the replay knows of every puzzle and every pair's/team's own earlier times
        $pieces = [];
        $imageLog = [];
        $secret = [];
        $ownEarlier = [];
        $recentTeams = [];
        $ownProbes = [];
        $firstVsKnowers = ['first, nobody knew' => 0, 'first, somebody knew' => 0, 'repeat, nobody knew' => 0, 'repeat, somebody knew' => 0];

        for ($i = 0; $i < $count; $i++) {
            $puzzle = $set->puzzle[$i];
            $pieces[$puzzle] = $set->pieces[$i];
            $imageLog[$puzzle] = $set->imageLog[$i];
            $secret[$puzzle] = $set->notPredictable[$i] === GroupResultSet::NOT_PREDICTABLE_SECRET;

            if ($set->isPredictable($i)) {
                $ownEarlier[$set->team[$i] . '|' . $puzzle] = log($set->seconds[$i]);
                $firstVsKnowers[($set->first[$i] ? 'first' : 'repeat') . ', ' . ($set->knowers[$i] > 0 ? 'somebody' : 'nobody') . ' knew']++;

                if ($set->solved[$i] >= $from) {
                    $recentTeams[$set->team[$i]] = true;
                    $ownProbes[$set->team[$i]][$puzzle] = true;
                }
            }
        }

        $teamIds = [];
        mt_srand(20261211);
        $recentTeams = array_keys($recentTeams);
        shuffle($recentTeams);

        foreach (array_slice($recentTeams, 0, $maxLineUps) as $team) {
            $teamIds[$team] = $set->teamIds[$team];
        }

        $people = $this->people(array_values($teamIds));
        $playerNumbers = array_flip($set->playerIds);
        $puzzleNumbers = array_flip($set->puzzleIds);

        // Probe puzzles per line-up: its own (own earlier time), its members' solo ones it never solved together (repeat),
        // other pairs'/teams' recent ones none of them has a time of (first try) - decided by an independent statement
        $candidates = [];
        $recentPuzzles = [];

        for ($i = 0; $i < $count; $i++) {
            if ($set->solved[$i] >= $from && $set->isPredictable($i)) {
                $recentPuzzles[$set->puzzle[$i]] = true;
            }
        }

        $recentPuzzles = array_keys($recentPuzzles);
        $soloPuzzles = $this->soloPuzzlesOfMembers(array_values(array_unique(array_merge(...array_values(array_map(static fn (array $p): array => $p[0], $people))))), $set->puzzleIds);

        foreach ($teamIds as $team => $teamId) {
            if (!isset($people[$teamId])) {
                continue;
            }

            $list = array_keys($ownProbes[$team] ?? []);

            foreach ($people[$teamId][0] as $playerId) {
                foreach (array_slice($soloPuzzles[$playerId] ?? [], 0, 2) as $puzzleId) {
                    $number = $puzzleNumbers[$puzzleId] ?? null;

                    if ($number !== null && !isset($ownProbes[$team][$number])) {
                        $list[] = $number;
                    }
                }
            }

            for ($tries = 0; $tries < 3 && $recentPuzzles !== []; $tries++) {
                $list[] = $recentPuzzles[mt_rand(0, count($recentPuzzles) - 1)];
            }

            $candidates[$team] = array_values(array_unique($list));
        }

        $knows = $this->knows($people, $candidates, $teamIds, $set->puzzleIds);
        $rows = [];
        $missing = ['forward only' => 0, 'replay only' => 0];
        $withPuzzleOffset = 0;

        foreach ($candidates as $team => $puzzles) {
            $teamId = $teamIds[$team];
            [$players, $guests] = $people[$teamId];
            $lineUp = LineUp::create($teamId, $players, $guests, null, []);
            $puzzleIdList = array_map(static fn (int $puzzle): string => $set->puzzleIds[$puzzle], $puzzles);
            $built = $this->forwardInputs->build($lineUp->playerIds[0], [$lineUp], $puzzleIdList, $now, $skipped);
            $forward = [];

            foreach ($built[1] ?? [] as $row) {
                $forward[$row['puzzleId']] = $row['inputs'];
            }

            foreach ($puzzles as $puzzle) {
                $puzzleId = $set->puzzleIds[$puzzle];
                $members = [...$lineUp->playerIds, ...array_fill(0, $guests, null)];
                [$rate, $rateWithoutDrift, $known] = GroupResultSetLoader::rates($timeline, $members, $pieces[$puzzle], $at, $at);
                $replay = null;

                if (!$secret[$puzzle] && $known > 0) {
                    $knowers = $knows[$teamId][$puzzleId] ?? 0;
                    [$k, $sumLog, $score] = $difficulty->at($puzzleId, $at, $at);
                    $teamState = $state->teams[$team] ?? [0.0, 0.0, $at, 0];
                    $puzzleState = $state->puzzles[$puzzle] ?? [0.0, 0.0, $at];
                    $memberStates = [];

                    foreach ($lineUp->playerIds as $playerId) {
                        $number = $playerNumbers[$playerId] ?? null;
                        $memberStates[] = $number !== null ? $state->members[$number] ?? [0, 0.0, 0, 0.0] : [0, 0.0, 0, 0.0];
                    }

                    $replay = new GroupRowInputs(
                        at: $at,
                        members: count($members),
                        unknown: count($members) - $known,
                        rate: $rate,
                        rateWithoutDrift: $rateWithoutDrift,
                        first: $knowers === 0,
                        knowers: $knowers,
                        competition: false,
                        k: $k,
                        sumLog: $sumLog,
                        score: $score,
                        imageLog: $imageLog[$puzzle],
                        experience: $teamState[3],
                        teamWeights: $teamState[0],
                        teamSum: $teamState[1],
                        teamLast: $teamState[2],
                        memberStates: $memberStates,
                        ownEarlier: $knowers > 0 ? $ownEarlier[$team . '|' . $puzzle] ?? null : null,
                        puzzleWeight: $puzzleState[0],
                        puzzleSum: $puzzleState[1],
                        puzzleLast: $puzzleState[2],
                    );
                }

                $forwardInputs = $forward[$puzzleId] ?? null;

                if ($replay === null || $forwardInputs === null) {
                    if ($replay !== null) {
                        $missing['replay only']++;
                        $why = $built === null ? 'no answer' : ($skipped['0|' . $puzzleId] ?? 'no row');
                        $missing['replay only: ' . $why] = ($missing['replay only: ' . $why] ?? 0) + 1;
                    } elseif ($forwardInputs !== null) {
                        $missing['forward only']++;
                    }

                    continue;
                }

                $r = GroupPredictionModel::predictRow($parameters, $replay);
                $f = GroupPredictionModel::predictRow($parameters, $forwardInputs);
                $kind = $r->kind . ($f->kind !== $r->kind ? ' (forward ' . $f->kind . ')' : '');
                $withPuzzleOffset += $r->puzzleOffset !== null && $r->puzzleOffset !== 0.0 ? 1 : 0;

                $windowDifference = 0.0;

                if ($r->window !== null && $f->window !== null) {
                    foreach ([0, 1, 2, 3] as $edge) {
                        $windowDifference = max($windowDifference, abs($r->window[$edge] - $f->window[$edge]));
                    }
                } elseif ($r->window !== $f->window) {
                    $windowDifference = INF;
                }

                $rows[] = [
                    'kind' => $kind,
                    'size' => GroupPredictionModel::sizeLabel($replay->members),
                    'centre' => abs($r->centre - $f->centre),
                    'window' => $windowDifference,
                    'rough' => $r->rough !== $f->rough,
                    'inputs' => self::differences($replay, $forwardInputs, $parameters),
                ];
            }
        }

        return [
            'fit' => $fit->fittedAt->format('Y-m-d H:i:s'),
            'off' => implode(',', $parameters->off),
            'line-ups' => count($candidates),
            'probes' => count($rows),
            'missing on one side' => $missing,
            'probes with an H3 puzzle offset' => $withPuzzleOffset,
            'first flag vs members who knew the puzzle (predictable results)' => $firstVsKnowers,
            'by kind and size' => self::summarise($rows, static fn (array $row): string => $row['kind'] . ' · size ' . $row['size']),
            'by kind' => self::summarise($rows, static fn (array $row): string => $row['kind']),
            'all' => self::summarise($rows, static fn (array $row): string => 'all'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function population(DateTimeImmutable $now, int $lineUps, int $puzzlesPerLineUp): array
    {
        /** @var list<array{team_id: string, players: string}> $teams */
        $teams = $this->connection->fetchAllAssociative("
            SELECT pst.puzzling_team_id AS team_id, (SELECT json_agg(m.player_id ORDER BY m.member_key) FROM puzzling_team_member m WHERE m.team_id = pst.puzzling_team_id) AS players
            FROM puzzle_solving_time pst
            JOIN puzzling_team t ON t.id = pst.puzzling_team_id
            WHERE pst.puzzling_type = 'duo' AND t.size = 2
                AND NOT EXISTS (SELECT 1 FROM puzzling_team_member g WHERE g.team_id = t.id AND g.player_id IS NULL)
                AND COALESCE(pst.finished_at, pst.tracked_at) >= CAST(:from AS timestamp)
            GROUP BY pst.puzzling_team_id
            ORDER BY count(*) DESC
            LIMIT :limit
        ", ['from' => $now->modify('-365 days')->format('Y-m-d H:i:s'), 'limit' => $lineUps]);

        $owned = OwnedCollectionItem::condition('ci');
        $counts = ['estimates asked' => 0, 'shown' => 0, 'rough' => 0, 'no difficulty (source none)' => 0, 'picture only' => 0];
        $kinds = [];
        $timings = [1 => [], 50 => [], 200 => []];

        foreach ($teams as $team) {
            /** @var list<string> $players */
            $players = json_decode($team['players'], true, flags: JSON_THROW_ON_ERROR);
            $lineUp = LineUp::create($team['team_id'], $players, 0, null, []);
            /** @var list<array{puzzle_id: string, secret: bool}> $unsolved */
            $unsolved = $this->connection->fetchAllAssociative("
                SELECT DISTINCT ON (x.puzzle_id) x.puzzle_id, (p.hide_until > CAST(:now AS timestamp) OR p.hide_image_until > CAST(:now AS timestamp)) IS TRUE AS secret
                FROM (
                    SELECT ci.puzzle_id FROM collection_item ci WHERE ci.player_id IN (:players) AND {$owned}
                    UNION ALL
                    SELECT w.puzzle_id FROM wish_list_item w WHERE w.player_id IN (:players)
                ) x
                JOIN puzzle p ON p.id = x.puzzle_id
                WHERE NOT EXISTS (SELECT 1 FROM puzzle_solving_time s WHERE s.puzzle_id = x.puzzle_id AND s.player_id IN (:players))
                    AND NOT EXISTS (SELECT 1 FROM puzzle_solving_time s JOIN puzzling_team_member m ON m.team_id = s.puzzling_team_id WHERE s.puzzle_id = x.puzzle_id AND m.player_id IN (:players))
                ORDER BY x.puzzle_id
            ", ['players' => $players, 'now' => $now->format('Y-m-d H:i:s')], ['players' => ArrayParameterType::STRING]);

            if ($unsolved === []) {
                continue;
            }

            shuffle($unsolved);
            $sample = array_slice($unsolved, 0, $puzzlesPerLineUp);
            $puzzleIds = array_column($sample, 'puzzle_id');
            $built = $this->forwardInputs->build($lineUp->playerIds[0], [$lineUp], $puzzleIds, $now, $skipped);
            $shown = [];

            if ($built !== null) {
                foreach ($built[1] as $row) {
                    $prediction = GroupPredictionModel::predictRow($built[0], $row['inputs']);

                    if ($prediction->window === null) {
                        $skipped['0|' . $row['puzzleId']] = 'no window';

                        continue;
                    }

                    $shown[$row['puzzleId']] = true;
                    $counts['shown']++;
                    $counts['rough'] += $prediction->rough !== false ? 1 : 0;
                    $counts['no difficulty (source none)'] += $prediction->source === 'none' ? 1 : 0;
                    $counts['picture only'] += $prediction->source === 'image' ? 1 : 0;
                    $kinds[$prediction->kind] = ($kinds[$prediction->kind] ?? 0) + 1;
                }
            }

            foreach ($sample as $puzzle) {
                $counts['estimates asked']++;

                if (!isset($shown[$puzzle['puzzle_id']])) {
                    $why = 'missing: ' . ($built === null ? 'no answer' : ($skipped['0|' . $puzzle['puzzle_id']] ?? 'no row'));
                    $counts[$why] = ($counts[$why] ?? 0) + 1;
                }
            }

            // The statement's own time (EXPLAIN ANALYZE, warm) for 1 / 50 / 200 puzzles - padded with any puzzles
            /** @var list<string> $padding */
            $padding = count($puzzleIds) >= 200 ? [] : $this->connection->fetchFirstColumn('SELECT CAST(id AS text) FROM puzzle ORDER BY id LIMIT 200');

            foreach (array_keys($timings) as $size) {
                $ids = array_slice(array_values(array_unique([...$puzzleIds, ...$padding])), 0, $size);
                $timings[$size][] = $this->explainMilliseconds($lineUp->playerIds[0], [$lineUp], $ids, $now);
            }
        }

        // The chooser's call: one viewer's 8 most recent line-ups (any size) × 1 puzzle, for the players with the most
        // pair/team results of the last year
        $chooser = [];
        /** @var list<string> $viewers */
        $viewers = $this->connection->fetchFirstColumn("
            SELECT CAST(m.player_id AS text)
            FROM puzzle_solving_time pst
            JOIN puzzling_team_member m ON m.team_id = pst.puzzling_team_id
            WHERE m.player_id IS NOT NULL AND COALESCE(pst.finished_at, pst.tracked_at) >= CAST(:from AS timestamp)
            GROUP BY m.player_id
            ORDER BY count(*) DESC
            LIMIT :limit
        ", ['from' => $now->modify('-365 days')->format('Y-m-d H:i:s'), 'limit' => $lineUps]);
        /** @var string $anyPuzzle */
        $anyPuzzle = $this->connection->fetchOne('SELECT CAST(id AS text) FROM puzzle ORDER BY id LIMIT 1');

        foreach ($viewers as $viewer) {
            /** @var list<array{team_id: string, players: string, guests: int|string}> $recent */
            $recent = $this->connection->fetchAllAssociative('
                SELECT CAST(t.team_id AS text) AS team_id,
                    (SELECT json_agg(x.player_id) FROM puzzling_team_member x WHERE x.team_id = t.team_id AND x.player_id IS NOT NULL) AS players,
                    (SELECT count(*) FROM puzzling_team_member x WHERE x.team_id = t.team_id AND x.player_id IS NULL) AS guests
                FROM (
                    SELECT pst.puzzling_team_id AS team_id, max(COALESCE(pst.finished_at, pst.tracked_at)) AS last
                    FROM puzzle_solving_time pst
                    JOIN puzzling_team_member m ON m.team_id = pst.puzzling_team_id AND m.player_id = CAST(:viewer AS uuid)
                    GROUP BY pst.puzzling_team_id
                ) t
                ORDER BY t.last DESC
                LIMIT 8
            ', ['viewer' => $viewer]);
            $chooserLineUps = [];

            foreach ($recent as $team) {
                /** @var list<string> $players */
                $players = json_decode($team['players'], true, flags: JSON_THROW_ON_ERROR);
                $chooserLineUps[] = LineUp::create($team['team_id'], $players, (int) $team['guests'], null, []);
            }

            if (count($chooserLineUps) === 8) {
                $chooser[] = $this->explainMilliseconds($viewer, $chooserLineUps, [$anyPuzzle], $now);
            }
        }

        sort($chooser);
        $timings['8 line-ups × 1 puzzle'] = $chooser;

        $timingSummary = [];

        foreach ($timings as $size => $values) {
            sort($values);
            $timingSummary[is_int($size) ? $size . ' puzzles' : $size] = $values === [] ? '-' : sprintf('median %.1f ms, max %.1f ms (n %d)', GroupPredictionModel::median($values), max($values), count($values));
        }

        return [
            'line-ups' => count($teams),
            'counts' => $counts,
            'shares' => $counts['estimates asked'] > 0 ? [
                'rough of shown' => $counts['shown'] > 0 ? round(100 * $counts['rough'] / $counts['shown'], 1) . ' %' : '-',
                'no difficulty of shown' => $counts['shown'] > 0 ? round(100 * $counts['no difficulty (source none)'] / $counts['shown'], 1) . ' %' : '-',
                'missing of asked' => round(100 * ($counts['estimates asked'] - $counts['shown']) / $counts['estimates asked'], 1) . ' %',
            ] : [],
            'kinds' => $kinds,
            'statement (EXPLAIN ANALYZE execution)' => $timingSummary,
        ];
    }

    /**
     * @param list<LineUp> $lineUps
     * @param list<string> $puzzleIds
     */
    private function explainMilliseconds(string $viewerId, array $lineUps, array $puzzleIds, DateTimeImmutable $now): float
    {
        $parameters = GetLineUpEstimateInputs::parameters($viewerId, $lineUps, $puzzleIds, $now, GroupPredictionModel::MODEL_VERSION);
        // Warm it once, then measure
        $this->connection->fetchAllAssociative(GetLineUpEstimateInputs::statement(), $parameters);
        /** @var string $plan */
        $plan = $this->connection->fetchOne('EXPLAIN (ANALYZE, FORMAT JSON) ' . GetLineUpEstimateInputs::statement(), $parameters);
        /** @var list<array{'Execution Time': float, 'Planning Time': float}> $decoded */
        $decoded = json_decode($plan, true, flags: JSON_THROW_ON_ERROR);

        return round($decoded[0]['Execution Time'] + $decoded[0]['Planning Time'], 2);
    }

    /**
     * Registered players and guests of each pair/team
     *
     * @param list<string> $teamIds
     * @return array<string, array{0: list<string>, 1: int}>
     */
    private function people(array $teamIds): array
    {
        $people = [];

        foreach (array_chunk($teamIds, 1000) as $chunk) {
            /** @var list<array{team_id: string, player_id: null|string}> $rows */
            $rows = $this->connection->fetchAllAssociative('SELECT m.team_id, m.player_id FROM puzzling_team_member m WHERE m.team_id IN (:teams) ORDER BY m.team_id, m.member_key', ['teams' => $chunk], ['teams' => ArrayParameterType::STRING]);

            foreach ($rows as $row) {
                $people[$row['team_id']] ??= [[], 0];

                if ($row['player_id'] === null) {
                    $people[$row['team_id']][1]++;
                } else {
                    $people[$row['team_id']][0][] = $row['player_id'];
                }
            }
        }

        return $people;
    }

    /**
     * Up to a few puzzles with a pair/team result each player solved alone
     *
     * @param list<string> $playerIds
     * @param list<string> $groupPuzzleIds
     * @return array<string, list<string>>
     */
    private function soloPuzzlesOfMembers(array $playerIds, array $groupPuzzleIds): array
    {
        $groupPuzzles = array_flip($groupPuzzleIds);
        $found = [];

        foreach (array_chunk($playerIds, 500) as $chunk) {
            /** @var list<array{player_id: string, puzzle_id: string}> $rows */
            $rows = $this->connection->fetchAllAssociative("
                SELECT DISTINCT pst.player_id, pst.puzzle_id
                FROM puzzle_solving_time pst
                WHERE pst.puzzling_type = 'solo' AND pst.player_id IN (:players)
                ORDER BY pst.player_id, pst.puzzle_id
            ", ['players' => $chunk], ['players' => ArrayParameterType::STRING]);

            foreach ($rows as $row) {
                if (isset($groupPuzzles[$row['puzzle_id']]) && count($found[$row['player_id']] ?? []) < 6) {
                    $found[$row['player_id']][] = $row['puzzle_id'];
                }
            }
        }

        foreach ($found as $playerId => $puzzles) {
            shuffle($puzzles);
            $found[$playerId] = $puzzles;
        }

        return $found;
    }

    /**
     * How many registered members of each line-up have any time of each probe puzzle - an independent statement (solo
     * times by the tracker, pair/team times by membership)
     *
     * @param array<string, array{0: list<string>, 1: int}> $people
     * @param array<int, list<int>> $candidates
     * @param array<int, string> $teamIds
     * @param list<string> $puzzleIds
     * @return array<string, array<string, int>>
     */
    private function knows(array $people, array $candidates, array $teamIds, array $puzzleIds): array
    {
        $pairs = [];

        foreach ($candidates as $team => $puzzles) {
            foreach ($people[$teamIds[$team]][0] ?? [] as $playerId) {
                foreach ($puzzles as $puzzle) {
                    $pairs[] = [$playerId, $puzzleIds[$puzzle], $teamIds[$team]];
                }
            }
        }

        $knows = [];

        foreach (array_chunk($pairs, 2000) as $chunk) {
            /** @var list<array{player_id: string, puzzle_id: string, team: string, known: bool}> $rows */
            $rows = $this->connection->fetchAllAssociative("
                SELECT x.player_id, x.puzzle_id, x.team,
                    EXISTS (SELECT 1 FROM puzzle_solving_time s WHERE s.player_id = CAST(x.player_id AS uuid) AND s.puzzle_id = CAST(x.puzzle_id AS uuid) AND s.puzzling_type = 'solo')
                    OR EXISTS (SELECT 1 FROM puzzling_team_member m JOIN puzzle_solving_time s ON s.puzzling_team_id = m.team_id WHERE m.player_id = CAST(x.player_id AS uuid) AND s.puzzle_id = CAST(x.puzzle_id AS uuid) AND s.puzzling_type IN ('duo', 'team')) AS known
                FROM json_to_recordset(CAST(:pairs AS json)) AS x(player_id text, puzzle_id text, team text)
            ", ['pairs' => json_encode(array_map(static fn (array $pair): array => ['player_id' => $pair[0], 'puzzle_id' => $pair[1], 'team' => $pair[2]], $chunk), JSON_THROW_ON_ERROR)]);

            foreach ($rows as $row) {
                $knows[$row['team']][$row['puzzle_id']] = ($knows[$row['team']][$row['puzzle_id']] ?? 0) + ($row['known'] ? 1 : 0);
            }
        }

        return $knows;
    }

    /**
     * @return array<string, true>
     */
    private static function differences(GroupRowInputs $replay, GroupRowInputs $forward, GroupModelParameters $parameters): array
    {
        $differences = [];
        $checks = [
            'members / unknown' => $replay->members !== $forward->members || $replay->unknown !== $forward->unknown,
            'rate (pace, drift)' => abs($replay->rate - $forward->rate) > self::TOLERANCE * $replay->rate || abs($replay->rateWithoutDrift - $forward->rateWithoutDrift) > self::TOLERANCE * $replay->rateWithoutDrift,
            'first / knowers' => $replay->first !== $forward->first || $replay->knowers !== $forward->knowers,
            'difficulty indices' => $replay->k !== $forward->k || abs($replay->sumLog - $forward->sumLog) > self::TOLERANCE || $replay->score !== $forward->score && ($replay->score === null || $forward->score === null || abs($replay->score - $forward->score) > self::TOLERANCE),
            'picture estimate' => $replay->imageLog !== $forward->imageLog && ($replay->imageLog === null || $forward->imageLog === null || abs($replay->imageLog - $forward->imageLog) > self::TOLERANCE),
            'experience' => $replay->experience !== $forward->experience,
            'synergy sums' => abs($replay->teamWeights - $forward->teamWeights) > self::TOLERANCE || abs($replay->teamSum - $forward->teamSum) > self::TOLERANCE || ($replay->experience > 0 && abs($replay->teamLast - $forward->teamLast) > 0.5),
            'member sums' => self::memberStatesDiffer($replay->memberStates, $forward->memberStates),
            'own earlier time' => $replay->ownEarlier !== $forward->ownEarlier && ($replay->ownEarlier === null || $forward->ownEarlier === null || abs($replay->ownEarlier - $forward->ownEarlier) > self::TOLERANCE),
            'puzzle sums (H3)' => $parameters->isOn(GroupModelParameters::PART_PUZZLE) && (abs($replay->puzzleWeight - $forward->puzzleWeight) > self::TOLERANCE || abs($replay->puzzleSum - $forward->puzzleSum) > self::TOLERANCE),
        ];

        foreach ($checks as $name => $differs) {
            if ($differs) {
                $differences[$name] = true;
            }
        }

        return $differences;
    }

    /**
     * @param list<array{0: int, 1: float, 2: int, 3: float}> $a
     * @param list<array{0: int, 1: float, 2: int, 3: float}> $b
     */
    private static function memberStatesDiffer(array $a, array $b): bool
    {
        if (count($a) !== count($b)) {
            return true;
        }

        foreach ($a as $index => $state) {
            $other = $b[$index];

            if ($state[0] !== $other[0] || $state[2] !== $other[2] || abs($state[1] - $other[1]) > self::TOLERANCE || abs($state[3] - $other[3]) > self::TOLERANCE) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{kind: string, size: string, centre: float, window: float, rough: bool, inputs: array<string, true>}> $rows
     * @param callable(array{kind: string, size: string, centre: float, window: float, rough: bool, inputs: array<string, true>}): string $key
     * @return array<string, array<string, int|string>>
     */
    private static function summarise(array $rows, callable $key): array
    {
        $groups = [];

        foreach ($rows as $row) {
            $groups[$key($row)][] = $row;
        }

        ksort($groups);
        $summary = [];

        foreach ($groups as $name => $group) {
            $centres = array_column($group, 'centre');
            $windows = array_column($group, 'window');
            $causes = [];

            foreach ($group as $row) {
                if ($row['centre'] > self::TOLERANCE || $row['window'] > self::TOLERANCE) {
                    foreach (array_keys($row['inputs']) as $input) {
                        $causes[$input] = ($causes[$input] ?? 0) + 1;
                    }

                    if ($row['inputs'] === []) {
                        $causes['(no input differs)'] = ($causes['(no input differs)'] ?? 0) + 1;
                    }
                }
            }

            arsort($causes);
            $summary[(string) $name] = [
                'n' => count($group),
                'centre median / p95 / max' => sprintf('%.2e / %.2e / %.2e', self::percentile($centres, 0.5), self::percentile($centres, 0.95), max($centres)),
                'window median / p95 / max' => sprintf('%.2e / %.2e / %.2e', self::percentile($windows, 0.5), self::percentile($windows, 0.95), max($windows)),
                'above 1e-6' => count(array_filter($group, static fn (array $row): bool => $row['centre'] > self::TOLERANCE || $row['window'] > self::TOLERANCE)),
                'rough differs' => count(array_filter($group, static fn (array $row): bool => $row['rough'])),
                'causes' => implode(', ', array_map(static fn (string $cause, int $n): string => $cause . ' ' . $n, array_keys($causes), $causes)),
            ];
        }

        return $summary;
    }

    /**
     * @param list<float> $values
     */
    private static function percentile(array $values, float $quantile): float
    {
        sort($values);
        $position = $quantile * (count($values) - 1);
        $low = (int) floor($position);
        $high = min($low + 1, count($values) - 1);

        return $values[$low] + ($values[$high] - $values[$low]) * ($position - $low);
    }
}
