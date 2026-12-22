<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The control room's reveal tick beside "Start in 10 s" (templates/competition_toolkit/_online_control_reveal.html.twig): every
 * text exists in each language on its own (no English fallback), the label and the real start's question name the
 * puzzle - a host must see which puzzle goes out at GO - and, when delayed, the minutes; "Test start" and its question
 * render for one and several puzzles.
 */
final class OnlineRevealTickTextsTest extends KernelTestCase
{
    private const array LOCALES = ['cs', 'de', 'en', 'es', 'fr', 'ja'];

    private const string PREFIX = 'competition_toolkit.reveal_stopwatch.control.';

    public function testTheTickNamesThePuzzleInEveryLanguage(): void
    {
        self::bootKernel();
        $translator = self::getContainer()->get(TranslatorInterface::class);

        foreach (self::LOCALES as $locale) {
            $catalogue = $translator->getCatalogue($locale);

            foreach (['checkbox', 'checkbox_delayed', 'test_run', 'test_start', 'test_confirm', 'confirm', 'confirm_delayed', 'help', 'help_delayed'] as $key) {
                self::assertTrue($catalogue->defines(self::PREFIX . $key), sprintf('%s%s missing in %s', self::PREFIX, $key, $locale));
            }

            foreach (['help_preticked', 'delayed.help_preticked'] as $key) {
                self::assertTrue($catalogue->defines('competition_toolkit.reveal_stopwatch.' . $key), sprintf('%s missing in %s', $key, $locale));
            }

            // The real start's question names the puzzle (and, delayed, the minutes)
            foreach ([1, 2] as $count) {
                $confirm = $translator->trans(self::PREFIX . 'confirm', ['%puzzles%' => 'Colorful Spices', '%count%' => $count], locale: $locale);
                self::assertStringContainsString('Colorful Spices', $confirm, $locale);
                self::assertStringNotContainsString('%', $confirm, $locale);
                self::assertStringNotContainsString('|', $confirm, $locale);
                $confirm = $translator->trans(self::PREFIX . 'confirm_delayed', ['%puzzles%' => 'Colorful Spices', '%count%' => $count, '%minutes%' => '7'], locale: $locale);
                self::assertStringContainsString('Colorful Spices', $confirm, $locale);
                self::assertStringContainsString('7', $confirm, $locale);
                self::assertStringNotContainsString('%', $confirm, $locale);

                foreach (['test_start', 'test_confirm'] as $key) {
                    $text = $translator->trans(self::PREFIX . $key, ['%count%' => $count], locale: $locale);
                    self::assertStringNotContainsString('|', $text, $locale);
                    self::assertStringNotContainsString('%', $text, $locale);
                }
            }

            $label = $translator->trans(self::PREFIX . 'checkbox', ['%puzzles%' => 'Colorful Spices'], locale: $locale);
            self::assertStringContainsString('Colorful Spices', $label, $locale);
            self::assertStringNotContainsString('%', $label, $locale);

            $delayed = $translator->trans(self::PREFIX . 'checkbox_delayed', ['%puzzles%' => 'Colorful Spices', '%minutes%' => '7'], locale: $locale);
            self::assertStringContainsString('Colorful Spices', $delayed, $locale);
            self::assertStringContainsString('7', $delayed, $locale);
            self::assertStringNotContainsString('%', $delayed, $locale);

            foreach ([1, 2] as $count) {
                self::assertStringNotContainsString('|', $translator->trans(self::PREFIX . 'test_run', ['%count%' => $count], locale: $locale), $locale);
            }
        }
    }
}
