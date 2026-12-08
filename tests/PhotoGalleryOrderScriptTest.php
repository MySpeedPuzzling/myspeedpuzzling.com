<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * docs/features/galleries.md §6.7 "Reorder" - the real controller of an album's order (assets/controllers/
 * photo_gallery_order_controller.js, real Stimulus, SortableJS stubbed) in jsdom (tests/photo-gallery-order-harness.mjs):
 * a move (button or drag) posts the full order as JSON with the X-CSRF-Token header; a refused save puts the tiles back
 * in the last order the server took and says so. What the server takes is AlbumFlowTest's.
 */
final class PhotoGalleryOrderScriptTest extends TestCase
{
    public function testAMovePostsTheFullOrder(): void
    {
        ['moves' => $facts] = $this->scenarios(['moves']);

        self::assertSame(['firstEarlier' => true, 'lastLater' => true], $facts['ends']);
        self::assertSame(['b', 'a', 'c'], $facts['afterMove']);
        self::assertSame(['c', 'b', 'a'], $facts['afterDrag']);
        self::assertSame([
            ['url' => '/en/my-galleries/g1/order', 'body' => ['order' => ['b', 'a', 'c']], 'token' => 'tok', 'type' => 'application/json'],
            ['url' => '/en/my-galleries/g1/order', 'body' => ['order' => ['c', 'b', 'a']], 'token' => 'tok', 'type' => 'application/json'],
        ], $facts['posts']);
        self::assertSame(['shown' => false, 'text' => ''], $facts['error']);
        // Only tiles drag, and a phone's long press starts it (never a scroll)
        self::assertSame('[data-result-id]', $facts['draggable']);
        self::assertTrue($facts['touchDelay']);
    }

    public function testARefusedSavePutsTheTilesBack(): void
    {
        ['refused' => $facts] = $this->scenarios(['refused']);

        self::assertSame(['b', 'a', 'c'], $facts['saved']);
        self::assertSame(['b', 'a', 'c'], $facts['after'], 'Back to the last order the server took');
        self::assertSame(['shown' => true, 'text' => 'Could not save'], $facts['error']);
        self::assertSame(2, $facts['posts']);
    }

    /**
     * @param list<string> $names
     * @return array<string, array<string, mixed>>
     */
    private function scenarios(array $names): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/photo-gallery-order-harness.mjs']);
        $process->setInput((string) json_encode($names, JSON_THROW_ON_ERROR));
        $process->setTimeout(60);
        $process->mustRun();

        /** @var list<array<string, mixed>> $answers */
        $answers = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(count($names), $answers);

        foreach ($answers as $index => $answer) {
            $crashed = $answer['crashed'] ?? null;
            self::assertNull($crashed, $names[$index] . ': ' . (is_string($crashed) ? $crashed : ''));
        }

        return array_combine($names, $answers);
    }
}
