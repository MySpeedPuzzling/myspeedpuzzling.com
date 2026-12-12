<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Twig\ImageThumbnailTwigExtension;
use SpeedPuzzling\Web\Twig\LazyImageTwigExtension;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A lazy puzzle picture over a Live Component re-render (assets/lazy_image_reveal.js; tests/lazy-image-reveal-harness.mjs
 * runs the real Stimulus and the real live library in jsdom). A list's rows keep their ids, so another sort moves a row
 * from the first four - rendered `loaded`, no `onload` (LazyImageTwigExtension) - further down, where the server's markup
 * has neither: the library sets the class as rendered and the picture, already loaded, never fires `onload` again. It
 * stayed a grey box (a tester's Solved puzzles filtered to 200 pieces and sorted Slowest, 2026-12-12: her four fastest
 * puzzles went grey - only with fewer rows than a page, else those rows leave and come back as new pictures).
 */
final class LazyImageRevealScriptTest extends TestCase
{
    public function testARowMovedOutOfTheFirstFourKeepsItsPicture(): void
    {
        $fastest = $this->rows(['a', 'b', 'c', 'd', 'e', 'f']);
        $slowest = $this->rows(['f', 'e', 'd', 'c', 'b', 'a']);

        $result = $this->harness(['before' => $fastest, 'after' => $slowest, 'reveal' => true]);

        $allShown = static fn (array $order): array => array_map(static fn (string $id): array => ['solved-solo-' . $id, true], $order);
        self::assertSame($allShown(['a', 'b', 'c', 'd', 'e', 'f']), $result['before']);
        self::assertSame($allShown(['f', 'e', 'd', 'c', 'b', 'a']), $result['after'], 'every picture still shown after the re-sort');
        self::assertTrue($result['samePictures'], 'the library moved the rows\' pictures - the case this guards');
    }

    /**
     * Without the reveal the library takes `loaded` from the two rows that left the first four - pins why the reveal
     * exists: when a library upgrade keeps the class by itself, this fails and the reveal can go
     */
    public function testWithoutTheRevealTheRowsThatLeftTheFirstFourWentGrey(): void
    {
        $result = $this->harness([
            'before' => $this->rows(['a', 'b', 'c', 'd', 'e', 'f']),
            'after' => $this->rows(['f', 'e', 'd', 'c', 'b', 'a']),
            'reveal' => false,
        ]);

        self::assertSame([
            ['solved-solo-f', true],
            ['solved-solo-e', true],
            ['solved-solo-d', true],
            ['solved-solo-c', true],
            ['solved-solo-b', false],
            ['solved-solo-a', false],
        ], $result['after']);
    }

    /**
     * The rows' pictures as the profile list renders them (`_puzzle_row_image.html.twig`: position = the row's place)
     *
     * @param list<string> $order
     * @return list<array{id: string, html: string}>
     */
    private function rows(array $order): array
    {
        $images = new LazyImageTwigExtension(new ImageThumbnailTwigExtension('https://img.msp.test'));
        $rows = [];

        foreach ($order as $index => $id) {
            $rows[] = [
                'id' => 'solved-solo-' . $id,
                'html' => $images->lazyPuzzleImage("puzzle-{$id}.jpg", 'puzzle_small', "Puzzle {$id}", $index + 1, 80, 'rounded-2 puzzle-row-image', 80, null),
            ];
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function harness(array $input): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/lazy-image-reveal-harness.mjs']);
        $process->setInput(json_encode($input, JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var array<string, mixed> $result */
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $result;
    }
}
