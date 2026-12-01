<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Message\SetNewPuzzleArtists;
use SpeedPuzzling\Web\Query\GetArtists;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Services\AddFormArtists;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Tests\TestClock;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The add form's artist step never throws - whatever the bus, the input or the switch (docs/features/artists/README.md
 * "P3"): the result is saved before it runs, and its answer is returned after it.
 */
final class AddFormArtistsTest extends KernelTestCase
{
    private const string NEW_PUZZLE = '018d0003-0000-0000-0000-0000000a0001';

    private TestHandler $logs;

    /** @var list<object> */
    private array $dispatched = [];

    private null|\Throwable $busFailure = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->logs = new TestHandler();
        $this->dispatched = [];
        $this->busFailure = null;
        $this->signIn(PlayerFixture::PLAYER_REGULAR);
    }

    public function testTheKeptArtistsAreDispatchedForTheNewPuzzleOfTheSignedInPlayer(): void
    {
        $request = $this->request([ArtistFixture::ARTIST_MILO, 'new:Hana Watercolour', 'Hana  watercolour', '']);

        $this->service()->saveSubmitted($request, self::NEW_PUZZLE);

        self::assertEquals([new SetNewPuzzleArtists(self::NEW_PUZZLE, PlayerFixture::PLAYER_REGULAR, [ArtistFixture::ARTIST_MILO, 'new:Hana Watercolour'])], $this->dispatched);
        self::assertSame([], $this->flashes($request));
    }

    public function testNothingHappensForAnExistingPuzzleNothingTypedOrWhileSwitchedOff(): void
    {
        $this->service()->saveSubmitted($this->request(['new:Hana Watercolour']), null);
        $this->service()->saveSubmitted($this->request(['', '  ', 'new:']), self::NEW_PUZZLE);
        $this->service()->saveSubmitted($this->request(null), self::NEW_PUZZLE);
        $this->service(enabled: false)->saveSubmitted($this->request(['new:Hana Watercolour']), self::NEW_PUZZLE);

        self::assertSame([], $this->dispatched);
        self::assertNull($this->service(enabled: false)->forForm($this->request(['new:Hana Watercolour'])));
    }

    public function testInputThatIsNoListOfTextsNeverThrows(): void
    {
        foreach (['a text', ['nested' => ['deeper']], ["\xC3\x28"], [12, null, true]] as $sent) {
            $request = Request::create('/en/puzzle-add', 'POST', [AddFormArtists::INPUT => $sent]);
            $request->setSession(new Session(new MockArraySessionStorage()));

            $this->service()->saveSubmitted($request, self::NEW_PUZZLE);
            self::assertIsArray($this->service()->forForm($request));
        }

        self::assertSame([], $this->dispatched);
        self::assertSame([], $this->logs->getRecords());
    }

    public function testARefusalOfTheResolverIsAFlashNotAnIssue(): void
    {
        $this->busFailure = new InvalidPuzzleValues('One of the artists no longer exists - it may have been merged. Pick it again.');
        $request = $this->request(['018d0080-0000-0000-0000-00000000dead']);

        $this->service()->saveSubmitted($request, self::NEW_PUZZLE);

        self::assertSame(['The puzzle is saved without its artists - they could not be added.'], $this->flashes($request));
        self::assertFalse($this->logs->hasWarningRecords());
        self::assertTrue($this->logs->hasInfoRecords());
    }

    public function testAnyOtherFailureIsLoggedAsAWarningWithTheExceptionAndFlashed(): void
    {
        $this->busFailure = new \RuntimeException('Unique violation on artist.name_key');
        $request = $this->request(['new:Hana Watercolour']);

        $this->service()->saveSubmitted($request, self::NEW_PUZZLE);

        self::assertSame(['The puzzle is saved without its artists - they could not be added.'], $this->flashes($request));
        self::assertTrue($this->logs->hasWarningRecords());
        $record = $this->logs->getRecords()[0];
        self::assertInstanceOf(HandlerFailedException::class, $record->context['exception']);
    }

    public function testEvenALoggerThatFailsNeverThrows(): void
    {
        $this->busFailure = new \RuntimeException('Database is gone');
        $failingLogger = new Logger('failing', [new class () extends TestHandler {
            protected function write(\Monolog\LogRecord $record): void
            {
                throw new \RuntimeException('The log is gone too');
            }
        }]);

        $this->service(logger: $failingLogger)->saveSubmitted($this->request(['new:Hana Watercolour']), self::NEW_PUZZLE);

        self::assertSame([], $this->dispatched, 'Reached the end without an exception');
    }

    public function testMoreThanFiveAndTooLongNamesAreLeftOutAndNamed(): void
    {
        $tooLong = str_repeat('x', 121);
        $request = $this->request(['One', $tooLong, 'Two', 'Three', 'Four', 'Five', 'Six']);

        $this->service()->saveSubmitted($request, self::NEW_PUZZLE);

        self::assertEquals([new SetNewPuzzleArtists(self::NEW_PUZZLE, PlayerFixture::PLAYER_REGULAR, ['new:One', 'new:Two', 'new:Three', 'new:Four', 'new:Five'])], $this->dispatched);
        self::assertSame(['The puzzle is saved without these artists: ' . mb_strimwidth($tooLong, 0, 60, '…') . ', Six.'], $this->flashes($request));
    }

    public function testARefusedFormShowsThePickedArtistsAgainWithTheirNames(): void
    {
        self::assertSame([], $this->service()->forForm(Request::create('/en/puzzle-add')));

        $shown = $this->service()->forForm($this->request([ArtistFixture::ARTIST_MILO, 'new:Hana Watercolour', '018d0080-0000-0000-0000-00000000dead']));

        self::assertSame([
            ['value' => ArtistFixture::ARTIST_MILO, 'text' => ArtistFixture::ARTIST_MILO_NAME],
            ['value' => 'new:Hana Watercolour', 'text' => 'Hana Watercolour'],
        ], $shown);
    }

    private function service(bool $enabled = true, null|Logger $logger = null): AddFormArtists
    {
        $container = self::getContainer();
        $test = $this;

        $bus = new class ($test) implements MessageBusInterface {
            public function __construct(private readonly AddFormArtistsTest $test)
            {
            }

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                return $this->test->dispatchedThroughTheBus($message);
            }
        };

        return new AddFormArtists(
            $container->get(RetrieveLoggedUserProfile::class),
            $container->get(GetArtists::class),
            $bus,
            $container->get(TranslatorInterface::class),
            $logger ?? new Logger('test', [$this->logs]),
            $enabled,
        );
    }

    /**
     * @internal the bus of service()
     */
    public function dispatchedThroughTheBus(object $message): Envelope
    {
        $envelope = new Envelope($message);

        // As the real bus throws it: an HTTP exception unwrapped (UnwrapHttpExceptionMiddleware), anything else wrapped
        if ($this->busFailure instanceof InvalidPuzzleValues) {
            throw $this->busFailure;
        }

        if ($this->busFailure !== null) {
            throw new HandlerFailedException($envelope, [$this->busFailure]);
        }

        $this->dispatched[] = $message;

        return $envelope;
    }

    /**
     * @param mixed $artists null = the request has no artists at all
     */
    private function request(mixed $artists): Request
    {
        $request = Request::create('/en/puzzle-add', 'POST', $artists === null ? [] : [AddFormArtists::INPUT => $artists]);
        $request->setSession(new Session(new MockArraySessionStorage()));

        return $request;
    }

    /**
     * @return list<string>
     */
    private function flashes(Request $request): array
    {
        $session = $request->getSession();
        assert($session instanceof Session);

        /** @var list<string> $warnings */
        $warnings = $session->getFlashBag()->peek('warning');

        return $warnings;
    }

    private function signIn(string $playerId): void
    {
        $container = self::getContainer();
        $player = $container->get(PlayerRepository::class)->get($playerId);
        assert($player->userId !== null);
        $userAccount = $container->get(UserAccountRepository::class)->findByUserId($player->userId)
            ?? new UserAccount(Uuid::uuid7(), $player->userId, $player->code . '@test.local', TestClock::now());

        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($userAccount, 'main', $userAccount->getRoles()));
    }
}
