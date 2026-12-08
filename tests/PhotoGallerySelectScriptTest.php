<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * docs/features/galleries.md §6.4 - the real controller of the bulk picker (assets/controllers/
 * photo_gallery_select_controller.js, real Stimulus) in jsdom (tests/photo-gallery-select-harness.mjs): the bar counts
 * the picks, its button is on from the first one, and the form carries the picked results (`results[]`) to "Add to
 * gallery" - a finish already in the gallery (disabled) never goes. What the server does with them is AlbumFlowTest's.
 */
final class PhotoGallerySelectScriptTest extends TestCase
{
    public function testTheBarCountsThePicksAndTheFormCarriesThem(): void
    {
        ['select' => $facts] = $this->scenarios(['select']);

        self::assertSame(['count' => '0', 'disabled' => true, 'selecting' => false], $facts['start']);
        self::assertSame(['count' => '2', 'disabled' => false, 'selecting' => true], $facts['two']);
        self::assertSame(['a', 'c'], $facts['picked']);
        self::assertSame('results%5B%5D=a&results%5B%5D=c', $facts['url'], 'The "Add to gallery" modal\'s address carries the ids');
        self::assertSame(['count' => '1', 'disabled' => false, 'selecting' => true], $facts['one']);
        self::assertSame(['count' => '0', 'disabled' => true, 'selecting' => false], $facts['none']);
    }

    /**
     * @param list<string> $names
     * @return array<string, array<string, mixed>>
     */
    private function scenarios(array $names): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/photo-gallery-select-harness.mjs']);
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
