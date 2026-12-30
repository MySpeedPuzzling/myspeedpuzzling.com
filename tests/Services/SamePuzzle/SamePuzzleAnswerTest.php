<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\SamePuzzle;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PuzzleNeedsModerator;
use SpeedPuzzling\Web\Message\ApprovePuzzleMergeRequest;
use SpeedPuzzling\Web\Message\RevertPuzzleMergeRequest;
use SpeedPuzzling\Web\Message\SaveHiddenResult;
use SpeedPuzzling\Web\Message\SubmitPuzzleMergeRequest;
use SpeedPuzzling\Web\Query\GetModerators;
use SpeedPuzzling\Web\Query\GetPlayerStatsSnapshot;
use SpeedPuzzling\Web\Query\GetPuzzleHistory;
use SpeedPuzzling\Web\Results\Moderator;
use SpeedPuzzling\Web\Results\PuzzleHistoryEntry;
use SpeedPuzzling\Web\Services\SamePuzzle\SamePuzzleAnswer;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\HiddenResultKind;
use SpeedPuzzling\Web\Value\HiddenResultPayload;
use SpeedPuzzling\Web\Value\HiddenUntil;
use SpeedPuzzling\Web\Value\SamePuzzleOutcome;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

final class SamePuzzleAnswerTest extends KernelTestCase
{
    use JustAddedPuzzleSeeding;

    private const string PLAYER = PlayerFixture::PLAYER_REGULAR;
    private const string OLDER = PuzzleFixture::PUZZLE_300;
    private const string EAN = PuzzleFixture::EAN_PUZZLE_300;

