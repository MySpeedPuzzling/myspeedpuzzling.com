<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The counted texts of comments (docs/features/home-feed/phase-4-comments.md) in every locale and every plural form
 * Czech has (1 / 2-4 / 5+, 21 and 22 too): each picks a form with the number in it, never prints the pipe-separated
 * source or a placeholder. 0 is never printed by any of them.
 */
final class CommentPluralsTest extends KernelTestCase
{
    private const array KEYS = [
        'notifications.comments.named',
        'notifications.comments.anonymous',
        'notifications.comment_replies.named',
        'notifications.comment_replies.anonymous',
        'result_comments.show_earlier',
        'result_comments.entry_label',
        'result_comments.unread',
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

        foreach (self::KEYS as $key) {
            // Every one of them is printed from 1 up (0 never: named_alone, max(1, …), shown only while > 0)
            foreach ([1, 2, 3, 5, 21, 22] as $count) {
                $text = $translator->trans($key, ['%count%' => $count, '%name%' => 'Anna', '%puzzle%' => 'London'], 'messages', $locale);

                self::assertNotSame($key, $text, "{$locale} {$key}: missing");
                self::assertStringNotContainsString('|', $text, "{$locale} {$key} ({$count}): no plural form picked");
                self::assertStringNotContainsString('%', $text, "{$locale} {$key} ({$count}): a placeholder left");
                self::assertStringContainsString((string) $count, $text, "{$locale} {$key} ({$count}): the number is missing");
            }
        }
    }
}
