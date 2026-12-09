<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "↑ N new" on Home (docs/features/home-feed/ranking.md; Jan 2026-12-09: "I clicked and nothing displayed because the
 * algorithm put it under the post that was on 1st position"): the new cards go on the very top - above a followed card
 * the ranking lifted there - tinted for 1.5 s, the list below keeps its order, a card a merged session replaces leaves
 * (tests/home-feed-new-items-harness.mjs, the real Stimulus)
 */
final class HomeFeedNewItemsScriptTest extends TestCase
{
    public function testNewItemsGoOnTopEvenAboveALiftedFollowedCard(): void
    {
        $result = $this->harness([]);

        self::assertSame(['feed-card-new-1', 'feed-busy-new-2', 'feed-card-followed', 'feed-card-old-1', 'feed-card-old-2'], $result['ids']);
        self::assertSame(['feed-card-new-1', 'feed-busy-new-2'], $result['highlighted']);
        self::assertSame([], $result['highlightedLater'], 'The tint goes after 1.5 s');
        self::assertSame('TOP2', $result['top']);
        self::assertSame(['smooth'], $result['scrolls']);
        /** @var list<string> $fetched */
        $fetched = $result['fetched'];
        self::assertStringContainsString('after=TOP1', $fetched[0]);
    }

    public function testAMergedSessionTakesItsOldCardsOffTheList(): void
    {
        $result = $this->harness(['replaces' => ['feed-card-old-1', 'feed-busy-old-1'], 'reducedMotion' => true]);

        self::assertSame(['feed-card-new-1', 'feed-busy-new-2', 'feed-card-followed', 'feed-card-old-2'], $result['ids']);
        self::assertSame(['instant'], $result['scrolls'], 'Reduced motion: no smooth scroll');
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function harness(array $input): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/home-feed-new-items-harness.mjs']);
        $process->setInput(json_encode((object) $input, JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var array<string, mixed> $result */
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $result;
    }
}
