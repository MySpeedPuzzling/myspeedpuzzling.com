<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\SendEventReminders;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Results\PlayerNotification;
use SpeedPuzzling\Web\Services\Push\PushComposer;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\NotificationLook;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PushCategory;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * docs/features/event-reminders.md. The suite's now is Wednesday 14 October 2026, 14:00 in Prague.
 */
final class EventRemindersTest extends RoundRegistrationTestCase
{
    private const string EVENT_NAME = 'Czech National Championship 2024';

    protected function setUp(): void
    {
        parent::setUp();

        $this->byRound([]);
        $this->choose(self::REGULAR, [self::FIRST, self::SECOND]);
        $this->database->executeStatement('UPDATE competition_participant SET deleted_at = ' . TestClock::SQL_NOW . ' WHERE competition_id = ? AND player_id IS DISTINCT FROM ?', [self::EVENT, self::REGULAR]);
        $this->event("date_from = '2026-10-15', date_to = '2026-10-15', competitor_pages = true");
        $this->round(self::FIRST, "timezone = 'Europe/Prague', starts_at = '2026-10-15 08:00:00', day_known = true, start_time_known = true");
        $this->round(self::SECOND, "timezone = 'Europe/Prague', starts_at = '2026-10-15 12:00:00', day_known = true, start_time_known = true");
        $this->remind();
        self::assertSame([], $this->said());
    }

    public function testARoundIsToldAQuarterOfAnHourBeforeAndOnce(): void
    {
        $this->clockAt('2026-10-15 07:42:00');
        $this->remind();
        self::assertSame([], $this->said());

        $this->clockAt('2026-10-15 07:43:00');
        $this->table(self::FIRST, 14);
        $this->remind();
        $this->clockAt('2026-10-15 07:48:00');
        $this->remind();

        self::assertSame([self::EVENT_NAME . ': Final Round starts at 10:00. Your table: 14'], $this->said());

        $push = self::getContainer()->get(PushComposer::class)->forNotification($this->lines()[0], '018d0000-0000-7000-8000-0000000000aa', 'de');
        self::assertNotNull($push);
        self::assertSame('Deine Runde beginnt bald', $push->title);
        self::assertSame(self::EVENT_NAME . ': Final Round beginnt um 10:00. Dein Tisch: 14', $push->body);
        self::assertSame(PushCategory::RoundSoon, $push->category);
        self::assertStringNotContainsString('compete', $push->path);
    }

    public function testARoundPutOffIsToldAtItsNewTime(): void
    {
        $this->clockAt('2026-10-15 07:45:00');
        $this->remind();
        $this->round(self::FIRST, "starts_at = '2026-10-15 10:00:00'");
        $this->remind();
        // The line already there says the new time
        self::assertSame([self::EVENT_NAME . ': Final Round starts at 12:00'], $this->said());

        $this->clockAt('2026-10-15 09:45:00');
        $this->remind();
        self::assertCount(2, $this->said());
    }

    public function testTheStopwatchCountingDownSaysTheStart(): void
    {
        $this->round(self::FIRST, "stopwatch_status = 'scheduled', stopwatch_started_at = '2026-10-15 09:00:00'");

        $this->clockAt('2026-10-15 07:45:00');
        $this->remind();
        self::assertSame([], $this->said());

        $this->clockAt('2026-10-15 08:45:00');
        $this->remind();
        self::assertSame([self::EVENT_NAME . ': Final Round starts at 11:00'], $this->said());
    }

    public function testNobodyIsRemindedInVain(): void
    {
        $this->clockAt('2026-10-15 07:45:00');

        foreach (
            [
            ['UPDATE competition_round SET start_time_known = false WHERE id = ?', 'UPDATE competition_round SET start_time_known = true WHERE id = ?', self::FIRST],
            ['UPDATE competition_round SET day_known = false WHERE id = ?', 'UPDATE competition_round SET day_known = true WHERE id = ?', self::FIRST],
            ["UPDATE competition_round SET stopwatch_status = 'stopped' WHERE id = ?", 'UPDATE competition_round SET stopwatch_status = NULL WHERE id = ?', self::FIRST],
            ['UPDATE competition SET is_draft = true WHERE id = ?', 'UPDATE competition SET is_draft = false WHERE id = ?', self::EVENT],
            ["UPDATE competition_participant SET registration_status = 'waitlisted' WHERE id = ?", 'UPDATE competition_participant SET registration_status = NULL WHERE id = ?', $this->rowOf(self::REGULAR)],
            ['UPDATE competition_participant SET deleted_at = ' . TestClock::SQL_NOW . ' WHERE id = ?', 'UPDATE competition_participant SET deleted_at = NULL WHERE id = ?', $this->rowOf(self::REGULAR)],
            ] as [$break, $repair, $id]
        ) {
            $this->change($break, $id);
            $this->remind();
            self::assertSame([], $this->said(), $break);
            $this->change($repair, $id);
        }

        $this->remind();
        self::assertCount(1, $this->said(), 'and once all of it is right again');
    }

