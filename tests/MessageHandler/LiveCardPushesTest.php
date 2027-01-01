<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\Stopwatch;
use SpeedPuzzling\Web\Message\AddPuzzleToCompetitionRound;
use SpeedPuzzling\Web\Message\AssignStopwatchPuzzle;
use SpeedPuzzling\Web\Message\DeliverLiveCard;
use SpeedPuzzling\Web\Message\EditLockScreenSettings;
use SpeedPuzzling\Web\Message\EndStoppedStopwatchCard;
use SpeedPuzzling\Web\Message\JoinStopwatch;
use SpeedPuzzling\Web\Message\RegisterLiveCardToken;
use SpeedPuzzling\Web\Message\RegisterPushDevice;
use SpeedPuzzling\Web\Message\RemoveOwnPushDevice;
use SpeedPuzzling\Web\Message\RenameStopwatch;
use SpeedPuzzling\Web\Message\ResetStopwatch;
use SpeedPuzzling\Web\Message\ResumeStopwatch;
use SpeedPuzzling\Web\Message\SendStopwatchCards;
use SpeedPuzzling\Web\Message\SetStopwatchBackToZero;
use SpeedPuzzling\Web\Message\SignOutPushDevice;
use SpeedPuzzling\Web\Message\StartStopwatch;
use SpeedPuzzling\Web\Message\StopStopwatch;
use SpeedPuzzling\Web\MessageHandler\DeliverLiveCardHandler;
use SpeedPuzzling\Web\MessageHandler\EndStoppedStopwatchCardHandler;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;
use SpeedPuzzling\Web\Services\Push\ApnsClient;
use SpeedPuzzling\Web\Services\Push\PushDeviceRevocation;
use SpeedPuzzling\Web\Services\StopwatchJoinCode;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionApiFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\StopwatchFixture;
use SpeedPuzzling\Web\Tests\HiddenResults\HiddenResultScenario;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\ReadsRoundAutomaticReveal;
use SpeedPuzzling\Web\Tests\StopwatchesToJoin;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\PushHttpMock;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\LiveCard;
use SpeedPuzzling\Web\Value\LiveCardEvent;
use SpeedPuzzling\Web\Value\LiveCardPush;
use SpeedPuzzling\Web\Value\LiveCardSide;
use SpeedPuzzling\Web\Value\PushEnvironment;
use SpeedPuzzling\Web\Value\PushInstallationCookie;
use SpeedPuzzling\Web\Value\PushPlatform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * A stopwatch changed on one phone reaches the lock screens of the others (docs/features/mobile-apps/push-notifications.md "Lock
 * screen cards: which phones hear of a change"): who hears, what it says and what the answers of APNs and FCM do.
 */
final class LiveCardPushesTest extends KernelTestCase
{
    use HiddenResultScenario;
    use OverridesFeatureFlagEnv;
    use ReadsRoundAutomaticReveal;
    use StopwatchesToJoin;

    private const string RUNNING = StopwatchFixture::STOPWATCH_RUNNING;
    private const string STOPPED = StopwatchFixture::STOPWATCH_PAUSED;
    private const string SECRET_NAME = 'Lighthouse Secret';

    protected function setUp(): void
    {
        $this->overrideFeatureFlagEnv('LIVE_CARD_PUSHES', true);
        self::bootKernel();
        PushHttpMock::reset();
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testAStopOnOnePhoneReachesTheOthersInTheContractsForm(): void
    {
        $this->iPhone('iphone-tapped');
        $this->iPhone('iphone-other');
        $this->android('android-0001');
        $this->android('android-0002', '1.5.9');

        $this->on('iphone-tapped', new StopStopwatch(Uuid::fromString(self::RUNNING), PlayerFixture::PLAYER_REGULAR_USER_ID));
        $this->workOff();

        $requests = PushHttpMock::requests();
        self::assertCount(2, $requests, 'not the phone that was tapped, not an app that knows no cards');

        // APNs: the card's own token, the names Apple and the installed apps know
        self::assertSame('https://api.sandbox.push.apple.com/3/device/' . self::token('iphone-other'), $requests[0]['url']);
        $headers = strtolower(implode("\n", $requests[0]['headers']));
        self::assertStringContainsString('apns-push-type: liveactivity', $headers);
        self::assertStringContainsString('apns-topic: com.myspeedpuzzling.app.push-type.liveactivity', $headers);
        self::assertStringContainsString('apns-priority: 10', $headers);

        $stoppedAtMs = TestClock::now()->getTimestamp() * 1000;
        $card = [
            'v' => 1,
            'id' => 'stopwatch-' . self::RUNNING,
            'kind' => 'stopwatch',
            'rev' => 3,
            'title' => 'Stopwatch',
            'left' => ['label' => 'Stopped', 'text' => '10:00'],
            'right' => null,
            'progress' => null,
            'note' => null,
            'button' => 'Continue',
            'action' => 'continue',
            'path' => '/en/stopwatch/' . self::RUNNING,
            'line' => ['title' => 'Stopwatch', 'text' => 'Stopped: 10:00'],
            'goneAtMs' => $stoppedAtMs + 2 * 3_600_000,
        ];
        self::assertSame(['aps' => ['timestamp' => TestClock::now()->getTimestamp(), 'event' => 'update', 'content-state' => $card]], json_decode($requests[0]['body'], true));

        // FCM: data only, one key, JSON text - LiveCardPush.kt of the Android app reads exactly this
        self::assertSame(['message' => [
            'token' => self::token('android-0001'),
            'data' => ['live_card' => json_encode(['event' => 'update', 'card' => $card], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)],
            'android' => ['priority' => 'high', 'ttl' => '28800s', 'collapse_key' => 'stopwatch-' . self::RUNNING],
        ]], json_decode($requests[1]['body'], true));
    }

    /**
     * The clock of a common start begins some seconds after the tap: a card told at the tap would count from a moment still to come
     */
    public function testACommonStartIsToldWhenItComes(): void
    {
        [$id, $code] = $this->stopwatchToJoin(PlayerFixture::PLAYER_REGULAR);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new JoinStopwatch(Uuid::fromString($id), PlayerFixture::PLAYER_WITH_STRIPE_USER_ID, StopwatchJoinCode::hashOf($code)));
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $transport->reset();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new StartStopwatch(Uuid::fromString($id), PlayerFixture::PLAYER_REGULAR_USER_ID, null, 1000));

        $waits = [];

        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();

            if ($message instanceof SendStopwatchCards) {
                $waits[$message->playerId] = $envelope->last(DelayStamp::class)?->getDelay();
            }
        }

        ksort($waits);
        $expected = [PlayerFixture::PLAYER_REGULAR => 3000, PlayerFixture::PLAYER_WITH_STRIPE => 3000];
        ksort($expected);
        self::assertSame($expected, $waits);
    }

    public function testTheOtherChangesAreToldToo(): void
    {
        $this->iPhone('iphone-other', self::STOPPED);
        $this->android('android-0001');
        $id = Uuid::fromString(self::STOPPED);
        $me = PlayerFixture::PLAYER_REGULAR_USER_ID;

        $this->on(null, new ResumeStopwatch($id, $me));
        $this->workOff();
        self::assertSame(['update', 'update'], self::events());
        self::assertSame(4, self::cards()[0]['rev'] ?? null);
        self::assertArrayHasKey('clock', (array) (self::cards()[0]['left'] ?? []));

        PushHttpMock::reset();
        $this->on(null, new RenameStopwatch($id, $me, 'Evening race'));
        $this->workOff();
        self::assertSame('Evening race', self::cards()[0]['title'] ?? null);
        self::assertSame(4, self::cards()[0]['rev'] ?? null, 'a name is no lap: the apps take an equal rev');

        PushHttpMock::reset();
        $this->on(null, new RenameStopwatch($id, $me, null));
        $this->asyncTransport()->reset();
        $this->on(null, new AssignStopwatchPuzzle($id, $me, null));
        $this->workOff();
        self::assertSame('Stopwatch', self::cards()[0]['title'] ?? null);

        // Deleted: nothing is left to count from, the end says the last state
        PushHttpMock::reset();
        $this->on(null, new ResetStopwatch($id, $me));
        $this->workOff();
        $requests = PushHttpMock::requests();
        self::assertSame(['end', 'end'], self::events());
        $aps = self::aps($requests[0]['body']);
        self::assertSame(TestClock::now()->getTimestamp(), $aps['dismissal-date'] ?? null);
        self::assertSame(['id' => 'stopwatch-' . self::STOPPED, 'rev' => 5], array_intersect_key((array) $aps['content-state'], ['id' => 1, 'rev' => 1]));
        self::assertSame(['event' => 'end', 'id' => 'stopwatch-' . self::STOPPED, 'rev' => 5], self::androidSays($requests[1]['body']));
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM live_card_token'), 'an ended card has no token any more');
    }

    public function testTheFirstStartOfAStopwatchThatNeverRanIsToldLikeAContinue(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $player = $entityManager->find(Player::class, PlayerFixture::PLAYER_REGULAR);
        self::assertNotNull($player);
        $stopwatch = new Stopwatch(Uuid::uuid7(), $player, null);
        $entityManager->persist($stopwatch);
        $entityManager->flush();
        $id = $stopwatch->id->toString();

        // No card to register for while it never ran
        $this->iPhone('iphone-early', $id);
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM live_card_token'));

        $this->android('android-0001');
        $this->android('android-tapped');
        $start = new StartStopwatch($stopwatch->id, PlayerFixture::PLAYER_REGULAR_USER_ID, null, tappedMillisecondsAgo: 2000);
        $this->on('android-tapped', $start);
        $this->workOff();

        self::assertCount(1, PushHttpMock::requests(), 'not the phone that was tapped');
        $said = self::androidSays(PushHttpMock::requests()[0]['body']);
        self::assertSame('update', $said['event']);
        $card = (array) $said['card'];
        self::assertSame(2, $card['rev']);
        self::assertSame(['label' => 'Running', 'clock' => ['mode' => 'up', 'atMs' => TestClock::now()->getTimestamp() * 1000 - 2000]], $card['left']);

        // Sent again (its answer was lost): nothing changes, nothing is told
        PushHttpMock::reset();
        $this->on('android-tapped', $start);
        self::assertSame([], $this->sent(SendStopwatchCards::class));
    }

    /** "Back to 0:00" of a stopwatch for several people is a new one: its number starts again without ever falling */
    public function testBackToZeroEndsTheOldCardAndTheNewOneWaitsForItsFirstStart(): void
    {
        $this->iPhone('iphone-other', self::STOPPED);
        $this->android('android-0001');
        $me = PlayerFixture::PLAYER_REGULAR_USER_ID;
        $new = Uuid::uuid7();

        $this->on(null, new SetStopwatchBackToZero(Uuid::fromString(self::STOPPED), $new, $me));
        $this->workOff();
        $requests = PushHttpMock::requests();
        self::assertSame(['end', 'end'], self::events());
        $old = ['id' => 'stopwatch-' . self::STOPPED, 'rev' => 3];
        self::assertSame($old, array_intersect_key((array) self::aps($requests[0]['body'])['content-state'], $old));
        self::assertSame(['event' => 'end', ...$old], self::androidSays($requests[1]['body']));

        PushHttpMock::reset();
        $this->on(null, new StartStopwatch($new, $me, null));
        $this->workOff();
        self::assertCount(1, PushHttpMock::requests());
        $said = self::androidSays(PushHttpMock::requests()[0]['body']);
        self::assertSame('update', $said['event']);
        self::assertSame(['id' => 'stopwatch-' . $new->toString(), 'rev' => 2], array_intersect_key((array) $said['card'], $old));
    }

    public function testAFinishedStopwatchTakesTheCardsAway(): void
    {
        $this->iPhone('iphone-tapped', self::STOPPED);
        $this->iPhone('iphone-other', self::STOPPED);

        $this->from('iphone-tapped', function (): void {
            $entityManager = self::getContainer()->get(EntityManagerInterface::class);
            $puzzle = $entityManager->find(Puzzle::class, PuzzleFixture::PUZZLE_500_01);
            self::assertNotNull($puzzle);
            self::getContainer()->get(StopwatchRepository::class)->get(self::STOPPED)->finish($puzzle);
            $entityManager->flush();
        });
        $this->workOff();

        self::assertSame(['end'], self::events());
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM live_card_token'));
    }

    public function testChangedAndDeletedInOneGoItIsToldAsDeleted(): void
    {
        $this->iPhone('iphone-other');

        $this->from('iphone-tapped', function (): void {
            $entityManager = self::getContainer()->get(EntityManagerInterface::class);
            $stopwatch = self::getContainer()->get(StopwatchRepository::class)->get(self::RUNNING);
            $stopwatch->rename('Last words');
            $entityManager->remove($stopwatch);
            $entityManager->flush();
        });
        $this->workOff();

        self::assertSame(['end'], self::events());
    }

    public function testSwitchedOffByTheOperatorsNothingIsSent(): void
    {
        $this->iPhone('iphone-other');
        $this->overrideFeatureFlagEnv('LIVE_CARD_PUSHES', false);
        $this->on(null, new StopStopwatch(Uuid::fromString(self::RUNNING), PlayerFixture::PLAYER_REGULAR_USER_ID));

        self::assertSame([], $this->sent(SendStopwatchCards::class));
        // What still waited in the queue
        $this->deliver(self::RUNNING, 3);
        self::assertSame([], PushHttpMock::requests());
    }

    public function testAStoppedCardGoesAfterTwoHoursUnlessItWasContinued(): void
    {
        $this->iPhone('iphone-tapped');
        $id = Uuid::fromString(self::RUNNING);
        $this->on('iphone-tapped', new StopStopwatch($id, PlayerFixture::PLAYER_REGULAR_USER_ID));
        $delayed = $this->workOff();
        self::assertSame([], PushHttpMock::requests());

        self::assertCount(1, $delayed);
        $ending = $delayed[0]->getMessage();
        self::assertInstanceOf(EndStoppedStopwatchCard::class, $ending);
        self::assertSame(3, $ending->revision);
        self::assertSame(2 * 3_600_000, $delayed[0]->last(DelayStamp::class)?->getDelay());

        $this->moveClockTo(TestClock::now()->modify('+2 hours'));
        self::getContainer()->get(EndStoppedStopwatchCardHandler::class)($ending);
        $this->workOff();
        self::assertSame(['end'], self::events(), 'the phone that stopped it too');

        PushHttpMock::reset();
        $this->iPhone('iphone-tapped');
        $this->on('iphone-tapped', new ResumeStopwatch($id, PlayerFixture::PLAYER_REGULAR_USER_ID));
        $this->asyncTransport()->reset();
        self::getContainer()->get(EndStoppedStopwatchCardHandler::class)($ending);
        self::assertSame([], $this->sent(DeliverLiveCard::class));
    }

    public function testAStopThatWaitedOfflineForHoursTakesTheCardAwayAtOnce(): void
    {
        $this->iPhone('iphone-tapped', self::STOPPED);
        // Stopped 30 minutes ago; the phone comes back online much later
        $this->moveClockTo(TestClock::now()->modify('+3 hours'));
        $this->on('iphone-tapped', new RenameStopwatch(Uuid::fromString(self::STOPPED), PlayerFixture::PLAYER_REGULAR_USER_ID, 'Evening race'));
        $delayed = $this->workOff();

        self::assertCount(1, $delayed);
        self::assertSame(0, $delayed[0]->last(DelayStamp::class)?->getDelay());
        $this->bus()->dispatch($delayed[0]->getMessage(), [new ReceivedStamp('async')]);
        $this->workOff();
        self::assertSame(['end'], self::events());
        self::assertSame($this->clock()->now()->getTimestamp(), self::aps(PushHttpMock::requests()[0]['body'])['timestamp'], "the server's now, an iPhone drops an older one");
    }

    public function testAPushThatStartsACardHasTheNamesTheInstalledAppsKnow(): void
    {
        // For the rounds of a competition, nothing sends one yet
        $card = new LiveCard('round-1', 'round', 1, 'Round 1', LiveCardSide::text('Starts', '10:00'), null, null, null, 'Open', 'open', '/en/x', 'Round 1', 'Starts', null);
        $push = new LiveCardPush(LiveCardEvent::Start, $card, 'Round 1', 'Starts at 10:00');

        $aps = self::aps((string) json_encode(ApnsClient::liveCardPayload($push, TestClock::now())));
        self::assertSame('start', $aps['event']);
        self::assertSame('LiveCardAttributes', $aps['attributes-type']);
        self::assertSame(['id' => 'round-1', 'kind' => 'round'], $aps['attributes']);
        self::assertSame(['title' => 'Round 1', 'body' => 'Starts at 10:00'], $aps['alert']);
        self::assertSame(json_decode((string) json_encode($card), true), $aps['content-state']);

        $this->expectException(\InvalidArgumentException::class);
        new LiveCardPush(LiveCardEvent::Start, $card);
    }

    public function testAnOutdatedChangeIsNotSentAnyMore(): void
    {
        $this->iPhone('iphone-other', self::STOPPED);

        // The stopwatch has been stopped once: rev 3
        $this->deliver(self::STOPPED, 2);
        self::assertSame([], PushHttpMock::requests());
        $this->deliver(self::STOPPED, 3);
        self::assertSame(['update'], self::events());

        // Older than Apple keeps a card
        PushHttpMock::reset();
        $this->deliver(self::STOPPED, 3, TestClock::now()->modify('-8 hours'));
        self::assertSame([], PushHttpMock::requests());
    }

    public function testEveryCardSpeaksTheLanguageAndKeepsTheSwitchesOfItsPlayer(): void
    {
        $this->iPhone('iphone-other', self::STOPPED);
        $this->db()->executeStatement("UPDATE player SET locale = 'de' WHERE id = :id", ['id' => PlayerFixture::PLAYER_REGULAR]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $this->deliver(self::STOPPED, 3);
        $card = self::cards()[0];
        self::assertStringStartsWith('/de/', self::text($card['path']));
        self::assertStringContainsString('500 Teile', self::text($card['title']));
        self::assertNotNull($card['right'], 'the own best time');

        PushHttpMock::reset();
        $this->bus()->dispatch(new EditLockScreenSettings(PlayerFixture::PLAYER_REGULAR, ['best_time' => false]));
        $this->deliver(self::STOPPED, 3);
        self::assertNull(self::cards()[0]['right']);

        PushHttpMock::reset();
        $this->bus()->dispatch(new EditLockScreenSettings(PlayerFixture::PLAYER_REGULAR, ['stopwatch' => false]));
        $this->deliver(self::STOPPED, 3);
        self::assertSame(['end'], self::events());
        self::assertStringNotContainsString('500', self::text(self::cards()[0]['title']));
    }

    public function testASecretPuzzleAndAHiddenResultStayOffTheLockScreen(): void
    {
        $this->iPhone('iphone-other', self::STOPPED);
        $this->android('android-0001');

        $this->deliver(self::STOPPED, 3);
        $best = self::cards()[0]['right'];
        PushHttpMock::reset();
        // Faster than the 29:10 the player has
        $this->saveHidden(puzzleId: PuzzleFixture::PUZZLE_500_01, payloadOverrides: ['time' => '00:13:57']);
        $this->deliver(self::STOPPED, 3);
        self::assertSame($best, self::cards()[0]['right']);
        self::assertStringNotContainsString('13:57', PushHttpMock::requests()[0]['body']);

        // Became secret after it was queued: looked at when it is sent
        $roundPuzzleId = Uuid::uuid7();
        $this->bus()->dispatch(new AddPuzzleToCompetitionRound(
            roundPuzzleId: $roundPuzzleId,
            roundId: CompetitionApiFixture::ROUND_FUTURE,
            userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            brand: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            puzzle: self::SECRET_NAME,
            piecesCount: 1000,
            puzzlePhoto: null,
            eans: EanList::fromStored(null),
            brandCodes: BrandCodeList::fromStored(null),
            hideUntilRoundStarts: true,
            shownAutomaticRevealAt: self::automaticRevealOf(CompetitionApiFixture::ROUND_FUTURE),
        ));
        $this->db()->executeStatement(
            'UPDATE stopwatch SET puzzle_id = (SELECT puzzle_id FROM competition_round_puzzle WHERE id = :round) WHERE id = :id',
            ['round' => $roundPuzzleId->toString(), 'id' => self::STOPPED],
        );
        PushHttpMock::reset();
        $this->deliver(self::STOPPED, 3);
        $this->deliver(self::STOPPED, 3, platform: PushPlatform::Android);
        self::assertCount(2, PushHttpMock::requests());
        self::assertSame('Stopwatch', self::cards()[0]['title']);

        foreach (PushHttpMock::requests() as $request) {
            self::assertStringNotContainsString(self::SECRET_NAME, $request['body']);
        }
    }

    public function testACardOfSomebodyElsesStopwatchIsNeverKeptNorTold(): void
    {
        $this->iPhone('iphone-stranger', self::STOPPED, PlayerFixture::PLAYER_ADMIN);
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM live_card_token'));

        foreach (['round-019b2a00', 'stopwatch-nonsense', 'stopwatch-' . Uuid::uuid7()->toString()] as $cardId) {
            $this->bus()->dispatch(new RegisterLiveCardToken(PlayerFixture::PLAYER_REGULAR, 'iphone-0001', PushEnvironment::Sandbox, $cardId, self::token('x')));
        }
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM live_card_token'));

        // Not theirs any more since the token was taken: the card goes, and says nothing about it
        $this->iPhone('iphone-other', self::STOPPED);
        $this->db()->executeStatement('UPDATE live_card_token SET player_id = :id', ['id' => PlayerFixture::PLAYER_ADMIN]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->deliver(self::STOPPED, 3);
        self::assertSame(['end'], self::events());
        self::assertSame('Stopwatch', self::cards()[0]['title']);
    }

    public function testWhatTheProvidersAnswerDoesToTheTokens(): void
    {
        $this->iPhone('iphone-other', self::STOPPED);
        $this->android('android-0001');

        PushHttpMock::queue(503);

        try {
            $this->deliver(self::STOPPED, 3);
            self::fail('a busy provider is asked again later');
        } catch (RecoverableMessageHandlingException) {
        }
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM live_card_token'));

        PushHttpMock::queue(410, (string) json_encode(['reason' => 'Unregistered']));
        $this->deliver(self::STOPPED, 3);
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM live_card_token'));
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM push_device'));

        PushHttpMock::queue(404, (string) json_encode(['error' => ['code' => 404, 'status' => 'NOT_FOUND', 'details' => [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'UNREGISTERED']]]]));
        $this->deliver(self::STOPPED, 3, platform: PushPlatform::Android);
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM push_device'));

        // A mistake in what we send is no dead phone: it keeps its other notifications
        $this->android('android-0001');
        PushHttpMock::queue(400, (string) json_encode(['error' => ['code' => 400, 'status' => 'INVALID_ARGUMENT', 'message' => 'Android message is too big']]));
        $this->deliver(self::STOPPED, 3, platform: PushPlatform::Android);
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM push_device'));

        // One slow provider must not hold a transaction
        self::assertContains(HandledOutsideTransaction::class, class_implements(DeliverLiveCard::class));
    }

    public function testTheTokensGoWithThePhoneThePlayerAndTheTime(): void
    {
        $me = PlayerFixture::PLAYER_REGULAR;
        $rows = fn (): int => $this->rowCount('SELECT COUNT(*) FROM live_card_token');
        $register = function () use ($me): void {
            $this->iPhone('iphone-0001');
            $this->bus()->dispatch(new RegisterLiveCardToken($me, 'iphone-0001', PushEnvironment::Sandbox, null, self::token('start'), hash('sha256', 'secret')));
        };

        $register();
        self::assertSame(2, $rows());
        // Told again: the same rows
        $register();
        self::assertSame(2, $rows());

        // Somebody else signed out on it: not theirs to take away
        $this->bus()->dispatch(new SignOutPushDevice(PlayerFixture::PLAYER_ADMIN, 'iphone-0001'));
        self::assertSame(2, $rows());
        $this->bus()->dispatch(new SignOutPushDevice($me, 'iphone-0001'));
        self::assertSame(0, $rows());

        // Somebody else signs in without a sign-out: what the first one left goes
        $register();
        $this->bus()->dispatch(new RegisterLiveCardToken(PlayerFixture::PLAYER_ADMIN, 'iphone-0001', PushEnvironment::Sandbox, null, self::token('start'), hash('sha256', 'new')));
        self::assertSame([PlayerFixture::PLAYER_ADMIN], $this->db()->fetchFirstColumn('SELECT player_id FROM live_card_token'));
        self::assertSame(hash('sha256', 'new'), $this->db()->fetchOne('SELECT secret_hash FROM live_card_token'));

        // "Remove" beside the phone in the settings
        $register();
        $this->bus()->dispatch(new RegisterPushDevice($me, 'iphone-0001', PushPlatform::Ios, self::token('push'), PushEnvironment::Sandbox, '1.6.0'));
        $this->bus()->dispatch(new RemoveOwnPushDevice($me, self::text($this->db()->fetchOne('SELECT id FROM push_device'))));
        self::assertSame(0, $rows());

        // Old ones go with the next registration: a card after two days, a phone after a year
        $register();
        $this->db()->executeStatement("UPDATE live_card_token SET last_seen_at = :old", ['old' => TestClock::now()->modify('-3 days')->format('Y-m-d H:i:s')]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->iPhone('iphone-0002', self::STOPPED);
        self::assertSame(['start', 'stopwatch-' . self::STOPPED], $this->db()->fetchFirstColumn('SELECT card_id FROM live_card_token ORDER BY card_id'));
        $this->db()->executeStatement("UPDATE live_card_token SET last_seen_at = :old WHERE card_id = 'start'", ['old' => TestClock::now()->modify('-13 months')->format('Y-m-d H:i:s')]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->iPhone('iphone-0002', self::STOPPED);
        self::assertSame(1, $rows());

        // The account goes, and its phones with it
        self::assertSame('CASCADE', $this->db()->fetchOne("SELECT delete_rule FROM information_schema.referential_constraints JOIN information_schema.key_column_usage USING (constraint_name) WHERE table_name = 'live_card_token'"));
    }

    public function testANewPasswordTakesTheCardsTokensToo(): void
    {
        $this->iPhone('iphone-0001');
        self::getContainer()->get(PushDeviceRevocation::class)->forgetAllPhonesOf(PlayerFixture::PLAYER_REGULAR_USER_ID);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM live_card_token'));
    }

    // --- Helpers ---

    private static function token(string $installation): string
    {
        return hash('sha256', $installation) . str_repeat('0a', 16);
    }

    private function iPhone(string $installation, string $stopwatchId = self::RUNNING, string $playerId = PlayerFixture::PLAYER_REGULAR): void
    {
        $this->bus()->dispatch(new RegisterLiveCardToken($playerId, $installation, PushEnvironment::Sandbox, 'stopwatch-' . $stopwatchId, self::token($installation)));
    }

    private function android(string $installation, string $version = '1.6.0'): void
    {
        $this->bus()->dispatch(new RegisterPushDevice(PlayerFixture::PLAYER_REGULAR, $installation, PushPlatform::Android, self::token($installation), PushEnvironment::Production, $version));
    }

    /**
     * A change made by the page open on that phone (null = in a browser)
     */
    private function on(null|string $installation, object $message): void
    {
        $this->from($installation, fn () => $this->bus()->dispatch($message));
    }

    private function from(null|string $installation, callable $change): void
    {
        $requestStack = self::getContainer()->get(RequestStack::class);
        $requestStack->push(new Request(cookies: $installation === null ? [] : [PushInstallationCookie::NAME => $installation]));

        try {
            $change();
        } finally {
            $requestStack->pop();
        }
    }

    /**
     * What the workers do with the queue
     *
     * @return list<Envelope> what was queued with a delay
     */
    private function workOff(): array
    {
        foreach ($this->sent(SendStopwatchCards::class) as $message) {
            $this->bus()->dispatch($message, [new ReceivedStamp('async')]);
        }

        foreach ($this->sent(DeliverLiveCard::class) as $message) {
            $this->bus()->dispatch($message, [new ReceivedStamp('async')]);
        }

        $delayed = array_values(array_filter($this->asyncTransport()->getSent(), static fn (Envelope $envelope): bool => $envelope->last(DelayStamp::class) !== null));
        $this->asyncTransport()->reset();

        return $delayed;
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return list<T>
     */
    private function sent(string $class): array
    {
        $messages = [];

        foreach ($this->asyncTransport()->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof $class) {
                $messages[] = $envelope->getMessage();
            }
        }

        return $messages;
    }

    private function deliver(string $stopwatchId, int $revision, null|DateTimeImmutable $createdAt = null, PushPlatform $platform = PushPlatform::Ios): void
    {
        $target = $platform === PushPlatform::Ios
            ? $this->db()->fetchOne('SELECT id FROM live_card_token WHERE card_id = :card', ['card' => 'stopwatch-' . $stopwatchId])
            : $this->db()->fetchOne("SELECT id FROM push_device WHERE platform = 'android'");

        self::getContainer()->get(DeliverLiveCardHandler::class)(new DeliverLiveCard($platform, self::text($target), $stopwatchId, $revision, false, $createdAt ?? TestClock::now()));
    }

    /**
     * @return array<string, mixed>
     */
    private static function aps(string $body): array
    {
        /** @var array{aps?: array<string, mixed>} $payload */
        $payload = json_decode($body, true, flags: JSON_THROW_ON_ERROR);

        return $payload['aps'] ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    private static function androidSays(string $body): array
    {
        /** @var array{message: array{data: array{live_card: string}}} $payload */
        $payload = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $said */
        $said = json_decode($payload['message']['data']['live_card'], true, flags: JSON_THROW_ON_ERROR);

        return $said;
    }

    /**
     * @return list<mixed>
     */
    private static function events(): array
    {
        return array_map(static fn (array $request): mixed => self::aps($request['body'])['event'] ?? self::androidSays($request['body'])['event'], PushHttpMock::requests());
    }

    /**
     * The iPhones' cards
     *
     * @return list<array<string, mixed>>
     */
    private static function cards(): array
    {
        $cards = [];

        foreach (PushHttpMock::requests() as $request) {
            $state = self::aps($request['body'])['content-state'] ?? null;

            if (is_array($state)) {
                /** @var array<string, mixed> $state */
                $cards[] = $state;
            }
        }

        return $cards;
    }
}
