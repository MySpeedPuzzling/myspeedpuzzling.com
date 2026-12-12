<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The counted texts of puzzle Q&A (docs/features/home-feed/phase-5-puzzle-qa.md "Translations") in all 6 locales and
 * every plural form the locales have (Czech 1 / 2-4 / 5+, 21 and 22 too): each is defined in the locale itself (never the
 * English fallback), picks a whole form with the number in it, never prints the pipe-separated source or a placeholder.
 *
 * 0 is never printed by any of them - the templates show a count only above 0 ("No answers yet" / nothing otherwise),
 * the bell row says "%name% answered …" (`named_alone`) for one answerer - and must not be: French reads 0 as singular,
 * so "1 astuce|%count% astuces" would print "1 astuce". testZeroIsNeverPrinted pins that guard in the templates.
 */
final class PuzzleQaPluralsTest extends KernelTestCase
{
    private const array KEYS = [
        'puzzle_qa.entry.tips',
        'puzzle_qa.entry.questions',
        'puzzle_qa.answers_count',
        'puzzle_qa.helpful_count',
        'puzzle_qa.all_tips',
        'puzzle_qa.all_questions',
        'notifications.puzzle_question_answered.named',
        'notifications.puzzle_question_answered.anonymous',
    ];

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
    public function testEveryCountPicksAWholeFormWithTheNumber(string $locale): void
    {
        self::bootKernel();
        $translator = self::getContainer()->get(TranslatorInterface::class);
        self::assertInstanceOf(TranslatorBagInterface::class, $translator);
        $catalogue = $translator->getCatalogue($locale);

        foreach (self::KEYS as $key) {
            self::assertTrue($catalogue->defines($key, 'messages'), "{$locale} {$key}: not translated - it would fall back to English");

            foreach ([1, 2, 3, 5, 21, 22] as $count) {
                $text = $translator->trans($key, ['%count%' => $count, '%name%' => 'Anna', '%puzzle%' => 'London'], 'messages', $locale);

                self::assertStringNotContainsString('|', $text, "{$locale} {$key} ({$count}): no plural form picked");
                self::assertStringNotContainsString('%', $text, "{$locale} {$key} ({$count}): a placeholder left");
                self::assertStringContainsString((string) $count, $text, "{$locale} {$key} ({$count}): the number is missing");
            }

            // Even 0 picks one whole form (never shown - see the class comment)
            $zero = $translator->trans($key, ['%count%' => 0, '%name%' => 'Anna', '%puzzle%' => 'London'], 'messages', $locale);
            self::assertStringNotContainsString('|', $zero, "{$locale} {$key} (0): no plural form picked");
            self::assertStringNotContainsString('%', $zero, "{$locale} {$key} (0): a placeholder left");
        }
    }

    /**
     * Every template printing one of the counts guards it with "> 0" (or prints it only for a list it just checked is not
     * empty / for a guest's answered question, which has one at least)
     */
    public function testZeroIsNeverPrinted(): void
    {
        $templates = dirname(__DIR__) . '/templates';
        $guards = [
            'puzzle_qa/_entry_items.html.twig' => ['section.questionsCount > 0', 'section.tipsCount > 0'],
            'puzzle_qa/_question_row.html.twig' => ['entry.answerCount > 0 ?'],
            'puzzle_qa/_question_body.html.twig' => ['page.answers is empty ?'],
            'puzzle_qa/_helpful.html.twig' => ['entry.helpfulCount > 0'],
            'puzzle_qa/_guest_helpful.html.twig' => ['entry.helpfulCount > 0'],
            'home_feed/cards/question.html.twig' => ['question.answerCount > 0 ?'],
        ];

        foreach ($guards as $file => $expected) {
            $source = (string) file_get_contents($templates . '/' . $file);

            foreach ($expected as $guard) {
                self::assertStringContainsString($guard, $source, "{$file} prints a Q&A count without its guard");
            }
        }
    }
}