    private Connection $database;
    private MessageBusInterface $messageBus;
    private SamePuzzleAnswer $answer;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->answer = self::getContainer()->get(SamePuzzleAnswer::class);
        $this->seedJustAddedPuzzle($this->database);
    }

    public function testTheTwoAreOneAtOnceWithEverythingThePlayerHad(): void
    {
        $time = $this->ownResultOnTheNewPuzzle();
        $this->database->executeStatement("UPDATE player SET moderator_since = TIMESTAMP '2026-01-01' WHERE id = ?", [self::PLAYER]);
        $this->database->executeStatement('UPDATE collection_item SET puzzle_id = ? WHERE id = (SELECT id FROM collection_item WHERE player_id = ? AND collection_id IS NULL LIMIT 1)', [self::NEW_PUZZLE, self::PLAYER]);
        $this->hiddenResultOnTheNewPuzzle();
        $olderBefore = $this->older();
        $told = $this->told();
        $queued = $this->queued();
        $moderated = $this->moderated();
        $librarian = self::getContainer()->get(GetPlayerStatsSnapshot::class)->forPlayer(self::PLAYER)->librarianApprovedRequests;
        $firstTries = $this->database->fetchOne('SELECT COUNT(*) FROM puzzle_solving_time WHERE first_attempt');

        self::assertSame(SamePuzzleOutcome::Joined, $this->join());

        self::assertSame(self::OLDER, $this->answer->onePuzzle(self::NEW_PUZZLE, self::OLDER));
        self::assertSame($olderBefore, $this->older(), 'the older puzzle stays as it is, its name too');
        self::assertSame([self::OLDER, true], $this->database->fetchNumeric('SELECT puzzle_id, first_attempt FROM puzzle_solving_time WHERE id = ?', [$time]));
        self::assertSame($firstTries, $this->database->fetchOne('SELECT COUNT(*) FROM puzzle_solving_time WHERE first_attempt'));
        self::assertSame([self::OLDER, 'waiting'], $this->database->fetchNumeric('SELECT puzzle_id, status FROM hidden_result WHERE player_id = ?', [self::PLAYER]), 'not shown yet, and not by this either');
        self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM collection_item WHERE player_id = ? AND puzzle_id = ?', [self::PLAYER, self::OLDER]));

        self::assertSame($told, $this->told(), 'no bell, no line in the feed');
        self::assertEmailCount(0);
        // Worked out again later, for the older puzzle: numbers only, nobody hears of that either
        $later = array_slice($this->queued(), count($queued));
        self::assertNotSame([], $later);

        foreach ($later as $message) {
            $this->messageBus->dispatch($message, [new TransportNamesStamp(['sync'])]);
        }

        self::assertSame($told, $this->told(), 'no bell, no line in the feed later');
        self::assertEmailCount(0);
        self::assertSame($moderated, $this->moderated(), 'no review of a moderator');
        self::assertSame($librarian, self::getContainer()->get(GetPlayerStatsSnapshot::class)->forPlayer(self::PLAYER)->librarianApprovedRequests, 'a mistake taken back is no work for the badge');

        // The other name is for a moderator to look at
        $suggested = $this->database->fetchOne("SELECT proposed_alternative_names FROM puzzle_change_request WHERE puzzle_id = ? AND reporter_id = ? AND status = 'pending'", [self::OLDER, self::PLAYER]);
        self::assertIsString($suggested);
        self::assertStringContainsString(self::NEW_NAME, $suggested);

        // The moderators see who joined them
        $history = array_find(self::getContainer()->get(GetPuzzleHistory::class)->forPuzzle(self::OLDER), static fn (PuzzleHistoryEntry $entry): bool => $entry->mergeRequestId !== null);
        self::assertNotNull($history);
        self::assertTrue($history->joinedByAdder);
        self::assertSame(self::PLAYER, $history->byId);
        self::assertSame(self::EAN, $this->database->fetchOne('SELECT scanned_ean FROM puzzle_merge_request WHERE id = ?', [$history->mergeRequestId]));

        // A second tap, another window: the same good answer, one merge
        self::assertSame(SamePuzzleOutcome::Joined, $this->join());
        self::assertSame(SamePuzzleOutcome::Joined, $this->answer->report(self::NEW_PUZZLE, self::OLDER, self::EAN, self::PLAYER));
        self::assertSame(1, $this->reports());

        // An admin takes it back
        $this->messageBus->dispatch(new RevertPuzzleMergeRequest(mergeRequestId: $history->mergeRequestId ?? '', adminId: PlayerFixture::PLAYER_ADMIN, survivorPuzzleId: self::OLDER, note: 'Two boxes'));
        self::assertNull($this->answer->onePuzzle(self::NEW_PUZZLE, self::OLDER));
        self::assertSame([self::NEW_NAME, self::PLAYER], $this->database->fetchNumeric('SELECT name, added_by_user_id FROM puzzle WHERE id = ?', [self::NEW_PUZZLE]));
        self::assertSame(self::NEW_PUZZLE, $this->database->fetchOne('SELECT puzzle_id FROM puzzle_solving_time WHERE id = ?', [$time]));
        self::assertSame(self::NEW_PUZZLE, $this->database->fetchOne('SELECT puzzle_id FROM hidden_result WHERE player_id = ?', [self::PLAYER]));
        self::assertSame($olderBefore, $this->older());

        // Told apart by an admin: from now on it is theirs to say
        self::assertSame(SamePuzzleOutcome::NeedsModerator, $this->join());
    }

    public function testSomebodyElseHasUsedItMeanwhile(): void
    {
        $this->somebodyElsesResultOnTheNewPuzzle();

        self::assertSame(SamePuzzleOutcome::NeedsModerator, $this->join());
        self::assertSame(0, $this->reports(), 'nothing is sent before the player says so in the window');

        self::assertSame(SamePuzzleOutcome::Reported, $this->answer->report(self::NEW_PUZZLE, self::OLDER, self::EAN, self::PLAYER));
        self::assertSame(SamePuzzleOutcome::ReportedAlready, $this->answer->report(self::NEW_PUZZLE, self::OLDER, '0' . self::EAN, PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertSame(SamePuzzleOutcome::ReportedAlready, $this->join());
        self::assertSame([[self::EAN, 'pending']], $this->database->fetchAllNumeric('SELECT scanned_ean, status FROM puzzle_merge_request WHERE source_puzzle_id = ?', [self::NEW_PUZZLE]));
        self::assertNull($this->answer->onePuzzle(self::NEW_PUZZLE, self::OLDER));
    }

    /**
     * The first try broke off after its report: the second tap finishes it.
     */
    public function testTheirOwnWaitingReportIsJoined(): void
    {
        self::assertSame(SamePuzzleOutcome::Reported, $this->answer->report(self::NEW_PUZZLE, self::OLDER, self::EAN, self::PLAYER));
        self::assertSame(SamePuzzleOutcome::Joined, $this->join());
        self::assertSame(1, $this->reports());
    }

    public function testAReportOfSomebodyElseIsAModerators(): void
    {
        self::assertSame(SamePuzzleOutcome::Reported, $this->answer->report(self::NEW_PUZZLE, self::OLDER, self::EAN, PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertSame(SamePuzzleOutcome::ReportedAlready, $this->join());
        self::assertNull($this->answer->onePuzzle(self::NEW_PUZZLE, self::OLDER));
    }

    /**
     * What the merge itself checks once more, with everything locked.
     */
    public function testTheMergeRefusesWhatIsNotThePlayersAlone(): void
    {
        $scanned = $this->submitted(self::EAN);
        $this->somebodyElsesResultOnTheNewPuzzle();
        self::assertSame(['puzzle_solving_time.puzzle_id'], $this->refusedBecause($scanned, self::PLAYER));
        $this->database->executeStatement('DELETE FROM puzzle_solving_time WHERE puzzle_id = ?', [self::NEW_PUZZLE]);

        self::assertSame(["not the player's own answer after a scanned barcode"], $this->refusedBecause($scanned, PlayerFixture::PLAYER_WITH_STRIPE));
        $this->database->executeStatement('DELETE FROM puzzle_merge_request WHERE id = ?', [$scanned]);
        self::assertSame(["not the player's own answer after a scanned barcode"], $this->refusedBecause($this->submitted(null), self::PLAYER));

        self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM puzzle WHERE id = ?', [self::NEW_PUZZLE]));
    }

    private function join(): SamePuzzleOutcome
    {
        return $this->answer->join(self::NEW_PUZZLE, self::OLDER, self::EAN, self::PLAYER);
    }

    private function submitted(null|string $scannedEan): string
    {
        $id = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest($id, self::NEW_PUZZLE, self::PLAYER, [self::OLDER], scannedEan: $scannedEan));

        return $id;
    }

    /**
     * @return list<string>
     */
    private function refusedBecause(string $mergeRequestId, string $playerId): array
    {
        try {
            $this->messageBus->dispatch(ApprovePuzzleMergeRequest::ofJustAddedPuzzle($mergeRequestId, $playerId, self::OLDER));
        } catch (HandlerFailedException $e) {
            self::assertInstanceOf(PuzzleNeedsModerator::class, $e->getPrevious());

            return $e->getPrevious()->reasons;
        }

        self::fail('It was merged');
    }

    private function ownResultOnTheNewPuzzle(): string
    {
        $id = $this->database->fetchOne('UPDATE puzzle_solving_time SET puzzle_id = ?, first_attempt = true WHERE id = (SELECT id FROM puzzle_solving_time WHERE player_id = ? AND puzzling_team_id IS NULL LIMIT 1) RETURNING id', [self::NEW_PUZZLE, self::PLAYER]);
        self::assertIsString($id);

        return $id;
    }

    private function hiddenResultOnTheNewPuzzle(): void
    {
        $this->messageBus->dispatch(new SaveHiddenResult(
            hiddenResultId: Uuid::uuid7(),
            playerId: self::PLAYER,
            puzzleId: self::NEW_PUZZLE,
            hiddenUntil: HiddenUntil::at(TestClock::now()->modify('+2 days'), 'Europe/Prague', TestClock::now()),
            payload: new HiddenResultPayload(kind: HiddenResultKind::Finished, time: '00:59:00', comment: null, groupPlayers: [], finishedAt: null),
        ));
    }

    private function somebodyElsesResultOnTheNewPuzzle(): void
    {
        self::assertSame(1, $this->database->executeStatement('UPDATE puzzle_solving_time SET puzzle_id = ? WHERE id = (SELECT id FROM puzzle_solving_time WHERE player_id = ? LIMIT 1)', [self::NEW_PUZZLE, PlayerFixture::PLAYER_WITH_STRIPE]));
    }

    private function older(): string
    {
        $row = $this->database->fetchOne('SELECT to_jsonb(p)::text FROM puzzle p WHERE id = ?', [self::OLDER]);
        self::assertIsString($row);

        return $row;
    }

    /**
     * @return list<mixed>
     */
    private function told(): array
    {
        return array_values($this->database->fetchAssociative('SELECT (SELECT COUNT(*) FROM notification) AS bells, (SELECT COUNT(*) FROM feed_event) AS lines') ?: []);
    }

    /**
     * What waits to be done after the answer - a push or an e-mail would stand here.
     *
     * @return list<object>
     */
    private function queued(): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return array_values(array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $transport->getSent()));
    }

    private function moderated(): int
    {
        $moderator = array_find(self::getContainer()->get(GetModerators::class)->all(), static fn (Moderator $moderator): bool => $moderator->playerId === self::PLAYER);
        self::assertNotNull($moderator);

        return $moderator->reviewedMergeRequests;
    }

    private function reports(): int
    {
        $count = $this->database->fetchOne("SELECT COUNT(*) FROM puzzle_merge_request WHERE reported_duplicate_puzzle_ids::text LIKE '%' || ? || '%'", [self::NEW_PUZZLE]);
        self::assertIsInt($count);

        return $count;
    }
}
