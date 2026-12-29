<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The control room's reveal tick beside "Start in 10 s" (templates/competition_toolkit/_online_control_reveal.html.twig): every
 * text exists in each language on its own (no English fallback), the label and the real start's question say which puzzle goes
 * out at GO - without its name, "secret puzzle 2" - and, when delayed, the minutes; "Test start" and its question render for
 * one and several puzzles. The rows of the secret puzzles above it have their texts in each language too.
 */
final class OnlineRevealTickTextsTest extends KernelTestCase
{
    private const array LOCALES = ['cs', 'de', 'en', 'es', 'fr', 'ja'];

    private const string PREFIX = 'competition_toolkit.reveal_stopwatch.control.';

    public function testTheTickSaysWhichPuzzleInEveryLanguage(): void
    {
        self::bootKernel();
        $translator = self::getContainer()->get(TranslatorInterface::class);

        foreach (self::LOCALES as $locale) {
            $catalogue = $translator->getCatalogue($locale);
            $puzzles = $translator->trans('competition_toolkit.secret_puzzles.at_start.numbered', ['%number%' => 2], locale: $locale);
            self::assertStringContainsString('2', $puzzles, $locale);

            foreach (['checkbox', 'checkbox_delayed', 'test_run', 'test_start', 'test_confirm', 'confirm', 'confirm_delayed', 'help', 'help_delayed'] as $key) {
                self::assertTrue($catalogue->defines(self::PREFIX . $key), sprintf('%s%s missing in %s', self::PREFIX, $key, $locale));
            }

            foreach (['help_preticked', 'delayed.help_preticked'] as $key) {
                self::assertTrue($catalogue->defines('competition_toolkit.reveal_stopwatch.' . $key), sprintf('%s missing in %s', $key, $locale));
            }

            // The real start's question names the puzzle (and, delayed, the minutes)
            foreach ([1, 2] as $count) {
                $confirm = $translator->trans(self::PREFIX . 'confirm', ['%puzzles%' => $puzzles, '%count%' => $count], locale: $locale);
                self::assertStringContainsString($puzzles, $confirm, $locale);
                self::assertStringNotContainsString('%', $confirm, $locale);
                self::assertStringNotContainsString('|', $confirm, $locale);
                $confirm = $translator->trans(self::PREFIX . 'confirm_delayed', ['%puzzles%' => $puzzles, '%count%' => $count, '%minutes%' => '7'], locale: $locale);
                self::assertStringContainsString($puzzles, $confirm, $locale);
                self::assertStringContainsString('7', $confirm, $locale);
                self::assertStringNotContainsString('%', $confirm, $locale);

                foreach (['test_start', 'test_confirm'] as $key) {
                    $text = $translator->trans(self::PREFIX . $key, ['%count%' => $count], locale: $locale);
                    self::assertStringNotContainsString('|', $text, $locale);
                    self::assertStringNotContainsString('%', $text, $locale);
                }
            }

            $label = $translator->trans(self::PREFIX . 'checkbox', ['%puzzles%' => $puzzles], locale: $locale);
            self::assertStringContainsString($puzzles, $label, $locale);
            self::assertStringNotContainsString('%', $label, $locale);

            $delayed = $translator->trans(self::PREFIX . 'checkbox_delayed', ['%puzzles%' => $puzzles, '%minutes%' => '7'], locale: $locale);
            self::assertStringContainsString($puzzles, $delayed, $locale);
            self::assertStringContainsString('7', $delayed, $locale);
            self::assertStringNotContainsString('%', $delayed, $locale);

            foreach ([1, 2] as $count) {
                self::assertStringNotContainsString('|', $translator->trans(self::PREFIX . 'test_run', ['%count%' => $count], locale: $locale), $locale);
            }
        }
    }

    public function testTheRowsOfTheSecretPuzzlesSpeakEveryLanguage(): void
    {
        self::bootKernel();
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $prefix = 'competition_toolkit.secret_puzzles.';
        $english = array_filter(
            $translator->getCatalogue('en')->all('messages'),
            static fn (string $key): bool => str_starts_with($key, $prefix),
            ARRAY_FILTER_USE_KEY,
        );
        self::assertNotEmpty($english);

        foreach (self::LOCALES as $locale) {
            foreach (array_keys($english) as $key) {
                self::assertTrue($translator->getCatalogue($locale)->defines($key), sprintf('%s missing in %s', $key, $locale));

                foreach ([1, 2, 5] as $count) {
                    $text = $translator->trans($key, ['%count%' => $count, '%number%' => 2, '%minutes%' => 7, '%time%' => '19:30', '%name%' => 'Colorful Spices'], locale: $locale);
                    self::assertStringNotContainsString('%', $text, $key . ' ' . $locale);
                    self::assertStringNotContainsString('|', $text, $key . ' ' . $locale);
                }
            }

            // The site's question takes everything up to its last question mark for the title (assets/question.js)
            foreach (['only', 'numbered', 'picture'] as $question) {
                self::assertMatchesRegularExpression('/[?？]$/u', $translator->trans($prefix . 'question.' . $question, locale: $locale), $locale);
            }

            foreach (['all', 'name', 'picture', 'held', 'held_site'] as $text) {
                self::assertDoesNotMatchRegularExpression('/[?？]/u', $translator->trans($prefix . 'text.' . $text, locale: $locale), $locale);
            }
        }
    }
}
