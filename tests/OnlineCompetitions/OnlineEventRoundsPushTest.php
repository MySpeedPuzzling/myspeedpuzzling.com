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
        [$afternoon] = $this->afternoonRoundAndPia();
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

    /**
     * A round added while the pages are open (the third walk of #1053): none of them follows its topic. The event's
     * `online.venue` signal of its clock reaches them on the topics they do follow - also when it now is its day's first
     * round, and when it is on another day (a lounge day of its own)
     */
    public function testTheClockOfARoundAddedSinceReachesEveryOpenPageByTheVenueSignal(): void
    {
        $topics = $this->topicsOfThePageOfPia();

        foreach (['-2 hours' => 'the day\'s first round now', '+3 days' => 'a day of its own'] as $moved => $case) {
            $added = $this->addRound($moved);
            self::assertNotContains('/round-stopwatch/' . $added, $topics, 'not followed - no test otherwise');

            $this->organiser('/en/round-stopwatch/' . $added . '/schedule', ['countdown' => '10']);
            $signals = array_values(array_filter(
                self::hub()->getPublishedUpdates(),
                static fn (\Symfony\Component\Mercure\Update $update): bool => str_contains($update->getData(), '"online.venue"'),
            ));
            self::assertCount(1, $signals, $case . ': one update, whatever the number of rounds');
            self::assertNotSame([], array_filter($signals[0]->getTopics(), static fn (mixed $topic): bool => in_array($topic, $topics, true)), $case . ': on a topic the page follows');
            $data = json_decode($signals[0]->getData(), true);
            self::assertIsArray($data);
            self::assertTrue($data['clock'] ?? null, $case . ': the pages read `people` for it, not only the lounge');
        }
    }

    public function testTheStateFetchedAfterThePushIsAboutTheStartedRoundAndTheHeartbeatNamesItAtOnce(): void
    {
        [$afternoon, $pia] = $this->afternoonRoundAndPia();
        $this->topicsOfThePage(self::ROUND_1);
        // The heartbeat's view of the link, cached for a minute, names the morning round
        self::assertSame(self::ROUND_1, $this->heartbeatRound());
        // The organiser adds her to the afternoon's round while her page is open
        $this->enter($pia, $afternoon);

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

    public function testWhoIsOnlyInALaterRoundIsOnItsPageFromTheStart(): void
    {
        [$afternoon, $pia] = $this->afternoonRoundAndPia();
        $this->enter($pia, $afternoon);

        $state = $this->state();
        self::assertIsArray($state['round']);
        self::assertSame($afternoon, $state['round']['id'], 'not "you are not entered in this round" of the morning one');
        self::assertNotNull($state['entry']);
        self::assertIsArray($state['mercure']);
        self::assertSame(['/round-stopwatch/' . $afternoon, '/round-stopwatch/' . self::ROUND_1], $state['mercure']['topics']);
        self::assertSame($afternoon, $this->heartbeatRound());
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
     * The afternoon's online round and Pia, who is in no round yet
     *
     * @return array{string, string} the ids of the round and of Pia
     */
    private function afternoonRoundAndPia(): array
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
        $entityManager->flush();

        return [$afternoon->id->toString(), $pia->id->toString()];
    }

    /**
     * @return array<mixed>
     */
    private function topicsOfThePageOfPia(): array
    {
        $entityManager = $this->entityManager();
        $morning = $this->onlineRound();
        $pia = new CompetitionParticipant(id: Uuid::uuid7(), name: 'Pia Pairs', country: null, competition: $morning->competition);
        $pia->assignOnlineToken(self::TOKEN, $morning->startsAt->modify('-1 day'));
        $entityManager->persist($pia);
        $entityManager->flush();

        return $this->topicsOfThePage(self::ROUND_1);
    }

    private function addRound(string $fromTheMorning): string
    {
        $entityManager = $this->entityManager();
        $morning = $this->onlineRound();
        $startsAt = $morning->startsAt->modify($fromTheMorning);
        $round = new CompetitionRound(id: Uuid::uuid7(), competition: $morning->competition, name: 'Added ' . $fromTheMorning, minutesLimit: 60, startsAt: $startsAt);
        $entityManager->persist($round);
        $entityManager->persist(new OnlineRound(Uuid::uuid7(), $round, $startsAt->modify('-7 days'), null));
        $entityManager->flush();

        return $round->id->toString();
    }

    private function enter(string $participantId, string $roundId): void
    {
        $entityManager = $this->entityManager();
        $participant = $entityManager->find(CompetitionParticipant::class, $participantId);
        $round = $entityManager->find(CompetitionRound::class, $roundId);
        self::assertNotNull($participant);
        self::assertNotNull($round);
        $entityManager->persist(new CompetitionParticipantRound(Uuid::uuid7(), $participant, $round));
        $entityManager->flush();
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

    /**
     * The topic of the stopwatch's own update - one. The clock also tells the event day's lounge
     * (LoungeSignal::clockChanged(), a data-free `online.venue` signal of its own on every round of the event + the hosts)
     */
    private function pushedTopic(): string
    {
        $updates = array_values(array_filter(
            self::hub()->getPublishedUpdates(),
            static fn (\Symfony\Component\Mercure\Update $update): bool => !str_contains($update->getData(), '"type"'),
        ));
        self::assertCount(1, $updates);
        $topic = $updates[0]->getTopics()[0] ?? null;
        self::assertIsString($topic);

        return $topic;
    }

    private static function hub(): NullMercureHub
    {
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        assert($hub instanceof NullMercureHub);

        return $hub;
    }
}
