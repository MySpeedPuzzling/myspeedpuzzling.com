<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineRounds;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Services\OnlineRounds\InMemoryOnlinePresence;
use SpeedPuzzling\Web\Services\OnlineRounds\NextRoundTaps;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Services\OnlineVenue\PartnersOfEvent;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryNextRoundTaps;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The hosts' side of "After a round" (docs/features/online-competitions/README.md §5.4): who still looks at the result of the
 * solo round is counted on the control room of "Pairs" - not missing - and "Bring everyone to this round" ends their stay.
 */
final class BringEveryoneToRoundControllerTest extends WebTestCase
{
    use QueryCountAssertions;

    private const string SOLO = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    private const string GUEST = OnlineRoundsFixture::PARTICIPANT_ANONYMOUS;

    private KernelBrowser $browser;
    private string $pairs;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        InMemoryNextRoundTaps::reset();
        $this->seed();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
    }

    protected function tearDown(): void
    {
        InMemoryNextRoundTaps::reset();
        parent::tearDown();
    }

    public function testWhoStaysWithAnEarlierRoundIsCountedAndNotMissing(): void
    {
        $live = $this->live();
        self::assertArrayNotHasKey('staying', $live, 'nobody: the answer is as ever');
        $this->forgetThePartners();
        $this->startCountingQueries($this->browser);
        $this->live();
        $nobody = $this->queryCount($this->browser);

        $this->stays(self::OLIVIA);
        $this->stays(self::GUEST);
        $this->forgetThePartners();
        $this->startCountingQueries($this->browser);
        $live = $this->live();
        self::assertSame($nobody + 1, $this->queryCount($this->browser), 'one statement, only while somebody stays');
        self::assertSame(['count' => 2, 'rounds' => ['Online Round']], $live['staying'] ?? null);
        self::assertSame(['Online Round'], self::staysOn($live), 'people are counted, the pair is one row');

        // The page of one came here since
        $presence = self::getContainer()->get(InMemoryOnlinePresence::class);
        $presence->beat($this->pairs, self::OLIVIA, ['deviceId' => 'a-device', 'visible' => true], TestClock::milliseconds() + 1);
        self::assertSame(['count' => 1, 'rounds' => ['Online Round']], $this->live()['staying'] ?? null);
        $presence->forgetEverything();

        // redis-state is gone: the control room goes on without the line
        InMemoryNextRoundTaps::$broken = true;
        self::assertArrayNotHasKey('staying', $this->live());
    }

    public function testAClosedPageIsNobodyWhoLooks(): void
    {
        self::getContainer()->get(NextRoundTaps::class)->stays(self::OLIVIA, $this->pairs, self::SOLO, TestClock::milliseconds() - OnlinePresence::GONE_AFTER_MS);

        self::assertArrayNotHasKey('staying', $this->live());
    }

    public function testTheButtonBringsEveryoneAndTellsThePages(): void
    {
        $this->stays(self::OLIVIA);
        self::hub()->reset();

        $this->bring();
        self::assertResponseIsSuccessful();
        // Read before the next request resets it
        self::assertContains('/round-stopwatch/' . $this->pairs, array_merge(...array_map(static fn ($update): array => $update->getTopics(), self::hub()->getPublishedUpdates())));
        self::assertSame('{"called":true}', $this->browser->getResponse()->getContent());
        self::assertTrue($this->browser->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertGreaterThan(TestClock::milliseconds(), $this->lastOf(self::OLIVIA), 'also after an end stored as the next whole second');
        self::assertNotNull($this->lastOf(self::GUEST), 'everybody');
        self::assertArrayNotHasKey('staying', $this->live());

        // Nothing of the round itself changed
        self::assertNull($this->database()->fetchOne('SELECT stopwatch_status FROM competition_round WHERE id = :id', ['id' => $this->pairs]));
    }

    public function testWithoutRedisTheButtonSaysTryAgain(): void
    {
        InMemoryNextRoundTaps::$broken = true;
        self::hub()->reset();

        $this->bring();
        self::assertResponseStatusCodeSame(503);
        self::assertSame('{"error":"try_again"}', $this->browser->getResponse()->getContent());
        self::assertSame([], self::hub()->getPublishedUpdates());
    }

    public function testOnlyTheHostsOfTheEventFromThePage(): void
    {
        $this->browser->request('POST', $this->url(), [], [], ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('{"error":"invalid_csrf"}', $this->browser->getResponse()->getContent());

        // A round without online timing has no pages to bring
        $this->bring(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION);
        self::assertResponseStatusCodeSame(404);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->bring();
        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->lastOf(self::OLIVIA));
    }

    /**
     * A countdown takes everybody along: called off, or the round reset, the pages stay at this round - without a word of the
     * hosts' and without a tap
     */
    public function testACountdownCalledOffSendsNobodyBack(): void
    {
        // A Reset of a round that never counted down brings nobody here
        $this->clock('/en/reset-round-stopwatch/' . $this->pairs);
        self::assertNull($this->lastOf(self::OLIVIA));

        $this->clock('/en/round-stopwatch/' . $this->pairs . '/schedule', ['countdown' => '10']);
        $counted = $this->lastOf(self::OLIVIA);
        self::assertNotNull($counted);

        $this->clock('/en/round-stopwatch/' . $this->pairs . '/cancel');
        self::assertGreaterThanOrEqual($counted, $this->lastOf(self::OLIVIA));
        // The button while it counts down: there already
        $this->bring();
        self::assertResponseIsSuccessful();
    }

    public function testTheLineIsOnTheControlRoomAndTheRoundStopwatch(): void
    {
        foreach (['/en/online-rounds/' . $this->pairs . '/control', '/en/manage-round-stopwatch/' . $this->pairs] as $page) {
            $line = $this->browser->request('GET', $page)->filter('[data-online-staying]');
            self::assertResponseIsSuccessful();
            self::assertCount(1, $line, $page);
            self::assertNotNull($line->attr('hidden'), 'until there is somebody');
            self::assertStringContainsString('Bring everyone to this round', $line->text());
            $data = json_decode((string) $line->attr('data-online-staying'), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($data);
            self::assertSame($this->url(), $data['url'] ?? null);
        }

        // No such line without online timing
        $page = $this->browser->request('GET', '/en/manage-round-stopwatch/' . CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION);
        self::assertCount(0, $page->filter('[data-online-staying]'));
    }

    /**
     * A pair round's answer carries the event's shared partners (PartnersOfEvent), kept for 3 real seconds: on a slow
     * machine they ran out between two counted requests. Forgotten before each, both read them anew - always the same count.
     */
    private function forgetThePartners(): void
    {
        self::getContainer()->get(PartnersOfEvent::class)->forget(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
    }

    private function seed(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $solo = $entityManager->find(CompetitionRound::class, self::SOLO);
        self::assertNotNull($solo);
        $solo->startStopwatch(TestClock::now()->modify('-1 hour'), onlineTiming: true);
        $solo->stopStopwatch(TestClock::now()->modify('-10 minutes'));

        $pairs = new CompetitionRound(id: Uuid::uuid7(), competition: $solo->competition, name: 'Pairs', minutesLimit: 60, startsAt: TestClock::now()->modify('+2 hours'), category: RoundCategory::Duo);
        $entityManager->persist($pairs);
        $entityManager->persist(new OnlineRound(Uuid::uuid7(), $pairs, TestClock::now()->modify('-7 days'), null));
        $pair = new CompetitionTeam(Uuid::uuid7(), $pairs, 'The Edge Pieces');
        $entityManager->persist($pair);

        foreach ([self::OLIVIA, self::GUEST] as $participantId) {
            $participant = $entityManager->find(CompetitionParticipant::class, $participantId);
            self::assertNotNull($participant);
            $row = new CompetitionParticipantRound(Uuid::uuid7(), $participant, $pairs);
            $row->assignToTeam($pair);
            $entityManager->persist($row);
        }

        $entityManager->flush();
        $this->pairs = $pairs->id->toString();
        $entityManager->clear();
    }

    private function stays(string $participantId): void
    {
        self::getContainer()->get(NextRoundTaps::class)->stays($participantId, $this->pairs, self::SOLO, TestClock::milliseconds());
    }

    /**
     * @phpstan-impure
     */
    private function lastOf(string $participantId): null|int
    {
        return self::getContainer()->get(NextRoundTaps::class)->lastOf($participantId, $this->pairs);
    }

    private function url(null|string $roundId = null): string
    {
        return '/en/online-rounds/' . ($roundId ?? $this->pairs) . '/bring-everyone';
    }

    private function bring(null|string $roundId = null): void
    {
        $this->browser->request('POST', $this->url($roundId), ['_token' => 'csrf-token'], [], ['HTTP_ORIGIN' => 'http://localhost', 'HTTP_ACCEPT' => 'application/json']);
    }

    /**
     * @param array<string, string> $fields
     */
    private function clock(string $url, array $fields = []): void
    {
        $this->browser->request('POST', $url, ['_token' => 'csrf-token', ...$fields], [], ['HTTP_ORIGIN' => 'http://localhost', 'HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
    }

    /**
     * @return array<mixed>
     */
    private function live(): array
    {
        $this->browser->request('GET', '/en/online-rounds/' . $this->pairs . '/live.json', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $live = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($live);

        return $live;
    }

    /**
     * @param array<mixed> $live
     * @return list<string>
     */
    private static function staysOn(array $live): array
    {
        self::assertIsArray($live['participants'] ?? null);

        return array_values(array_filter(array_column($live['participants'], 'staysOn'), is_string(...)));
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private static function hub(): NullMercureHub
    {
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        assert($hub instanceof NullMercureHub);

        return $hub;
    }
}
