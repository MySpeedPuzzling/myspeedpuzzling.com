<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Repository\ChatMessageRepository;
use SpeedPuzzling\Web\Services\FirstTry\FirstTryAssessor;
use SpeedPuzzling\Web\Services\MercureNotifier;
use SpeedPuzzling\Web\Services\PlayersToday;
use SpeedPuzzling\Web\Services\ReadersClock;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\FirstTryScenario;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\TestingViewer;
use SpeedPuzzling\Web\Value\FirstTryEntry;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A clock time on a page is of whoever reads it, the running month of the player the page is about
 * (docs/features/player-timezone.md). Los Angeles and Auckland: never the same day as each other at these moments.
 */
final class ReadersClockTest extends WebTestCase
{
    private const string WEST = 'America/Los_Angeles';
    private const string EAST = 'Pacific/Auckland';

    private const string READER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string OTHER = PlayerFixture::PLAYER_WITH_FAVORITES;

    #[TestWith([self::WEST, 'cz', self::WEST])]
    #[TestWith([null, 'nz', self::EAST])]
    #[TestWith([null, null, 'Europe/Prague'])]
    public function testTheStoredZoneThenTheCountrysMainOneThenTheSites(null|string $timezone, null|string $country, string $expected): void
    {
        self::assertSame($expected, ReadersClock::of($timezone, $country)->getName());
    }

    /**
     * 03:30 UTC on 14 October; Auckland has its summer time since September, Los Angeles until November
     *
     * @return iterable<string, array{null|string, string, string, string}> zone, day, clock, the separator above it
     */
    public static function readers(): iterable
    {
        yield 'far west: still the 13th' => [self::WEST, '2026-10-13', '20:30', 'Today'];
        yield 'far east' => [self::EAST, '2026-10-14', '16:30', 'Today'];
        yield 'nobody knows: as the site prints' => [null, '2026-10-14', '05:30', 'Today'];
    }

