<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Message\PruneResultImages;
use SpeedPuzzling\Web\MessageHandler\PruneResultImagesHandler;
use SpeedPuzzling\Web\Services\Card\CardCache;
use SpeedPuzzling\Web\Services\ResultImageCache;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryLogger;
use SpeedPuzzling\Web\Value\CardKind;
use Symfony\Component\Clock\MockClock;

/**
 * The hourly `myspeedpuzzling:prune-result-images` prunes the result share images and the preview cards of galleries
 * and event photos (docs/features/galleries.md §5.3) - both kept on the same local disk
 */
final class PruneResultImagesHandlerTest extends TestCase
{
    public function testResultImagesAndCardsArePrunedTogether(): void
    {
        $directory = sys_get_temp_dir() . '/prune-result-images-test-' . bin2hex(random_bytes(4));
        $filesystem = new Filesystem(new LocalFilesystemAdapter($directory));
        $clock = new MockClock('2026-12-07 12:00:00');
        $logger = new InMemoryLogger();

        try {
            $card = CardCache::pathOf(CardKind::Gallery, '018d000a-0000-0000-0000-000000000001', '0123456789abcdef');
            $resultImage = 'players/018d0000-0000-0000-0000-000000000001/results/time-1.jpg';
            $freshCard = CardCache::pathOf(CardKind::EventPhotos, '018d0004-0000-0000-0000-000000000001', '0123456789abcdef');

            foreach ([$card, $resultImage, $freshCard] as $path) {
                $filesystem->write($path, 'jpeg');
            }

            foreach ([$card, $resultImage] as $path) {
                touch($directory . '/' . $path, $clock->now()->getTimestamp() - 49 * 3600);
            }

            $handler = new PruneResultImagesHandler(
                new ResultImageCache($filesystem, $clock, $logger),
                new CardCache($filesystem, $clock, $logger),
            );

            self::assertSame(2, $handler(new PruneResultImages()));
            self::assertFalse($filesystem->fileExists($card));
            self::assertFalse($filesystem->fileExists($resultImage));
            self::assertTrue($filesystem->fileExists($freshCard));
        } finally {
            $filesystem->deleteDirectory('');
            @rmdir($directory);
        }
    }
}
