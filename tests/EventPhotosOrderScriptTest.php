<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * docs/features/galleries.md §4.2 - the real controller of an event's photo order (assets/controllers/
 * event_photos_order_controller.js, real Stimulus, SortableJS stubbed) in jsdom (tests/event-photos-order-harness.mjs):
 * an order that is not saved puts the photos back where they were, on a touch screen too, where SortableJS has its
 * floating copy of the dragged photo in the same list when it says "start".
 */
final class EventPhotosOrderScriptTest extends TestCase
{
    public function testAnOrderThatIsNotSavedPutsThePhotosBack(): void
    {
        $facts = $this->scenarios(['touch', 'mouse', 'pressFirst', 'putBack']);

        $refused = ['order' => '123', 'posts' => ['213'], 'messages' => [['Not saved', 'danger']]];
        self::assertSame($refused, $facts['touch']);
        self::assertSame($refused, $facts['mouse']);

        // A press without a move leaves nothing behind: back to the order that was saved after it
        self::assertSame(['saved' => '213', 'order' => '213', 'posts' => ['213', '321'], 'messages' => [['Not saved', 'danger']]], $facts['pressFirst']);

        self::assertSame(['order' => '123', 'posts' => [], 'messages' => []], $facts['putBack']);
    }

    /**
     * @param list<string> $names
     * @return array<string, array<string, mixed>>
     */
    private function scenarios(array $names): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/event-photos-order-harness.mjs']);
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