    public function testAnEventIsToldTheAfternoonBeforeAndOnce(): void
    {
        $this->clockAt('2026-10-14 13:00:00');
        $this->remind();
        $this->clockAt('2026-10-14 18:55:00');
        $this->remind();

        self::assertSame(['Get ready for ' . self::EVENT_NAME . ': Thursday 15 October at 10:00'], $this->said());

        $push = self::getContainer()->get(PushComposer::class)->forNotification($this->lines()[0], '018d0000-0000-7000-8000-0000000000aa', 'cs');
        self::assertNotNull($push);
        self::assertSame(PushCategory::EventTomorrow, $push->category);
        self::assertSame('Zítra máš akci', $push->title);
        self::assertStringContainsString('čtvrtek 15. října', $push->body);
    }

    public function testTheDayIsTheOneOfTheirOwnFirstRoundWhereTheEventIs(): void
    {
        // Theirs is on the day after the first day of the event, in the evening in Chicago - already the 17th in UTC
        $this->event("date_to = '2026-10-16'");
        $this->change('DELETE FROM competition_participant_round WHERE round_id = ?', self::FIRST);
        $this->round(self::SECOND, "timezone = 'America/Chicago', starts_at = '2026-10-17 01:00:00', start_time_known = false");

        $this->clockAt('2026-10-14 21:00:00');
        $this->remind();
        self::assertSame([], $this->said());

        $this->clockAt('2026-10-15 21:00:00');
        $this->remind();
        self::assertSame(['Get ready for ' . self::EVENT_NAME . ': Friday 16 October'], $this->said());
    }

    public function testAnEventWithoutRoundsHasItsDate(): void
    {
        $this->change('DELETE FROM competition_participant_round WHERE participant_id = ?', $this->rowOf(self::REGULAR));
        $this->change('UPDATE competition_round SET competition_id = (SELECT id FROM competition WHERE id <> competition_round.competition_id ORDER BY id LIMIT 1) WHERE competition_id = ?', self::EVENT);

        $this->clockAt('2026-10-14 13:00:00');
        $this->remind();

        self::assertSame(['Get ready for ' . self::EVENT_NAME . ': Thursday 15 October'], $this->said());
    }

    public function testAnOnlineEventIsToldWithoutAClock(): void
    {
        $this->event("is_online = true, date_from = '2027-03-10', date_to = '2027-03-10'");
        $this->round(self::FIRST, "starts_at = '2027-03-10 09:00:00'");
        $this->round(self::SECOND, "starts_at = '2027-03-10 12:00:00'");

        $this->clockAt('2027-03-09 14:00:00');
        $this->remind();
        $this->clockAt('2027-03-10 08:45:00');
        $this->remind();

        self::assertSame([self::EVENT_NAME . ': Final Round starts soon', 'Get ready for ' . self::EVENT_NAME . ': Wednesday 10 March'], $this->said());
    }

    /**
     * Their phone is their camera at the events of January and February 2027
     */
    public function testAnOnlineEventIsNotRemindedOfBeforeMarch(): void
    {
        $this->event('is_online = true');

        $this->clockAt('2026-10-14 13:00:00');
        $this->remind();
        $this->clockAt('2026-10-15 07:45:00');
        $this->remind();

        self::assertSame([], $this->said());
    }

    public function testSomebodyListedTwiceIsToldOnce(): void
    {
        $this->choose(self::ADMIN, [self::SECOND]);
        $this->change("UPDATE competition_participant SET player_id = '" . self::REGULAR . "' WHERE id = ?", $this->rowOf(self::ADMIN));
        self::assertSame(2, $this->database->fetchOne('SELECT COUNT(*) FROM competition_participant WHERE competition_id = ? AND player_id = ? AND deleted_at IS NULL', [self::EVENT, self::REGULAR]));

        foreach (['13:00:00', '13:05:00', '13:10:00'] as $time) {
            $this->clockAt('2026-10-14 ' . $time);
            $this->remind();
        }

        self::assertCount(1, $this->said());
    }

    /**
     * Numbers an organiser only prepares are not told: players see them on the competitor pages, or nowhere
     */
    public function testATableIsNamedOnlyWherePlayersSeeItOnTheSiteToo(): void
    {
        $this->table(self::FIRST, 14);
        $this->clockAt('2026-10-15 07:45:00');
        $this->remind();
        self::assertStringEndsWith('Your table: 14', $this->said()[0]);

        $this->event('competitor_pages = false');
        self::assertStringEndsWith('starts at 10:00', $this->said()[0]);

        $this->event('competitor_pages = true');
        $this->round(self::FIRST, 'table_numbers_off = true');
        self::assertStringEndsWith('starts at 10:00', $this->said()[0]);
    }

    /**
     * Its page is not found then
     */
    public function testTheLineIsGoneWhileTheEventIsNotPublic(): void
    {
        $this->clockAt('2026-10-15 07:45:00');
        $this->remind();

        $this->event('is_draft = true');
        self::assertSame([], $this->said());

        $this->event('is_draft = false');
        self::assertCount(1, $this->said());
    }

