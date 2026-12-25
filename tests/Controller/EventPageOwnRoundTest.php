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
 * Today's rounds on the event page: a calm row for everybody, marked for whoever is in it (GetOwnRoundsToday).
 */
final class EventPageOwnRoundTest extends WebTestCase
{
    private const string PAGE = '/en/events/results-cup';
    // The player of PLAYER_REGULAR is in it, the one of PLAYER_WITH_STRIPE is not at the event
    private const string PAIRS = OfficialResultsFixture::ROUND_PAIRS;
    private const string FINAL = OfficialResultsFixture::ROUND_FINAL;
    private const string PAIRS_FINAL = OfficialResultsFixture::ROUND_PAIRS_FINAL;

    public function testARunningRoundIsMarkedOnlyForWhoeverIsInIt(): void
    {
        $own = $this->page(PlayerFixture::PLAYER_REGULAR, '12:30');
        self::assertSame(['round-' . self::PAIRS], $own->filter('.ev-round-own-now')->extract(['id']));
        self::assertStringContainsString("You're in it", $own->filter('.ev-round-own-now .ev-round-meta')->text());

        foreach ([null, PlayerFixture::PLAYER_WITH_STRIPE] as $playerId) {
            $page = $this->page($playerId, '12:30');

            self::assertCount(0, $page->filter('.ev-round-own-now, [data-round-own]'));
            self::assertCount(1, $page->filter('#round-' . self::PAIRS . ' .ev-when-live'), 'everybody sees that it runs');
        }
    }

    public function testEveryOwnRoundOfTodayThatIsNotOverSaysSo(): void
    {
        // Pairs and Pairs Final are theirs, Final between them is not
        self::assertSame([self::PAIRS, self::PAIRS_FINAL], $this->ownRounds('10:00'), 'both are still ahead');
        self::assertSame([self::PAIRS, self::PAIRS_FINAL], $this->ownRounds('12:30'), 'the first one runs');
        self::assertSame([self::PAIRS_FINAL], $this->ownRounds('14:00'), 'the first one is over');
        self::assertSame([], $this->ownRounds('10:00', '2026-06-19'), 'the day before');

        self::assertCount(0, $this->page(null, '10:00')->filter('[data-round-own]'));
    }

    /**
     * @return list<string>
     */
    private function ownRounds(string $time, string $day = '2026-06-20'): array
    {
        $rounds = $this->page(PlayerFixture::PLAYER_REGULAR, $time, $day)->filter('li.ev-round')->reduce(static fn (Crawler $round): bool => $round->filter('[data-round-own]')->count() === 1);

        return array_values($rounds->each(static fn (Crawler $round): string => substr((string) $round->attr('id'), strlen('round-'))));
    }

    /** On 20 June Pairs runs 12:00-13:30, Final and Pairs Final 15:00-16:30; every other round of the event is long over */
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
            "UPDATE competition_round SET starts_at = CASE id WHEN :pairs THEN '2026-06-20 12:00' WHEN :final THEN '2026-06-20 15:00' WHEN :pairsFinal THEN '2026-06-20 15:00' ELSE '2026-06-10 12:00' END::timestamp,
                minutes_limit = 90, stopwatch_started_at = NULL, stopwatch_status = NULL, results_published_at = NULL
            WHERE competition_id = :event",
            ['pairs' => self::PAIRS, 'final' => self::FINAL, 'pairsFinal' => self::PAIRS_FINAL, 'event' => OfficialResultsFixture::COMPETITION_RESULTS_CUP],
        );
        $connection->executeStatement(
            'INSERT INTO competition_participant_round (id, participant_id, round_id)
            SELECT gen_uuid_v7(), entry.participant_id, :pairsFinal
            FROM competition_participant_round entry
            INNER JOIN competition_participant cp ON cp.id = entry.participant_id
            WHERE entry.round_id = :pairs AND cp.player_id = :player
            ON CONFLICT DO NOTHING',
            ['pairs' => self::PAIRS, 'pairsFinal' => self::PAIRS_FINAL, 'player' => PlayerFixture::PLAYER_REGULAR],
        );
    }
}
