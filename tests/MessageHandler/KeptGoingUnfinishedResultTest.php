<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Message\EditCompetitionRound;
use SpeedPuzzling\Web\Query\GetEditionRounds;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetPuzzleResultDetail;
use SpeedPuzzling\Web\Query\GetPuzzleSolvers;
use SpeedPuzzling\Web\Query\GetRoundResults;
use SpeedPuzzling\Web\Services\RoundResults\RoundResultsReconciler;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\UnfinishedResultSeeding;
use SpeedPuzzling\Web\Value\UnfinishedPace;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * An unfinished result that kept going into its online round's extra time keeps how long it solved
 * (docs/features/online-competitions/extra-time.md "As built: the profile keeps the time kept going"): a change of the
 * round's limit moves its time limit as for everybody, never that time - its PPM stays over the time it solved on the
 * profile, the puzzle page, the result detail and the round page's own times; the reconciler keeps it while it fits. A result that stopped in the limit follows the round as before.
 */
final class KeptGoingUnfinishedResultTest extends KernelTestCase
{
    use UnfinishedResultSeeding;

    private MessageBusInterface $messageBus;
    private Connection $database;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testTheTimeKeptGoingStaysWhenTheRoundsLimitChangesAndItsPpmIsOverIt(): void
    {
        // The qualification's 60 min, solved on to 70 min in the extra time, 479 of 500 pieces
        $timeId = $this->seedUnfinishedResult(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02, 479, round: $this->round(), keptGoingSeconds: 4200)->id->toString();

        $this->changeLimit(50);

        self::assertSame(['time_limit_seconds' => 3000, 'kept_going_seconds' => 4200, 'seconds_spent' => 4200], $this->row($timeId));

        $ppm = UnfinishedPace::ppm(479, 4200);
        self::assertNotNull($ppm);
        self::assertNotSame(UnfinishedPace::ppm(479, 3000), $ppm);

        // The profile's list and the result's own page (recap, share card)
        $solved = array_values(array_filter(
            self::getContainer()->get(GetPlayerSolvedPuzzles::class)->soloByPlayerId(PlayerFixture::PLAYER_REGULAR),
            static fn ($puzzle): bool => $puzzle->timeId === $timeId,
        ));
        self::assertCount(1, $solved);
        self::assertSame(3000, $solved[0]->timeLimitSeconds);
        self::assertSame(4200, $solved[0]->placedInSeconds());
        self::assertSame($ppm, UnfinishedPace::ppm(479, $solved[0]->placedInSeconds()));
        self::assertSame(4200, self::getContainer()->get(GetPlayerSolvedPuzzles::class)->byTimeId($timeId)->placedInSeconds());

        // "Puzzlers' own times" on the puzzle page
        $unfinished = array_values(array_filter(
            self::getContainer()->get(GetPuzzleSolvers::class)->unfinishedByPuzzleId(PuzzleFixture::PUZZLE_500_02),
            static fn ($result): bool => $result->timeId === $timeId,
        ));
        self::assertCount(1, $unfinished);
        self::assertSame(4200, $unfinished[0]->placedInSeconds());

        // The result detail
        $attempts = array_values(array_filter(
            self::getContainer()->get(GetPuzzleResultDetail::class)->byTimeId($timeId, PlayerFixture::PLAYER_REGULAR)->attempts,
            static fn ($attempt): bool => $attempt->timeId === $timeId,
        ));
        self::assertCount(1, $attempts);
        self::assertSame(4200, $attempts[0]->placedInSeconds());

        // "Puzzlers' own times" under the round's official results
        $detail = null;
        foreach (self::getContainer()->get(GetEditionRounds::class)->forCompetition(CompetitionFixture::COMPETITION_WJPC_2024) as $editionRound) {
            if ($editionRound->id === CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION) {
                $detail = $editionRound;
            }
        }
        self::assertNotNull($detail);
        $own = array_values(array_filter(
            array_merge(...array_values(self::getContainer()->get(GetRoundResults::class)->forRound($detail, null))),
            static fn ($result): bool => $result->timeId === $timeId,
        ));
        self::assertCount(1, $own);
        self::assertSame(4200, $own[0]->placedInSeconds());
    }

