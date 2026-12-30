<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\RoundBadgeColor;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The preview in the round's form (assets/round_badge_color.js) must take the same colour as the event pages
 * (RoundBadgeColor) - or the organiser sees one dot while typing and another one on the page.
 */
final class RoundBadgeColorParityTest extends TestCase
{
    public function testTheBrowserPicksTheColoursThePagesShow(): void
    {
        $colors = [
            ...RoundBadgeColor::PALETTE,
            // The old form default, short and upper case forms, garbage
            '#fe696a', '#FE696A', 'fe696a', '#ffc107', '#ABC', 'abc', '  #123456  ', '#1234567', 'red', '', '#', '#ggg', '#00000',
        ];

        $actual = $this->runInNode($colors);

        self::assertNull($actual[count(RoundBadgeColor::PALETTE)], 'The old form default says nothing about the round');
        self::assertSame(array_map(RoundBadgeColor::chosen(...), $colors), $actual);
    }

    /**
     * @param list<string> $colors
     * @return list<null|string>
     */
    private function runInNode(array $colors): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/round-badge-color-harness.mjs']);
        $process->setInput((string) json_encode([
            'colors' => $colors,
            'roundFormDefault' => RoundBadgeColor::ROUND_FORM_DEFAULT,
        ], JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var list<null|string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $results;
    }
}
