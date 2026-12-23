<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Query\GetRoundResultEntries;
use SpeedPuzzling\Web\Results\RoundDivision;
use SpeedPuzzling\Web\Results\RoundResultEntry;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The results desk re-ranks every live update in the browser (assets/official_results_ranking.js) - it must rank and
 * order exactly like the server (OfficialResultsRanking + GetRoundResultEntries), or the desk would show another
 * order than the next page load, the export and the public page.
 */
final class OfficialResultsRankingParityTest extends TestCase
{
    public function testTheBrowserRanksAndOrdersLikeTheServer(): void
    {
        $rounds = [
            // The fixture's Group A: a winner, a tie for second, unfinished, did not start, no result
            [
                ['seconds' => 3600], ['seconds' => 4200], ['seconds' => 4200], ['piecesPlaced' => 850], ['didNotStart' => true], null,
            ],
            // Everything tied, unfinished ties, several without a result
            [
                ['seconds' => 100], ['seconds' => 100], ['seconds' => 100], ['piecesPlaced' => 5], ['piecesPlaced' => 5], ['piecesPlaced' => 900], null, null, ['didNotStart' => true], ['didNotStart' => true],
            ],
            // Nobody has a result yet
            [null, null, null],
            [],
        ];

        // A pseudo-random round of 120 entries with many ties (deterministic)
        $seed = 7;
        $random = [];
        for ($i = 0; $i < 120; $i++) {
            $seed = ($seed * 1103515245 + 12345) % 2147483648;
            $random[] = match ($seed % 6) {
                0 => null,
                1 => ['didNotStart' => true],
                2 => ['piecesPlaced' => 400 + $seed % 5],
                default => ['seconds' => 3000 + $seed % 40],
            };
        }
        $rounds[] = $random;

        $names = ['Anna', 'anna', 'Ben', 'Čeněk', 'Zoë', 'zoe', 'ÁDÁM', 'adam', 'Øyvind', 'Ola', 'Ölf', 'émile', 'Émile', 'Puzzle Sharks', 'puzzle sharks', '#1', '', 'b', 'B', 'Ž'];

        $entrySets = [];
        foreach ($rounds as $roundIndex => $results) {
            $entries = [];
            foreach ($results as $index => $result) {
                $tableNumber = $index % 4 === 0 ? null : ($index * 7) % 13 + 1;
                $entries[] = [
                    'id' => sprintf('018d0020-0000-0000-%04d-%012d', $roundIndex, ($index * 37) % 1000),
                    'displayName' => $names[($index * 3) % count($names)],
                    'tableNumber' => $tableNumber,
                    'result' => $result,
                ];
            }
            $entrySets[] = $entries;
        }

        $expected = array_map(static fn (array $entries): array => self::ranked($entries), $entrySets);

        self::assertSame($expected, $this->runInNode($entrySets));
    }

    /**
     * A round with divisions (shared-puzzles-and-divisions.md D2): the desk ranks within each division like the server
     * (OfficialResultsRanking::rankWithin()) - entries without a division unranked in it.
     */
    public function testTheBrowserRanksWithinDivisionsLikeTheServer(): void
    {
        $divisions = [null, 'regular', 'senior', 'junior'];
        $results = [['seconds' => 100], ['seconds' => 100], ['seconds' => 90], ['piecesPlaced' => 5], ['didNotStart' => true], null];

        $entries = [];
        $seed = 11;
        for ($i = 0; $i < 60; $i++) {
            $seed = ($seed * 1103515245 + 12345) % 2147483648;
            $entries[] = [
                'id' => sprintf('018d0020-0000-0000-0099-%012d', ($i * 37) % 1000),
                'displayName' => 'Entrant ' . ($seed % 7),
                'tableNumber' => $i % 5 === 0 ? null : $i,
                'result' => $results[$seed % count($results)],
                'division' => ($division = $divisions[intdiv($seed, 7) % count($divisions)]) !== null ? ['id' => $division] : null,
            ];
        }

        self::assertSame([self::ranked($entries)], $this->runInNode([$entries]));
    }

    /**
     * A round with extra time (docs/features/online-competitions/extra-time.md): finished in time, finished in the extra
     * time, stopped at the limit, kept going - the desk orders the four groups like the server.
     */
    public function testTheBrowserRanksExtraTimeLikeTheServer(): void
    {
        $results = [
            [['seconds' => 2700], false],
            [['seconds' => 2600], false],
            [['seconds' => 3100], true],
            [['seconds' => 2900], true],
            [['piecesPlaced' => 400], false],
            [['piecesPlaced' => 350], false],
            [['piecesPlaced' => 480], true],
            [['piecesPlaced' => 400], true],
            [['didNotStart' => true], false],
            [null, false],
        ];

        $entries = [];
        $seed = 5;
        for ($i = 0; $i < 50; $i++) {
            $seed = ($seed * 1103515245 + 12345) % 2147483648;
            [$result, $inExtraTime] = $results[$seed % count($results)];
            $entries[] = [
                'id' => sprintf('018d0020-0000-0000-0098-%012d', ($i * 37) % 1000),
                'displayName' => 'Entrant ' . ($seed % 9),
                'tableNumber' => $i % 3 === 0 ? null : $i,
                'result' => $result,
                ...($inExtraTime ? ['inExtraTime' => true] : []),
            ];
        }

        self::assertSame([self::ranked($entries)], $this->runInNode([$entries]));
    }

    /**
     * The server's order: GetRoundResultEntries' own ranking of the entries.
     *
     * @param list<array{id: string, displayName: string, tableNumber: null|int, result: null|array<string, int|bool>, division?: null|array{id: string}, inExtraTime?: bool}> $entries
     * @return list<array{id: string, rank: null|int, divisionRank?: null|int}>
     */
    private static function ranked(array $entries): array
    {
        $roundEntries = array_map(static fn (array $entry): RoundResultEntry => new RoundResultEntry(
            ref: RoundEntryRef::participantRound($entry['id']),
            kind: RoundResultEntry::KIND_PERSON,
            roundId: '018d0020-0000-0000-0000-000000000101',
            name: $entry['displayName'],
            participantId: null,
            country: null,
            countries: [],
            members: [],
            playerId: null,
            playerCode: null,
            playerName: null,
            tableNumber: $entry['tableNumber'],
            result: RoundEntryResult::fromWire($entry['result'])->withExtraTime($entry['inExtraTime'] ?? false),
            rank: null,
            qualifiedAt: null,
            resultEnteredAt: null,
            resultEnteredById: null,
            resultEnteredByName: null,
            divisionsUsed: array_key_exists('division', $entry),
            division: isset($entry['division']) ? new RoundDivision($entry['division']['id'], $entry['division']['id'], null) : null,
        ), $entries);

        $method = new \ReflectionMethod(GetRoundResultEntries::class, 'ranked');
        /** @var list<RoundResultEntry> $ranked */
        $ranked = $method->invoke(null, $roundEntries);

        return array_map(static fn (RoundResultEntry $entry): array => $entry->divisionsUsed
            ? ['id' => $entry->ref->id, 'rank' => $entry->rank, 'divisionRank' => $entry->divisionRank]
            : ['id' => $entry->ref->id, 'rank' => $entry->rank], $ranked);
    }

    /**
     * @param list<list<array<string, mixed>>> $rounds
     * @return list<list<array{id: string, rank: null|int, divisionRank?: null|int}>>
     */
    private function runInNode(array $rounds): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/official-results-ranking-harness.mjs']);
        $process->setInput((string) json_encode(['rounds' => $rounds], JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var list<list<array{id: string, rank: null|int, divisionRank?: null|int}>> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $results;
    }
}