    #[DataProvider('readers')]
    public function testAMessageIsOfTheReadersDayAndClockOnThePageAndLive(null|string $zone, string $day, string $clock, string $separator): void
    {
        $browser = $this->browserAt('2026-10-14 03:30:00');
        $this->zone(self::READER, $zone);
        // Never the sender's
        $this->zone(self::OTHER, $zone === self::WEST ? self::EAST : self::WEST);

        TestingLogin::asPlayer($browser, self::OTHER);
        $browser->request('POST', '/en/messages/' . ConversationFixture::CONVERSATION_MARKETPLACE . '/send', ['message' => 'Is it complete?'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html']);
        self::assertResponseIsSuccessful();

        // As the worker sends it to the open conversation (NotifyOnChatMessageSent)
        $container = self::getContainer();
        $messageId = $container->get(Connection::class)->fetchOne("SELECT id FROM chat_message WHERE content = 'Is it complete?'");
        self::assertIsString($messageId);
        $container->get(MercureNotifier::class)->notifyNewMessage($container->get(ChatMessageRepository::class)->get($messageId));
        $hub = $container->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        assert($hub instanceof NullMercureHub);
        $update = array_last($hub->getPublishedUpdates());
        self::assertSame(['/messages/' . ConversationFixture::CONVERSATION_MARKETPLACE . '/user/' . self::READER], $update?->getTopics());
        self::assertSame(1, preg_match('~<template>(.+)</template>~s', $update->getData(), $inside));
        $live = new Crawler($inside[1])->filter('.chat-row');
        self::assertSame($day, $live->attr('data-day'));
        self::assertStringContainsString($clock, $live->text());

        TestingLogin::asPlayer($browser, self::READER);
        $page = $browser->request('GET', '/en/messages/' . ConversationFixture::CONVERSATION_MARKETPLACE);
        self::assertResponseIsSuccessful();
        $row = $page->filter('#messages-container .chat-row')->last();
        self::assertSame($day, $row->attr('data-day'));
        self::assertStringContainsString($clock, $row->text());
        // The script compares a live message's day with it
        self::assertSame($day, $page->filter('[data-messaging-today-value]')->attr('data-messaging-today-value'));
        $last = $page->filter('#messages-container .chat-day')->last();
        self::assertSame([$day, $separator], [$last->attr('data-day'), $last->text()]);
    }

    /**
     * Saved at 06:30 UTC, looked at 08:30 UTC: midnight in Los Angeles was between them (07:00), in Auckland it was not
     */
    #[TestWith([self::WEST, false])]
    #[TestWith([self::EAST, true])]
    public function testTheSameTimeWasSavedTodayByTheReadersCalendar(string $zone, bool $today): void
    {
        $this->browserAt('2026-10-14 06:30:00');
        $this->zone(self::READER, $zone);
        new FirstTryScenario(self::getContainer())->add(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID);
        $this->moveTo('2026-10-14 08:30:00');
        TestingViewer::signIn(self::getContainer(), self::READER);

        $check = self::getContainer()->get(FirstTryAssessor::class)->check(new FirstTryEntry(
            puzzleId: FirstTryScenario::PUZZLE,
            actorPlayerId: self::READER,
            memberPlayerIds: [self::READER],
            solvedAt: new DateTimeImmutable('2026-10-14'),
        ), false);
        self::assertNull($check->duplicates, 'No time, nothing to compare');

        $lines = self::getContainer()->get(FirstTryAssessor::class)->check(new FirstTryEntry(
            puzzleId: FirstTryScenario::PUZZLE,
            actorPlayerId: self::READER,
            memberPlayerIds: [self::READER],
            solvedAt: new DateTimeImmutable('2026-10-14'),
            secondsToSolve: 5 * 3600,
        ), false)->duplicates->sameDayLines ?? [];

        self::assertCount(1, $lines);
        self::assertSame($today, $lines[0]->savedToday);
    }

    /**
     * Two copies of a pair saved at 03:30 UTC
     */
    #[TestWith([self::WEST, '13 Oct 2026, 20:30:00'])]
    #[TestWith([self::EAST, '14 Oct 2026, 16:30:00'])]
    public function testTheReviewOfDuplicatesSaysWhenACopyWasSavedByTheReadersClock(string $zone, string $saved): void
    {
        $browser = $this->browserAt('2026-10-14 03:30:00');
        $this->zone(self::READER, $zone);
        $scenario = new FirstTryScenario(self::getContainer());
        $copy = $scenario->add(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID, ['#admin'], daysAgo: 3, comment: 'Mine');
        $scenario->add(FirstTryScenario::ADMIN_USER_ID, ['#player4'], daysAgo: 3, comment: 'Theirs');

        TestingLogin::asPlayer($browser, self::READER);
        $page = $browser->request('GET', '/en/review-results');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($saved, $page->filter('[data-time-id="' . $copy . '"]')->text());
    }

    /**
     * @return iterable<string, array{string, null|string, null|string, string, string}> moment in UTC, zone, country, the month shown, the last day to choose
     */
    public static function monthEdges(): iterable
    {
        yield 'Auckland is in November already' => ['2026-10-31 20:00:00', self::EAST, null, '2026-11', '2026-11-01'];
        yield 'by the country alone' => ['2026-10-31 20:00:00', null, 'nz', '2026-11', '2026-11-01'];
        yield 'Los Angeles is still in October' => ['2026-11-01 06:30:00', self::WEST, null, '2026-10', '2026-10-31'];
        yield 'nobody knows: UTC' => ['2026-10-31 20:00:00', null, null, '2026-10', '2026-10-31'];
    }

    #[DataProvider('monthEdges')]
    public function testTheStatisticsOpenOnThePlayersMonthWhoeverLooks(string $moment, null|string $zone, null|string $country, string $month, string $lastDay): void
    {
        $browser = $this->browserAt($moment);
        $this->zone(self::OTHER, $zone, $country);
        $this->zone(self::READER, $zone === self::WEST ? self::EAST : self::WEST);
        self::assertSame($month, self::getContainer()->get(PlayersToday::class)->of(self::OTHER)->format('Y-m'));
        // Solved in October only: the month is shown because it has begun, not for what is in it
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE puzzle_solving_time SET finished_at = '2026-10-31' WHERE player_id = :player AND finished_at IS NOT NULL", ['player' => self::OTHER]);

        TestingLogin::asPlayer($browser, self::READER);
        // Asked for by name: a month still to come is never shown, the running one is instead
        $page = $browser->request('GET', '/en/player-statistics/' . self::OTHER . '?year=2026&month=11');
        self::assertResponseIsSuccessful();
        self::assertSame(
            new DateTimeImmutable($month . '-01')->format('F Y'),
            $page->filter('[data-testid="period-picker"] span')->first()->text(),
        );
        // Half past eleven at night in Los Angeles: written in UTC, never moved to Prague's next day
        $options = $page->filter('#statistics-filters [data-datepicker-options]')->first()->attr('data-datepicker-options');
        self::assertStringContainsString('"maxDate":"' . $lastDay . '"', (string) $options);
    }

    private function browserAt(string $moment): KernelBrowser
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $this->moveTo($moment);

        return $browser;
    }

    private function moveTo(string $moment): void
    {
        $clock = $this->clock();
        self::assertInstanceOf(MockClock::class, $clock);
        $clock->modify($moment);
    }

    private function zone(string $playerId, null|string $timezone, null|string $country = null): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE player SET timezone = :timezone, country = :country WHERE id = :id',
            ['timezone' => $timezone, 'country' => $country, 'id' => $playerId],
        );
    }

    private function clock(): ClockInterface
    {
        return self::getContainer()->get(ClockInterface::class);
    }
}
