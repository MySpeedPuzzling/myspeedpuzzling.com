<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Message\EditCompetitionRound;
use SpeedPuzzling\Web\Services\UnfinishedResults\UnfinishedResultsFollowRoundLimit;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\UnfinishedResultSeeding;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The time limit is the same for everyone in the round (Jan, 2026-11-30): an organiser's change of the round's limit
 * moves its unfinished results along - their limit (PPM) and, without a later total, their time spent
 * (UnfinishedResultsFollowRoundLimit). A result the new limit does not fit keeps what it had; nothing else changes.
 */
final class UnfinishedResultsFollowRoundLimitTest extends KernelTestCase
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

    public function testAStoppedResultFollowsTheNewLimitWithItsTimeSpent(): void
    {
        // The WJPC qualification: 60 min
        $timeId = $this->seedUnfinishedResult(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02, 479, round: $this->round(), secondsSpent: 3600)->id->toString();

        $this->changeLimit(75);

        self::assertSame(['time_limit_seconds' => 4500, 'seconds_spent' => 4500, 'pieces_placed' => 479, 'finished_later_seconds' => null], $this->row($timeId));
    }

    public function testAResultFinishedAfterwardsKeepsItsTotalAsTimeSpent(): void
    {
        $timeId = $this->seedUnfinishedResult(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02, 479, finishedLaterSeconds: 6000, round: $this->round())->id->toString();

        $this->changeLimit(75);

        self::assertSame(['time_limit_seconds' => 4500, 'seconds_spent' => 6000, 'pieces_placed' => 479, 'finished_later_seconds' => 6000], $this->row($timeId));
    }

    public function testAResultTheNewLimitDoesNotFitKeepsWhatItHad(): void
    {
        // Finished afterwards in 72:30 - within a 75 min limit, so the new limit would make it a finished time
        $timeId = $this->seedUnfinishedResult(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02, 479, finishedLaterSeconds: 4350, round: $this->round())->id->toString();

        $this->changeLimit(75);

        self::assertSame(['time_limit_seconds' => 3600, 'seconds_spent' => 4350, 'pieces_placed' => 479, 'finished_later_seconds' => 4350], $this->row($timeId));
    }

    public function testAnEditThatKeepsTheLimitChangesNoResult(): void
    {
        // Recorded with a limit its round no longer says - only a change of the round's limit moves it
        $timeId = $this->seedUnfinishedResult(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02, 479, round: $this->round(), secondsSpent: 5400, timeLimitSeconds: 5400)->id->toString();

        $this->changeLimit(60);

        self::assertSame(5400, $this->row($timeId)['time_limit_seconds']);
    }

    public function testFinishedResultsAndOtherRoundsAreUntouched(): void
    {
        $before = $this->database->fetchAllAssociative('SELECT id, seconds_to_solve, seconds_spent, time_limit_seconds FROM puzzle_solving_time WHERE pieces_placed IS NULL ORDER BY id');
        $otherRound = $this->entityManager->find(CompetitionRound::class, CompetitionRoundFixture::ROUND_CZECH_FINAL);
        self::assertNotNull($otherRound);
        $elsewhere = $this->seedUnfinishedResult(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_01, 400, round: $otherRound, secondsSpent: 5400)->id->toString();

        $this->changeLimit(75);

        self::assertSame($before, $this->database->fetchAllAssociative('SELECT id, seconds_to_solve, seconds_spent, time_limit_seconds FROM puzzle_solving_time WHERE pieces_placed IS NULL ORDER BY id'));
        self::assertSame(5400, $this->row($elsewhere)['time_limit_seconds']);
        self::assertNotNull($this->database->fetchOne('SELECT 1 FROM puzzle_solving_time WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_01]));
    }

    public function testAResultRemovedInTheSameUnitOfWorkIsNotFollowed(): void
    {
        // The results import deletes a team gone from the sheet in the same flush that changes the round's limit
        $kept = $this->seedUnfinishedResult(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02, 479, round: $this->round(), secondsSpent: 3600)->id->toString();
        $removed = $this->seedUnfinishedResult(PlayerFixture::PLAYER_ADMIN, PuzzleFixture::PUZZLE_500_02, 450, round: $this->round(), secondsSpent: 3600)->id->toString();
        $this->entityManager->clear();

        $removedTime = $this->entityManager->find(PuzzleSolvingTime::class, $removed);
        self::assertNotNull($removedTime);
        $this->entityManager->remove($removedTime);

        $round = $this->round();
        $round->edit(
            name: $round->name,
            minutesLimit: 75,
            startsAt: $round->startsAt,
            timezone: $round->displayTimezone(),
            badgeBackgroundColor: $round->badgeBackgroundColor,
            badgeTextColor: $round->badgeTextColor,
            category: $round->category,
        );

        $changed = self::getContainer()->get(UnfinishedResultsFollowRoundLimit::class)->follow($round);

        self::assertSame(1, $changed);
        self::assertSame(3600, $removedTime->timeLimitSeconds);
        $this->entityManager->flush();
        self::assertSame(4500, $this->row($kept)['time_limit_seconds']);
        self::assertFalse($this->database->fetchOne('SELECT 1 FROM puzzle_solving_time WHERE id = :id', ['id' => $removed]));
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
     * @return array{time_limit_seconds: null|int, seconds_spent: null|int, pieces_placed: null|int, finished_later_seconds: null|int}
     */
    private function row(string $timeId): array
    {
        /** @var false|array{time_limit_seconds: null|int, seconds_spent: null|int, pieces_placed: null|int, finished_later_seconds: null|int} $row */
        $row = $this->database->fetchAssociative(
            'SELECT time_limit_seconds, seconds_spent, pieces_placed, finished_later_seconds FROM puzzle_solving_time WHERE id = :id',
            ['id' => $timeId],
        );
        self::assertIsArray($row);

        return $row;
    }
}
