<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\PuzzleResultNotFound;
use SpeedPuzzling\Web\Query\GetPuzzleResultDetail;
use SpeedPuzzling\Web\Query\GetReactableResult;
use SpeedPuzzling\Web\Query\GetResultReactions;
use SpeedPuzzling\Web\Results\PuzzleResultAttempt;
use SpeedPuzzling\Web\Tests\ResultQueriesParityScenario;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingViewer;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The gate of applause and comments (GetReactableResult, docs/features/home-feed/phase-3-reactions-share.md "Reactions:
 * the rules", phase-4-comments.md "Who may comment") must open exactly the results the result detail opens
 * (GetPuzzleResultDetail::byTimeId()) - for every time of the test database and every kind of viewer (guest, a
 * blocker, a private player, an allow-listed viewer, an admin): a gate wider than the detail would let a viewer comment
 * on a result they cannot open, a narrower one would hide the thread of a result they can. Where both open it, the gate's
 * fields agree with the attempt the detail shows.
 */
final class GetReactableResultAgreementTest extends KernelTestCase
{
    public function testTheGateOpensExactlyWhatTheResultDetailOpens(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        ResultQueriesParityScenario::seed($container);
        $detail = $container->get(GetPuzzleResultDetail::class);
        $gate = $container->get(GetReactableResult::class);

        /** @var list<string> $timeIds */
        $timeIds = $container->get(Connection::class)->fetchFirstColumn('SELECT id::text FROM puzzle_solving_time ORDER BY id');
        $mismatches = [];
        $seen = ['open' => 0, 'closed' => 0, 'commentable' => 0, 'closed for verification' => 0, 'owned by the viewer' => 0];

        foreach (ResultQueriesParityScenario::viewers() as $viewerId) {
            if ($viewerId === null) {
                TestingViewer::signOut($container);
            } else {
                TestingViewer::signIn($container, $viewerId);
            }

            foreach ($timeIds as $timeId) {
                $context = sprintf('time %s, viewer %s', $timeId, $viewerId ?? 'anonymous');

                try {
                    $attempt = self::attemptOf($detail->byTimeId($timeId, $viewerId)->attempts, $timeId);
                } catch (PuzzleResultNotFound) {
                    $attempt = null;
                }

                $result = $gate->forViewer([$timeId], $viewerId)[$timeId] ?? null;

                if (($attempt === null) !== ($result === null)) {
                    $mismatches[] = $context . ($attempt === null ? ': the gate opens it, the detail does not' : ': the detail opens it, the gate does not');

                    continue;
                }

                if ($attempt === null || $result === null) {
                    $seen['closed']++;

                    continue;
                }

                $seen['open']++;
                self::assertSame($attempt->trackedByPlayerId, $result->trackerId, $context);
                self::assertSame($attempt->isEditableBy($viewerId), $result->isOwnedBy($viewerId) && $result->trackerId !== null, $context . ': owners');
                // Commentable: a timed or relax finish with a tracker, not needing verification (secret puzzles aside -
                // none in the scenario)
                $commentable = $attempt->suspicious === false && $attempt->isUnfinished() === false && $attempt->importedFromEvent === false;
                self::assertSame($commentable, $result->commentable, $context . ': commentable');
                self::assertSame($result->commentable, $result->reactable, $context . ': comments and applause share the rule');
                self::assertSame($attempt->suspicious && $attempt->isUnfinished() === false && $attempt->importedFromEvent === false, $result->closedForVerification, $context . ': closed for verification');

                $seen['commentable'] += $result->commentable ? 1 : 0;
                $seen['closed for verification'] += $result->closedForVerification ? 1 : 0;
                $seen['owned by the viewer'] += $result->isOwnedBy($viewerId) ? 1 : 0;
            }
        }

        self::assertSame([], $mismatches);

        foreach ($seen as $case => $count) {
            self::assertGreaterThan(0, $count, sprintf('The data must contain a result %s', $case));
        }
    }

    /**
     * The profile's lists cannot ask the gate per row: they read "may be applauded" in their counts statement
     * (GetReactableResult::sqlReactable() through GetResultReactions::countsFor() / applauseTotals()). It must say what
     * the gate says of every time of the test database - a relay leg or a time without a brand (the gate does not open
     * them at all) is not reactable either.
     */
    public function testTheCountsStatementSaysReactableExactlyWhereTheGateDoes(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        ResultQueriesParityScenario::seed($container);
        $gate = $container->get(GetReactableResult::class);
        $reactions = $container->get(GetResultReactions::class);
        $connection = $container->get(Connection::class);

        // One puzzle with results made secret (hidden until far ahead, not approved - PuzzleSecrecy): none of its results
        // may be applauded
        /** @var string $secretPuzzle */
        $secretPuzzle = $connection->fetchOne('SELECT puzzle_id FROM puzzle_solving_time WHERE player_id IS NOT NULL AND suspicious = false AND pieces_placed IS NULL AND relay_result_id IS NULL ORDER BY id LIMIT 1');
        $connection->executeStatement("UPDATE puzzle SET hide_until = '2999-01-01', approved = false WHERE id = :id", ['id' => $secretPuzzle]);

        /** @var list<string> $timeIds */
        $timeIds = $connection->fetchFirstColumn('SELECT id::text FROM puzzle_solving_time ORDER BY id');
        /** @var list<string> $secretTimes */
        $secretTimes = $connection->fetchFirstColumn('SELECT id::text FROM puzzle_solving_time WHERE puzzle_id = :id', ['id' => $secretPuzzle]);
        $counts = $reactions->countsFor($timeIds, null);
        // Whether a result may be applauded does not depend on the viewer - asked as every viewer of the scenario, the
        // first one the gate opens it to answers; one it opens to nobody must be a relay leg or a puzzle without a brand
        $expected = [];

        foreach (ResultQueriesParityScenario::viewers() as $viewerId) {
            foreach (array_chunk($timeIds, GetReactableResult::MAX_IDS) as $chunk) {
                foreach ($gate->forViewer($chunk, $viewerId) as $timeId => $result) {
                    $expected[$timeId] ??= $result->reactable;
                }
            }
        }

        /** @var list<string> $neverOpened */
        $neverOpened = $connection->fetchFirstColumn(
            'SELECT pst.id::text FROM puzzle_solving_time pst INNER JOIN puzzle p ON p.id = pst.puzzle_id WHERE pst.relay_result_id IS NOT NULL OR p.manufacturer_id IS NULL',
        );

        foreach ($neverOpened as $timeId) {
            $expected[$timeId] ??= false;
        }

        $seen = [true => 0, false => 0];

        foreach ($timeIds as $timeId) {
            self::assertArrayHasKey($timeId, $counts);

            if (array_key_exists($timeId, $expected) === false) {
                continue;
            }

            self::assertSame($expected[$timeId], $counts[$timeId]->reactable, 'time ' . $timeId);
            $seen[$expected[$timeId]]++;
        }

        self::assertSame(count($timeIds), array_sum($seen), 'Every result of the data must be compared');
        self::assertNotSame([], $secretTimes);

        foreach ($secretTimes as $timeId) {
            self::assertFalse($counts[$timeId]->reactable, 'A result of a secret puzzle may be applauded: ' . $timeId);
        }

        self::assertGreaterThan(0, $seen[true], 'The data must contain a reactable result');
        self::assertGreaterThan(0, $seen[false], 'The data must contain a result that is not reactable');

        // applauseTotals() counts applause on reactable results only: one applause on every time, every id at once
        $connection->executeStatement('DELETE FROM result_reaction');
        $connection->executeStatement(
            "INSERT INTO result_reaction (id, solving_time_id, player_id, kind, created_at)
             SELECT gen_uuid_v7(), pst.id, (SELECT id FROM player ORDER BY id LIMIT 1), 'applause', " . TestClock::SQL_NOW . ' FROM puzzle_solving_time pst',
        );
        $totals = $reactions->applauseTotals($timeIds);

        foreach ($timeIds as $timeId) {
            self::assertSame($counts[$timeId]->reactable ? 1 : null, $totals[$timeId] ?? null, 'time ' . $timeId);
        }

        self::assertGreaterThan(GetReactableResult::MAX_IDS, count($timeIds), 'The data must hold more results than the gate\'s id cap - applauseTotals() has none');
    }

    /**
     * @param list<PuzzleResultAttempt> $attempts
     */
    private static function attemptOf(array $attempts, string $timeId): null|PuzzleResultAttempt
    {
        foreach ($attempts as $attempt) {
            if (strtolower($attempt->timeId) === strtolower($timeId)) {
                return $attempt;
            }
        }

        return null;
    }
}
