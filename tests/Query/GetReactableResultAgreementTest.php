<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\PuzzleResultNotFound;
use SpeedPuzzling\Web\Query\GetPuzzleResultDetail;
use SpeedPuzzling\Web\Query\GetReactableResult;
use SpeedPuzzling\Web\Results\PuzzleResultAttempt;
use SpeedPuzzling\Web\Tests\ResultQueriesParityScenario;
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
