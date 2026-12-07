<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Card;

use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\Card\CardCache;
use SpeedPuzzling\Web\Services\ResultImageCache;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryLogger;
use SpeedPuzzling\Web\Value\CardKind;
use Symfony\Component\Clock\MockClock;

final class CardCacheTest extends TestCase
{
    private const string GALLERY = '018d000a-0000-0000-0000-000000000001';
    private const string OTHER_GALLERY = '018d000a-0000-0000-0000-000000000002';
    private const string EVENT = '018d0004-0000-0000-0000-000000000001';
    private const string VERSION = '0123456789abcdef';

    private string $directory;
    private MockClock $clock;
    private InMemoryLogger $logger;
    private Filesystem $filesystem;
    private CardCache $cache;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/card-cache-test-' . bin2hex(random_bytes(4));
        $this->clock = new MockClock('2026-12-07 12:00:00');
        $this->logger = new InMemoryLogger();
        $this->filesystem = new Filesystem(new LocalFilesystemAdapter($this->directory));
        $this->cache = new CardCache($this->filesystem, $this->clock, $this->logger);
    }

    protected function tearDown(): void
    {
        $this->filesystem->deleteDirectory('');
        @rmdir($this->directory);
    }

    public function testACardIsKeptUnderItsKindIdAndVersion(): void
    {
        self::assertSame('cards/galleries/' . self::GALLERY . '/' . self::VERSION . '.jpg', CardCache::pathOf(CardKind::Gallery, strtoupper(self::GALLERY), self::VERSION));
        self::assertSame('cards/events/' . self::EVENT . '/' . self::VERSION . '.jpg', CardCache::pathOf(CardKind::EventPhotos, self::EVENT, self::VERSION));
    }

    public function testNothingButAnIdAndAVersionMakesAPath(): void
    {
        $accepted = [];

        foreach ([['2ConnectedTestCupToken', self::VERSION], ['../players', self::VERSION], [self::GALLERY, '../../x'], [self::GALLERY, 'ABCDEF0123456789']] as [$id, $version]) {
            try {
                $accepted[] = CardCache::pathOf(CardKind::Gallery, $id, $version);
            } catch (\InvalidArgumentException) {
                // refused, as it should be
            }
        }

        self::assertSame([], $accepted);
    }

    public function testAKeptCardIsReadUntilItIsTooOld(): void
    {
        $path = CardCache::pathOf(CardKind::Gallery, self::GALLERY, self::VERSION);
        $this->cache->write($path, 'jpeg');

        $this->age($path, hours: 47);
        self::assertSame('jpeg', $this->cache->read($path)?->content);

        $this->age($path, hours: 49);
        self::assertNull($this->cache->read($path), 'An older card is drawn again');
        self::assertNull($this->cache->read(CardCache::pathOf(CardKind::Gallery, self::OTHER_GALLERY, self::VERSION)));
        self::assertSame([], $this->logger->records, 'Not kept is the normal case');
    }

    public function testACardIsServedForWhatIsLeftOfItsHours(): void
    {
        self::assertSame(48 * 3600, $this->cache->secondsKeptAfter($this->clock->now()));
        self::assertSame(1800, $this->cache->secondsKeptAfter($this->clock->now()->modify('-47 hours -30 minutes')));
        self::assertSame(0, $this->cache->secondsKeptAfter($this->clock->now()->modify('-49 hours')));
    }

    public function testWriteLeavesNoTemporaryFileBehind(): void
    {
        $path = CardCache::pathOf(CardKind::Gallery, self::GALLERY, self::VERSION);
        $this->cache->write($path, 'jpeg');

        self::assertSame(['cards/galleries/' . self::GALLERY . '/' . self::VERSION . '.jpg'], $this->files());
    }

    public function testPruneDeletesOldCardsAndEmptiedDirectoriesOnly(): void
    {
        $old = CardCache::pathOf(CardKind::Gallery, self::GALLERY, self::VERSION);
        $fresh = CardCache::pathOf(CardKind::Gallery, self::OTHER_GALLERY, self::VERSION);
        $oldEvent = CardCache::pathOf(CardKind::EventPhotos, self::EVENT, self::VERSION);
        $resultImage = 'players/' . self::GALLERY . '/results/time-1.jpg';

        foreach ([$old, $fresh, $oldEvent, $resultImage] as $path) {
            $this->cache->write($path, 'jpeg');
        }

        $this->age($old, hours: 49);
        $this->age($oldEvent, hours: 49);
        $this->age($resultImage, hours: 49);

        self::assertSame(2, $this->cache->prune());
        self::assertSame([$fresh, $resultImage], $this->files(), 'A result image is ResultImageCache\'s to prune');
        self::assertDirectoryDoesNotExist($this->directory . '/cards/galleries/' . self::GALLERY);
        self::assertDirectoryDoesNotExist($this->directory . '/cards/events/' . self::EVENT);
    }

    public function testResultImagesPruneLeavesTheCardsAlone(): void
    {
        $card = CardCache::pathOf(CardKind::Gallery, self::GALLERY, self::VERSION);
        $this->cache->write($card, 'jpeg');
        $this->age($card, hours: 49);

        (new ResultImageCache($this->filesystem, $this->clock, $this->logger))->prune();

        self::assertSame([$card], $this->files());
    }

    public function testAStorageFailureIsAWarningNeverAnError(): void
    {
        $file = $this->directory . '/cards';
        @mkdir($this->directory, 0o777, true);
        file_put_contents($file, 'not a directory');

        $this->cache->write(CardCache::pathOf(CardKind::Gallery, self::GALLERY, self::VERSION), 'jpeg');

        self::assertCount(1, $this->logger->records);
        self::assertSame('warning', $this->logger->records[0]['level']);
    }

    private function age(string $path, int $hours): void
    {
        touch($this->directory . '/' . $path, $this->clock->now()->getTimestamp() - $hours * 3600);
    }

    /**
     * @return list<string>
     */
    private function files(): array
    {
        $files = [];

        foreach ($this->filesystem->listContents('', true) as $item) {
            if ($item->isFile()) {
                $files[] = $item->path();
            }
        }

        sort($files);

        return $files;
    }
}
