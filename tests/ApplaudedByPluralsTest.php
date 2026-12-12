<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Applauded by Anna, Petr and 3 others" (docs/features/home-feed/phase-3-reactions-share.md "Applauded by") in every
 * locale: the sentence keeps the names placeholder exactly once (the template splits around it to end the names in
 * "…" and keep the count whole), every count picks a whole plural form with the number in it (cs 1 / 2-4 / 5+, 21 and
 * 22 too) - never the pipe-separated source or a placeholder left.
 */
final class ApplaudedByPluralsTest extends KernelTestCase
{
    private const string MARKER = '{{applauded-by-names}}';

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideLocales(): iterable
    {
        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            yield $locale => [$locale];
        }
    }

    #[DataProvider('provideLocales')]
    public function testEverySentenceKeepsTheNamesAndTheNumber(string $locale): void
    {
        self::bootKernel();
        $translator = self::getContainer()->get(TranslatorInterface::class);

        $names = $translator->trans('reactions.applauded_by.names', ['%names%' => self::MARKER], 'messages', $locale);
        self::assertSame(1, substr_count($names, self::MARKER), "{$locale}: the names placeholder");
        self::assertStringNotContainsString('%', $names, $locale);

        // "Others" is printed from 1 up (shown only while > 0)
        foreach ([1, 2, 3, 5, 21, 22] as $count) {
            $text = $translator->trans('reactions.applauded_by.with_others', ['%names%' => self::MARKER, '%count%' => $count], 'messages', $locale);

            self::assertSame(1, substr_count($text, self::MARKER), "{$locale} ({$count}): the names placeholder");
            self::assertStringNotContainsString('|', $text, "{$locale} ({$count}): no plural form picked");
            self::assertStringNotContainsString('%', $text, "{$locale} ({$count}): a placeholder left");
            self::assertStringContainsString((string) $count, $text, "{$locale} ({$count}): the number is missing");
            // The words before the names are the same with or without others: a bare plural form starting with
            // "Word:" loses that word (Symfony reads it as a form's label) - cs "Potlesk:" did
            self::assertSame(strstr($names, self::MARKER, true), strstr($text, self::MARKER, true), "{$locale} ({$count}): the words before the names");
        }

        $pair = $translator->trans('reactions.applauded_by.pair', ['%first%' => 'Anna', '%second%' => 'Petr'], 'messages', $locale);
        self::assertStringContainsString('Anna', $pair, $locale);
        self::assertStringContainsString('Petr', $pair, $locale);
        self::assertStringContainsString('Anna', $translator->trans('reactions.applauded_by.name', ['%name%' => 'Anna'], 'messages', $locale), $locale);

        foreach (['you', 'separator'] as $key) {
            self::assertNotSame("reactions.applauded_by.{$key}", $translator->trans("reactions.applauded_by.{$key}", [], 'messages', $locale), "{$locale} {$key}: missing");
        }
    }
}
