<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\MessageCatalogue;

/**
 * One set of words for "Who can see it" (docs/design-system/decisions/icons-colours-words.md): Everybody / Only people I
 * choose / Only me. Galleries say the same, and a sentence that names a choice names it as it is written there.
 */
final class WhoCanSeeItWordsTest extends TestCase
{
    #[DataProvider('provideLocales')]
    public function testOneSetOfWords(string $locale): void
    {
        $texts = new YamlFileLoader()->load(dirname(__DIR__) . '/translations/messages.' . $locale . '.yml', $locale);
        $words = array_map(static fn (CollectionVisibility $visibility): string => self::text($texts, $visibility->translationKey()), CollectionVisibility::cases());
        self::assertCount(3, array_unique($words));

        $shared = self::text($texts, CollectionVisibility::Shared->translationKey());
        $onlyMe = self::text($texts, CollectionVisibility::Private->translationKey());
        $everybody = self::text($texts, CollectionVisibility::Public->translationKey());
        self::assertSame($shared, self::text($texts, 'gallery.visibility.chosen'));
        self::assertSame($onlyMe, self::text($texts, 'gallery.visibility.only_me'));

        self::assertSame(self::text($texts, 'collections.form.who_sees'), self::text($texts, 'gallery.form.visibility'));

        $named = [
            'collection_sharing.status.private' => $shared,
            'collection_sharing.status.public' => $shared,
            'gallery_sharing.status.other' => $shared,
            'collections.change_to_public_hint' => $everybody,
        ];

        foreach ($named as $key => $word) {
            self::assertStringContainsString($word, self::text($texts, $key), $key);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function provideLocales(): iterable
    {
        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            yield $locale => [$locale];
        }
    }

    private static function text(MessageCatalogue $texts, string $key): string
    {
        self::assertTrue($texts->has($key), $key);

        return $texts->get($key);
    }
}