    public function testTheReconcilerKeepsTheTimeKeptGoingWhileItIsOverTheLimit(): void
    {
        $timeId = $this->seedUnfinishedResult(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02, 479, round: $this->round(), keptGoingSeconds: 4200)->id->toString();
        $reconciler = self::getContainer()->get(RoundResultsReconciler::class);

        // The 15-minute run: a result already in its round is not touched
        $reconciler->reconcile(Uuid::fromString(CompetitionFixture::COMPETITION_WJPC_2024));
        self::assertSame(['time_limit_seconds' => 3600, 'kept_going_seconds' => 4200, 'seconds_spent' => 4200], $this->row($timeId));

        // Linked anew to a round of the same limit: kept
        $this->database->executeStatement('UPDATE puzzle_solving_time SET competition_round_id = NULL WHERE id = :id', ['id' => $timeId]);
        $reconciler->reconcile(Uuid::fromString(CompetitionFixture::COMPETITION_WJPC_2024));
        self::assertSame(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, $this->database->fetchOne('SELECT competition_round_id FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]));
        self::assertSame(['time_limit_seconds' => 3600, 'kept_going_seconds' => 4200, 'seconds_spent' => 4200], $this->row($timeId));

        // Linked anew to a round whose limit reaches it: the pieces were placed in that limit
        $this->database->executeStatement('UPDATE competition_round SET minutes_limit = 75 WHERE id = :id', ['id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION]);
        $this->database->executeStatement('UPDATE puzzle_solving_time SET competition_round_id = NULL WHERE id = :id', ['id' => $timeId]);
        $reconciler->reconcile(Uuid::fromString(CompetitionFixture::COMPETITION_WJPC_2024));
        self::assertSame(['time_limit_seconds' => 4500, 'kept_going_seconds' => null, 'seconds_spent' => 4500], $this->row($timeId));
    }

    public function testANewLimitThatReachesTheTimeKeptGoingEndsIt(): void
    {
        $timeId = $this->seedUnfinishedResult(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02, 479, round: $this->round(), keptGoingSeconds: 4200)->id->toString();

        // 75 min: they stopped within the limit - the pieces were placed in it
        $this->changeLimit(75);

        self::assertSame(['time_limit_seconds' => 4500, 'kept_going_seconds' => null, 'seconds_spent' => 4500], $this->row($timeId));
    }

    public function testAResultThatStoppedInTheLimitStillFollowsTheRound(): void
    {
        $timeId = $this->seedUnfinishedResult(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02, 479, round: $this->round(), secondsSpent: 3600)->id->toString();

        $this->changeLimit(50);

        self::assertSame(['time_limit_seconds' => 3000, 'kept_going_seconds' => null, 'seconds_spent' => 3000], $this->row($timeId));
        self::assertSame(3000, self::getContainer()->get(GetPlayerSolvedPuzzles::class)->byTimeId($timeId)->placedInSeconds());
    }

    private function changeLimit(int $minutes): void
    {
        $round = $this->round();

        $this->messageBus->dispatch(new EditCompetitionRound(
            roundId: CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION,
            competitionId: CompetitionFixture::COMPETITION_WJPC_2024,
            name: $round->name,
            minutesLimit: $minutes,
            startsAt: $round->startsAt,
            timezone: $round->displayTimezone(),
            badgeBackgroundColor: $round->badgeBackgroundColor,
            badgeTextColor: $round->badgeTextColor,
            category: $round->category,
            keepFields: ['name', 'startsAt', 'timezone', 'badgeBackgroundColor', 'badgeTextColor', 'category', 'resultsLink'],
        ));

        $this->entityManager->clear();
    }

    private function round(): CompetitionRound
    {
        $round = $this->entityManager->find(CompetitionRound::class, CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION);
        self::assertNotNull($round);

        return $round;
    }

    /**
     * @return array{time_limit_seconds: null|int, kept_going_seconds: null|int, seconds_spent: null|int}
     */
    private function row(string $timeId): array
    {
        /** @var false|array{time_limit_seconds: null|int, kept_going_seconds: null|int, seconds_spent: null|int} $row */
        $row = $this->database->fetchAssociative(
            'SELECT time_limit_seconds, kept_going_seconds, seconds_spent FROM puzzle_solving_time WHERE id = :id',
            ['id' => $timeId],
        );
        self::assertIsArray($row);

        return $row;
    }
}
