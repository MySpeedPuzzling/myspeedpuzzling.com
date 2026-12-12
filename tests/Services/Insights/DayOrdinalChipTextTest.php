<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Insights;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The Insights "why" chip of a result that was not the first of its day names which one it was (a player's 3rd puzzle
 * of a day was shown as "2nd puzzle that day", feedback 2026-12-12) - templates/insights/_result_row.html.twig
 */
final class DayOrdinalChipTextTest extends KernelTestCase
{
    public function testTheChipNamesWhichPuzzleOfTheDayItWas(): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        self::assertInstanceOf(TranslatorInterface::class, $translator);

        $chip = static fn (int $ordinal, string $locale): string => $translator->trans('insights.why.second_of_the_day', ['%count%' => $ordinal], 'messages', $locale);

        self::assertSame('2nd puzzle that day', $chip(2, 'en'));
        self::assertSame('3rd puzzle that day', $chip(3, 'en'));
        self::assertSame('4th puzzle that day', $chip(4, 'en'));
        self::assertSame('Puzzle no. 21 that day', $chip(21, 'en'));
        self::assertSame('3. puzzle dne', $chip(3, 'cs'));
        self::assertSame('その日3つ目', $chip(3, 'ja'));
    }
}
