<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * A localized route (`path: ['cs' => ..., 'en' => ...]`) only exists in the locales it
 * lists, and `path('name')` resolves it through the *current* request locale - so a
 * page rendered in any other locale that links to it fails with a 500
 * (RouteNotFoundException wrapped in a Twig RuntimeError).
 */
final class LocalizedRoutesTest extends KernelTestCase
{
    private const array LOCALES = ['cs', 'de', 'en', 'es', 'fr', 'ja'];

    /**
     * Deliberately partial: nothing ever links to these through path(), they only
     * catch old inbound URLs that existed in these locales.
     */
    private const array PARTIAL_BY_DESIGN = [
        'wjpc_2024',
    ];

    /**
     * One address in one language: in English on purpose, or an old address that only redirects
     */
    private const array ONE_LANGUAGE_BY_DESIGN = [
        'guide_average_puzzle_time',
        'guide_puzzle_time_by_pieces',
        'guide_puzzle_time_for_pieces',
        'guide_puzzle_time_pairs_and_teams',
        'guide_speed_puzzling_tips',
        'guide_what_is_speed_puzzling',
        'guides',
        'moderator_guide',
        'moderator_invitation_decline',
        'organizer_guide',
        'puzzles_plural_redirect',
    ];

    public function testEveryLocalizedRouteExistsInEveryLocale(): void
    {
        $router = self::getContainer()->get(RouterInterface::class);

        /** @var array<string, list<string>> $localesByRoute */
        $localesByRoute = [];

        foreach ($router->getRouteCollection() as $route) {
            $canonicalName = $route->getDefault('_canonical_route');
            $locale = $route->getDefault('_locale');

            if (!is_string($canonicalName) || !is_string($locale)) {
                continue;
            }

            $localesByRoute[$canonicalName][] = $locale;
        }

        self::assertNotEmpty($localesByRoute);

        $incomplete = [];

        foreach ($localesByRoute as $routeName => $locales) {
            if (in_array($routeName, self::PARTIAL_BY_DESIGN, true)) {
                continue;
            }

            $missing = array_values(array_diff(self::LOCALES, $locales));

            if ($missing !== []) {
                $incomplete[$routeName] = implode(', ', $missing);
            }
        }

        self::assertSame([], $incomplete, 'Localized routes missing some locales (route => missing locales)');
    }

    /**
     * A single path with a language written into it (`path: '/en/rate-transaction/{id}'`) switches everybody who opens
     * it to that language, and they stay there: list the path per locale, or start it with `/{_locale}`
     */
    public function testNoPageHasOnlyAnEnglishAddress(): void
    {
        $oneLanguage = [];

        foreach (self::getContainer()->get(RouterInterface::class)->getRouteCollection() as $name => $route) {
            if ($route->getDefault('_canonical_route') === null && preg_match('~^/(?:' . implode('|', self::LOCALES) . ')/~', $route->getPath()) === 1) {
                $oneLanguage[] = $name;
            }
        }

        sort($oneLanguage);

        self::assertSame(self::ONE_LANGUAGE_BY_DESIGN, $oneLanguage);
    }
}
