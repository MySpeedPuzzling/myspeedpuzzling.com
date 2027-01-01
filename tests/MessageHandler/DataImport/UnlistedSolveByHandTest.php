<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\DataImport;

use SpeedPuzzling\Web\Entity\Manufacturer;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\UnlistedPuzzleNotFound;
use SpeedPuzzling\Web\Message\DeleteUnlistedSolve;
use SpeedPuzzling\Web\Message\EditUnlistedSolve;
use SpeedPuzzling\Web\Message\RemoveUnlistedPuzzle;
use SpeedPuzzling\Web\Query\GetMyDataResultContext;
use SpeedPuzzling\Web\Query\GetMyDataResults;
use SpeedPuzzling\Web\Results\MyData\MyDataResultRow;
use SpeedPuzzling\Web\Value\DataImportUndoScope;
use SpeedPuzzling\Web\Value\MyDataCriteria;
use SpeedPuzzling\Web\Value\SolvingTimeSource;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedSolve;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedSolveOutcome;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * A solve the player types on a puzzle only they see (docs/features/data-import/unlisted-puzzles.md "A solve by hand"): with a
 * time and relaxed without one, counted nowhere, and a real result once the puzzle is matched - with Undo. What the
 * questions answer case by case: ImportResultQuestionsParityTest.
 */
final class UnlistedSolveByHandTest extends KernelTestCase
{
    use UnlistedScenario;

    private const string FIRST = '0193f000-0000-7000-8000-0000000000a1';

