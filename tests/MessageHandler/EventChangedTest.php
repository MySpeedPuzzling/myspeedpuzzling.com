<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\AssignTableNumbers;
use SpeedPuzzling\Web\Message\SendEventReminders;
use SpeedPuzzling\Web\Message\TellEventChanges;
use SpeedPuzzling\Web\MessageHandler\TellEventChangesHandler;
use SpeedPuzzling\Web\Query\GetEventsOfPeopleNow;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\EventAsToldRepository;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Results\PlayerNotification;
use SpeedPuzzling\Web\Security\UserAccountProvider;
use SpeedPuzzling\Web\Services\Push\PushComposer;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PushCategory;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Throwable;

/**
 * docs/features/event-changed.md. The suite's now is Wednesday 14 October 2026, 14:00 in Prague; the two rounds are on
 * Tuesday 20 October at 10:00 and 14:00.
 */
final class EventChangedTest extends RoundRegistrationTestCase
{
    private const string EVENT_NAME = 'Czech National Championship 2024';

    private ClockInterface $clock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clock = self::getContainer()->get(ClockInterface::class);
        $this->byRound([]);
        $this->choose(self::REGULAR, [self::FIRST, self::SECOND]);
        $this->database->executeStatement('UPDATE competition_participant SET deleted_at = ' . TestClock::SQL_NOW . ' WHERE competition_id = ? AND player_id IS DISTINCT FROM ?', [self::EVENT, self::REGULAR]);
        $this->event("date_from = '2026-10-20', date_to = '2026-10-20', competitor_pages = true, location = 'Brno'");
        $this->round(self::FIRST, "timezone = 'Europe/Prague', starts_at = '2026-10-20 08:00:00', day_known = true, start_time_known = true");
        $this->round(self::SECOND, "timezone = 'Europe/Prague', starts_at = '2026-10-20 12:00:00', day_known = true, start_time_known = true");
        $this->look();
        self::assertSame([], $this->said(), 'What is there at the first look they know');
    }

    public function testAMovedStartIsToldOnceItIsQuiet(): void
    {
        $this->round(self::FIRST, "starts_at = '2026-10-20 08:30:00'");
        $this->look();
        $this->lookAt('2026-10-14 12:10:00');
        self::assertSame([], $this->said());

        // Still at it: the wait begins again
        $this->round(self::FIRST, "starts_at = '2026-10-20 08:45:00'");
        $this->lookAt('2026-10-14 12:15:00');
        $this->lookAt('2026-10-14 12:25:00');
        self::assertSame([], $this->said());

        $this->lookAt('2026-10-14 12:30:00');
        self::assertSame([self::EVENT_NAME . ': Final Round now starts at 10:45'], $this->said());

        $this->lookAt('2026-10-14 12:35:00');
        $this->lookAt('2026-10-14 13:35:00');
        self::assertCount(1, $this->said());
        self::assertSame(['2026-10-14 12:30:00'], $this->toldAt(), 'Once');

        $push = self::getContainer()->get(PushComposer::class)->forNotification($this->lines()[0], '018d0000-0000-7000-8000-0000000000aa', 'de');
        self::assertNotNull($push);
        self::assertSame('Bei deiner Veranstaltung hat sich etwas geändert', $push->title);
        self::assertSame(self::EVENT_NAME . ': Final Round hat eine neue Startzeit: 10:45', $push->body);
        self::assertSame(PushCategory::EventTomorrow, $push->category);
        self::assertSame('events', $push->category->androidChannel());
    }

    public function testAChangeTakenBackIsNoNews(): void
    {
        $this->round(self::FIRST, "starts_at = '2026-10-20 09:00:00'");
        $this->look();
        $this->round(self::FIRST, "starts_at = '2026-10-20 08:00:00'");
        $this->lookAt('2026-10-14 12:05:00');
        $this->lookAt('2026-10-14 13:00:00');

        self::assertSame([], $this->said());
    }

    public function testEverythingOfOneEditingIsOneLine(): void
    {
        $this->round(self::FIRST, "starts_at = '2026-10-21 08:30:00'");
        $this->look();
        $this->event("location = 'Sports hall, Olomouc'");
        $this->lookAt('2026-10-14 12:05:00');
        $this->lookAt('2026-10-14 12:20:00');

        self::assertSame([self::EVENT_NAME . ': Final Round is now on Wednesday 21 October at 10:30. New place: Sports hall, Olomouc'], $this->said());
    }

    /**
     * The words are made when the line is shown, and the next change moves the same line up
     */
    public function testTheLineSaysWhatIsTrueNowAndComesUpAgain(): void
    {
        $this->round(self::FIRST, "starts_at = '2026-10-20 08:30:00'");
        $this->toldAfter('2026-10-14 12:15:00');
        $this->round(self::FIRST, "starts_at = '2026-10-20 08:40:00'");
        self::assertSame([self::EVENT_NAME . ': Final Round now starts at 10:40'], $this->said());

        $this->event("location = 'Olomouc'");
        $this->lookAt('2026-10-14 12:20:00');
        $this->lookAt('2026-10-14 12:35:00');
        // The first line was not opened: it still says what it said
        self::assertSame([self::EVENT_NAME . ': Final Round now starts at 10:40. New place: Olomouc'], $this->said());
        self::assertSame(['2026-10-14 12:35:00'], $this->toldAt());

        $this->change("UPDATE notification SET read_at = '2026-10-14 12:36:00' WHERE player_id = ? AND type = 'EventChanged'", self::REGULAR);
        $this->round(self::SECOND, "starts_at = '2026-10-20 13:00:00'");
        $this->lookAt('2026-10-14 12:40:00');
        $this->lookAt('2026-10-14 12:55:00');
        self::assertSame([self::EVENT_NAME . ': Second round now starts at 15:00'], $this->said());
        self::assertNull($this->lines()[0]->readAt);
    }

    public function testATableIsNewsOnlyFromTheDayBefore(): void
    {
        $this->table(self::FIRST, 14);
        $this->look();
        $this->table(self::FIRST, 15);
        $this->lookAt('2026-10-14 12:05:00');
        $this->lookAt('2026-10-14 13:00:00');
        self::assertSame([], $this->said());

        $this->lookAt('2026-10-19 08:00:00');
        // Nobody is told a table the organiser has not shown before
        $this->table(self::SECOND, 3);
        $this->table(self::FIRST, 2);
        $this->round(self::FIRST, "table_labels = '[\"A 1\", \"B 3\"]'");
        $this->lookAt('2026-10-19 08:05:00');
        $this->lookAt('2026-10-19 08:20:00');
        self::assertSame([self::EVENT_NAME . ': Your table in Final Round is now B 3'], $this->said());

        // Seated anew: the numbers go and come
        $this->table(self::FIRST, null);
        $this->lookAt('2026-10-19 08:25:00');
        $this->table(self::FIRST, 1);
        $this->lookAt('2026-10-19 08:30:00');
        $this->lookAt('2026-10-19 08:45:00');
        self::assertSame([self::EVENT_NAME . ': Your table in Final Round is now A 1'], $this->said());
    }

    public function testATableThePlayersDoNotSeeOnTheSiteIsNotTold(): void
    {
        $this->event('competitor_pages = false');
        $this->table(self::FIRST, 14);
        $this->lookAt('2026-10-19 08:00:00');
        $this->table(self::FIRST, 15);
        $this->toldAfter('2026-10-19 08:15:00');

        self::assertSame([], $this->said());
    }

    /**
     * One boot for all of them, each taken back
     */
    public function testNoNews(): void
    {
        foreach (self::noNews() as $what => [$before, $after]) {
            $this->database->beginTransaction();
            $this->sql([...$before, 'DELETE FROM event_as_told']);
            $this->clockAt('2026-10-14 12:00:00');
            $this->look();
            $this->sql($after);
            $this->toldAfter('2026-10-14 13:00:00');
            self::assertSame([], $this->said(), $what);
            $this->database->rollBack();
        }

        $this->round(self::FIRST, "starts_at = '2026-10-20 09:00:00'");
        $this->clockAt('2026-10-14 12:00:00');
        $this->toldAfter('2026-10-14 13:00:00');
        self::assertCount(1, $this->said(), 'The same way something is told');
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    private static function noNews(): iterable
    {
        $first = " WHERE id = '" . self::FIRST . "'";
        $event = " WHERE id = '" . self::EVENT . "'";
        $rounds = " WHERE competition_id = '" . self::EVENT . "'";

        yield 'the time was never known' => [["UPDATE competition_round SET start_time_known = false{$first}"], ["UPDATE competition_round SET start_time_known = true, starts_at = '2026-10-20 07:00:00'{$first}"]];
        yield 'the day was never known' => [["UPDATE competition_round SET day_known = false{$first}"], ["UPDATE competition_round SET day_known = true, starts_at = '2026-10-22 07:00:00'{$first}"]];
        yield 'the time is not known any more' => [[], ["UPDATE competition_round SET start_time_known = false{$first}"]];
        yield 'a few minutes' => [[], ["UPDATE competition_round SET starts_at = '2026-10-20 08:04:00'{$first}"]];
        yield 'far away' => [["UPDATE competition_round SET starts_at = '2026-11-30 08:00:00'{$rounds}", "UPDATE competition SET date_from = '2026-11-30', date_to = '2026-11-30'{$event}"], ["UPDATE competition_round SET starts_at = '2026-12-01 09:00:00'{$rounds}", "UPDATE competition SET location = 'Olomouc'{$event}"]];
        yield 'over' => [[], ["UPDATE competition_round SET starts_at = '2026-10-14 08:00:00'{$first}"]];
        yield 'the clock in the hall says it' => [[], ["UPDATE competition_round SET stopwatch_status = 'scheduled', stopwatch_started_at = '2026-10-20 08:10:00'{$first}"]];
        yield 'the same place, more exactly' => [[], ["UPDATE competition SET location = 'Hall 3, BRNO'{$event}"]];
        yield 'no place any more' => [[], ["UPDATE competition SET location = NULL{$event}"]];
        yield 'the zone was wrong, the clock on the wall is the same' => [[], ["UPDATE competition_round SET timezone = 'Europe/London', starts_at = '2026-10-20 09:00:00'{$first}"]];
        yield 'a draft' => [[], ["UPDATE competition SET is_draft = true, location = 'Olomouc'{$event}"]];
        yield 'not going any more' => [[], ["UPDATE competition_participant SET deleted_at = '2026-10-14 12:00:00'{$rounds}", "UPDATE competition SET location = 'Olomouc'{$event}"]];
        yield 'on the waitlist' => [[], ["UPDATE competition_participant SET registration_status = 'waitlisted'{$rounds}", "UPDATE competition SET location = 'Olomouc'{$event}"]];
        yield 'online, before March 2027' => [[], ["UPDATE competition SET is_online = true{$event}", "UPDATE competition_round SET starts_at = '2026-10-20 09:00:00'{$first}"]];
        yield 'another round of theirs' => [["DELETE FROM competition_participant_round WHERE round_id = '" . self::SECOND . "'"], ["INSERT INTO competition_participant_round (id, participant_id, round_id) SELECT gen_uuid_v7(), participant_id, '" . self::SECOND . "' FROM competition_participant_round WHERE round_id = '" . self::FIRST . "'"]];
        yield 'a round that is not theirs' => [["DELETE FROM competition_participant_round WHERE round_id = '" . self::SECOND . "'"], ["UPDATE competition_round SET starts_at = '2026-10-20 14:00:00' WHERE id = '" . self::SECOND . "'"]];
    }

    /**
     * What an organiser does while nobody sees the event is no news when it is public again
     */
    public function testWhatHappenedInADraftIsNotToldAfterwards(): void
    {
        $this->event('is_draft = true');
        $this->look();
        $this->round(self::FIRST, "starts_at = '2026-10-20 09:00:00'");
        $this->lookAt('2026-10-14 12:05:00');
        $this->event('is_draft = false');
        $this->lookAt('2026-10-14 12:10:00');
        $this->lookAt('2026-10-14 13:00:00');
        self::assertSame([], $this->said());

        $this->round(self::FIRST, "starts_at = '2026-10-20 10:00:00'");
        $this->lookAt('2026-10-14 13:05:00');
        $this->lookAt('2026-10-14 13:20:00');
        self::assertCount(1, $this->said());
    }

    /**
     * The one people most need to hear of
     */
    public function testAnEventPutOffByMonthsAndOneBroughtNearAreTold(): void
    {
        $this->round(self::FIRST, "starts_at = '2027-01-20 09:00:00'");
        $this->toldAfter('2026-10-14 12:15:00');
        self::assertSame([self::EVENT_NAME . ': Final Round is now on Wednesday 20 January at 10:00'], $this->said());

        $this->round(self::FIRST, "starts_at = '2026-10-23 08:00:00'");
        $this->lookAt('2026-10-14 12:20:00');
        $this->lookAt('2026-10-14 12:35:00');
        self::assertSame([self::EVENT_NAME . ': Final Round is now on Friday 23 October at 10:00'], $this->said());
    }

    public function testSomebodyInNoRoundHearsOfTheDayOfTheEvent(): void
    {
        $this->change('DELETE FROM competition_participant_round WHERE participant_id = ?', $this->rowOf(self::REGULAR));
        $this->change('UPDATE competition_round SET competition_id = (SELECT id FROM competition WHERE id <> competition_round.competition_id ORDER BY id LIMIT 1) WHERE competition_id = ?', self::EVENT);
        $this->look();
        $this->event("date_from = '2026-10-27', date_to = '2026-10-27'");
        $this->toldAfter('2026-10-14 12:20:00');

        self::assertSame([self::EVENT_NAME . ': New day: Tuesday 27 October'], $this->said());
    }

    public function testInTheNightOnlyWhatCannotWaitIsTold(): void
    {
        $this->lookAt('2026-10-14 20:00:00');
        $this->event("location = 'Olomouc'");
        $this->lookAt('2026-10-14 20:05:00');
        $this->lookAt('2026-10-15 05:55:00');
        self::assertSame([], $this->said());
        $this->lookAt('2026-10-15 06:00:00');
        self::assertCount(1, $this->said());

        $this->lookAt('2026-10-19 21:00:00');
        $this->round(self::FIRST, "starts_at = '2026-10-20 07:00:00'");
        $this->lookAt('2026-10-19 21:05:00');
        $this->lookAt('2026-10-19 21:20:00');
        self::assertStringContainsString('Final Round now starts at 09:00', $this->said()[0]);
    }

    public function testRightBeforeTheRoundNobodyWaits(): void
    {
        $this->lookAt('2026-10-20 07:30:00');
        $this->round(self::FIRST, "starts_at = '2026-10-20 09:00:00'");
        $this->lookAt('2026-10-20 07:45:00');

        self::assertSame([self::EVENT_NAME . ': Final Round now starts at 11:00'], $this->said());
    }

    /**
     * "Your round starts soon" with the new time and the new table is enough
     */
    public function testWhatAReminderSaysIsNotToldAgain(): void
    {
        $this->table(self::FIRST, 14);
        $this->lookAt('2026-10-20 07:00:00');
        $this->round(self::FIRST, "starts_at = '2026-10-20 07:30:00'");
        $this->table(self::FIRST, 15);
        $this->clockAt('2026-10-20 07:15:00');
        $this->messageBus->dispatch(new SendEventReminders());
        $this->look();
        $this->lookAt('2026-10-20 07:20:00');

        self::assertSame([], $this->said());
        self::assertSame(1, $this->database->fetchOne("SELECT COUNT(*) FROM notification WHERE type = 'RoundStartsSoon' AND player_id = ?", [self::REGULAR]));
    }

    public function testWhoeverChangesItThemselvesIsNotTold(): void
    {
        $this->table(self::FIRST, 14);
        $this->choose(self::FAVORITES, [self::FIRST]);
        $this->lookAt('2026-10-19 08:00:00');

        $userId = $this->database->fetchOne('SELECT user_id FROM player WHERE id = ?', [self::REGULAR]);
        self::assertIsString($userId);
        $account = self::getContainer()->get(UserAccountProvider::class)->loadUserByIdentifier($userId);
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($account, 'main', $account->getRoles()));
        $entry = $this->database->fetchOne('SELECT id FROM competition_participant_round WHERE round_id = ? AND participant_id = ?', [self::FIRST, $this->rowOf(self::REGULAR)]);
        $other = $this->database->fetchOne('SELECT id FROM competition_participant_round WHERE round_id = ? AND participant_id = ?', [self::FIRST, $this->rowOf(self::FAVORITES)]);
        self::assertIsString($entry);
        self::assertIsString($other);
        $this->seat([$entry => [14, 15], $other => [null, 3]]);
        $this->lookAt('2026-10-19 08:05:00');
        $this->seat([$other => [3, 4]]);
        self::getContainer()->get(TokenStorageInterface::class)->setToken(null);
        $this->lookAt('2026-10-19 08:10:00');
        $this->lookAt('2026-10-19 08:25:00');

        self::assertSame([], $this->said());
        self::assertSame([self::EVENT_NAME . ': Your table is now 4'], $this->said(self::FAVORITES), 'Everybody else is');
    }

    public function testAnOnlineEventIsToldWithoutAClock(): void
    {
        $this->event("is_online = true, date_from = '2027-03-10', date_to = '2027-03-10'");
        $this->round(self::FIRST, "starts_at = '2027-03-10 09:00:00'");
        $this->round(self::SECOND, "starts_at = '2027-03-10 12:00:00'");
        $this->lookAt('2027-03-02 10:00:00');
        $this->round(self::FIRST, "starts_at = '2027-03-10 10:00:00'");
        $this->toldAfter('2027-03-02 10:20:00');

        self::assertSame([self::EVENT_NAME . ': Final Round has a new time'], $this->said());
    }

    public function testTheLineIsGoneWhileTheEventIsNotPublicAndNoNewsAfterwards(): void
    {
        $this->event("location = 'Olomouc'");
        $this->toldAfter('2026-10-14 12:15:00');
        $this->event('is_draft = true');
        self::assertSame([], $this->said());
        $this->event('is_draft = false');
        self::assertNull($this->lines()[0]->readAt);

        $this->lookAt('2026-10-22 08:00:00');
        self::assertNotNull($this->lines()[0]->readAt);
    }

    public function testARoundThatIsGoneLeavesAGeneralLine(): void
    {
        $this->round(self::FIRST, "starts_at = '2026-10-20 08:30:00'");
        $this->toldAfter('2026-10-14 12:15:00');
        $this->change('DELETE FROM competition_participant_round WHERE round_id = ?', self::FIRST);

        self::assertSame([self::EVENT_NAME . ": Something changed. The event's page says how it is now"], $this->said());
    }

    public function testWhatAnOrganiserTypedStaysText(): void
    {
        $this->database->executeStatement('UPDATE competition SET location = ? WHERE id = ?', ['Hall <b onclick="x">&amp; %event%', self::EVENT]);
        $this->toldAfter('2026-10-14 12:15:00');

        self::assertSame([self::EVENT_NAME . ': New place: Hall <b onclick="x">&amp; %event%'], $this->said());
    }

    public function testManyChangesStillFitAPhone(): void
    {
        $this->table(self::FIRST, 1);
        $this->table(self::SECOND, 2);
        $this->lookAt('2026-10-19 08:00:00');
        $this->round(self::FIRST, "starts_at = '2026-10-20 08:30:00'");
        $this->round(self::SECOND, "starts_at = '2026-10-20 12:30:00'");
        $this->table(self::FIRST, 3);
        $this->event("location = 'Olomouc'");
        $this->lookAt('2026-10-19 08:05:00');
        $this->lookAt('2026-10-19 08:20:00');

        self::assertSame([self::EVENT_NAME . ": Final Round now starts at 10:30. Second round now starts at 14:30. There is more new on the event's page"], $this->said());
    }

    public function testWhatCannotBeReadOfOnePersonStopsNobodyElse(): void
    {
        $this->choose(self::FAVORITES, [self::FIRST]);
        $this->look();
        // The one who is read first
        $this->sql(["UPDATE event_as_told SET known = known || '{\"rounds\": 7}' WHERE player_id = '" . self::REGULAR . "' AND competition_id = '" . self::EVENT . "'"]);
        $this->round(self::FIRST, "starts_at = '2026-10-20 08:30:00'");
        $this->toldAfter('2026-10-14 12:20:00');

        self::assertSame([], $this->lines());
        self::assertSame([self::EVENT_NAME . ': Final Round now starts at 10:30'], $this->said(self::FAVORITES));
        self::assertSame('7', $this->database->fetchOne("SELECT known ->> 'rounds' FROM event_as_told WHERE player_id = ? AND competition_id = ?", [self::REGULAR, self::EVENT]), 'As it was');
        self::assertTrue(self::getContainer()->get(EntityManagerInterface::class)->isOpen());

        // Said once, not with every run
        $log = new BufferingLogger();
        $container = self::getContainer();
        $handler = new TellEventChangesHandler(
            $container->get(GetEventsOfPeopleNow::class),
            $container->get(EventAsToldRepository::class),
            $container->get(NotificationRepository::class),
            $container->get(CompetitionParticipantRepository::class),
            $this->clock,
            new ArrayAdapter(),
            $log,
        );
        $handler(new TellEventChanges());
        $handler(new TellEventChanges());
        /** @var list<array{string, string, array{exception: mixed, competitionIds: mixed}}> $said */
        $said = $log->cleanLogs();
        self::assertCount(1, $said);
        self::assertSame('warning', $said[0][0]);
        self::assertInstanceOf(Throwable::class, $said[0][2]['exception']);
        self::assertSame([self::EVENT], $said[0][2]['competitionIds']);
    }

    /**
     * @param array<string, array{null|int, int}> $seats entry id => from, to
     */
    private function seat(array $seats): void
    {
        $this->messageBus->dispatch(new AssignTableNumbers(self::EVENT, self::FIRST, array_map(
            static fn (string $entry, array $numbers): array => ['entry' => RoundEntryRef::participantRound($entry)->toString(), 'from' => $numbers[0], 'number' => $numbers[1]],
            array_keys($seats),
            $seats,
        )));
    }

    /**
     * Noticed at once, looked at again then
     */
    private function toldAfter(string $utc): void
    {
        $this->look();
        $this->lookAt($utc);
    }

    private function lookAt(string $utc): void
    {
        $this->clockAt($utc);
        $this->look();
    }

    private function look(): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->messageBus->dispatch(new TellEventChanges());
    }

    private function clockAt(string $utc): void
    {
        // Also back: sleep() does not
        self::assertInstanceOf(MockClock::class, $this->clock);
        $this->clock->modify($utc . ' UTC');
    }

    private function event(string $set): void
    {
        $this->change("UPDATE competition SET {$set} WHERE id = ?", self::EVENT);
    }

    private function round(string $roundId, string $set): void
    {
        $this->change("UPDATE competition_round SET {$set} WHERE id = ?", $roundId);
    }

    private function table(string $roundId, null|int $number): void
    {
        $this->database->executeStatement('UPDATE competition_participant_round SET table_number = ? WHERE round_id = ? AND participant_id = ?', [$number, $roundId, $this->rowOf(self::REGULAR)]);
    }

    private function change(string $sql, string $id): void
    {
        self::assertGreaterThan(0, $this->database->executeStatement($sql, [$id]), $sql);
    }

    /**
     * @param list<string> $statements
     */
    private function sql(array $statements): void
    {
        foreach ($statements as $statement) {
            self::assertGreaterThan(0, $this->database->executeStatement($statement), $statement);
        }
    }

    /**
     * @return list<PlayerNotification>
     */
    private function lines(string $playerId = self::REGULAR): array
    {
        return array_values(array_filter(
            self::getContainer()->get(GetNotifications::class)->forPlayer($playerId, 50),
            static fn (PlayerNotification $line): bool => $line->notificationType === NotificationType::EventChanged,
        ));
    }

    /**
     * @return list<string>
     */
    private function toldAt(): array
    {
        return array_map(static fn (PlayerNotification $line): string => $line->notifiedAt->format('Y-m-d H:i:s'), $this->lines());
    }

    /**
     * @return list<string> the sentences of the bell
     */
    private function said(string $playerId = self::REGULAR): array
    {
        self::getContainer()->get(RequestStack::class)->push(Request::create('/en/notifications'));

        return array_map(static function (PlayerNotification $line): string {
            $row = new Crawler(self::getContainer()->get('twig')->render('notifications/_event.html.twig', ['notification' => $line, 'position' => 1, 'is_new' => false, 'social' => null]));
            self::assertCount(1, $row->filter('[data-testid="event-changed-notification"]'));
            self::assertStringStartsWith('/en/events/', (string) $row->filter('.ntf-sentence')->attr('href'));

            return $row->filter('.ntf-sentence')->text();
        }, $this->lines($playerId));
    }
}
