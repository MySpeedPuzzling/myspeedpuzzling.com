<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\CreateGallery;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The apps show a page's `<title>` in their native top bar (base.html.twig `native_title`): a long one is cut off
 * ("Speed Puzzling Competitions & E…", seen on the Android emulator 2026-12-02). Every tab root, every page the More
 * page links to and the static pages one tap further (ONE_TAP_FURTHER) keep a title that fits a small phone's bar, in
 * all six languages; a page whose title is long on the web gives the apps a short one (`native_app.titles.*`, or the
 * menu's own label when that fits).
 *
 * Titles made of a player's, puzzle's or event's name are not static and are left out (NAMED_TITLES).
 */
final class NativeTitlesTest extends WebTestCase
{
    /**
     * About this many Latin characters fit the bar of a small phone (360 pt/dp) next to the back button or the
     * avatar and one action; a full-width (CJK) character counts twice.
     */
    private const int MAX_WIDTH = 22;

    private const array LOCALES = ['en', 'cs', 'de', 'es', 'fr', 'ja'];

    private const array TAB_STARTS = ['home', 'puzzles', 'add', 'community', 'profile'];

    /**
     * Static pages one tap further than the More page (from Events, Guides, a result) - route => parameters. Guides
     * are English-only routes. Plus the member's own Edit time and "Who can see it" of an album of theirs.
     */
    private const array ONE_TAP_FURTHER = [
        'organizations' => [],
        'events_archive' => ['year' => 2025],
        'guides' => [],
        'guide_average_puzzle_time' => [],
        'guide_puzzle_time_by_pieces' => [],
        // "See all" photos: "Photos" in the bar, the puzzle's / player's name under it
        'puzzle_photos' => ['puzzleId' => PuzzleFixture::PUZZLE_500_01],
        'player_photos' => ['playerId' => PlayerFixture::PLAYER_REGULAR],
        // "Share my photos" (galleries G1), one tap from My galleries on the "You" page
        'photo_wall' => [],
        // The bulk picker (galleries G2), one tap from My galleries and the own photo grid
        'photos_select' => [],
        // A player's galleries (galleries G3): "See all" of the profile's galleries row
        'player_galleries' => ['playerId' => PlayerFixture::PLAYER_REGULAR],
        // An event's Photos page (galleries E1): "Photos" in the bar, the event's name under it
        'event_photos' => ['slug' => 'wjpc-2024'],
    ];

    /** Route => why its title is not checked */
    private const array NAMED_TITLES = [
        'player_profile' => 'the player\'s name (the Profile tab\'s root in older shells, one tap from the "You" page)',
        'my_profile' => 'redirects to the player\'s profile',
        'player_collections' => 'the player\'s name',
        'logout' => 'signs out, no page (and would sign the rest of the walk out)',
    ];

    public function testTabRootsAndThePagesOfTheMorePageFitTheNativeBar(): void
    {
        $browser = self::createClient();
        $browser->followRedirects();

        $tooLong = [];

        // An album of the signed-in member, for its "Who can see it" (galleries G3)
        $album = Uuid::uuid7()->toString();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new CreateGallery($album, PlayerFixture::PLAYER_WITH_STRIPE, 'Native titles', null, GalleryVisibility::Chosen));

        foreach ([null, PlayerFixture::PLAYER_WITH_STRIPE] as $player) {
            if ($player !== null) {
                TestingLogin::asPlayer($browser, $player);
            }

            foreach (self::LOCALES as $locale) {
                foreach ($this->pagesOfTheTabBar($browser, $locale, $player !== null ? $album : null) as $path) {
                    $title = $this->nativeTitle($browser, $path);

                    if ($title !== null && self::width($title) > self::MAX_WIDTH) {
                        $tooLong[$path] = sprintf('%s (%d)', $title, self::width($title));
                    }
                }
            }
        }

        ksort($tooLong);

        self::assertSame([], $tooLong, sprintf('Titles too long for the apps\' top bar (max %d, a full-width character counts twice) - give the page a short `native_title` (native_app.titles.*, all 6 locales)', self::MAX_WIDTH));
    }

    /**
     * A tab root's title is the tab's own name: the same word as the shells' tab label (ios Localizable.strings
     * `tab.*`, android strings.xml `tab_*`) in every locale - F9 renamed Profile to Me / Já / Ich / Yo / Moi / マイページ
     */
    public function testTabTitlesAreTheShellsTabLabels(): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $root = __DIR__ . '/../../..';

        foreach (self::LOCALES as $locale) {
            $ios = (string) file_get_contents("{$root}/ios/MySpeedPuzzling/{$locale}.lproj/Localizable.strings");
            $android = (string) file_get_contents($root . '/android/app/src/main/res/values' . ($locale === 'en' ? '' : '-' . $locale) . '/strings.xml');

            foreach (self::TAB_STARTS as $tab) {
                $title = $translator->trans('native_app.titles.' . $tab, locale: $locale);
                self::assertStringContainsString(sprintf('"tab.%s" = "%s";', $tab, $title), $ios, "iOS {$locale} {$tab}");
                self::assertStringContainsString(sprintf('<string name="tab_%s">%s</string>', $tab, $title), $android, "Android {$locale} {$tab}");
            }
        }
    }

    public function testWidthCountsFullWidthCharactersTwice(): void
    {
        self::assertSame(9, self::width('Community'));
        self::assertSame(10, self::width('ランキング'));
        self::assertSame(6, self::width('Zpět ×'));
    }

    /**
     * @param null|string $album the signed-in member's album, null for a guest
     * @return list<string> the tab roots (after their start redirect), every page the More page links and ONE_TAP_FURTHER
     */
    private function pagesOfTheTabBar(KernelBrowser $browser, string $locale, null|string $album): array
    {
        $router = self::getContainer()->get(RouterInterface::class);
        $paths = [];

        foreach (self::TAB_STARTS as $tab) {
            $browser->request('GET', '/native/tab/' . $tab, server: self::server($locale));
            self::assertResponseIsSuccessful();
            $paths[] = (string) parse_url($browser->getRequest()->getUri(), PHP_URL_PATH);
        }

        $more = $browser->request('GET', '/native/' . $locale . '/more', server: self::server($locale));
        self::assertResponseIsSuccessful();

        foreach ($more->filter('[data-testid="native-more"] a[href^="/"]') as $link) {
            assert($link instanceof \DOMElement);
            $path = (string) parse_url($link->getAttribute('href'), PHP_URL_PATH);

            try {
                $match = $router->match(rawurldecode($path));
            } catch (RoutingException) {
                continue;
            }

            $route = $match['_canonical_route'] ?? $match['_route'];

            if (is_string($route) && !array_key_exists($route, self::NAMED_TITLES) && !str_starts_with($path, '/native/')) {
                $paths[] = $path;
            }
        }

        foreach (self::ONE_TAP_FURTHER as $route => $parameters) {
            $isGuide = str_starts_with($route, 'guide');
            $paths[] = $router->generate($route, $isGuide ? $parameters : [...$parameters, '_locale' => $locale]);
        }

        if ($album !== null) {
            $paths[] = $router->generate('edit_time', ['_locale' => $locale, 'timeId' => PuzzleSolvingTimeFixture::TIME_05]);
            $paths[] = $router->generate('gallery_sharing', ['_locale' => $locale, 'galleryId' => $album]);
        }

        return array_values(array_unique($paths));
    }

    private function nativeTitle(KernelBrowser $browser, string $path): null|string
    {
        $router = self::getContainer()->get(RouterInterface::class);
        $match = $router->match(rawurldecode($path));
        $route = $match['_canonical_route'] ?? $match['_route'] ?? null;

        if (is_string($route) && array_key_exists($route, self::NAMED_TITLES)) {
            return null;
        }

        $crawler = $browser->request('GET', $path, server: self::server('en'));
        $title = $crawler->filter('title');

        // Pages that leave the app (files, Turbo-less pages) or are no HTML have no bar to fit
        if ($browser->getResponse()->getStatusCode() !== 200 || $title->count() === 0) {
            return null;
        }

        return trim($title->text());
    }

    /** @return array<string, string> */
    private static function server(string $locale): array
    {
        return [
            // With the native top bar: the Profile tab starts on the "You" page (NativeTabController)
            'HTTP_USER_AGENT' => NativeChromeTest::android('button', 'auth-state', 'top-bar'),
            'HTTP_ACCEPT_LANGUAGE' => $locale,
        ];
    }

    private static function width(string $title): int
    {
        $width = 0;

        foreach (mb_str_split($title) as $character) {
            $width += mb_strwidth($character);
        }

        return $width;
    }
}
