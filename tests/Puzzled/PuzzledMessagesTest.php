<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Puzzled;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Puzzled 2026 (docs/features/puzzled-2026.md) speaks all six languages: every `puzzled.*` text exists in each of them
 * with the same placeholders as English, and "Puzzled 2026" stays the name it is (never translated). Plural forms are
 * rendered for every count by OnlinePluralMessagesTest.
 */
final class PuzzledMessagesTest extends KernelTestCase
{
    private const array LOCALES = ['en', 'cs', 'de', 'es', 'fr', 'ja'];

    public function testEveryTextExistsInEveryLanguageWithTheSamePlaceholders(): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);

        $english = self::puzzledMessages($translator, 'en');
        self::assertGreaterThan(100, count($english));
        $failures = [];

        foreach (self::LOCALES as $locale) {
            $messages = self::puzzledMessages($translator, $locale);

            foreach ($english as $key => $text) {
                if (!isset($messages[$key])) {
                    $failures[] = sprintf('%s %s: missing', $locale, $key);

                    continue;
                }

                if (self::placeholders($messages[$key]) !== self::placeholders($text)) {
                    $failures[] = sprintf('%s %s: placeholders %s, English has %s', $locale, $key, implode(' ', self::placeholders($messages[$key])), implode(' ', self::placeholders($text)));
                }

                if (str_contains($text, 'Puzzled 2026') && !str_contains($messages[$key], 'Puzzled 2026')) {
                    $failures[] = sprintf('%s %s: "Puzzled 2026" is a name, never translated', $locale, $key);
                }
            }

            foreach (array_diff_key($messages, $english) as $key => $text) {
                $failures[] = sprintf('%s %s: not in English', $locale, $key);
            }
        }

        self::assertSame([], $failures);
    }

    /**
     * @return array<string, string>
     */
    private static function puzzledMessages(TranslatorBagInterface $translator, string $locale): array
    {
        $messages = [];

        // The catalogue of a locale has no fallback in it: only its own texts
        foreach ($translator->getCatalogue($locale)->all('messages') as $key => $message) {
            if (is_string($message) && str_starts_with((string) $key, 'puzzled.')) {
                $messages[(string) $key] = $message;
            }
        }

        return $messages;
    }

    /**
     * @return list<string>
     */
    private static function placeholders(string $text): array
    {
        preg_match_all('/%[a-z_]+%/', $text, $matches);
        $found = array_values(array_unique(array_filter($matches[0], static fn (string $placeholder): bool => $placeholder !== '%count%')));
        sort($found);

        return $found;
    }
}
