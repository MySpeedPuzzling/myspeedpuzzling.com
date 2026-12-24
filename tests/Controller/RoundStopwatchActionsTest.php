<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\StartRoundStopwatch;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueLiveUpdates;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The round stopwatch's actions (AbstractRoundStopwatchController): every form needs the stateless CSRF token, the open
 * pages learn the new state from one public update on `/round-stopwatch/{roundId}` sent after the dispatch returned
 * (RoundStopwatchLiveUpdates - the state read back from the database), a refusal changes nothing and is said, and the
 * online control room may ask for JSON.
 */
final class RoundStopwatchActionsTest extends WebTestCase
{
    private const string ROUND = CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION;
    private const string TOPIC = '/round-stopwatch/' . self::ROUND;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
    }

    public function testStartRunsTheClockAndTellsEveryPageAfterTheWrite(): void
    {
        $this->post('/en/start-round-stopwatch/' . self::ROUND);

        self::assertResponseRedirects('/en/round-stopwatch/' . self::ROUND);
        self::assertSame('running', $this->column('stopwatch_status'));

        $update = $this->onlyUpdate();
        self::assertSame([self::TOPIC], $update->getTopics());
        self::assertFalse($update->isPrivate(), 'the stopwatch topic is public - projector pages and phones without an account');

        $payload = self::payload($update);
        self::assertSame(self::ROUND, $payload['roundId']);
        self::assertSame('running', $payload['status']);
        self::assertSame(60, $payload['minutesLimit']);
        self::assertIsString($payload['startedAt']);
        self::assertIsInt($payload['startedAtMs']);
        self::assertSame(new DateTimeImmutable($payload['startedAt'])->getTimestamp() * 1000, $payload['startedAtMs']);
        self::assertNull($payload['stoppedAt']);
        self::assertNull($payload['stoppedAtMs']);
        self::assertIsInt($payload['asOfMs']);
        self::assertIsString($payload['stateHash']);
        self::assertArrayNotHasKey('type', $payload, 'the live entry tells stopwatch updates by the missing type');
    }

    public function testAStartFromTheControlPageStaysThere(): void
    {
        $page = $this->browser->request('GET', '/en/manage-round-stopwatch/' . self::ROUND);
        self::assertSame('1', $page->filter('form[action="/en/start-round-stopwatch/' . self::ROUND . '"] input[name="stay"]')->attr('value'));

        $this->browser->request('POST', '/en/start-round-stopwatch/' . self::ROUND, ['_token' => 'csrf-token', 'stay' => '1'], [], ['HTTP_ORIGIN' => 'http://localhost']);

        self::assertResponseRedirects('/en/manage-round-stopwatch/' . self::ROUND);
        self::assertSame('running', $this->column('stopwatch_status'));
    }

    public function testStopAndResetTellThePagesToo(): void
    {
        $this->post('/en/start-round-stopwatch/' . self::ROUND);
        $this->post('/en/stop-round-stopwatch/' . self::ROUND);

        self::assertResponseRedirects('/en/manage-round-stopwatch/' . self::ROUND);
        self::assertSame('stopped', $this->column('stopwatch_status'));

        $stopped = self::payload($this->onlyUpdate());
        self::assertSame('stopped', $stopped['status']);
        self::assertIsInt($stopped['stoppedAtMs']);

        $this->post('/en/reset-round-stopwatch/' . self::ROUND);

        self::assertResponseRedirects('/en/manage-round-stopwatch/' . self::ROUND);
        self::assertNull($this->column('stopwatch_status'));

        $reset = self::payload($this->onlyUpdate());
        self::assertNull($reset['status']);
        self::assertNull($reset['startedAtMs']);
        self::assertNotSame($stopped['stateHash'], $reset['stateHash']);
    }

    public function testWithoutTheTokenNothingHappens(): void
    {
        foreach (['start', 'stop', 'reset'] as $action) {
            $this->browser->request('POST', '/en/' . $action . '-round-stopwatch/' . self::ROUND, [], [], ['HTTP_ORIGIN' => 'http://localhost']);

            self::assertResponseRedirects('/en/manage-round-stopwatch/' . self::ROUND);
            self::assertNull($this->column('stopwatch_status'));
            self::assertSame([], self::hub()->getPublishedUpdates());
        }

        $this->browser->followRedirect();
        self::assertSelectorTextContains('main > [data-flash]', 'open too long');
    }

    public function testAForeignPageCannotPostTheForm(): void
    {
        $this->browser->request('POST', '/en/start-round-stopwatch/' . self::ROUND, ['_token' => 'csrf-token'], [], ['HTTP_ORIGIN' => 'https://evil.example']);

        self::assertResponseRedirects('/en/manage-round-stopwatch/' . self::ROUND);
        self::assertNull($this->column('stopwatch_status'));
    }

    public function testTheControlRoomGetsJson(): void
    {
        $this->post('/en/start-round-stopwatch/' . self::ROUND, json: true);

        self::assertResponseIsSuccessful();
        self::assertTrue($this->browser->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertTrue($this->browser->getResponse()->headers->hasCacheControlDirective('private'));
        $answer = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);
        self::assertIsArray($answer['stopwatch']);
        self::assertSame('running', $answer['stopwatch']['status']);
        self::assertSame(self::payload($this->onlyUpdate())['stateHash'], $answer['stopwatch']['stateHash']);

        $this->browser->request('POST', '/en/stop-round-stopwatch/' . self::ROUND, [], [], ['HTTP_ORIGIN' => 'http://localhost', 'HTTP_ACCEPT' => 'application/json']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('{"error":"invalid_csrf"}', $this->browser->getResponse()->getContent());
        self::assertSame('running', $this->column('stopwatch_status'));
    }

    /**
     * A Reset of an online round starts a fresh run - refused while the round has official results: said on the
     * control page, `results_confirmed` 409 as JSON, nothing changes
     */
    public function testAResetOverAnOnlineRoundsResultsIsRefusedAndSaid(): void
    {
        $online = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
        $connection = self::getContainer()->get(Connection::class);
        $this->startedOnline();
        $connection->executeStatement('UPDATE competition_participant_round SET result_seconds = 1234 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);

        $this->post('/en/reset-round-stopwatch/' . $online);

        self::assertResponseRedirects('/en/manage-round-stopwatch/' . $online);
        self::assertSame([], self::hub()->getPublishedUpdates());
        self::assertSame('running', $connection->fetchOne('SELECT stopwatch_status FROM competition_round WHERE id = :id', ['id' => $online]));
        $this->browser->followRedirect();
        self::assertSelectorTextContains('main > [data-flash]', 'Clear them at the results desk first');

        $this->post('/en/reset-round-stopwatch/' . $online, json: true);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('{"error":"results_confirmed"}', $this->browser->getResponse()->getContent());
    }

    /**
     * "End now" ends an online round for good (docs/features/online-competitions/README.md §5.1): Start - now, in 10 s
     * or at a set time - is refused and said (`ended_use_reset` 409 as JSON, a flash on the control page), nothing is
     * written or published; the pages offer no Start while it is stopped, only Reset
     */
    public function testAnEndedOnlineRoundIsNotStartedAgain(): void
    {
        $online = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
        $connection = self::getContainer()->get(Connection::class);
        $this->startedOnline();
        $this->post('/en/stop-round-stopwatch/' . $online);
        $before = $connection->fetchAssociative('SELECT stopwatch_status, stopwatch_started_at, stopwatch_stopped_at FROM competition_round WHERE id = :id', ['id' => $online]);
        self::assertIsArray($before);
        self::assertSame('stopped', $before['stopwatch_status']);

        $this->post('/en/start-round-stopwatch/' . $online);

        self::assertResponseRedirects('/en/manage-round-stopwatch/' . $online);
        self::assertSame([], self::hub()->getPublishedUpdates());
        self::assertSame($before, $connection->fetchAssociative('SELECT stopwatch_status, stopwatch_started_at, stopwatch_stopped_at FROM competition_round WHERE id = :id', ['id' => $online]));
        $page = $this->browser->followRedirect();
        self::assertSelectorTextContains('main > [data-flash]', 'This online round has ended - Reset it to run it again.');
        // The page offers Reset, no start at all
        self::assertCount(0, $page->filter('form[action$="/en/start-round-stopwatch/' . $online . '"]'));
        self::assertNotNull($page->filter('input[name="countdown"]')->closest('[data-stopwatch-when]')?->attr('hidden'));
        self::assertNull($page->filter('form[action$="/en/reset-round-stopwatch/' . $online . '"]')->closest('[data-stopwatch-when]')?->attr('hidden'));
        $projector = $this->browser->request('GET', '/en/round-stopwatch/' . $online);
        self::assertNotNull($projector->filter('form[action$="/en/start-round-stopwatch/' . $online . '"]')->closest('[data-stopwatch-when]')?->attr('hidden'));

        $this->post('/en/start-round-stopwatch/' . $online, json: true);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('{"error":"ended_use_reset"}', $this->browser->getResponse()->getContent());

        // The control room's "Start in 10 s"
        self::hub()->reset();
        $this->browser->request('POST', '/en/round-stopwatch/' . $online . '/schedule', ['_token' => 'csrf-token', 'countdown' => '10'], [], ['HTTP_ORIGIN' => 'http://localhost', 'HTTP_ACCEPT' => 'application/json']);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('{"error":"ended_use_reset"}', $this->browser->getResponse()->getContent());
        self::assertSame([], self::hub()->getPublishedUpdates());
        self::assertSame($before, $connection->fetchAssociative('SELECT stopwatch_status, stopwatch_started_at, stopwatch_stopped_at FROM competition_round WHERE id = :id', ['id' => $online]));

        // A Reset runs it again - and takes the lounge microphone of before the start along: nothing would switch it off then
        $connection->executeStatement(
            "INSERT INTO live_video_voice (id, competition_id, scope, participant_id, custom_participant_id, allowed_at) SELECT gen_uuid_v7(), competition_id, :scope, :olivia, 'p:olivia', stopwatch_started_at - interval '1 minute' FROM competition_round WHERE id = :id",
            ['scope' => LiveVideoScope::hall(self::getContainer()->get(CompetitionRoundRepository::class)->get($online))->value, 'olivia' => OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'id' => $online],
        );
        $this->post('/en/reset-round-stopwatch/' . $online);
        self::assertSame([], $connection->fetchFirstColumn('SELECT id FROM live_video_voice'));
        $this->post('/en/start-round-stopwatch/' . $online);
        self::assertResponseRedirects('/en/round-stopwatch/' . $online);
        self::assertSame('scheduled', $connection->fetchOne('SELECT stopwatch_status FROM competition_round WHERE id = :id', ['id' => $online]));
    }

    /**
     * An online round starts with a countdown only (start-precision.md): the pages offer nothing else, and a "Start" from
     * a page opened before that is the 10-second countdown, counted from the press - a second press moves nothing
     */
    public function testAnOnlineRoundStartsWithACountdownOnly(): void
    {
        $online = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
        $page = $this->browser->request('GET', '/en/manage-round-stopwatch/' . $online);
        self::assertCount(0, $page->filter('form[action$="/en/start-round-stopwatch/' . $online . '"]'));
        self::assertCount(1, $page->filter('form[data-stopwatch-start] input[name="countdown"]'));
        $projector = $this->browser->request('GET', '/en/round-stopwatch/' . $online);
        self::assertSame('Start in 10 s', trim($projector->filter('form[action$="/en/start-round-stopwatch/' . $online . '"] button')->text()));

        $this->post('/en/start-round-stopwatch/' . $online, fields: ['clicked_at' => (string) (TestClock::milliseconds() - 1_200)]);

        self::assertResponseRedirects('/en/round-stopwatch/' . $online);
        $pushed = self::payload($this->onlyUpdate());
        self::assertSame('scheduled', $pushed['status']);
        self::assertSame(TestClock::milliseconds() + 9_000, $pushed['startedAtMs']);

        $this->post('/en/start-round-stopwatch/' . $online, json: true);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('{"error":"start_scheduled"}', $this->browser->getResponse()->getContent());
        self::assertSame([], self::hub()->getPublishedUpdates());
    }

    /**
     * The control room's "End now" (JSON) pushes the ended clock on the very topic every participant's phone follows -
     * the phones stop at once (the heartbeat's state hash is only the fallback for a phone without a live stream)
     */
    public function testEndNowOfAnOnlineRoundIsPushedToEveryPhone(): void
    {
        $online = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
        $this->startedOnline();

        $this->post('/en/stop-round-stopwatch/' . $online, json: true);

        self::assertResponseIsSuccessful();
        $update = $this->onlyUpdate();
        self::assertSame(['/round-stopwatch/' . $online], $update->getTopics());
        self::assertFalse($update->isPrivate());
        $pushed = self::payload($update);
        self::assertSame('stopped', $pushed['status']);
        self::assertIsInt($pushed['stoppedAtMs']);
        self::assertIsInt($pushed['asOfMs']);

        // The phone's subscription lists exactly this topic
        $this->browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/state');
        self::assertResponseIsSuccessful();
        $state = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($state);
        self::assertIsArray($state['mercure']);
        self::assertSame($update->getTopics(), $state['mercure']['topics']);
        self::assertIsArray($state['round']);
        self::assertSame($pushed['stoppedAtMs'], $state['round']['stoppedAtMs']);
    }

    /**
     * In person Stop is a pause and Start resumes it - unchanged, and the pages keep offering Start while stopped
     */
    public function testAStoppedInPersonRoundIsResumed(): void
    {
        $this->post('/en/start-round-stopwatch/' . self::ROUND);
        $this->post('/en/stop-round-stopwatch/' . self::ROUND);

        $page = $this->browser->request('GET', '/en/manage-round-stopwatch/' . self::ROUND);
        self::assertSame('idle stopped', $page->filter('form[action$="/en/start-round-stopwatch/' . self::ROUND . '"]')->closest('[data-stopwatch-when]')?->attr('data-stopwatch-when'));
        self::assertNull($page->filter('form[action$="/en/start-round-stopwatch/' . self::ROUND . '"]')->closest('[data-stopwatch-when]')->attr('hidden'));
        $projector = $this->browser->request('GET', '/en/round-stopwatch/' . self::ROUND);
        self::assertNull($projector->filter('form[action$="/en/start-round-stopwatch/' . self::ROUND . '"]')->closest('[data-stopwatch-when]')?->attr('hidden'));

        $this->post('/en/start-round-stopwatch/' . self::ROUND);

        self::assertResponseRedirects('/en/round-stopwatch/' . self::ROUND);
        self::assertSame('running', $this->column('stopwatch_status'));
        self::assertNull($this->column('stopwatch_stopped_at'));
        self::assertSame('running', self::payload($this->onlyUpdate())['status']);
    }

    public function testANonOrganiserIsDenied(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->post('/en/start-round-stopwatch/' . self::ROUND);

        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->column('stopwatch_status'));
        self::assertSame([], self::hub()->getPublishedUpdates());
    }

    /**
     * The online round running since now - the pages start it with a countdown only
     */
    /**
     * The hosts' attendance page: pairs nobody confirmed are urgent once their round starts and go with its end
     */
    public function testTheClockOfAPairRoundReachesTheAttendancePage(): void
    {
        $container = self::getContainer();
        $pairs = OnlineVenueScene::addTeamRound($container->get(Connection::class), $container->get(MessageBusInterface::class), joinLink: false);
        $topic = OnlineVenueLiveUpdates::attendanceTopic(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);

        foreach (['/en/round-stopwatch/' . $pairs . '/schedule' => 1, '/en/stop-round-stopwatch/' . $pairs => 1, '/en/round-stopwatch/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '/schedule' => 0] as $url => $told) {
            $this->post($url, json: true, fields: str_ends_with($url, 'schedule') ? ['countdown' => '10'] : []);
            self::assertResponseIsSuccessful($url);
            self::assertCount($told, array_filter(self::hub()->getPublishedUpdates(), static fn (Update $update): bool => $update->getTopics() === [$topic]), $url);
        }
    }

    private function startedOnline(): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new StartRoundStopwatch(OnlineRoundsFixture::ROUND_ONLINE_SOLO));
    }

    /**
     * @param array<string, string> $fields
     */
    private function post(string $url, bool $json = false, array $fields = []): void
    {
        self::hub()->reset();

        $server = ['HTTP_ORIGIN' => 'http://localhost'];

        if ($json) {
            $server['HTTP_ACCEPT'] = 'application/json';
        }

        $this->browser->request('POST', $url, ['_token' => 'csrf-token', ...$fields], [], $server);
    }

    /**
     * The stopwatch's own update - one. An online round's clock also tells its lounge (LoungeSignal::clockChanged(): who
     * may be in it changes with the clock), a data-free `online.venue` signal of its own
     */
    private function onlyUpdate(): Update
    {
        $updates = array_values(array_filter(
            self::hub()->getPublishedUpdates(),
            static fn (Update $update): bool => !str_contains($update->getData(), '"type"'),
        ));
        self::assertCount(1, $updates);

        return $updates[0];
    }

    /**
     * @return array<string, mixed>
     */
    private static function payload(Update $update): array
    {
        $payload = json_decode($update->getData(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        /** @var array<string, mixed> $payload */
        return $payload;
    }

    private function column(string $column): mixed
    {
        return self::getContainer()->get(Connection::class)->fetchOne(
            sprintf('SELECT %s FROM competition_round WHERE id = :id', $column),
            ['id' => self::ROUND],
        );
    }

    private static function hub(): NullMercureHub
    {
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        assert($hub instanceof NullMercureHub);

        return $hub;
    }
}