    public function testASolveIsKeptForThePlayerAloneAndChangesNoPublicNumber(): void
    {
        self::bootKernel();
        $player = $this->seedPairingPlayer('hand-owner');
        $kept = $this->keepByHand($player, 'Zq Hand Quokka Harbour');
        $before = $this->publicCounts();
        $notifications = $this->pairingCount('SELECT COUNT(*) FROM notification');
        $feed = $this->pairingCount('SELECT COUNT(*) FROM feed_event');
        $code = $this->pairingDatabase()->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => $this->seedPairingPlayer('hand-partner')->id->toString()]);
        self::assertIsString($code);

        $timed = new UnlistedSolve(3723, '2024-03-01', ['#' . $code, ' ', 'Anna'], true, 'Zq words');
        self::assertSame(UnlistedSolveOutcome::Done, $this->typeSolve($player, $kept, $timed, self::FIRST));
        // Relaxed: no time, and no date either
        self::assertSame(UnlistedSolveOutcome::Done, $this->typeSolve($player, $kept, new UnlistedSolve()));
        // The form sent twice is one solve; an equal one from a new form is said to be there
        self::assertSame(UnlistedSolveOutcome::Done, $this->typeSolve($player, $kept, $timed, self::FIRST));
        self::assertSame(UnlistedSolveOutcome::AlreadyThere, $this->typeSolve($player, $kept, $timed));
        // Back, and another solve typed into the same form: both stay
        self::assertSame(UnlistedSolveOutcome::Done, $this->typeSolve($player, $kept, new UnlistedSolve(3600, '2024-03-02'), self::FIRST));

        $results = $this->unlistedResults($kept);
        self::assertSame(
            [[3723, '2024-03-01', 'day', 'team', true, 'Zq words'], [null, null, null, 'solo', false, null], [3600, '2024-03-02', 'day', 'solo', false, null]],
            array_map(static fn (array $result): array => [$result['seconds_to_solve'], $result['solved_on'], $result['date_precision'], $result['puzzling_type'], $result['first_attempt'], $result['comment']], $results),
        );
        self::assertSame([null, null, null], array_column($results, 'import_row_id'));
        // A code typed as a name is a name: nobody registered hangs on it
        self::assertIsString($results[0]['people']);
        self::assertSame([$code, 'Anna'], json_decode($results[0]['people'], true));
        self::assertSame($before, $this->publicCounts());
        self::assertSame([$notifications, $feed], [$this->pairingCount('SELECT COUNT(*) FROM notification'), $this->pairingCount('SELECT COUNT(*) FROM feed_event')]);
    }

    public function testMatchingMakesThemRealAndUndoBringsThemBack(): void
    {
        self::bootKernel();
        $brand = $this->seedBrand('Zqhand');
        $catalogue = $this->seedCataloguePuzzle('Zq Hand Lighthouse', 1000, $brand);
        $player = $this->seedPairingPlayer('hand-match');
        $partner = $this->seedPairingPlayer('hand-match-partner');
        $code = $this->pairingDatabase()->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => $partner->id->toString()]);
        self::assertIsString($code);
        $kept = $this->keepByHand($player, 'Zq Hand My Lighthouse');
        $notifications = $this->pairingCount('SELECT COUNT(*) FROM notification WHERE player_id = :id', ['id' => $partner->id->toString()]);

        // Two of one day with different times: the player typed both, neither is asked about the other
        $this->typeSolve($player, $kept, new UnlistedSolve(3600, '2024-03-01'));
        $this->typeSolve($player, $kept, new UnlistedSolve(3400, '2024-03-01', comment: 'Zq second round'));
        $this->typeSolve($player, $kept, new UnlistedSolve(null, '2024-04-01', ['#' . $code]));
        $this->typeSolve($player, $kept, new UnlistedSolve(3500));

        $outcome = $this->pairUnlisted($player, $kept, $catalogue);
        $results = $this->resultsOf($player, $catalogue);
        self::assertSame(
            [['2024-03-01 00:00:00', 3400, 'solo', 'Zq second round'], ['2024-03-01 00:00:00', 3600, 'solo', null], ['2024-04-01 00:00:00', null, 'duo', null]],
            array_map(static fn (array $result): array => [$result['finished_at'], $result['seconds_to_solve'], $result['puzzling_type'], $result['comment']], $results),
        );
        // "My data" knows that no file said them
        $myData = self::getContainer()->get(GetMyDataResults::class);
        $rows = $myData->page($player->id->toString(), MyDataCriteria::fromUserInput([]))->rows;
        self::assertSame([SolvingTimeSource::Form], array_values(array_unique(array_map(static fn (MyDataResultRow $row): null|SolvingTimeSource => $row->source, $rows), SORT_REGULAR)));
        self::assertFalse($myData->facts($player->id->toString())->hasImported);
        self::assertSame(SolvingTimeSource::Form, self::getContainer()->get(GetMyDataResultContext::class)->ofResult($rows[0]->timeId, $player->id->toString())['source']);

        // The partner's code is a guest's name: not their result, and they hear nothing
        self::assertIsString($results[2]['team']);
        self::assertStringNotContainsString($partner->id->toString(), $results[2]['team']);
        self::assertStringContainsString($code, $results[2]['team']);
        self::assertSame($notifications, $this->pairingCount('SELECT COUNT(*) FROM notification WHERE player_id = :id', ['id' => $partner->id->toString()]));

        // The one without a date stays, and says why; a real one is not changed or deleted from here
        $stays = $this->resultWith($kept, 3500);
        self::assertSame([false, 'needs_exact_day'], [$stays['converted'], $stays['kept_reason']]);
        self::assertSame(UnlistedSolveOutcome::Matched, $this->typeSolve($player, $kept, new UnlistedSolve(3000, '2024-05-05')));
        $real = $this->resultWith($kept, 3600);
        self::assertTrue($this->isNotFound(fn () => $this->edit($player, $kept, $real['id'], new UnlistedSolve(1, '2024-05-05'))));
        self::assertTrue($this->isNotFound(fn () => $this->delete($player, $kept, $real['id'])));

        // With a date it goes in with "Try to add the rest again"
        self::assertSame(UnlistedSolveOutcome::Done, $this->edit($player, $kept, $stays['id'], new UnlistedSolve(3500, '2024-06-01')));
        self::assertNull($this->resultWith($kept, 3500)['kept_reason']);
        $rest = $this->pairUnlisted($player, $kept, $catalogue);
        self::assertCount(4, $this->resultsOf($player, $catalogue));

        $this->undoPairing($player, (string) $rest->pairingId);
        $this->undoPairing($player, (string) $outcome->pairingId);
        self::assertSame([], $this->resultsOf($player, $catalogue));
        self::assertSame([false, false, false, false], array_column($this->unlistedResults($kept), 'converted'));
        self::assertSame(UnlistedSolveOutcome::Done, $this->delete($player, $kept, $real['id']));
        self::assertCount(3, $this->unlistedResults($kept));
    }

    public function testASimilarResultTheyHaveAlreadyIsStillAskedAbout(): void
    {
        self::bootKernel();
        $catalogue = $this->seedCataloguePuzzle('Zq Hand Similar', 1000, $this->seedBrand('Zqhandsim'));
        $player = $this->seedPairingPlayer('hand-similar');
        $this->typedResult($player, $catalogue, '2024-03-01', 3600);
        $kept = $this->keepByHand($player, 'Zq Hand My Similar');
        $this->typeSolve($player, $kept, new UnlistedSolve(3500, '2024-03-01'));
        $this->typeSolve($player, $kept, new UnlistedSolve(3600, '2024-03-01'));

        $this->pairUnlisted($player, $kept, $catalogue);
        self::assertCount(1, $this->resultsOf($player, $catalogue));
        self::assertSame('similar_result_exists', $this->resultWith($kept, 3500)['kept_reason']);
        self::assertSame([true, false], [$this->resultWith($kept, 3600)['converted'], $this->resultWith($kept, 3600)['converted_created']]);
    }

    public function testOnlyTheOwnerAndOnlyWhatAHandTyped(): void
    {
        self::bootKernel();
        $brand = $this->seedBrand('Zqhandfile');
        $player = $this->seedPairingPlayer('hand-rights');
        $other = $this->seedPairingPlayer('hand-rights-other');

        [$import, $sheet] = $this->importOf($player);
        $this->resultRow($import, $sheet, 'Zq Hand From A File', 500, 'Zqhandfile', '2024-01-02', 2000);
        $this->resultRow($import, $sheet, 'Zq Hand From A File', 500, 'Zqhandfile', '2024-01-03', 2100);
        $this->pair($import);
        $this->keepUnlisted($import, $player, 'Zq Hand From A File');
        $kept = $this->unlistedPuzzleAfter(fn () => $this->addAndWork($import, $player), $player, 'Zq Hand From A File');
        $this->typeSolve($player, $kept, new UnlistedSolve(1900, '2024-02-02'));
        $ofTheFile = $this->resultWith($kept, 2000)['id'];
        $byHand = $this->resultWith($kept, 1900)['id'];
        $elsewhere = $this->keepByHand($player, 'Zq Hand Another One');
        $solve = new UnlistedSolve(1000, '2024-07-07');

        foreach (
            [
                'somebody else adds' => fn () => $this->typeSolve($other, $kept, $solve),
                'somebody else edits' => fn () => $this->edit($other, $kept, $byHand, $solve),
                'somebody else deletes' => fn () => $this->delete($other, $kept, $byHand),
                'edit of what a file said' => fn () => $this->edit($player, $kept, $ofTheFile, $solve),
                'delete of what a file said' => fn () => $this->delete($player, $kept, $ofTheFile),
                'a solve of another puzzle' => fn () => $this->edit($player, $elsewhere, $byHand, $solve),
                'a solve that is not there' => fn () => $this->delete($player, $kept, self::FIRST),
            ] as $what => $call
        ) {
            self::assertTrue($this->isNotFound($call), $what);
        }

        self::assertSame([2000, 2100, 1900], array_column($this->unlistedResults($kept), 'seconds_to_solve'));
        // Changed into one that is there already; saved as it was is fine
        self::assertSame(UnlistedSolveOutcome::AlreadyThere, $this->edit($player, $kept, $byHand, new UnlistedSolve(2000, '2024-01-02')));
        self::assertSame(UnlistedSolveOutcome::Done, $this->edit($player, $kept, $byHand, new UnlistedSolve(1900, '2024-02-02', ['Anna'])));

        // While a match is at work nothing changes under it
        $catalogue = $this->seedCataloguePuzzle('Zq Hand At Work', 500, $this->pairingEntityManager()->find(Manufacturer::class, $brand->id->toString()));
        $outcome = $this->pairUnlisted($player, $kept, $catalogue, work: false);
        self::assertSame(UnlistedSolveOutcome::AtWork, $this->typeSolve($player, $kept, $solve));
        self::assertSame(UnlistedSolveOutcome::AtWork, $this->edit($player, $kept, $byHand, $solve));
        self::assertSame(UnlistedSolveOutcome::AtWork, $this->delete($player, $kept, $byHand));
        $this->workPairing((string) $outcome->pairingId);
        $this->undoPairing($player, (string) $outcome->pairingId);

        // The Undo of the import takes its own away and leaves the puzzle with what was typed
        $this->undo($import, $player, DataImportUndoScope::Import);
        self::assertSame([1900], array_column($this->unlistedResults($kept), 'seconds_to_solve'));

        // A file that says what was typed makes no second one
        [$again, $sheet] = $this->importOf($player);
        $row = $this->resultRow($again, $sheet, 'Zq Hand From A File', 500, 'Zqhandfile', '2024-08-08', 1800);
        $this->typeSolve($player, $kept, new UnlistedSolve(1800, '2024-08-08'));
        $this->pair($again);
        $this->addAndWork($again, $player);
        self::assertSame('already_yours', $this->rowNow($row)['state']);
        self::assertSame([1900, 1800], array_column($this->unlistedResults($kept), 'seconds_to_solve'));

        // "Remove" takes the puzzle with everything typed on it
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RemoveUnlistedPuzzle($kept, $player->id->toString()));
        self::assertSame(0, $this->pairingCount('SELECT COUNT(*) FROM unlisted_result WHERE player_id = :id', ['id' => $player->id->toString()]));
    }

    private function edit(Player $player, string $puzzleId, string $resultId, UnlistedSolve $solve): mixed
    {
        $result = self::getContainer()->get(MessageBusInterface::class)->dispatch(new EditUnlistedSolve($resultId, $puzzleId, $player->id->toString(), $solve))->last(HandledStamp::class)?->getResult();
        $this->pairingEntityManager()->clear();

        return $result;
    }

    private function delete(Player $player, string $puzzleId, string $resultId): mixed
    {
        $result = self::getContainer()->get(MessageBusInterface::class)->dispatch(new DeleteUnlistedSolve($resultId, $puzzleId, $player->id->toString()))->last(HandledStamp::class)?->getResult();
        $this->pairingEntityManager()->clear();

        return $result;
    }

    /**
     * @param callable(): mixed $call
     */
    private function isNotFound(callable $call): bool
    {
        try {
            $call();
        } catch (HandlerFailedException $exception) {
            $this->pairingEntityManager()->clear();

            return $exception->getPrevious() instanceof UnlistedPuzzleNotFound;
        }

        return false;
    }

    /**
     * @param callable(): mixed $work
     */
    private function unlistedPuzzleAfter(callable $work, Player $player, string $name): string
    {
        $work();

        return $this->unlistedPuzzle($player, $name)['id'];
    }

    /**
     * @return array{id: string, converted: bool, converted_created: null|bool, kept_reason: null|string}
     */
    private function resultWith(string $unlistedPuzzleId, int $seconds): array
    {
        foreach ($this->unlistedResults($unlistedPuzzleId) as $result) {
            if ($result['seconds_to_solve'] === $seconds) {
                /** @var array{id: string, converted: bool, converted_created: null|bool, kept_reason: null|string} $result */
                return $result;
            }
        }

        self::fail(sprintf('No solve of %d seconds.', $seconds));
    }
}
