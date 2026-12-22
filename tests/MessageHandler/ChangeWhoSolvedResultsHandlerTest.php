<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Events\GroupSolvingTimeEdited;
use SpeedPuzzling\Web\Exceptions\PlayerCanNotBeAddedToResults;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\ChangeWhoSolvedResults;
use SpeedPuzzling\Web\Results\MyData\WhoSolvedOutcome;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * "Who solved these?" for many results at once (docs/features/my-data.md "Many at once: who solved them"): what
 * changes, what stays, and that a registered partner hears of it once.
 */
final class ChangeWhoSolvedResultsHandlerTest extends KernelTestCase
{
    private const string ME = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string ME_USER = PlayerFixture::PLAYER_WITH_STRIPE_USER_ID;
    private const string PARTNER = PlayerFixture::PLAYER_WITH_FAVORITES;

    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testSoloResultsBecomeOnePairAndEverythingElseStays(): void
    {
        $one = $this->addTime([], '03:00:00', PuzzleFixture::PUZZLE_1500_01, comment: "Two\nlines", unboxed: true);
        $two = $this->addTime([], '01:20:00', PuzzleFixture::PUZZLE_1000_01);
        // A relax result of which only the month is known
        $this->database->executeStatement("UPDATE puzzle_solving_time SET seconds_to_solve = NULL, finished_at_precision = 'month' WHERE id = :id", ['id' => $two]);
        $before = [$this->stored($one), $this->stored($two)];

        $outcome = $this->change([$one, $two], ['Nicole K']);

        self::assertSame([$one, $two], $outcome->changedTimeIds);
        self::assertSame([], $outcome->skipped);
        self::assertSame($before, [$this->stored($one), $this->stored($two)]);
        self::assertSame(['duo', 'duo'], [$this->type($one), $this->type($two)]);
        self::assertSame($this->teamOf($one), $this->teamOf($two));

        // Again: nothing to do - and back the same way
        self::assertSame(2, $this->change([$one, $two], ['nicole k'])->alreadySo);
        self::assertSame(2, $this->change([$one, $two], [])->changed());
        self::assertSame($before, [$this->stored($one), $this->stored($two)]);
        self::assertSame(['solo', 'solo'], [$this->type($one), $this->type($two)]);
    }

    public function testARegisteredPartnerHearsOfManyResultsOnceAndOfOneAsOfAnyEdit(): void
    {
        $times = [
            $this->addTime([], '01:00:00', PuzzleFixture::PUZZLE_1500_01),
            $this->addTime([], '01:20:00', PuzzleFixture::PUZZLE_1000_01),
            $this->addTime([], '00:40:00', PuzzleFixture::PUZZLE_1000_02),
        ];
        $code = $this->codeOf(self::PARTNER);

        self::assertSame(3, $this->change($times, ['#' . $code])->changed());
        self::assertSame(['ResultsSharedWithYou'], $this->newsOf(self::PARTNER));

        self::assertSame(0, $this->editsTold());

        // The next page of the list: still the one unread row
        $more = [$this->addTime([], '02:00:00', PuzzleFixture::PUZZLE_1500_02), $this->addTime([], '01:30:00', PuzzleFixture::PUZZLE_1000_03)];
        self::assertSame(2, $this->change($more, ['#' . $code])->changed());
        self::assertSame(['ResultsSharedWithYou'], $this->newsOf(self::PARTNER));

        $single = $this->addTime([], '02:10:00', PuzzleFixture::PUZZLE_1500_02);
        self::assertSame(1, $this->change([$single], ['#' . $code])->changed());
        self::assertSame(['ResultsSharedWithYou'], $this->newsOf(self::PARTNER));
        self::assertSame(1, $this->editsTold());

        // They are on them now: taking them off again is not a bulk matter
        $outcome = $this->change($times, []);
        self::assertSame(0, $outcome->changed());
        self::assertSame(['shared', 'shared', 'shared'], self::reasons($outcome));
    }

