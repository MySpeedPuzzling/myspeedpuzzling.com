<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Exceptions\TooManyStopwatchPeople;
use SpeedPuzzling\Web\Message\AddStopwatchPeople;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\PrepareStopwatch;
use SpeedPuzzling\Web\Message\RemoveStopwatchPerson;
use SpeedPuzzling\Web\Message\ResetStopwatch;
use SpeedPuzzling\Web\Message\SetStopwatchBackToZero;
use SpeedPuzzling\Web\Query\GetStopwatchPeople;
use SpeedPuzzling\Web\Results\StopwatchPersonOnList;
use SpeedPuzzling\Web\Services\PuzzlersGrouping;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\StopwatchFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

/**
 * A stopwatch for several people: prepared with them, more added, somebody taken off, and back to 0:00 with everybody
 */
final class StopwatchPeopleHandlersTest extends KernelTestCase
{
    private const string OWNER = PlayerFixture::PLAYER_REGULAR_USER_ID;
    private const string SOMEBODY_ELSE = PlayerFixture::PLAYER_WITH_STRIPE_USER_ID;

    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testPreparedWithPeopleItDoesNotRunAndASecondTapPreparesNoOther(): void
    {
        $id = Uuid::uuid7();
        $people = [$this->code(PlayerFixture::PLAYER_WITH_STRIPE), 'Quiet Guest, Aunt Zoe', $this->code(PlayerFixture::PLAYER_REGULAR), '#nobodyhasthis', '#', ' '];

        for ($tap = 0; $tap < 2; $tap++) {
            $this->dispatch(new PrepareStopwatch($id, self::OWNER, PuzzleFixture::PUZZLE_500_02, $people));
        }

        self::assertSame(
            ['player_id' => PlayerFixture::PLAYER_REGULAR, 'puzzle_id' => PuzzleFixture::PUZZLE_500_02, 'status' => 'not_started', 'laps' => '[]'],
            $this->stored($id),
        );
        // Read as the add form reads them: an unknown code is a guest, the owner is not on their own list
        self::assertSame([$this->code(PlayerFixture::PLAYER_WITH_STRIPE), 'Quiet Guest', 'Aunt Zoe', 'nobodyhasthis'], $this->people($id));

        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new PrepareStopwatch($id, self::SOMEBODY_ELSE, null, ['Stranger'])));
        self::assertCount(4, $this->people($id));
    }

    public function testSomebodyIsAddedOnceWhetherItRunsOrNot(): void
    {
        foreach ([StopwatchFixture::STOPWATCH_RUNNING, StopwatchFixture::STOPWATCH_PAUSED] as $stopwatch) {
            $id = Uuid::fromString($stopwatch);
            $before = $this->stored($id);

            $this->dispatch(new AddStopwatchPeople($id, self::OWNER, ['Žofie', $this->code(PlayerFixture::PLAYER_ADMIN)]));
            $this->dispatch(new AddStopwatchPeople($id, self::OWNER, ['zofie ', strtolower($this->code(PlayerFixture::PLAYER_ADMIN)), 'Ben']));

            self::assertSame(['Žofie', $this->code(PlayerFixture::PLAYER_ADMIN), 'Ben'], $this->people($id));
            self::assertSame($before, $this->stored($id), 'its time is not touched');

            self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new AddStopwatchPeople($id, self::SOMEBODY_ELSE, ['Stranger'])));
        }

        $this->database->executeStatement("UPDATE stopwatch SET status = 'finished' WHERE id = ?", [StopwatchFixture::STOPWATCH_PAUSED]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new AddStopwatchPeople(Uuid::fromString(StopwatchFixture::STOPWATCH_PAUSED), self::OWNER, ['Late'])));
        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new PrepareStopwatch(Uuid::fromString(StopwatchFixture::STOPWATCH_PAUSED), self::OWNER, null, ['Late'])));
    }

    public function testAsManyAsTheAddFormTakesAndNobodyWhenItIsOneMore(): void
    {
        $guests = array_map(static fn (int $number): string => 'Guest ' . $number, range(1, PuzzlersGrouping::MOST_CO_PUZZLERS));
        $id = Uuid::uuid7();

        self::assertInstanceOf(TooManyStopwatchPeople::class, $this->refused(new PrepareStopwatch($id, self::OWNER, null, [...$guests, 'One more'])));
        self::assertNull($this->stored($id));

        $this->dispatch(new PrepareStopwatch($id, self::OWNER, null, $guests));
        self::assertSame($guests, $this->people($id));

        self::assertInstanceOf(TooManyStopwatchPeople::class, $this->refused(new AddStopwatchPeople($id, self::OWNER, ['One more'])));
        $this->dispatch(new AddStopwatchPeople($id, self::OWNER, ['Guest 1']));
        self::assertSame($guests, $this->people($id));
    }

    public function testOnlyTheOwnerTakesSomebodyOff(): void
    {
        $id = Uuid::fromString(StopwatchFixture::STOPWATCH_PAUSED);
        $other = Uuid::fromString(StopwatchFixture::STOPWATCH_RUNNING);
        $this->dispatch(new AddStopwatchPeople($id, self::OWNER, ['Anna', 'Ben']));
        $anna = self::getContainer()->get(GetStopwatchPeople::class)->ofStopwatch($id->toString())[0]->personId;

        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new RemoveStopwatchPerson($id, self::SOMEBODY_ELSE, $anna)));
        $this->dispatch(new RemoveStopwatchPerson($other, self::OWNER, $anna));
        self::assertSame(['Anna', 'Ben'], $this->people($id), 'she is on the other list');

        $this->dispatch(new RemoveStopwatchPerson($id, self::OWNER, $anna));
        $this->dispatch(new RemoveStopwatchPerson($id, self::OWNER, $anna));
        self::assertSame(['Ben'], $this->people($id));

        $this->dispatch(new AddStopwatchPeople($id, self::OWNER, ['Anna']));
        self::assertSame(['Ben', 'Anna'], $this->people($id));
    }

    /** Their row is what will keep them from coming back by the code. For everybody else they are not there */
    public function testAPlayerTakenOutIsOffTheListUntilTheOwnerAddsThemAgain(): void
    {
        $id = Uuid::fromString(StopwatchFixture::STOPWATCH_PAUSED);
        $code = $this->code(PlayerFixture::PLAYER_ADMIN);
        $guests = array_map(static fn (int $number): string => 'Guest ' . $number, range(1, PuzzlersGrouping::MOST_CO_PUZZLERS - 1));
        $this->dispatch(new AddStopwatchPeople($id, self::OWNER, [$code, ...$guests]));
        $personId = self::getContainer()->get(GetStopwatchPeople::class)->ofStopwatch($id->toString())[0]->personId;
        $this->database->executeStatement('UPDATE stopwatch_person SET joined_at = added_at WHERE id = ?', [$personId]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $this->dispatch(new RemoveStopwatchPerson($id, self::OWNER, $personId));
        self::assertSame($guests, $this->people($id));
        self::assertSame(['gone' => true, 'removed_by_owner' => true, 'joined' => false], $this->person($personId));

        // Their place is free, and "Back to 0:00" does not forget who was taken out
        $this->dispatch(new AddStopwatchPeople($id, self::OWNER, ['Guest 15']));
        $this->dispatch(new SetStopwatchBackToZero($id, $new = Uuid::uuid7(), self::OWNER));
        self::assertSame([...$guests, 'Guest 15'], $this->people($new));
        self::assertSame(['gone' => true, 'removed_by_owner' => true, 'joined' => false], $this->person($personId));

        // One too many changes nobody, also not who is gone
        self::assertInstanceOf(TooManyStopwatchPeople::class, $this->refused(new AddStopwatchPeople($new, self::OWNER, [$code])));
        self::assertSame(['gone' => true, 'removed_by_owner' => true, 'joined' => false], $this->person($personId));

        $guest = self::getContainer()->get(GetStopwatchPeople::class)->ofStopwatch($new->toString())[0]->personId;
        $this->dispatch(new RemoveStopwatchPerson($new, self::OWNER, $guest));
        self::assertNull($this->person($guest), 'a name leaves nothing behind');

        $this->dispatch(new AddStopwatchPeople($new, self::OWNER, [$code]));
        self::assertSame([...array_slice($guests, 1), 'Guest 15', $code], $this->people($new));
        self::assertSame(['gone' => false, 'removed_by_owner' => false, 'joined' => false], $this->person($personId));
    }

    /** The owner's page still showed them: the × counts as much as on somebody who is there */
    public function testWhoLeftAndIsTakenOutAfterwardsIsTakenOut(): void
    {
        $id = Uuid::fromString(StopwatchFixture::STOPWATCH_PAUSED);
        $this->dispatch(new AddStopwatchPeople($id, self::OWNER, [$this->code(PlayerFixture::PLAYER_ADMIN)]));
        $personId = self::getContainer()->get(GetStopwatchPeople::class)->ofStopwatch($id->toString())[0]->personId;
        $this->database->executeStatement('UPDATE stopwatch_person SET gone_at = added_at WHERE id = ?', [$personId]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertSame([], $this->people($id));

        $this->dispatch(new RemoveStopwatchPerson($id, self::OWNER, $personId));

        self::assertSame(['gone' => true, 'removed_by_owner' => true, 'joined' => false], $this->person($personId));
    }

    public function testWhoJoinedAndLeftIsNotInItAgainJustByBeingAdded(): void
    {
        $id = Uuid::fromString(StopwatchFixture::STOPWATCH_PAUSED);
        $code = $this->code(PlayerFixture::PLAYER_ADMIN);
        $this->dispatch(new AddStopwatchPeople($id, self::OWNER, [$code]));
        $personId = self::getContainer()->get(GetStopwatchPeople::class)->ofStopwatch($id->toString())[0]->personId;
        $this->database->executeStatement('UPDATE stopwatch_person SET joined_at = added_at, gone_at = added_at WHERE id = ?', [$personId]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $this->dispatch(new AddStopwatchPeople($id, self::OWNER, [$code]));

        self::assertSame([$code], $this->people($id));
        self::assertSame(['gone' => false, 'removed_by_owner' => false, 'joined' => false], $this->person($personId));
    }

    public function testThePeopleOfAllStopwatchesInOneGo(): void
    {
        $this->dispatch(new AddStopwatchPeople(Uuid::fromString(StopwatchFixture::STOPWATCH_PAUSED), self::OWNER, ['Anna', 'Ben']));
        $this->dispatch(new PrepareStopwatch($prepared = Uuid::uuid7(), self::OWNER, null, ['Clara']));

        $people = self::getContainer()->get(GetStopwatchPeople::class)->ofStopwatches([StopwatchFixture::STOPWATCH_RUNNING, StopwatchFixture::STOPWATCH_PAUSED, $prepared->toString()]);

        self::assertEquals(
            [StopwatchFixture::STOPWATCH_PAUSED => ['Anna', 'Ben'], $prepared->toString() => ['Clara']],
            array_map(static fn (array $list): array => array_column($list, 'label'), $people),
        );
    }

    public function testBackToZeroKeepsPuzzleNameAndPeopleUnderANewId(): void
    {
        $old = Uuid::fromString(StopwatchFixture::STOPWATCH_PAUSED);
        $new = Uuid::uuid7();
        $this->database->executeStatement("UPDATE stopwatch SET name = 'Kitchen table' WHERE id = ?", [$old->toString()]);
        $this->dispatch(new AddStopwatchPeople($old, self::OWNER, ['Anna', $this->code(PlayerFixture::PLAYER_ADMIN)]));

        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new SetStopwatchBackToZero($old, $new, self::SOMEBODY_ELSE)));
        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new SetStopwatchBackToZero($old, $old, self::OWNER)));
        self::assertNotNull($this->stored($old));

        // The second time its answer was lost
        $this->dispatch(new SetStopwatchBackToZero($old, $new, self::OWNER));
        $this->dispatch(new SetStopwatchBackToZero($old, $new, self::OWNER));

        self::assertNull($this->stored($old));
        self::assertSame(
            ['player_id' => PlayerFixture::PLAYER_REGULAR, 'puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'status' => 'not_started', 'laps' => '[]'],
            $this->stored($new),
        );
        self::assertSame('Kitchen table', $this->database->fetchOne('SELECT name FROM stopwatch WHERE id = ?', [$new->toString()]));
        self::assertSame(['Anna', $this->code(PlayerFixture::PLAYER_ADMIN)], $this->people($new));

        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new SetStopwatchBackToZero(Uuid::fromString(StopwatchFixture::STOPWATCH_RUNNING), $new, self::SOMEBODY_ELSE)));
    }

    public function testTheListGoesWithItsStopwatch(): void
    {
        $id = Uuid::fromString(StopwatchFixture::STOPWATCH_PAUSED);
        $this->dispatch(new AddStopwatchPeople($id, self::OWNER, ['Anna']));

        $this->dispatch(new ResetStopwatch($id, self::OWNER));

        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM stopwatch_person'));
    }

    public function testADeletedAccountLeavesTheListAndTakesItsOwnAlong(): void
    {
        $kept = Uuid::fromString(StopwatchFixture::STOPWATCH_PAUSED);
        $this->dispatch(new AddStopwatchPeople($kept, self::OWNER, ['Anna', $this->code(PlayerFixture::PLAYER_WITH_STRIPE)]));
        $gone = Uuid::uuid7();
        $this->dispatch(new PrepareStopwatch($gone, self::SOMEBODY_ELSE, null, [$this->code(PlayerFixture::PLAYER_REGULAR)]));

        $this->dispatch(new DeletePlayer(PlayerFixture::PLAYER_WITH_STRIPE));

        self::assertSame(['Anna'], $this->people($kept));
        self::assertNull($this->stored($gone));
        self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM stopwatch_person'));
    }

    private function dispatch(object $message): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch($message);
    }

    private function refused(object $message): Throwable
    {
        try {
            $this->dispatch($message);
        } catch (HandlerFailedException $exception) {
            return $exception->getPrevious() ?? $exception;
        } catch (Throwable $exception) {
            return $exception;
        }

        self::fail('It was taken');
    }

    /**
     * @return null|array<string, mixed>
     */
    private function stored(UuidInterface $id): null|array
    {
        $row = $this->database->fetchAssociative('SELECT player_id, puzzle_id, status, laps::text AS laps FROM stopwatch WHERE id = ?', [$id->toString()]);

        return $row === false ? null : $row;
    }

    /**
     * @return null|array<string, mixed>
     */
    private function person(string $personId): null|array
    {
        $row = $this->database->fetchAssociative('SELECT gone_at IS NOT NULL AS gone, removed_by_owner, joined_at IS NOT NULL AS joined FROM stopwatch_person WHERE id = ?', [$personId]);

        return $row === false ? null : $row;
    }

    /**
     * @return list<string>
     */
    private function people(UuidInterface $id): array
    {
        return array_map(static fn (StopwatchPersonOnList $person): string => $person->value, self::getContainer()->get(GetStopwatchPeople::class)->ofStopwatch($id->toString()));
    }

    private function code(string $playerId): string
    {
        $code = $this->database->fetchOne('SELECT code FROM player WHERE id = ?', [$playerId]);
        self::assertIsString($code);

        return '#' . strtoupper($code);
    }
}
