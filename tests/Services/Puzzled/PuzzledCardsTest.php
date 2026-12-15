<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Puzzled;

use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetYearRecap;
use SpeedPuzzling\Web\Results\Puzzled\PuzzledCard;
use SpeedPuzzling\Web\Results\Puzzled\PuzzledCardFacts;
use SpeedPuzzling\Web\Results\Puzzled\RecapPersonalityReason;
use SpeedPuzzling\Web\Services\Puzzled\EnsureYearRecap;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCards;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardSignature;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\ClockedInMemoryFilesystemAdapter;
use SpeedPuzzling\Web\Value\PuzzledCardStyle;
use SpeedPuzzling\Web\Value\PuzzledCardVariant;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Psr\Log\NullLogger;
use SpeedPuzzling\Web\Services\Card\CardCache;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardRenderer;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCoverFetcher;
use SpeedPuzzling\Web\Services\Storage\UploadSpool;
use SpeedPuzzling\Web\Tests\TestDouble\PuzzledCoversHttpMock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * A card's version is everything it draws (a new name = a new URL, never the old bytes under it), its name follows
 * the owner's own privacy, and only a URL this server signed - for exactly that year, variant, style and language - opens.
 */
final class PuzzledCardsTest extends KernelTestCase
{
    public function testAPrivateOwnersCardCarriesTheCode(): void
    {
        $facts = $this->facts(PlayerFixture::PLAYER_PRIVATE);
        $profile = self::getContainer()->get(GetPlayerProfile::class)->byId(PlayerFixture::PLAYER_PRIVATE);

        self::assertTrue($profile->isPrivateProfile);
        self::assertSame('#' . strtoupper($profile->code), $facts->name);
    }

    public function testTheVersionChangesWithWhatIsDrawn(): void
    {
        $cards = self::getContainer()->get(PuzzledCards::class);
        $facts = $this->facts(PlayerFixture::PLAYER_REGULAR);
        $version = $cards->versionOf($facts, PuzzledCardVariant::Story, PuzzledCardStyle::Covers, 'en');

        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $version);
        self::assertSame($version, $cards->versionOf($facts, PuzzledCardVariant::Story, PuzzledCardStyle::Covers, 'en'));
        self::assertNotSame($version, $cards->versionOf($facts, PuzzledCardVariant::Og, PuzzledCardStyle::Covers, 'en'));
        self::assertNotSame($version, $cards->versionOf($facts, PuzzledCardVariant::Story, PuzzledCardStyle::Covers, 'cs'));

        // Every style is its own card
        $versions = array_map(static fn (PuzzledCardStyle $style): string => $cards->versionOf($facts, PuzzledCardVariant::Story, $style, 'en'), PuzzledCardStyle::cases());
        self::assertCount(count(PuzzledCardStyle::cases()), array_unique($versions));

        $renamed = new PuzzledCardFacts($facts->playerId, $facts->year, $facts->tier, 'Another Name', $facts->code, $facts->personality, $facts->solves, $facts->pieces, $facts->seconds, $facts->activeDays, $facts->covers, $facts->colours, $facts->communityPuzzlers, $facts->communitySolves, $facts->communityPieces);
        self::assertNotSame($version, $cards->versionOf($renamed, PuzzledCardVariant::Story, PuzzledCardStyle::Covers, 'en'));

        $morePieces = new PuzzledCardFacts($facts->playerId, $facts->year, $facts->tier, $facts->name, $facts->code, $facts->personality, $facts->solves, $facts->pieces + 1, $facts->seconds, $facts->activeDays, $facts->covers, $facts->colours, $facts->communityPuzzlers, $facts->communitySolves, $facts->communityPieces);
        self::assertNotSame($version, $cards->versionOf($morePieces, PuzzledCardVariant::Story, PuzzledCardStyle::Covers, 'en'));

