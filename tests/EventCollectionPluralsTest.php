<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The counted texts of events' collections (docs/features/collections/event-collections.md) in every locale: each count
 * picks a whole form with the number in it (cs 1 / 2-4 / 5+) - never the pipe-separated source or a placeholder left.
 */
final class EventCollectionPluralsTest extends KernelTestCase
{
    private const array KEYS = ['add.mine', 'add.limit', 'selected.title', 'selected.submit', 'selected.added', 'selected.already', 'selected.skipped', 'settings.kept', 'people.limit'];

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
    public function testEveryCountPicksAWholeForm(string $locale): void
    {
        self::bootKernel();
        $translator = self::getContainer()->get(TranslatorInterface::class);

        foreach (self::KEYS as $key) {
            foreach ([0, 1, 2, 4, 5, 21, 22, 100] as $count) {
                $text = $translator->trans('event_collection.' . $key, ['%count%' => $count, '%event%' => 'Meetup'], 'messages', $locale);
                $case = "{$locale} {$key} ({$count}): {$text}";

                self::assertStringNotContainsString('|', $text, $case);
                self::assertStringNotContainsString('%', $text, $case);
                self::assertStringNotContainsString('event_collection.', $text, $case);

                if ($count > 0) {
                    self::assertStringContainsString((string) $count, $text, $case);
                }
            }
        }
    }
}