    public function testSomebodyWhoBlocksThePlayerIsNotPutOnTheirResults(): void
    {
        $time = $this->addTime([], '01:00:00');
        $this->database->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at) VALUES (:id, :partner, :me, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'partner' => self::PARTNER, 'me' => self::ME],
        );

        try {
            $this->change([$time], ['#' . $this->codeOf(self::PARTNER)]);
            self::fail('A player who blocks somebody was put on their result');
        } catch (HandlerFailedException $exception) {
            self::assertInstanceOf(PlayerCanNotBeAddedToResults::class, $exception->getPrevious());
        }

        self::assertSame('solo', $this->type($time));
    }

    public function testWhatNeedsTheEditFormStaysAsItIs(): void
    {
        $plain = $this->addTime([], '01:00:00', PuzzleFixture::PUZZLE_1500_01);
        $event = $this->addTime([], '01:20:00', PuzzleFixture::PUZZLE_1000_01, competitionId: CompetitionFixture::COMPETITION_WJPC_2024);
        // The partner has a first try of this puzzle already
        $firstTry = $this->addTime([], '02:45:00', PuzzleFixture::PUZZLE_1000_04, firstAttempt: true, finishedAt: '-10 days');
        $this->addTime([], '02:50:00', PuzzleFixture::PUZZLE_1000_04, firstAttempt: true, finishedAt: '-20 days', userId: PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID);
        // The partner solved this one on an earlier day without saying it was the first try
        $untagged = $this->addTime([], '02:45:00', PuzzleFixture::PUZZLE_3000, firstAttempt: true, finishedAt: '-10 days');
        $this->addTime([], '05:50:00', PuzzleFixture::PUZZLE_3000, finishedAt: '-20 days', userId: PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID);
        // Somebody else's result, and one that is not there
        $stranger = PuzzleSolvingTimeFixture::TIME_12;
        $before = $this->stored($stranger);

        $outcome = $this->change([$plain, $event, $firstTry, $untagged, $stranger, Uuid::uuid7()->toString()], ['#' . $this->codeOf(self::PARTNER)]);

        self::assertSame([$plain], $outcome->changedTimeIds);
        self::assertSame(['event', 'first_try', 'first_try'], self::reasons($outcome));
        self::assertSame(['duo', 'solo', 'solo'], [$this->type($plain), $this->type($event), $this->type($firstTry)]);
        self::assertSame($before, $this->stored($stranger));
    }

    public function testAnImpossiblePaceAloneIsNotSaved(): void
    {
        // 1500 pieces in 10 minutes: 75 a minute each for two, 150 for one
        $fast = $this->addTime(['Nicole K'], '00:10:00', PuzzleFixture::PUZZLE_1500_01);

        $outcome = $this->change([$fast], []);

        self::assertSame(['needs_a_look'], self::reasons($outcome));
        self::assertSame('duo', $this->type($fast));
    }

    /**
     * @param list<string> $timeIds
     * @param list<string> $groupPlayers
     */
    private function change(array $timeIds, array $groupPlayers): WhoSolvedOutcome
    {
        $outcome = $this->messageBus->dispatch(new ChangeWhoSolvedResults(self::ME, $timeIds, $groupPlayers))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(WhoSolvedOutcome::class, $outcome);

        return $outcome;
    }

    /**
     * @return list<string>
     */
    private static function reasons(WhoSolvedOutcome $outcome): array
    {
        return array_map(static fn (array $skipped): string => $skipped['reason']->value, $outcome->skipped);
    }

    /**
     * @param list<string> $groupPlayers
     */
    private function addTime(
        array $groupPlayers,
        string $time,
        string $puzzleId = PuzzleFixture::PUZZLE_1500_01,
        null|string $comment = null,
        bool $unboxed = false,
        bool $firstAttempt = false,
        null|string $competitionId = null,
        string $finishedAt = '-30 days',
        string $userId = self::ME_USER,
    ): string {
        $timeId = Uuid::uuid7();

        $this->messageBus->dispatch(new AddPuzzleSolvingTime(
            timeId: $timeId,
            userId: $userId,
            puzzleId: $puzzleId,
            competitionId: $competitionId,
            time: $time,
            comment: $comment,
            finishedPuzzlesPhoto: null,
            groupPlayers: $groupPlayers,
            finishedAt: TestClock::now()->modify($finishedAt),
            firstAttempt: $firstAttempt,
            unboxed: $unboxed,
        ));

        return $timeId->toString();
    }

    /**
     * Every column a change of people must not touch.
     *
     * @return array<string, mixed>
     */
    private function stored(string $timeId): array
    {
        $row = $this->database->fetchAssociative(
            'SELECT player_id, puzzle_id, seconds_to_solve, comment, finished_at, finished_at_precision, tracked_at, finished_puzzle_photo,
                first_attempt, unboxed, competition_id, competition_series_id, competition_round_id, created_via, verified, suspicious
             FROM puzzle_solving_time WHERE id = :id',
            ['id' => $timeId],
        );
        self::assertIsArray($row);

        return $row;
    }

    private function type(string $timeId): mixed
    {
        return $this->database->fetchOne('SELECT puzzling_type FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]);
    }

    private function teamOf(string $timeId): mixed
    {
        return $this->database->fetchOne('SELECT puzzling_team_id FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]);
    }

    private function codeOf(string $playerId): string
    {
        $code = $this->database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => $playerId]);
        self::assertIsString($code);

        return $code;
    }

    /**
     * "Edited your shared result" is made by the worker - here it only waits for it
     */
    private function editsTold(): int
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return count(array_filter($transport->getSent(), static fn (Envelope $sent): bool => $sent->getMessage() instanceof GroupSolvingTimeEdited));
    }

    /**
     * @return list<mixed>
     */
    private function newsOf(string $playerId): array
    {
        return $this->database->fetchFirstColumn(
            "SELECT type FROM notification WHERE player_id = :player AND actor_player_id = :me AND type = 'ResultsSharedWithYou'",
            ['player' => $playerId, 'me' => self::ME],
        );
    }
}
