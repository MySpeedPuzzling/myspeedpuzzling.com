<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The web says the apps' words (phase 1b, docs/features/home-feed/phase-1b-navigation.md "Naming"): the bar's places are
 * the apps' tab labels in every locale, "Hub" is gone (Home), Spanish says "puzzles".
 */
final class NavigationWordsTest extends KernelTestCase
{
    private const array LOCALES = ['en', 'cs', 'de', 'es', 'fr', 'ja'];

    /**
     * @return iterable<string, array{string}>
     */
    public static function locales(): iterable
    {
        foreach (self::LOCALES as $locale) {
            yield $locale => [$locale];
        }
    }

    #[DataProvider('locales')]
    public function testTheWebsPlacesAreTheAppsTabWords(string $locale): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $pairs = [
            'menu.hub' => 'native_app.titles.home',
            'menu.puzzles_overview' => 'native_app.titles.puzzles',
            'menu.puzzle_add' => 'native_app.titles.add',
            'menu.community' => 'native_app.titles.community',
        ];

        foreach ($pairs as $web => $app) {
            self::assertSame($translator->trans($app, locale: $locale), $translator->trans($web, locale: $locale), "{$web} must say the apps' {$app} ({$locale})");
        }

        self::assertSame($translator->trans('menu.hub', locale: $locale), $translator->trans('hub.title', locale: $locale));
    }

    #[DataProvider('locales')]
    public function testNoHubLeft(string $locale): void
    {
        $offenders = [];

        foreach ($this->messages($locale) as $key => $value) {
            // GitHub stays; keys (wjpc.hub, progression_hub…) are not words people read
            $text = str_ireplace('github', '', $value);

            if (preg_match('/\bhubs?\b|ハブ|\bhubu\b/iu', $text) === 1) {
                $offenders[] = $key;
            }
        }

        self::assertSame([], $offenders, "\"Hub\" is Home now ({$locale})");
    }

    /**
     * The guides' "where" lines name the places and items as they are now (the tab bar, Me = the You page, the desktop
     * avatar panel with the same items): no "avatar menu" left, and the bolded words are the items' own labels -
     * passed in by the templates (onboarding/_guide_step.html.twig, getting_started.html.twig), never typed again.
     */
    #[DataProvider('locales')]
    public function testTheGuidesSayWhereThingsAreNow(string $locale): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $lines = [
            'onboarding.guide.track.where' => ['%add%'],
            'onboarding.guide.profile.where' => ['%me%', '%edit_profile%'],
            'onboarding.guide.library.where' => ['%me%', '%library%'],
            'onboarding.guide.statistics.where' => ['%me%', '%statistics%'],
            'import_guide.newcomer.where' => ['%me%', '%import%'],
        ];

        foreach ($lines as $key => $placeholders) {
            $line = $translator->trans($key, locale: $locale);

            foreach ($placeholders as $placeholder) {
                self::assertStringContainsString($placeholder . '</strong>', $line, "{$key} ({$locale}) bolds the item's own label {$placeholder}");
            }

            self::assertDoesNotMatchRegularExpression('/avatar|アバター/iu', $line, "{$key} ({$locale}): there is no avatar menu on a phone");
        }
    }

    public function testSpanishSaysPuzzles(): void
    {
        $offenders = array_keys(array_filter($this->messages('es'), static fn (string $value): bool => preg_match('/\bpuzles?\b/iu', $value) === 1));

        self::assertSame([], $offenders, 'Spanish says "puzzle(s)" everywhere (Jan\'s round-2 pick)');
        self::assertStringContainsString('"tab.puzzles" = "Puzzles";', (string) file_get_contents(__DIR__ . '/../ios/MySpeedPuzzling/es.lproj/Localizable.strings'));
        self::assertStringContainsString('<string name="tab_puzzles">Puzzles</string>', (string) file_get_contents(__DIR__ . '/../android/app/src/main/res/values-es/strings.xml'));
    }

    /** @return array<string, string> */
    private function messages(string $locale): array
    {
        $catalogue = self::getContainer()->get(TranslatorInterface::class)->getCatalogue($locale);
        $messages = [];

        foreach (['messages', 'emails'] as $domain) {
            foreach ($catalogue->all($domain) as $key => $value) {
                $messages[$domain . ':' . $key] = is_string($value) ? $value : '';
            }
        }

        return $messages;
    }
}
