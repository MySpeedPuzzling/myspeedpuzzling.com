<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Compete;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\OnlineEntry;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Message\ScheduleRoundStart;
use SpeedPuzzling\Web\Message\SendOnlineHostMessage;
use SpeedPuzzling\Web\Services\Api\ApiRoundStopwatchActions;
use SpeedPuzzling\Web\Services\OnlineRounds\NextRoundTaps;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\OnlineTimelapse\OnlineTimelapseScene;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryNextRoundTaps;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\ScheduledStartKind;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Between two rounds over the participant API (README §5.4 "After a round"): `next-round` (go on), `earlier-rounds` (the
 * link's own rounds that are over) and the time-lapse of one of them, `timelapse/video?round=`. Olivia and the guest were
 * in the solo round that ended an hour ago and are a pair in "Pairs" tomorrow, Olivia its captain.
 */
final class ApiAfterARoundTest extends WebTestCase
{
    use CompeteApiRequests;
    use LiveVideoTesting;
    use OverridesFeatureFlagEnv;

    private const string OLIVIA = OnlineRoundsFixture::TOKEN_CONNECTED;
    private const string GUEST = OnlineRoundsFixture::TOKEN_ANONYMOUS;
    private const string SOLO = OnlineRoundsFixture::ROUND_ONLINE_SOLO;

    private KernelBrowser $browser;
    private string $pairs;

    protected function setUp(): void
    {
        foreach (OnlineTimelapseScene::env() as $name => $value) {
            $this->overrideFeatureFlagEnvValue($name, $value);
        }

        $this->browser = self::createClient();
        self::forgetCachedAccess($this->browser);
        InMemoryNextRoundTaps::reset();
        $this->pairs = $this->seed();
        // The live results are shared for two seconds, over tests too
        $this->browser->getContainer()->get(OnlineBoard::class)->forget(self::SOLO);
    }

    protected function tearDown(): void
    {
        self::forgetCachedAccess($this->browser);
        InMemoryNextRoundTaps::reset();
        parent::tearDown();
        $this->restoreFeatureFlagEnv();
    }

    public function testGoingOnMovesTheLinkForGoodAndOnlyThisLink(): void
    {
        $state = $this->get(self::OLIVIA, 'state');
        self::assertSame(self::SOLO, self::at($state, 'round', 'id'));
        self::assertSame($this->pairs, self::at($state, 'nextRound', 'id'));
        self::assertSame(self::SOLO, self::at($this->heartbeat(self::OLIVIA), 'roundId'));

        // Not the round that is next: nothing happens
        self::postJson($this->browser, self::api(self::OLIVIA, 'next-round'), ['roundId' => self::SOLO]);
        self::assertResponseIsSuccessful();
        self::assertFalse(self::json($this->browser)['goesOn'] ?? null);
        self::assertSame(self::SOLO, self::at($this->get(self::OLIVIA, 'state'), 'round', 'id'));

        self::postJson($this->browser, self::api(self::OLIVIA, 'next-round'), ['roundId' => $this->pairs]);
        self::assertResponseIsSuccessful();
        self::assertPrivateNoStore($this->browser);
        self::assertNoCookie($this->browser);
        self::assertTrue(self::json($this->browser)['goesOn'] ?? null);

        // A reload, another browser with the same link, the heartbeat - all at the next round now
        self::assertSame($this->pairs, self::at($this->get(self::OLIVIA, 'state'), 'round', 'id'));
        self::assertSame($this->pairs, self::at($this->heartbeat(self::OLIVIA), 'roundId'));
        // Her partner reads their own result on
        self::assertSame(self::SOLO, self::at($this->get(self::GUEST, 'state'), 'round', 'id'));
    }

    /**
     * "End now" stores the end rounded up to the next whole second (CompetitionRound::endStopwatch()): the card is on the
     * page at once, and a tap within that second is after the end all the same
     */
    public function testAQuickTapRightAfterTheEndCounts(): void
    {
        $this->database()->executeStatement('UPDATE competition_round SET stopwatch_started_at = :start, stopwatch_stopped_at = :end WHERE id = :id', [
            'start' => TestClock::now()->modify('-10 minutes')->format('Y-m-d H:i:s'),
            'end' => TestClock::now()->modify('+1 second')->format('Y-m-d H:i:s'),
            'id' => self::SOLO,
        ]);
        self::forgetCachedAccess($this->browser);
        self::assertSame($this->pairs, self::at($this->get(self::OLIVIA, 'state'), 'nextRound', 'id'));

        $this->goOn(self::OLIVIA);

        self::assertSame($this->pairs, self::at($this->get(self::OLIVIA, 'state'), 'round', 'id'));
    }

    /**
     * Without redis-state the tap says "try again" (never a 500), the page stays, and everything else of it works
     */
    public function testATapThatIsNotStoredSaysTryAgain(): void
    {
        InMemoryNextRoundTaps::$broken = true;
        self::postJson($this->browser, self::api(self::OLIVIA, 'next-round'), ['roundId' => $this->pairs]);
        self::assertRefused($this->browser, 503, 'try_again');
        self::assertSame($this->pairs, self::at($this->get(self::OLIVIA, 'state'), 'nextRound', 'id'));
        self::assertSame(self::SOLO, self::at($this->heartbeat(self::OLIVIA), 'roundId'));

        InMemoryNextRoundTaps::$broken = false;
        $this->goOn(self::OLIVIA);
    }

    /**
     * Somebody who talks in the lounge beside their result: the next round's countdown switches their microphone off, their page
     * still at the result or not - no list has them, and a tap opens nothing
     */
    public function testTheNextRoundsStartSwitchesTheMicrophoneOffOfWhoStayed(): void
    {
        $container = $this->browser->getContainer();
        // Both on one day: one lounge
        foreach ([self::SOLO => TestClock::now()->modify('-2 hours'), $this->pairs => TestClock::now()->modify('+2 hours')] as $roundId => $startsAt) {
            $this->database()->executeStatement('UPDATE competition_round SET starts_at = :at WHERE id = :id', ['at' => $startsAt->format('Y-m-d H:i:s'), 'id' => $roundId]);
        }

        $container->get(EntityManagerInterface::class)->clear();
        $solo = $container->get(EntityManagerInterface::class)->find(CompetitionRound::class, self::SOLO);
        self::assertNotNull($solo);
        self::giveVideoNumber($this->database(), $solo, OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'p:0a1b2c3d4e5f6a7b');
        $this->database()->executeStatement("UPDATE online_round SET camera_mode = 'required', video_enabled = true WHERE round_id IN (:solo, :pairs)", ['solo' => self::SOLO, 'pairs' => $this->pairs]);
        $container->get(EntityManagerInterface::class)->clear();
        self::forgetCachedAccess($this->browser);
        $speak = function (): array {
            self::postJson($this->browser, self::api(self::OLIVIA, 'lounge/voice'), ['action' => 'open']);
            self::assertResponseIsSuccessful();

            return self::json($this->browser);
        };

        self::assertTrue($speak()['done'] ?? null);
        $venue = $this->get(self::OLIVIA, 'venue');
        self::assertTrue(self::at($venue, 'me', 'voice'));
        self::assertSame(['h:*', 'p:0a1b2c3d4e5f6a7b'], self::at($venue, 'lounge', 'heard'));
        self::assertSame(self::SOLO, self::at($this->get(self::OLIVIA, 'state'), 'round', 'id'), 'she stays at her result');

        $container->get(ApiRoundStopwatchActions::class)->dispatch(new ScheduleRoundStart($this->pairs, TestClock::now()->modify('+50 seconds'), PlayerFixture::PLAYER_ADMIN, kind: ScheduledStartKind::Countdown));

        $venue = $this->get(self::OLIVIA, 'venue');
        self::assertFalse(self::at($venue, 'me', 'voice'));
        self::assertSame([], self::at($venue, 'lounge', 'voices'));
        self::assertSame(['h:*'], self::at($venue, 'lounge', 'heard'));
        self::assertSame('still_solving', $speak()['refused'] ?? null);
    }

    /**
     * What the hosts of the next round say reaches who still looks at their result, each round on its own cursor - and a
     * message moves nobody. An answer goes to the round it answers
     */
    public function testTheMessagesOfTheNextRoundReachWhoStays(): void
    {
        $bus = $this->browser->getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new SendOnlineHostMessage(Uuid::uuid7()->toString(), self::SOLO, PlayerFixture::PLAYER_ADMIN, 'Well done, everyone'));
        $bus->dispatch(new SendOnlineHostMessage(Uuid::uuid7()->toString(), $this->pairs, PlayerFixture::PLAYER_ADMIN, 'Pairs start at four'));

        $read = $this->get(self::OLIVIA, 'messages');
        self::assertSame(self::SOLO, $read['roundId'] ?? null);
        self::assertSame(['Well done, everyone'], self::textsOf($read));
        $next = self::at($read, 'next');
        self::assertIsArray($next);
        self::assertSame($this->pairs, $next['roundId'] ?? null);
        self::assertSame(['Pairs start at four'], self::textsOf($next));
        self::assertSame(self::SOLO, self::at($this->get(self::OLIVIA, 'state'), 'round', 'id'));

        $bus->dispatch(new SendOnlineHostMessage(Uuid::uuid7()->toString(), $this->pairs, PlayerFixture::PLAYER_ADMIN, 'Ten minutes'));
        $later = $this->get(self::OLIVIA, 'messages?after=' . self::lastIdOf($read) . '&nextAfter=' . self::lastIdOf($next));
        self::assertSame([], self::textsOf($later));
        $next = self::at($later, 'next');
        self::assertIsArray($next);
        self::assertSame(['Ten minutes'], self::textsOf($next));

        self::postJson($this->browser, self::api(self::OLIVIA, 'messages'), ['id' => Uuid::uuid7()->toString(), 'roundId' => $this->pairs, 'kind' => 'text', 'text' => 'We are here', 'claimedMs' => TestClock::milliseconds()]);
        self::assertResponseIsSuccessful();
        self::assertSame([$this->pairs], $this->database()->fetchFirstColumn("SELECT round_id FROM online_message WHERE text = 'We are here'"));

        // At the next round its messages are the page's own
        $this->goOn(self::OLIVIA);
        $read = $this->get(self::OLIVIA, 'messages');
        self::assertSame(['Pairs start at four', 'Ten minutes'], self::textsOf($read));
        self::assertArrayNotHasKey('next', $read);
    }

    public function testNextRoundRefusesWhatDoesNotRead(): void
    {
        self::postJson($this->browser, self::api(self::OLIVIA, 'next-round'), ['roundId' => 5]);
        self::assertRefused($this->browser, 422, 'invalid_fields');
        self::postJson($this->browser, self::api('AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA', 'next-round'), ['roundId' => $this->pairs]);
        self::assertResponseStatusCodeSame(404);
        $this->browser->request('GET', self::api('AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA', 'earlier-rounds/en'));
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * A page that was still with the round before when its time to go on came, and missed the push of "Bring everyone to this
     * round": both answers say when that was - and only to who comes from an earlier round
     */
    public function testTheHostsCallIsInTheAnswers(): void
    {
        $this->database()->executeStatement('UPDATE competition_round SET starts_at = :at WHERE id = :id', ['at' => TestClock::now()->modify('+10 minutes')->format('Y-m-d H:i:s'), 'id' => $this->pairs]);
        self::forgetCachedAccess($this->browser);
        $state = $this->get(self::OLIVIA, 'state');
        self::assertSame($this->pairs, self::at($state, 'round', 'id'), 'time to get ready');
        self::assertArrayNotHasKey('calledAtMs', $state);
        $beat = $this->heartbeat(self::OLIVIA);
        self::assertSame($this->pairs, $beat['roundId'] ?? null);
        self::assertArrayHasKey('calledAtMs', $beat);
        self::assertNull($beat['calledAtMs']);

        $calledAtMs = TestClock::milliseconds();
        $this->browser->getContainer()->get(NextRoundTaps::class)->recordForEverybody($this->pairs, $calledAtMs);
        self::assertSame($calledAtMs, $this->get(self::OLIVIA, 'state')['calledAtMs'] ?? null);
        self::assertSame($calledAtMs, $this->heartbeat(self::OLIVIA)['calledAtMs'] ?? null);
        self::assertArrayNotHasKey('calledAtMs', $this->heartbeat(self::OLIVIA, $this->pairs), 'a page that is there already');
    }

    public function testTheEarlierRoundsAreTheLinksOwn(): void
    {
        // On the page of the round itself there is nothing "earlier"
        self::assertSame([], $this->earlier(self::OLIVIA));

        OnlineTimelapseScene::seed(self::getContainer(), shared: false);
        $this->goOn(self::OLIVIA);
        $this->goOn(self::GUEST);

        $rounds = $this->earlier(self::OLIVIA);
        self::assertCount(1, $rounds);
        self::assertSame(self::SOLO, $rounds[0]['id']);
        self::assertSame('Online Round', $rounds[0]['name']);
        self::assertSame(TestClock::milliseconds() - 3600_000, $rounds[0]['endedAtMs']);
        self::assertSame(['state' => 'official', 'place' => 1, 'seconds' => 1234, 'pieces' => null], $rounds[0]['result']);
        self::assertTrue($rounds[0]['timelapse']);
        self::assertSame(OnlineTimelapseScene::RESULTS_PAGE, $rounds[0]['resultsUrl']);

        // The guest's own: a result of theirs, never Olivia's, and no time-lapse
        $rounds = $this->earlier(self::GUEST);
        self::assertCount(1, $rounds);
        self::assertNotSame(1234, self::at($rounds[0], 'result', 'seconds'));
        self::assertFalse($rounds[0]['timelapse']);
    }

    public function testWhoTookNoPartInARoundHasNothingOfIt(): void
    {
        $this->database()->executeStatement('UPDATE online_entry SET ready_at = NULL WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]);
        $this->database()->executeStatement('UPDATE competition_participant_round SET result_seconds = NULL WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        $this->browser->getContainer()->get(OnlineBoard::class)->forget(self::SOLO);

        self::assertSame($this->pairs, self::at($this->get(self::OLIVIA, 'state'), 'round', 'id'), 'at the next one at once');
        self::assertSame([], $this->earlier(self::OLIVIA));
    }

    public function testTheTimelapseOfAnEarlierRoundIsTheOwnersOnly(): void
    {
        $videoId = OnlineTimelapseScene::seed(self::getContainer(), shared: false);
        $this->goOn(self::OLIVIA);
        $this->goOn(self::GUEST);

        // The page's own round has none
        self::assertNull($this->get(self::OLIVIA, 'timelapse/video')['video'] ?? null);

        $answer = $this->get(self::OLIVIA, 'timelapse/video?round=' . self::SOLO);
        self::assertSame('ready', self::at($answer, 'video', 'status'));
        self::assertIsString(self::at($answer, 'video', 'watchUrl'));
        self::assertIsString(self::at($answer, 'video', 'downloadUrl'));

        self::postJson($this->browser, self::api(self::OLIVIA, 'timelapse/video?round=' . self::SOLO), ['shared' => true]);
        self::assertResponseIsSuccessful();
        self::assertTrue(self::at(self::json($this->browser), 'video', 'shared'));

        // Somebody else of the same round, and of the same pair now: neither sees nor shares it, shared or not
        self::assertArrayHasKey('video', $this->get(self::GUEST, 'timelapse/video?round=' . self::SOLO));
        self::assertNull($this->get(self::GUEST, 'timelapse/video?round=' . self::SOLO)['video']);
        self::postJson($this->browser, self::api(self::GUEST, 'timelapse/video?round=' . self::SOLO), ['shared' => false]);
        self::assertRefused($this->browser, 409, 'timelapse_video_not_ready');
        self::assertNotNull($this->database()->fetchOne('SELECT shared_at FROM online_timelapse_video WHERE id = :id', ['id' => $videoId]));

        // A round of another event, one that is none, and no uuid at all
        foreach ([Uuid::uuid7()->toString(), $this->pairs, 'nonsense'] as $round) {
            self::assertNull($this->get(self::OLIVIA, 'timelapse/video?round=' . $round)['video'] ?? null);
        }
    }

    /**
     * A pair's time-lapse is its captain's: the partner's link says nothing of it
     */
    public function testAPairsTimelapseBelongsToItsCaptainsLink(): void
    {
        OnlineTimelapseScene::seed(self::getContainer(), shared: false);
        // The solo round was a pair round: both in one pair, Olivia its captain
        $pair = Uuid::uuid7()->toString();
        $this->database()->executeStatement("UPDATE competition_round SET category = 'duo' WHERE id = :id", ['id' => self::SOLO]);
        $this->database()->executeStatement(
            'INSERT INTO competition_team (id, round_id, name, online_captain_round_id) VALUES (:id, :round, :name, :captain)',
            ['id' => $pair, 'round' => self::SOLO, 'name' => 'Corner Finders', 'captain' => OnlineRoundsFixture::ENTRY_CONNECTED],
        );
        $this->database()->executeStatement('UPDATE competition_participant_round SET team_id = :team WHERE id IN (:a, :b)', ['team' => $pair, 'a' => OnlineRoundsFixture::ENTRY_CONNECTED, 'b' => OnlineRoundsFixture::ENTRY_ANONYMOUS]);
        $this->goOn(self::OLIVIA);
        $this->goOn(self::GUEST);

        self::assertTrue($this->earlier(self::OLIVIA)[0]['timelapse']);
        self::assertSame('ready', self::at($this->get(self::OLIVIA, 'timelapse/video?round=' . self::SOLO), 'video', 'status'));
        self::assertFalse($this->earlier(self::GUEST)[0]['timelapse']);
        self::assertNull($this->get(self::GUEST, 'timelapse/video?round=' . self::SOLO)['video'] ?? null);
    }

    public function testThePageHasBothPanels(): void
    {
        $crawler = $this->browser->request('GET', '/en/compete/' . self::OLIVIA);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Get ready for', (string) $crawler->filter('[data-compete-panel="next_round"]')->attr('data-compete-panel-texts'));
        self::assertStringContainsString('Your time-lapse is ready', (string) $crawler->filter('[data-compete-panel="earlier_rounds"]')->attr('data-compete-panel-texts'));
    }

    /**
     * A page may show the round that is over while the link is at the next one already (its window is open): what it names is
     * what it gets and what its answers are about
     */
    public function testAPageThatStillShowsTheRoundWritesToThatRound(): void
    {
        OnlineTimelapseScene::seed(self::getContainer(), shared: false);
        $this->database()->executeStatement('UPDATE competition_participant SET connected_at = COALESCE(connected_at, ' . TestClock::SQL_NOW . '), online_link_confirmed_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        $round = '?round=' . self::SOLO;
        $firstTry = fn (): mixed => $this->database()->fetchOne('SELECT result_first_try FROM online_entry WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]);

        // Staying, and after it: the same answers
        foreach ([false, true] as $wentOn) {
            if ($wentOn) {
                $this->goOn(self::OLIVIA);
            }

            self::assertSame('ready', self::at($this->get(self::OLIVIA, 'timelapse/video' . $round), 'video', 'status'));
            self::postJson($this->browser, self::api(self::OLIVIA, 'timelapse/video' . $round), ['shared' => $wentOn]);
            self::assertSame($wentOn, self::at(self::json($this->browser), 'video', 'shared'));

            self::postJson($this->browser, self::api(self::OLIVIA, 'profile' . $round), ['firstTry' => $wentOn]);
            self::assertResponseIsSuccessful();
            self::assertSame($wentOn, self::json($this->browser)['firstTry'] ?? null);
            self::assertSame($wentOn, $firstTry());
            self::assertSame($wentOn, $this->get(self::OLIVIA, 'profile' . $round)['firstTry'] ?? null);
        }

        // Without a round, or with one that is not over or none of theirs: the link's own, at the next round nothing yet
        foreach (['', '?round=' . $this->pairs, '?round=' . Uuid::uuid7()->toString(), '?round=nonsense'] as $named) {
            self::assertNull($this->get(self::OLIVIA, 'profile' . $named)['firstTry'] ?? null, $named);
        }
    }

    private function seed(): string
    {
        $entityManager = $this->browser->getContainer()->get(EntityManagerInterface::class);
        $solo = $entityManager->find(CompetitionRound::class, self::SOLO);
        self::assertNotNull($solo);
        $solo->startStopwatch(TestClock::now()->modify('-2 hours'), onlineTiming: true);
        $solo->stopStopwatch(TestClock::now()->modify('-1 hour'));

        $pairs = new CompetitionRound(id: Uuid::uuid7(), competition: $solo->competition, name: 'Pairs', minutesLimit: 60, startsAt: TestClock::now()->modify('+1 day'), category: RoundCategory::Duo);
        $entityManager->persist($pairs);
        $entityManager->persist(new OnlineRound(Uuid::uuid7(), $pairs, TestClock::now()->modify('-7 days'), null));
        $pair = new CompetitionTeam(Uuid::uuid7(), $pairs, 'The Edge Pieces');
        $entityManager->persist($pair);

        foreach ([OnlineRoundsFixture::PARTICIPANT_CONNECTED, OnlineRoundsFixture::PARTICIPANT_ANONYMOUS] as $participantId) {
            $participant = $entityManager->find(CompetitionParticipant::class, $participantId);
            self::assertNotNull($participant);
            $row = new CompetitionParticipantRound(Uuid::uuid7(), $participant, $pairs);
            $row->assignToTeam($pair);
            $entityManager->persist($row);
            $pair->claimOnlineCaptain($row);
        }

        $entityManager->flush();

        // Both were ready and are done - Olivia first
        foreach ([OnlineRoundsFixture::ENTRY_CONNECTED => 1234, OnlineRoundsFixture::ENTRY_ANONYMOUS => 2345] as $rowId => $seconds) {
            $row = $entityManager->find(CompetitionParticipantRound::class, $rowId);
            self::assertNotNull($row);
            $online = $entityManager->getRepository(OnlineEntry::class)->findOneBy(['entry' => $row]);

            if ($online === null) {
                $online = new OnlineEntry(Uuid::uuid7(), $row, TestClock::now()->modify('-3 hours'));
                $entityManager->persist($online);
            }

            $online->readyAt = TestClock::now()->modify('-2 hours');
            $entityManager->flush();
            $this->database()->executeStatement('UPDATE competition_participant_round SET result_seconds = :seconds WHERE id = :id', ['seconds' => $seconds, 'id' => $rowId]);
        }

        $entityManager->clear();

        return $pairs->id->toString();
    }

    private function goOn(string $token): void
    {
        self::postJson($this->browser, self::api($token, 'next-round'), ['roundId' => $this->pairs]);
        self::assertTrue(self::json($this->browser)['goesOn'] ?? null);
    }

    /**
     * @param array<mixed> $read
     * @return list<mixed>
     */
    private static function textsOf(array $read): array
    {
        self::assertIsArray($read['messages'] ?? null);

        return array_column($read['messages'], 'text');
    }

    /**
     * @param array<mixed> $read
     */
    private static function lastIdOf(array $read): string
    {
        self::assertIsArray($read['messages'] ?? null);
        $id = array_column($read['messages'], 'id')[count($read['messages']) - 1] ?? null;
        self::assertIsString($id);

        return $id;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function earlier(string $token): array
    {
        $rounds = $this->get($token, 'earlier-rounds/en')['rounds'] ?? null;
        self::assertIsArray($rounds);

        /** @var list<array<string, mixed>> $rounds */
        return $rounds;
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $token, string $endpoint): array
    {
        $this->browser->request('GET', self::api($token, $endpoint));
        self::assertResponseIsSuccessful();
        self::assertPrivateNoStore($this->browser);

        return self::json($this->browser);
    }

    /**
     * @return array<string, mixed>
     */
    private function heartbeat(string $token, string $at = self::SOLO): array
    {
        self::postJson($this->browser, self::api($token, 'heartbeat'), ['deviceId' => 'a-device', 'roundId' => $at, 'visible' => true]);
        self::assertResponseIsSuccessful();

        return self::json($this->browser);
    }

    /**
     * @param array<string, mixed> $json
     */
    private static function at(array $json, string ...$path): mixed
    {
        $value = $json;

        foreach ($path as $key) {
            self::assertIsArray($value);
            $value = $value[$key] ?? null;
        }

        return $value;
    }

    private function database(): \Doctrine\DBAL\Connection
    {
        return $this->browser->getContainer()->get(EntityManagerInterface::class)->getConnection();
    }
}