    public function testAnUnopenedReminderIsNoNewsAfterwards(): void
    {
        $this->clockAt('2026-10-15 07:45:00');
        $this->remind();
        self::assertNull($this->lines()[0]->readAt);

        $this->clockAt('2026-10-15 09:46:00');
        $this->remind();
        self::assertNotNull($this->lines()[0]->readAt);
    }

    public function testItStandsFirstOnlyWhileItIsNewAndStillToCome(): void
    {
        $this->clockAt('2026-10-14 13:00:00');
        $this->remind();
        $this->clockAt('2026-10-15 07:45:00');
        $this->remind();
        $this->database->executeStatement(
            "INSERT INTO notification (id, player_id, type, notified_at) VALUES (gen_uuid_v7(), ?, 'ModeratorRoleGranted', '2026-10-15 07:50:00')",
            [self::REGULAR],
        );
        $round = NotificationType::RoundStartsSoon;
        $event = NotificationType::EventTomorrow;
        $newer = NotificationType::ModeratorRoleGranted;

        self::assertSame([$round, $event, $newer], $this->orderAt('2026-10-15 07:55:00'), 'Both above what came after them');
        self::assertSame([$newer, $round, $event], $this->orderAt('2026-10-15 08:05:00'), 'The round has started: by their time');

        $this->database->executeStatement("UPDATE notification SET read_at = '2026-10-15 07:52:00' WHERE player_id = ? AND type = 'RoundStartsSoon'", [self::REGULAR]);
        self::assertSame([$event, $newer, $round], $this->orderAt('2026-10-15 07:55:00'), 'A read one: by its time');

        // An event without a round of theirs: until its day begins for the reader
        $this->database->executeStatement("UPDATE notification SET target_competition_round_id = NULL WHERE player_id = ? AND type = 'EventTomorrow'", [self::REGULAR]);
        self::assertSame([$round, $event, $newer], $this->orderAt('2026-10-14 21:30:00'));
        self::assertSame([$round, $newer, $event], $this->orderAt('2026-10-14 22:30:00'));
    }

    /**
     * @return list<null|NotificationType> the two reminders and the other row, as a look begun then shows them
     */
    private function orderAt(string $utc): array
    {
        $look = new NotificationLook(new DateTimeImmutable($utc . ' UTC'), new DateTimeZone('Europe/Prague'));
        $types = array_map(
            static fn (PlayerNotification $line): null|NotificationType => $line->notificationType,
            self::getContainer()->get(GetNotifications::class)->forPlayer(self::REGULAR, 50, look: $look),
        );

        return array_values(array_filter(
            $types,
            static fn (null|NotificationType $type): bool => in_array($type, [NotificationType::RoundStartsSoon, NotificationType::EventTomorrow, NotificationType::ModeratorRoleGranted], true),
        ));
    }

    private function clockAt(string $utc): void
    {
        $clock = self::getContainer()->get(ClockInterface::class);
        $clock->sleep((new DateTimeImmutable($utc . ' UTC'))->getTimestamp() - $clock->now()->getTimestamp());
    }

    private function remind(): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->messageBus->dispatch(new SendEventReminders());
    }

    private function event(string $set): void
    {
        $this->change("UPDATE competition SET {$set} WHERE id = ?", self::EVENT);
    }

    private function round(string $roundId, string $set): void
    {
        $this->change("UPDATE competition_round SET {$set} WHERE id = ?", $roundId);
    }

    private function table(string $roundId, int $number): void
    {
        $this->database->executeStatement('UPDATE competition_participant_round SET table_number = ? WHERE round_id = ? AND participant_id = ?', [$number, $roundId, $this->rowOf(self::REGULAR)]);
    }

    private function change(string $sql, string $id): void
    {
        self::assertGreaterThan(0, $this->database->executeStatement($sql, [$id]), $sql);
    }

    /**
     * @return list<PlayerNotification> the newest first
     */
    private function lines(): array
    {
        return array_values(array_filter(
            self::getContainer()->get(GetNotifications::class)->forPlayer(self::REGULAR, 50),
            static fn (PlayerNotification $line): bool => in_array($line->notificationType, [NotificationType::RoundStartsSoon, NotificationType::EventTomorrow], true),
        ));
    }

    /**
     * @return list<string> the sentences of the bell
     */
    private function said(): array
    {
        self::getContainer()->get(RequestStack::class)->push(Request::create('/en/notifications'));

        return array_map(static function (PlayerNotification $line): string {
            $row = new Crawler(self::getContainer()->get('twig')->render('notifications/_event.html.twig', ['notification' => $line, 'position' => 1, 'is_new' => false, 'social' => null]));
            self::assertStringStartsWith('/en/events/', (string) $row->filter('.ntf-sentence')->attr('href'));

            return $row->filter('.ntf-sentence')->text();
        }, $this->lines());
    }
}
