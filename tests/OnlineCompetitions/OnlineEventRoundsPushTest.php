<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineCompetitions;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Tests\Controller\Compete\CompeteApiRequests;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineReviewSeeding;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mercure\Update;

/**
 * An event with several online rounds: the page of a personal link shows one round - and follows the stopwatch of every
 * one, so a puzzler whose page is on another round (one they are not in, or one that ended) learns of their own round's
 * start by push. Before 2026-12-15 the page followed only the round it showed: a pairs-only puzzler waiting on "You are
 * not entered in this round" learned of the pairs round's 10-second start 31-51 s after the click (the one-minute poll,
 * measured on the sandbox).
 */
final class OnlineEventRoundsPushTest extends WebTestCase
{
    use CompeteApiRequests;
    use OnlineReviewSeeding;

    private const string ROUND_1 = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string TOKEN = 'PiaPairsonyPuzzLer2222';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        self::forgetCachedAccess($this->browser, self::TOKEN);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
    }

    protected function tearDown(): void
    {
        self::forgetCachedAccess($this->browser, self::TOKEN);

        parent::tearDown();
    }

    public function testEveryClockChangeOfAnotherRoundIsOnATopicThePageFollows(): void
    {
        $afternoon = $this->afternoonRoundWithPia();
        $topics = $this->topicsOfThePage(self::ROUND_1);

        self::assertSame(['/round-stopwatch/' . self::ROUND_1, '/round-stopwatch/' . $afternoon], $topics, 'the shown round first, then the others');

        $this->organiser('/en/round-stopwatch/' . $afternoon . '/schedule', ['countdown' => '10']);
        self::assertContains($this->pushedTopic(), $topics, 'Start in 10 s');

        $this->organiser('/en/round-stopwatch/' . $afternoon . '/cancel');
        self::assertContains($this->pushedTopic(), $topics, 'the countdown called off');

        $this->organiser('/en/start-round-stopwatch/' . $afternoon);
        self::assertContains($this->pushedTopic(), $topics, 'Start Stopwatch');

        $this->organiser('/en/stop-round-stopwatch/' . $afternoon);
        self::assertContains($this->pushedTopic(), $topics, 'End now');

        $this->organiser('/en/reset-round-stopwatch/' . $afternoon);
        self::assertContains($this->pushedTopic(), $topics, 'Reset');
    }

    public function testTheStateFetchedAfterThePushIsAboutTheStartedRoundAndTheHeartbeatNamesItAtOnce(): void
    {
        $afternoon = $this->afternoonRoundWithPia();
        $this->topicsOfThePage(self::ROUND_1);
        // The heartbeat's view of the link, cached for a minute, names the morning round
        self::assertSame(self::ROUND_1, $this->heartbeatRound());

        $this->organiser('/en/start-round-stopwatch/' . $afternoon);

        $state = $this->state();
        self::assertIsArray($state['round']);
        self::assertSame($afternoon, $state['round']['id']);
        self::assertNotNull($state['entry'], 'entered there');
        self::assertIsArray($state['mercure']);
        self::assertSame(
            ['/round-stopwatch/' . $afternoon, '/round-stopwatch/' . self::ROUND_1],
            $state['mercure']['topics'],
            'the same topics, so the page keeps its one stream',
        );
        self::assertSame($afternoon, $this->heartbeatRound(), 'present in the started round with the next beat, not a minute later');
    }

    public function testARoundWithoutOnlineTimingIsNotFollowed(): void
    {
        $roundOne = $this->onlineRound();
        $this->entityManager()->persist(new CompetitionRound(
            id: Uuid::uuid7(),
            competition: $roundOne->competition,
            name: 'In the hall',
            minutesLimit: 60,
            startsAt: $roundOne->startsAt->modify('+2 hours'),
        ));
        $this->entityManager()->flush();

        $this->browser->request('GET', self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'state'));
        $mercure = self::json($this->browser)['mercure'];
        self::assertIsArray($mercure);
        self::assertSame(['/round-stopwatch/' . self::ROUND_1], $mercure['topics']);
    }

    /**
     * The afternoon's online round and Pia, who is entered only there - the id of the round
     */
    private function afternoonRoundWithPia(): string
    {
        $entityManager = $this->entityManager();
        $morning = $this->onlineRound();
        $startsAt = $morning->startsAt->modify('+4 hours');
        $afternoon = new CompetitionRound(
            id: Uuid::uuid7(),
            competition: $morning->competition,
            name: 'Afternoon round',
            minutesLimit: 60,
            startsAt: $startsAt,
        );
        $pia = new CompetitionParticipant(id: Uuid::uuid7(), name: 'Pia Pairs', country: null, competition: $morning->competition);
        $pia->assignOnlineToken(self::TOKEN, $morning->startsAt->modify('-1 day'));

        $entityManager->persist($afternoon);
        $entityManager->persist(new OnlineRound(Uuid::uuid7(), $afternoon, $startsAt->modify('-7 days'), null));
        $entityManager->persist($pia);
        $entityManager->persist(new CompetitionParticipantRound(Uuid::uuid7(), $pia, $afternoon));
        $entityManager->flush();

        return $afternoon->id->toString();
    }

    /**
     * @return array<mixed>
     */
    private function topicsOfThePage(string $shownRound): array
    {
        $state = $this->state();
        self::assertIsArray($state['round']);
        self::assertSame($shownRound, $state['round']['id']);
        self::assertNull($state['entry'], 'not in the round shown - the page sends no heartbeat, the push is all it has');
        self::assertIsArray($state['mercure']);
        self::assertIsArray($state['mercure']['topics']);

        return $state['mercure']['topics'];
    }

    /**
     * @return array<string, mixed>
     */
    private function state(): array
    {
        $this->entityManager()->clear();
        $this->browser->request('GET', self::api(self::TOKEN, 'state'));
        self::assertResponseIsSuccessful();

        return self::json($this->browser);
    }

    private function heartbeatRound(): mixed
    {
        self::postJson($this->browser, self::api(self::TOKEN, 'heartbeat'), ['deviceId' => 'pia-phone', 'visible' => true]);
        self::assertResponseIsSuccessful();

        return self::json($this->browser)['roundId'];
    }

    /**
     * @param array<string, string> $fields
     */
    private function organiser(string $url, array $fields = []): void
    {
        self::hub()->reset();
        $this->browser->request('POST', $url, ['_token' => 'csrf-token', ...$fields], [], ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects();
    }

    private function pushedTopic(): string
    {
        $topics = array_map(static fn (Update $update): array => $update->getTopics(), self::hub()->getPublishedUpdates());
        self::assertCount(1, $topics);

        return $topics[0][0] ?? '';
    }

    private static function hub(): NullMercureHub
    {
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        assert($hub instanceof NullMercureHub);

        return $hub;
    }
}
