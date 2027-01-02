<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\DataImport;

use SpeedPuzzling\Web\Entity\Manufacturer;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\UnlistedPuzzleNotFound;
use SpeedPuzzling\Web\Message\ApplyUnlistedPairingStep;
use SpeedPuzzling\Web\Message\DeleteUnlistedSolve;
use SpeedPuzzling\Web\Message\EditUnlistedSolve;
use SpeedPuzzling\Web\Message\ProcessUnlistedPairing;
use SpeedPuzzling\Web\Message\RemoveUnlistedPuzzle;
use SpeedPuzzling\Web\MessageHandler\ProcessUnlistedPairingHandler;
use SpeedPuzzling\Web\Query\GetMyDataResultContext;
use SpeedPuzzling\Web\Query\GetMyDataResults;
use SpeedPuzzling\Web\Query\GetUnlistedPuzzles;
use SpeedPuzzling\Web\Results\MyData\MyDataResultRow;
use SpeedPuzzling\Web\Value\DataImportUndoScope;
use SpeedPuzzling\Web\Value\MyDataCriteria;
use SpeedPuzzling\Web\Value\SolvingTimeSource;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedPairingOutcome;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedSolve;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedSolveOutcome;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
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
        $notifications = $this->pairingCount('SELECT COUNT(*) FROM notification');
        $feed = $this->pairingCount('SELECT COUNT(*) FROM feed_event');

        // Two of one day with different times: the player typed both, neither is asked about the other
        $this->typeSolve($player, $kept, new UnlistedSolve(3600, '2024-03-01'));
        $this->typeSolve($player, $kept, new UnlistedSolve(3400, '2024-03-01', comment: 'Zq second round'));
        $this->typeSolve($player, $kept, new UnlistedSolve(null, '2024-04-01', ['#' . $code]));
        $this->typeSolve($player, $kept, new UnlistedSolve(3800, '2024-04-02', ['#' . $code, 'Zq Anna']));
        $this->typeSolve($player, $kept, new UnlistedSolve(3500));

        $outcome = $this->pairUnlisted($player, $kept, $catalogue);
        $results = $this->resultsOf($player, $catalogue);
        self::assertSame(
            [['2024-03-01 00:00:00', 3400, 'solo', 'Zq second round'], ['2024-03-01 00:00:00', 3600, 'solo', null], ['2024-04-01 00:00:00', null, 'duo', null], ['2024-04-02 00:00:00', 3800, 'team', null]],
            array_map(static fn (array $result): array => [$result['finished_at'], $result['seconds_to_solve'], $result['puzzling_type'], $result['comment']], $results),
        );
        // "My data" knows that no file said them
        $myData = self::getContainer()->get(GetMyDataResults::class);
        $rows = $myData->page($player->id->toString(), MyDataCriteria::fromUserInput([]))->rows;
        self::assertSame([SolvingTimeSource::Form], array_values(array_unique(array_map(static fn (MyDataResultRow $row): null|SolvingTimeSource => $row->source, $rows), SORT_REGULAR)));
        self::assertFalse($myData->facts($player->id->toString())->hasImported);
        self::assertSame(SolvingTimeSource::Form, self::getContainer()->get(GetMyDataResultContext::class)->ofResult($rows[0]->timeId, $player->id->toString())['source']);

        // The partner's code is a guest's name: not their result, and they hear nothing
        foreach ([$results[2], $results[3]] as $together) {
            self::assertIsString($together['team']);
            self::assertStringNotContainsString($partner->id->toString(), $together['team']);
            self::assertStringContainsString($code, $together['team']);
        }

        self::assertSame(0, $this->pairingCount('SELECT COUNT(*) FROM puzzling_team_member WHERE player_id = :id', ['id' => $partner->id->toString()]));
        // ... nobody does, and no feed has it
        self::assertSame([$notifications, $feed], [$this->pairingCount('SELECT COUNT(*) FROM notification'), $this->pairingCount('SELECT COUNT(*) FROM feed_event')]);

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
        self::assertCount(5, $this->resultsOf($player, $catalogue));

        $this->undoPairing($player, (string) $rest->pairingId);
        $this->undoPairing($player, (string) $outcome->pairingId);
        self::assertSame([], $this->resultsOf($player, $catalogue));
        self::assertSame([false, false, false, false, false], array_column($this->unlistedResults($kept), 'converted'));
        self::assertSame(UnlistedSolveOutcome::Done, $this->delete($player, $kept, $real['id']));
        self::assertCount(4, $this->unlistedResults($kept));
    }

    public function testASimilarResultTheyHaveAlreadyIsStillAskedAbout(): void
    {
        self::bootKernel();
        $catalogue = $this->seedCataloguePuzzle('Zq Hand Similar', 1000, $this->seedBrand('Zqhandsim'));
        $player = $this->seedPairingPlayer('hand-similar');
        $older = $this->typedResult($player, $catalogue, '2024-03-01', 3600);
        $kept = $this->keepByHand($player, 'Zq Hand My Similar');
        $this->typeSolve($player, $kept, new UnlistedSolve(3500, '2024-03-01'));
        $this->typeSolve($player, $kept, new UnlistedSolve(3600, '2024-03-01'));

        $outcome = $this->pairUnlisted($player, $kept, $catalogue);
        self::assertSame([$older], array_column($this->resultsOf($player, $catalogue), 'id'));
        self::assertSame('similar_result_exists', $this->resultWith($kept, 3500)['kept_reason']);
        // The equal one is that result: joined, not made - so the Undo leaves it alone
        self::assertSame([true, false], [$this->resultWith($kept, 3600)['converted'], $this->resultWith($kept, 3600)['converted_created']]);
        $this->undoPairing($player, (string) $outcome->pairingId);
        self::assertSame([$older], array_column($this->resultsOf($player, $catalogue), 'id'));
        self::assertFalse($this->resultWith($kept, 3600)['converted']);
    }

    /**
     * The match twice at once, its step delivered twice, and the match again after an Undo: one result every time.
     */
    public function testMatchingTwiceOrAgainMakesOneResult(): void
    {
        self::bootKernel();
        $catalogue = $this->seedCataloguePuzzle('Zq Hand Twice', 1000, $this->seedBrand('Zqhandtwo'));
        $player = $this->seedPairingPlayer('hand-twice');
        $kept = $this->keepByHand($player, 'Zq Hand My Twice');
        $this->typeSolve($player, $kept, new UnlistedSolve(3600, '2024-03-01'));

        $first = $this->pairUnlisted($player, $kept, $catalogue, work: false);
        $second = $this->pairUnlisted($player, $kept, $catalogue, work: false);
        self::assertSame(UnlistedPairingOutcome::STARTED, $first->status);
        self::assertNotSame(UnlistedPairingOutcome::STARTED, $second->status);
        self::assertSame(1, $this->pairingCount('SELECT COUNT(*) FROM unlisted_pairing WHERE player_id = :id', ['id' => $player->id->toString()]));

        $this->workPairing((string) $first->pairingId);
        $result = $this->resultWith($kept, 3600);
        // The queue hands the same turn and the same step out once more
        self::getContainer()->get(ProcessUnlistedPairingHandler::class)(new ProcessUnlistedPairing((string) $first->pairingId));
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ApplyUnlistedPairingStep((string) $first->pairingId, ApplyUnlistedPairingStep::RESULT, $result['id']));
        $this->pairingEntityManager()->clear();
        self::assertCount(1, $this->resultsOf($player, $catalogue));

        $this->undoPairing($player, (string) $first->pairingId);
        self::assertSame([], $this->resultsOf($player, $catalogue));
        $this->pairUnlisted($player, $kept, $catalogue);
        self::assertCount(1, $this->resultsOf($player, $catalogue));
        self::assertSame([true, true], [$this->resultWith($kept, 3600)['converted'], $this->resultWith($kept, 3600)['converted_created']]);
    }

    /**
     * One day, two times, one of them from a file, whichever was there first: two solves, no question.
     */
    public function testOneFromAFileAndOneByHandOfTheSameDayBothGetThrough(): void
    {
        self::bootKernel();
        $brand = $this->seedBrand('Zqhandday');

        foreach (['the file first', 'the hand first'] as $position => $order) {
            $catalogue = $this->seedCataloguePuzzle('Zq Hand Day ' . $position, 500, $this->pairingEntityManager()->find(Manufacturer::class, $brand->id->toString()));
            $player = $this->seedPairingPlayer('hand-day-' . $position);
            $name = 'Zq Hand My Day ' . $position;
            $kept = null;

            if ($order === 'the hand first') {
                $kept = $this->keepByHand($player, $name, 500, 'Zqhandday');
                $this->typeSolve($player, $kept, new UnlistedSolve(3400, '2024-03-01'));
            }

            [$import, $sheet] = $this->importOf($player);
            $this->resultRow($import, $sheet, $name, 500, 'Zqhandday', '2024-03-01', 3600);
            $this->pair($import);
            $this->keepUnlisted($import, $player, $name);
            $puzzle = $this->unlistedPuzzleAfter(fn () => $this->addAndWork($import, $player), $player, $name);
            self::assertSame($kept ?? $puzzle, $puzzle, $order);

            if ($order === 'the file first') {
                $this->typeSolve($player, $puzzle, new UnlistedSolve(3400, '2024-03-01'));
            }

            $this->pairUnlisted($player, $puzzle, $catalogue);
            self::assertSame([3400, 3600], array_column($this->resultsOf($player, $catalogue), 'seconds_to_solve'), $order);
            self::assertSame([null, null], array_column($this->unlistedResults($puzzle), 'kept_reason'), $order);
        }
    }

    /**
     * The solve comes in a file after its match: it is there already. Once the match is undone the row stands for nothing that
     * exists - it is not stuck on "already yours" but ready again, and a later match joins what it made.
     */
    public function testTheSameSolveInAFileAfterTheMatch(): void
    {
        self::bootKernel();
        $brand = $this->seedBrand('Zqhandlate');
        $catalogue = $this->seedCataloguePuzzle('Zq Hand Late', 500, $brand);
        $player = $this->seedPairingPlayer('hand-late');
        $kept = $this->keepByHand($player, 'Zq Hand My Late');
        $this->typeSolve($player, $kept, new UnlistedSolve(3600, '2024-03-01'));
        $outcome = $this->pairUnlisted($player, $kept, $catalogue);
        $matched = array_column($this->resultsOf($player, $catalogue), 'id');
        self::assertCount(1, $matched);

        [$import, $sheet] = $this->importOf($player);
        $row = $this->resultRow($import, $sheet, 'Zq Hand Late', 500, 'Zqhandlate', '2024-03-01', 3600);
        $this->pair($import);
        $this->addAndWork($import, $player);
        self::assertSame($matched, array_column($this->resultsOf($player, $catalogue), 'id'));
        self::assertSame(['already_yours', $matched[0]], [$this->rowNow($row)['state'], $this->rowNow($row)['already_yours_solving_time_id']]);

        $this->undoPairing($player, (string) $outcome->pairingId);
        self::assertSame([], $this->resultsOf($player, $catalogue));
        $this->addAndWork($import, $player);
        $made = array_column($this->resultsOf($player, $catalogue), 'id');
        self::assertCount(1, $made);
        self::assertSame(['added', $made[0], null], [$this->rowNow($row)['state'], $this->rowNow($row)['solving_time_id'], $this->rowNow($row)['already_yours_solving_time_id']]);

        $again = $this->pairUnlisted($player, $kept, $catalogue);
        self::assertSame([true, false], [$this->resultWith($kept, 3600)['converted'], $this->resultWith($kept, 3600)['converted_created']]);
        self::assertSame($made, array_column($this->resultsOf($player, $catalogue), 'id'));
        $this->undoPairing($player, (string) $again->pairingId);
        self::assertSame($made, array_column($this->resultsOf($player, $catalogue), 'id'));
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

    /**
     * Every statement about unlisted results beside an import's rows: a solve without a row is in it where it belongs, and
     * only the questions about rows leave it out.
     */
    public function testEveryReaderKnowsASolveThatHasNoRow(): void
    {
        self::bootKernel();
        $catalogue = $this->seedCataloguePuzzle('Zq Hand Readers Shown', 500, $this->seedBrand('Zqhandread'));
        $player = $this->seedPairingPlayer('hand-readers');
        $playerId = $player->id->toString();
        $readers = self::getContainer()->get(GetUnlistedPuzzles::class);

        // Typed only, no import at all
        $alone = $this->keepByHand($player, 'Zq Hand Alone');
        $this->typeSolve($player, $alone, new UnlistedSolve(3000, '2024-01-01'));
        $this->typeSolve($player, $alone, new UnlistedSolve(null, '2024-01-02'));
        // Typed beside a file's row
        [$import, $sheet] = $this->importOf($player);
        $row = $this->resultRow($import, $sheet, 'Zq Hand Beside', 500, 'Zqhandread', '2024-02-01', 2000);
        $this->pair($import);
        $this->keepUnlisted($import, $player, 'Zq Hand Beside');
        $beside = $this->unlistedPuzzleAfter(fn () => $this->addAndWork($import, $player), $player, 'Zq Hand Beside');
        $this->typeSolve($player, $beside, new UnlistedSolve(2500, '2024-03-01'));
        $this->typeSolve($player, $beside, new UnlistedSolve(2600));

        // The list and the numbers above it
        self::assertSame(['Zq Hand Alone' => 2, 'Zq Hand Beside' => 3], array_column($readers->page($playerId, 50, 0), 'results', 'name'));
        $summary = $readers->summary($playerId);
        self::assertSame([2, 5], [$summary['puzzles'], $summary['results']]);
        // The puzzle's own page
        self::assertSame([3000, null], self::sorted(array_column($readers->one($playerId, $alone)['results'], 'seconds')));
        self::assertSame([false, true, true], self::sorted(array_column($readers->one($playerId, $beside)['results'], 'byHand')));

        // The worker's list of what waits takes them along; only the undated one is left afterwards and keeps the puzzle listed
        $outcome = $this->pairUnlisted($player, $beside, $catalogue);
        self::assertCount(2, $this->resultsOf($player, $catalogue));
        self::assertSame(['Zq Hand Alone' => 2, 'Zq Hand Beside' => 1], array_column($readers->page($playerId, 50, 0), 'results', 'name'));
        // Asked about rows, it answers with rows
        self::assertSame([$row], $readers->matchedImportRows($playerId, [$row]));
        $pairing = $this->pairingNow($outcome->pairingId);
        self::assertSame([2, 1], [$pairing['results_added'], $pairing['results_kept']]);
        $this->undoPairing($player, (string) $outcome->pairingId);
        self::assertSame(2, $this->pairingNow($outcome->pairingId)['results_taken_back']);
        self::assertSame(5, $readers->summary($playerId)['results']);
    }

    /**
     * What a hand typed is never an import's to take: not by its Undo (testOnlyTheOwnerAndOnlyWhatAHandTyped), and not when
     * the import and its rows are deleted.
     */
    public function testADeletedImportTakesNoSolveAlong(): void
    {
        self::bootKernel();
        $this->seedBrand('Zqhandgone');
        $player = $this->seedPairingPlayer('hand-gone');
        [$import, $sheet] = $this->importOf($player);
        $this->resultRow($import, $sheet, 'Zq Hand Outlives', 500, 'Zqhandgone', '2024-02-01', 2000);
        $this->pair($import);
        $this->keepUnlisted($import, $player, 'Zq Hand Outlives');
        // The puzzle itself came with the file
        $kept = $this->unlistedPuzzleAfter(fn () => $this->addAndWork($import, $player), $player, 'Zq Hand Outlives');
        $this->typeSolve($player, $kept, new UnlistedSolve(2500, '2024-03-01'));
        $this->typeSolve($player, $kept, new UnlistedSolve());

        $database = $this->pairingDatabase();
        self::assertSame(1, $database->executeStatement('DELETE FROM data_import_row WHERE import_id = :id', ['id' => $import->id->toString()]));
        self::assertSame(1, $database->executeStatement('DELETE FROM data_import WHERE id = :id', ['id' => $import->id->toString()]));
        self::assertSame([2000, 2500, null], array_column($this->unlistedResults($kept), 'seconds_to_solve'));
        self::assertSame([2000, 2500, null], array_column(self::getContainer()->get(GetUnlistedPuzzles::class)->one($player->id->toString(), $kept)['results'], 'seconds'));

        // The reason: only the puzzle and the player can take a solve along, and only the player the puzzle
        $references = static fn (string $table): array => $database->fetchFirstColumn("SELECT confrelid::regclass::text FROM pg_constraint WHERE contype = 'f' AND conrelid = CAST(:table AS regclass) ORDER BY 1", ['table' => $table]);
        self::assertSame(['player', 'unlisted_puzzle'], $references('unlisted_result'));
        self::assertSame(['player'], $references('unlisted_puzzle'));
    }

    /**
     * @param list<mixed> $values
     *
     * @return list<mixed> the numbers first, false before true
     */
    private static function sorted(array $values): array
    {
        usort($values, static fn (mixed $one, mixed $other): int => [$one === null, $one] <=> [$other === null, $other]);

        return $values;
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
        } catch (UnlistedPuzzleNotFound) {
            $this->pairingEntityManager()->clear();

            return true;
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