        // The why line is drawn: another count of the habit (or none) is another card
        $versionOf = static fn (null|RecapPersonalityReason $reason): string => $cards->versionOf(
            new PuzzledCardFacts($facts->playerId, $facts->year, $facts->tier, $facts->name, $facts->code, $facts->personality, $facts->solves, $facts->pieces, $facts->seconds, $facts->activeDays, $facts->covers, $facts->colours, $facts->communityPuzzlers, $facts->communitySolves, $facts->communityPieces, $reason),
            PuzzledCardVariant::Story,
            PuzzledCardStyle::Covers,
            'en',
        );
        $reasons = [$versionOf(null), $versionOf(new RecapPersonalityReason(12, 40)), $versionOf(new RecapPersonalityReason(13, 40)), $versionOf(new RecapPersonalityReason(12, 41))];
        self::assertCount(4, array_unique($reasons));
    }

    public function testTheFormatIsKnownBeforeDrawing(): void
    {
        $facts = $this->facts(PlayerFixture::PLAYER_REGULAR);
        $withPicture = new PuzzledCardFacts($facts->playerId, $facts->year, $facts->tier, $facts->name, $facts->code, $facts->personality, $facts->solves, $facts->pieces, $facts->seconds, $facts->activeDays, ['puzzles/a.jpg', null], $facts->colours, $facts->communityPuzzlers, $facts->communitySolves, $facts->communityPieces);
        $withoutPicture = new PuzzledCardFacts($facts->playerId, $facts->year, $facts->tier, $facts->name, $facts->code, $facts->personality, $facts->solves, $facts->pieces, $facts->seconds, $facts->activeDays, [null], $facts->colours, $facts->communityPuzzlers, $facts->communitySolves, $facts->communityPieces);

        self::assertSame('jpg', PuzzledCards::extensionOf($withPicture, PuzzledCardVariant::Story));
        self::assertSame('jpg', PuzzledCards::extensionOf($withoutPicture, PuzzledCardVariant::Story));
        self::assertSame('jpg', PuzzledCards::extensionOf($withoutPicture, PuzzledCardVariant::Og));
    }

    public function testOnlyAnUntouchedSignatureOpens(): void
    {
        $signature = new PuzzledCardSignature('a-kernel-secret');
        $token = $signature->token(PlayerFixture::PLAYER_ADMIN, 2026, PuzzledCardVariant::Story, PuzzledCardStyle::Dark, 'en', '0123456789abcdef');

        self::assertMatchesRegularExpression('/^' . PuzzledCardSignature::PATTERN . '$/', $token);
        self::assertSame(
            ['playerId' => PlayerFixture::PLAYER_ADMIN, 'cardVersion' => '0123456789abcdef'],
            $signature->verify($token, 2026, PuzzledCardVariant::Story, PuzzledCardStyle::Dark, 'en'),
        );

        self::assertNull($signature->verify($token, 2027, PuzzledCardVariant::Story, PuzzledCardStyle::Dark, 'en'));
        self::assertNull($signature->verify($token, 2026, PuzzledCardVariant::Og, PuzzledCardStyle::Dark, 'en'));
        self::assertNull($signature->verify($token, 2026, PuzzledCardVariant::Story, PuzzledCardStyle::Dark, 'cs'));
        // The style is signed: the Dark card's token opens no other style
        foreach ([PuzzledCardStyle::Light, PuzzledCardStyle::Colour, PuzzledCardStyle::Covers] as $other) {
            self::assertNull($signature->verify($token, 2026, PuzzledCardVariant::Story, $other, 'en'));
        }
        self::assertNull((new PuzzledCardSignature('another-secret'))->verify($token, 2026, PuzzledCardVariant::Story, PuzzledCardStyle::Dark, 'en'));

        // Another owner or another card version under the same signature
        $otherOwner = str_replace(str_replace('-', '', PlayerFixture::PLAYER_ADMIN), str_replace('-', '', PlayerFixture::PLAYER_REGULAR), $token);
        self::assertNull($signature->verify($otherOwner, 2026, PuzzledCardVariant::Story, PuzzledCardStyle::Dark, 'en'));
        self::assertNull($signature->verify(str_replace('0123456789abcdef', 'fedcba9876543210', $token), 2026, PuzzledCardVariant::Story, PuzzledCardStyle::Dark, 'en'));
        self::assertNull($signature->verify('nonsense', 2026, PuzzledCardVariant::Story, PuzzledCardStyle::Dark, 'en'));
    }

    public function testACoverThatCannotBeFetchedIsAColourTileNotAFailedCard(): void
    {
        $cover = PuzzledCoversHttpMock::png();
        $urls = [];
        $log = new TestHandler();
        $cards = $this->cards(static function (string $method, string $url) use ($cover, &$urls): MockResponse {
            $urls[] = $url;

            return match (true) {
                str_ends_with($url, 'slow.jpg') => new MockResponse((static function (): \Generator {
                    yield 'half a picture';
                    // The client's own timeout, thrown while the body streams in (Sentry WEB-J6)
                    yield new TimeoutException('Idle timeout reached for "http://images.test/slow.jpg".');
                })(), ['response_headers' => ['Content-Type' => 'image/jpeg']]),
                str_ends_with($url, 'gone.jpg') => new MockResponse('', ['http_code' => 404]),
                default => new MockResponse($cover, ['response_headers' => ['Content-Type' => 'image/png']]),
            };
        }, log: $log);
        // null = no picture to show (a secret one): never asked for
        $facts = $this->factsWithCovers(['first.jpg', 'slow.jpg', null, 'gone.jpg', 'last.jpg']);

        self::assertSame([$cover, null, null, null, $cover], $cards->covers($facts));
        self::assertSame(
            array_map(static fn (string $path): string => 'http://images.test/preset:puzzle_large/plain/' . $path, ['first.jpg', 'slow.jpg', 'gone.jpg', 'last.jpg']),
            $urls,
        );

        $warnings = $log->getRecords();
        self::assertCount(2, $warnings);
        self::assertSame(['slow.jpg', 'gone.jpg'], array_map(static fn (LogRecord $record): mixed => $record->context['path'], $warnings));
        self::assertSame([Level::Warning, Level::Warning], array_map(static fn (LogRecord $record): Level => $record->level, $warnings));
        self::assertInstanceOf(TransportExceptionInterface::class, $warnings[0]->context['exception']);
        self::assertSame('The image proxy answered 404', $warnings[1]->context['reason']);

        // The card is drawn all the same
        $card = $cards->get($facts, PuzzledCardVariant::Og, PuzzledCardStyle::Covers, 'en');
        self::assertStringStartsWith("\xFF\xD8", $card->content);
    }

    public function testAnUploadStillWaitingForTheStorageIsReadFromTheLocalSpool(): void
    {
        $spool = new UploadSpool(new InMemoryFilesystemAdapter(), new MockClock(TestClock::now()), new NullLogger());
        $spool->spoolWrite('waiting.jpg', 'the original', 'storage down');
        $log = new TestHandler();
        $cards = $this->cards(static fn (): MockResponse => new MockResponse('', ['http_code' => 404]), $spool, $log);

        self::assertSame(['the original', null], $cards->covers($this->factsWithCovers(['waiting.jpg', 'gone.jpg'])));
        self::assertCount(1, $log->getRecords());
    }

    /**
     * @param callable(string, string): MockResponse $imageProxy
     */
    private function cards(callable $imageProxy, null|UploadSpool $spool = null, null|TestHandler $log = null): PuzzledCards
    {
        $container = self::getContainer();

        return new PuzzledCards(
            $container->get(PuzzledCardRenderer::class),
            $container->get(CardCache::class),
            new PuzzledCoverFetcher(new MockHttpClient($imageProxy), 'http://images.test'),
            $spool ?? new UploadSpool(new InMemoryFilesystemAdapter(), new MockClock(TestClock::now()), new NullLogger()),
            $log !== null ? new Logger('test', [$log]) : new NullLogger(),
        );
    }

    /**
     * @param list<null|string> $covers
     */
    private function factsWithCovers(array $covers): PuzzledCardFacts
    {
        $facts = $this->facts(PlayerFixture::PLAYER_REGULAR);

        return new PuzzledCardFacts($facts->playerId, $facts->year, $facts->tier, $facts->name, $facts->code, $facts->personality, $facts->solves, $facts->pieces, $facts->seconds, $facts->activeDays, $covers, $facts->colours, $facts->communityPuzzlers, $facts->communitySolves, $facts->communityPieces);
    }

    /**
     * A puzzle without a picture to show (none, or still secret) has no path in the facts: its colour tile is the
     * finished card, kept like any other
     */
    public function testACardWhoseCoverIsAbsentOnPurposeIsKept(): void
    {
        $clock = new MockClock(TestClock::now());
        $kept = new Filesystem(new ClockedInMemoryFilesystemAdapter($clock));
        $cards = $this->cardsKeptIn($kept, $clock);
        $facts = $this->factsWithCovers([null, null]);

        $card = $cards->get($facts, PuzzledCardVariant::Og, PuzzledCardStyle::Light, 'en');

        self::assertTrue($card->complete);
        self::assertSame([$this->pathOf($cards, $facts)], self::files($kept));
    }

    /**
     * The database names a picture storage does not have: never kept as the card, but not drawn on every request either
     */
    public function testACoverMissingForGoodIsDrawnAgainOnlyNowAndThen(): void
    {
        $clock = new MockClock(TestClock::now());
        $kept = new Filesystem(new ClockedInMemoryFilesystemAdapter($clock));
        $cards = $this->cardsKeptIn($kept, $clock);
        $facts = $this->factsWithCovers(['gone.jpg', null]);
        $get = static fn (): PuzzledCard => $cards->get($facts, PuzzledCardVariant::Og, PuzzledCardStyle::Light, 'en');

        self::assertFalse($get()->complete);
        $files = self::files($kept);
        self::assertCount(1, $files);
        self::assertNotSame($this->pathOf($cards, $facts), $files[0], 'Never under the complete card\'s path');
        $drawnAt = $kept->lastModified($files[0]);

        $clock->sleep(PuzzledCards::INCOMPLETE_KEEP_SECONDS - 1);
        self::assertFalse($get()->complete);
        self::assertSame($drawnAt, $kept->lastModified($files[0]), 'The kept drawing is served');

        $clock->sleep(2);
        self::assertFalse($get()->complete);
        self::assertSame($files, self::files($kept));
        self::assertSame($clock->now()->getTimestamp(), $kept->lastModified($files[0]), 'Drawn again');
    }

    /**
     * Whatever kept the image proxy from giving a cover (it asks storage once, without a retry), the card is incomplete -
     * unless the picture waits in the local upload spool
     */
    public function testOnlyACoverNobodyCouldGiveMakesACardIncomplete(): void
    {
        $clock = new MockClock(TestClock::now());
        $spool = new UploadSpool(new InMemoryFilesystemAdapter(), $clock, new NullLogger());
        $spool->spoolWrite('waiting.jpg', PuzzledCoversHttpMock::png(), 'storage down');
        $cover = PuzzledCoversHttpMock::png();
        $proxy = static fn (string $method, string $url): MockResponse => match (true) {
            str_ends_with($url, 'fine.jpg') => new MockResponse($cover, ['response_headers' => ['Content-Type' => 'image/png']]),
            str_ends_with($url, 'slow.jpg') => new MockResponse((static function (): \Generator {
                yield 'half a picture';
                yield new TimeoutException('Idle timeout reached for "http://images.test/slow.jpg".');
            })(), ['response_headers' => ['Content-Type' => 'image/jpeg']]),
            str_ends_with($url, 'placeholder.jpg') => new MockResponse($cover, ['response_headers' => ['Content-Type' => 'image/jpeg', 'X-Cache-Status' => 'PLACEHOLDER']]),
            default => new MockResponse('', ['http_code' => 404]),
        };

        $complete = [];

        foreach (['waiting.jpg', 'slow.jpg', 'placeholder.jpg', 'gone.jpg'] as $path) {
            $kept = new Filesystem(new ClockedInMemoryFilesystemAdapter($clock));
            $cards = $this->cardsKeptIn($kept, $clock, $proxy, $spool);
            $facts = $this->factsWithCovers(['fine.jpg', $path]);
            $complete[$path] = $cards->get($facts, PuzzledCardVariant::Og, PuzzledCardStyle::Light, 'en')->complete;

            self::assertSame($complete[$path], self::files($kept) === [$this->pathOf($cards, $facts)], $path);
        }

        self::assertSame(['waiting.jpg' => true, 'slow.jpg' => false, 'placeholder.jpg' => false, 'gone.jpg' => false], $complete);
    }

    /**
     * @param null|callable(string, string): MockResponse $imageProxy null: it has no picture at all
     */
    private function cardsKeptIn(Filesystem $kept, MockClock $clock, null|callable $imageProxy = null, null|UploadSpool $spool = null): PuzzledCards
    {
        $imageProxy ??= static fn (): MockResponse => new MockResponse('', ['http_code' => 404]);

        return new PuzzledCards(
            self::getContainer()->get(PuzzledCardRenderer::class),
            new CardCache($kept, $clock, new NullLogger()),
            new PuzzledCoverFetcher(new MockHttpClient($imageProxy), 'http://images.test'),
            $spool ?? new UploadSpool(new InMemoryFilesystemAdapter(), $clock, new NullLogger()),
            new NullLogger(),
        );
    }

    private function pathOf(PuzzledCards $cards, PuzzledCardFacts $facts): string
    {
        return PuzzledCards::pathOf($facts->playerId, $cards->versionOf($facts, PuzzledCardVariant::Og, PuzzledCardStyle::Light, 'en'), 'jpg');
    }

    /**
     * @return list<string>
     */
    private static function files(Filesystem $filesystem): array
    {
        $files = [];

        foreach ($filesystem->listContents('', true) as $item) {
            if ($item->isFile()) {
                $files[] = $item->path();
            }
        }

        return $files;
    }

    private function facts(string $playerId): PuzzledCardFacts
    {
        $container = self::getContainer();
        $container->get(EnsureYearRecap::class)->ensure($playerId, 2026);
        $recap = $container->get(GetYearRecap::class)->forOwner($playerId, 2026);
        self::assertNotNull($recap);

        return PuzzledCardFacts::of($recap, $container->get(GetPlayerProfile::class)->byId($playerId));
    }
}
