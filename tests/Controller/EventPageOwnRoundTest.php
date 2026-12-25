<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The round of the moment on the event page: a calm row for everybody, marked for whoever is in it (GetOwnRoundsNow).
 */
final class EventPageOwnRoundTest extends WebTestCase
{
    private const string PAGE = '/en/events/results-cup';
    // The player of PLAYER_REGULAR is in it, the one of PLAYER_WITH_STRIPE is not at the event
    private const string PAIRS = OfficialResultsFixture::ROUND_PAIRS;
    private const string FINAL = OfficialResultsFixture::ROUND_FINAL;

    public function testARunningRoundIsMarkedOnlyForWhoeverIsInIt(): void
    {
        $own = $this->page(PlayerFixture::PLAYER_REGULAR, '12:30');
        self::assertSame(['round-' . self::PAIRS], $own->filter('.ev-round-own-now')->extract(['id']));

        foreach ([null, PlayerFixture::PLAYER_WITH_STRIPE] as $playerId) {
            $page = $this->page($playerId, '12:30');

            self::assertCount(0, $page->filter('.ev-round-own-now'));
            self::assertCount(1, $page->filter('#round-' . self::PAIRS . ' .ev-when-live'), 'everybody sees that it runs');
        }
    }

    public function testLaterTodayItSaysNextToWhoeverIsInIt(): void
    {
        $own = $this->page(PlayerFixture::PLAYER_REGULAR, '10:00');
        self::assertSame('Next', trim($own->filter('#round-' . self::PAIRS . ' [data-round-own-next]')->text()));
        self::assertCount(0, $own->filter('.ev-round-own-now'));

        self::assertCount(0, $this->page(null, '10:00')->filter('[data-round-own-next]'));

        // The day before nobody needs it yet
        self::assertCount(0, $this->page(PlayerFixture::PLAYER_REGULAR, '10:00', '2026-06-19')->filter('[data-round-own-next]'));
    }

    public function testARoundThePlayerIsNotInStaysCalm(): void
    {
        self::assertCount(0, $this->page(PlayerFixture::PLAYER_REGULAR, '15:30')->filter('.ev-round-own-now, [data-round-own-next]'));
    }

    /** Pairs runs 12:00-13:30 and Final 15:00-16:30 on 20 June, every other round of the event is long over */
    private function page(null|string $playerId, string $time, string $day = '2026-06-20'): Crawler
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        $this->schedule($browser);
        self::getContainer()->set(ClockInterface::class, new MockClock(new DateTimeImmutable($day . ' ' . $time, new DateTimeZone('UTC'))));

        if ($playerId !== null) {
            TestingLogin::asPlayer($browser, $playerId);
        }

        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function schedule(KernelBrowser $browser): void
    {
        $connection = $browser->getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        $connection->executeStatement(
            "UPDATE competition_round SET starts_at = CASE id WHEN :pairs THEN '2026-06-20 12:00' WHEN :final THEN '2026-06-20 15:00' ELSE '2026-06-10 12:00' END::timestamp,
                minutes_limit = 90, stopwatch_started_at = NULL, stopwatch_status = NULL, results_published_at = NULL
            WHERE competition_id = :event",
            ['pairs' => self::PAIRS, 'final' => self::FINAL, 'event' => OfficialResultsFixture::COMPETITION_RESULTS_CUP],
        );
    }
}
