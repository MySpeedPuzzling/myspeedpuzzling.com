<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Repository;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\DBAL\Exception\DriverException;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The lock a save takes on a round whose time limit a player types (CompetitionRoundRepository::lockForChange(),
 * unfinished-results-plan.md "Typed time limit") must never make anybody else's add or edit wait: it is
 * `FOR NO KEY UPDATE`, which the `FOR KEY SHARE` of a foreign key check does not wait for - `FOR UPDATE` would. It still
 * keeps out a second fill of the same round (or the organiser's round edit) until the save commits.
 *
 * A second session on the same database (the test's own connection holds the lock inside its transaction), with
 * `lock_timeout` 1 s: waiting = SQLSTATE 55P03.
 */
final class RoundLockKeepsAddsFlowingTest extends KernelTestCase
{
    private const string ROUND = CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION;

    public function testAnotherSaveOfATimeInTheRoundDoesNotWaitButASecondFillDoes(): void
    {
        self::bootKernel();
        $repository = self::getContainer()->get(CompetitionRoundRepository::class);
        $own = self::getContainer()->get(Connection::class);
        // As in a handler: the lock is held until the transaction ends
        $own->beginTransaction();
        $repository->lockForChange($repository->get(self::ROUND));

        $other = $this->anotherSession($own);

        try {
            // Every add/edit of a time linked to the round checks its foreign key (FOR KEY SHARE on the round)
            $other->beginTransaction();
            $other->executeStatement(
                'CREATE TEMPORARY TABLE copied ON COMMIT DROP AS SELECT * FROM puzzle_solving_time WHERE competition_round_id = :round LIMIT 1',
                ['round' => self::ROUND],
            );
            $other->executeStatement('UPDATE copied SET id = gen_uuid_v7()');
            $inserted = $other->executeStatement('INSERT INTO puzzle_solving_time SELECT * FROM copied');
            self::assertSame(1, $inserted, 'A time of the round saved while the round was locked - without waiting');
            $other->rollBack();

            // ... while a second fill of the same round (or the organiser's round edit) waits for the save to commit
            $other->beginTransaction();

            try {
                $other->executeQuery('SELECT 1 FROM competition_round WHERE id = :id FOR NO KEY UPDATE', ['id' => self::ROUND]);
                self::fail('The round was not locked');
            } catch (DriverException $exception) {
                // Waited and was cut by lock_timeout (55P03 lock_not_available) - as it should
                self::assertSame('55P03', $exception->getSQLState());
            }

            $other->rollBack();
        } finally {
            $other->close();
            $own->rollBack();
        }
    }

    /**
     * The control: what `FOR UPDATE` (Doctrine's PESSIMISTIC_WRITE) would have done - the same save waits
     */
    public function testUnderForUpdateTheSameSaveWouldWait(): void
    {
        self::bootKernel();
        $own = self::getContainer()->get(Connection::class);
        $own->beginTransaction();
        $own->executeQuery('SELECT 1 FROM competition_round WHERE id = :id FOR UPDATE', ['id' => self::ROUND]);

        $other = $this->anotherSession($own);

        try {
            $other->beginTransaction();
            $other->executeStatement(
                'CREATE TEMPORARY TABLE copied ON COMMIT DROP AS SELECT * FROM puzzle_solving_time WHERE competition_round_id = :round LIMIT 1',
                ['round' => self::ROUND],
            );
            $other->executeStatement('UPDATE copied SET id = gen_uuid_v7()');

            try {
                $other->executeStatement('INSERT INTO puzzle_solving_time SELECT * FROM copied');
                self::fail('The foreign key check did not wait for FOR UPDATE');
            } catch (DriverException $exception) {
                self::assertSame('55P03', $exception->getSQLState());
            }

            $other->rollBack();
        } finally {
            $other->close();
            $own->rollBack();
        }
    }

    /**
     * A second session on the database the test's own connection uses (never the URL in the environment: ParaTest
     * workers run on clones), lock waits cut after 1 s
     */
    private function anotherSession(Connection $own): Connection
    {
        $databaseUrl = $_SERVER['DATABASE_URL'] ?? null;
        self::assertIsString($databaseUrl);
        $database = $own->fetchOne('SELECT current_database()');
        self::assertIsString($database);

        $params = (new DsnParser(['postgres' => 'pdo_pgsql', 'postgresql' => 'pdo_pgsql', 'pgsql' => 'pdo_pgsql']))->parse($databaseUrl);
        $params['dbname'] = $database;
        $other = DriverManager::getConnection($params);
        $other->executeStatement("SET lock_timeout = '1s'");

        // The fixture round is committed - the other session sees it
        self::assertSame(1, $other->fetchOne('SELECT 1 FROM competition_round WHERE id = :id', ['id' => self::ROUND]));

        return $other;
    }
}
