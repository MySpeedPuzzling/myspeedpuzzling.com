<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use SpeedPuzzling\Web\Controller\Native\NativeBrowserTicketController;
use SpeedPuzzling\Web\Services\Native\NativePathConfiguration;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * No dead taps in the apps (docs/features/mobile-apps/native-chrome.md WP13, V1-PLAN WP13): a file or a page without
 * Turbo opens in the system browser (path property `open_externally`), a signed-in one through a one-time ticket.
 */
final class NativeNoDeadTapsTest extends WebTestCase
{
    /** Turbo-less layouts that no app link reaches - route-less or outside the WebView (with the reason) */
    private const array TURBOLESS_WITHOUT_A_ROUTE_OF_THEIR_OWN = [
        'puzzle_chess/copy.html.twig' => 'puzzle chess without a signal: fetched by the website\'s service worker, which the apps do not run - no page links to it',
        'native/confirm_sign_in.html.twig' => 'the system browser\'s page of the social sign-in',
        'native/auth_callback.html.twig' => 'the system browser\'s page of the social sign-in (native_auth_callback / native_auth_start), never a link in an app page',
        'native/browser_ticket_used.html.twig' => 'the system browser\'s page of a used one-time link (native_browser_ticket_open, listed)',
        'profile_link/preview.html.twig' => 'answered by /@code only to apps that preview a link; a tap in the apps is redirected to the profile, an app page',
        'oauth2/consent.html.twig' => 'a third-party app\'s OAuth consent in that app\'s browser',
        'sandbox/gate.html.twig' => 'the sandbox gate before the site',
        'competition_display/not_found.html.twig' => 'answered by competition_display (listed)',
        'standing/embed_not_found.html.twig' => 'answered by standing_embed (listed)',
        'league/embed_not_found.html.twig' => 'answered by league_embed (listed)',
        'analytics_studio/layout.html.twig' => 'the layout of the analytics studio pages (listed)',
        'live_results/competition_tags.html.twig' => 'answered by competition_name_tags (listed)',
    ];

    /** Routes answering a file that no app screen links to (with the reason) */
    private const array FILES_NOT_LINKED_IN_THE_APPS = [
        'internal_api_finished_photo' => 'the internal admin API, a server-to-server call',
        'photo_stash_preview' => 'the preview <img> of a photo being uploaded, loaded by the page itself',
        'voucher_image' => 'a printed voucher\'s picture, linked only from the vouchers console export (vouchers are web-only, D5)',
        'gift_voucher_image' => 'a bought gift voucher\'s picture, linked only from the buyer\'s e-mail and the web membership page (vouchers are web-only, D5)',
        'puzzled_mosaic' => 'the Puzzled 2026 colour slide\'s picture, an <img> the story page loads itself - nothing links to it',
        'result_picture_source' => 'the photo the picture editor draws on, loaded by its script - nothing links to it',
        'month_recap_picture' => 'a puzzle the month recap draws on its canvas, loaded by its script - nothing links to it',
        'event_photos_card' => 'an event Photos page\'s preview card: its og:image, fetched by chat apps and crawlers - no page links it (galleries E1)',
        'collection_print' => 'a collection\'s list on paper: collections/detail.html.twig offers it outside the apps only (CollectionWindowTest)',
        'main_collection_print' => 'the main collection on paper, the same way',
        'solved_puzzles_print' => 'the solved puzzles on paper: solved_puzzles/detail.html.twig offers it outside the apps only (SolvedWindowTest)',
        'unsolved_puzzles_print' => 'the unsolved puzzles on paper: unsolved_puzzles/detail.html.twig offers it outside the apps only (UnsolvedWindowTest)',
        'wishlist_print' => 'the wishlist on paper: wishlist/detail.html.twig offers it outside the apps only (WishlistWindowTest)',
    ];

    public function testEveryFileAndTurbolessPageOpensInTheSystemBrowser(): void
    {
        $router = self::getContainer()->get(RouterInterface::class);
        $listed = [
            ...NativePathConfiguration::EXTERNAL_ROUTES,
            ...NativePathConfiguration::DOWNLOAD_ROUTES,
            ...array_keys(NativePathConfiguration::DOWNLOAD_QUERIES),
            ...NativePathConfiguration::BROWSER_HANDOFF_ROUTES,
            ...array_keys(self::FILES_NOT_LINKED_IN_THE_APPS),
        ];
        $turboless = array_diff(array_keys(NativeSnapshotCacheTest::NOT_VISITED_IN_THE_APPS), array_keys(self::TURBOLESS_WITHOUT_A_ROUTE_OF_THEIR_OWN));
        $unlisted = [];

        foreach ($router->getRouteCollection()->all() as $name => $route) {
            $controller = $route->getDefault('_controller');

            if (!is_string($controller) || !class_exists($class = explode('::', $controller)[0])) {
                continue;
            }

            $canonical = $route->getDefault('_canonical_route');
            $canonical = is_string($canonical) ? $canonical : $name;
            $file = (new \ReflectionClass($class))->getFileName();
            $source = $file === false ? '' : (string) file_get_contents($file);

            $isFile = preg_match('/DISPOSITION_ATTACHMENT|attachment;|BinaryFileResponse|->file\(/', $source) === 1
                || preg_match('~[\'"]image/(?:jpeg|png|svg\+xml|webp)[\'"]~', $source) === 1 && str_contains($source, 'Content-Type');
            $isTurboless = array_any($turboless, static fn (string $template): bool => str_contains($source, "'{$template}'"))
                || str_contains($source, "'analytics_studio/page.html.twig'");

            if (($isFile || $isTurboless) && !in_array($canonical, $listed, true)) {
                $unlisted[] = $canonical;
            }
        }

        self::assertSame([], array_values(array_unique($unlisted)), 'Routes answering a file or a page without Turbo must be in NativePathConfiguration::EXTERNAL_ROUTES / DOWNLOAD_ROUTES / DOWNLOAD_QUERIES');
    }

    public function testThePathConfigurationSendsThemOutAndMarksTheAddFlow(): void
    {
        $browser = self::createClient();

        foreach (['ios', 'android'] as $platform) {
            $browser->request('GET', "/native/path-configuration/{$platform}_v1.json");
            /** @var array{rules: list<array{patterns: list<string>, properties: array<string, mixed>}>} $configuration */
            $configuration = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

            self::assertTrue($this->property($configuration, '/en/export-puzzler-data/' . PlayerFixture::PLAYER_REGULAR . '/download/csv', 'open_externally'));
            self::assertTrue($this->property($configuration, '/native/browser/t/' . str_repeat('a', 64), 'open_externally'));
            self::assertTrue($this->property($configuration, '/native/browser/open?to=/en/hub', 'open_externally'));
            self::assertTrue($this->property($configuration, '/en/online-rounds/x/accuracy?format=csv', 'open_externally'));
            self::assertNull($this->property($configuration, '/en/online-rounds/x/accuracy', 'open_externally'), 'the page itself stays in the app');
            self::assertNull($this->property($configuration, '/en/puzzle', 'open_externally'));
            // The add flow (AddFlow.swift / .kt): the installed 1.0.0 build sees no presentation change
            self::assertTrue($this->property($configuration, '/en/time-added/0190', 'form_result'));
            self::assertNull($this->property($configuration, '/en/time-added/0190', 'presentation'));
            self::assertTrue($this->property($configuration, '/en/puzzle-add', 'add_form'));

            // A form opened for one puzzle is pushed like any page on iOS: resetting the Add tab and pushing it in the same
            // moment left that puzzle as the tab's first screen, with no way to a blank form (2026-12-16)
            foreach (['/en/puzzle-add/018d0002-0000-0000-0000-000000000001', '/en/puzzle-add/018d0002-0000-0000-0000-000000000001?competition=018d0002-0000-0000-0000-000000000001'] as $forOnePuzzle) {
                self::assertSame($platform === 'android' ? true : null, $this->property($configuration, $forOnePuzzle, 'add_form'), $platform . ' ' . $forOnePuzzle);
            }

            // What only the query names is pushed on both: Android's Add tab opened the blank form instead (2027-01-01)
            foreach (['competition', 'series', 'team', 'box_with', 'mode=collection&collection'] as $parameter) {
                foreach (['/en/puzzle-add', '/pridat-puzzle', '/ja/' . rawurlencode('パズル追加')] as $form) {
                    self::assertNull($this->property($configuration, $form . '?' . $parameter . '=018d0002-0000-0000-0000-000000000001', 'add_form'), $platform . ' ' . $form . '?' . $parameter);
                }
            }

            foreach (['/pridat-puzzle', '/ja/パズル追加', '/ja/' . rawurlencode('パズル追加')] as $blankForm) {
                self::assertTrue($this->property($configuration, $blankForm, 'add_form'), $platform . ' ' . $blankForm);
            }
        }
    }

    public function testAGuestGetsTheUrlItselfAndAPlayerAOneTimeTicket(): void
    {
        $download = '/en/export-puzzler-data/' . PlayerFixture::PLAYER_REGULAR . '/download/csv';
        $browser = self::createClient();

        // Not for a browser, not without the header, not for a page of the app
        $this->askTicket($browser, $download, NativeChromeTest::WEB);
        self::assertResponseStatusCodeSame(404);
        $browser->request('POST', '/native/browser-ticket', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios()], content: (string) json_encode(['url' => $download]));
        self::assertResponseStatusCodeSame(404);
        $this->askTicket($browser, '/en/puzzle', NativeChromeTest::ios());
        self::assertResponseStatusCodeSame(422);
        $this->askTicket($browser, 'https://evil.example.com' . $download, NativeChromeTest::ios());
        self::assertResponseStatusCodeSame(422);

        $this->askTicket($browser, 'http://localhost' . $download, NativeChromeTest::android());
        self::assertResponseIsSuccessful();
        self::assertSame($download, $this->answeredUrl($browser), 'a guest opens the URL itself');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->askTicket($browser, $download, NativeChromeTest::ios());
        self::assertResponseIsSuccessful();
        $ticketUrl = $this->answeredUrl($browser);
        self::assertMatchesRegularExpression('~^/native/browser/t/[a-f0-9]{64}$~', $ticketUrl);

        // The system browser: no session, no cookie of the app
        $browser->getCookieJar()->clear();
        $systemBrowser = $browser;
        $systemBrowser->request('GET', $ticketUrl, server: ['HTTP_USER_AGENT' => NativeChromeTest::WEB]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('attachment', (string) $systemBrowser->getResponse()->headers->get('Content-Disposition'));
        self::assertStringContainsString('no-store', (string) $systemBrowser->getResponse()->headers->get('Cache-Control'));
        self::assertSame([], $systemBrowser->getResponse()->headers->getCookies(), 'the browser is never signed in, nothing is set');

        // Once only
        $systemBrowser->request('GET', $ticketUrl, server: ['HTTP_USER_AGENT' => NativeChromeTest::WEB]);
        self::assertResponseStatusCodeSame(410);
    }

    public function testEveryListedPageCanGetATicket(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $router = self::getContainer()->get(RouterInterface::class);
        $tested = 0;

        foreach ($router->getRouteCollection()->all() as $name => $route) {
            $canonical = $route->getDefault('_canonical_route');
            $canonical = is_string($canonical) ? $canonical : $name;

            if (!in_array($canonical, [...NativePathConfiguration::EXTERNAL_ROUTES, ...NativePathConfiguration::DOWNLOAD_ROUTES], true)) {
                continue;
            }

            // Every variable a value its requirement accepts - matching is all the ticket endpoint does with it
            $path = (string) preg_replace_callback('/\{!?(\w+)[^}]*\}/', static function (array $variable) use ($route): string {
                $requirement = $route->getRequirement($variable[1]) ?? '[^/]+';
                // …and a signed card token (puzzled_card: 32-16-32 hex; result_social_story_card: 32 hex; shared_picture: also ten digits)
                $candidates = [explode('|', $requirement)[0], 'en', '00000000-0000-0000-0000-000000000000', str_repeat('1', 22), '1', '0123456789abcdef', str_repeat('0', 32) . '-' . str_repeat('0', 16) . '-' . str_repeat('0', 32), str_repeat('0', 32), '0123456789'];

                foreach ($candidates as $candidate) {
                    if (preg_match('#^(?:' . $requirement . ')$#', $candidate) === 1) {
                        return $candidate;
                    }
                }

                return 'x';
            }, $route->getPath());
            $this->askTicket($browser, $path, NativeChromeTest::ios());
            self::assertResponseIsSuccessful("{$canonical} ({$path}) gets no ticket");
            $tested++;
        }

        self::assertGreaterThan(10, $tested);
    }

    public function testTheLiveEntryPageOffersTheBrowserOnlyToAShellThatHasIt(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $page = '/en/live-results/' . OfficialResultsFixture::ROUND_GROUP_A;

        $crawler = $browser->request('GET', $page, server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('system-browser')]);
        self::assertResponseIsSuccessful();
        $messages = json_decode((string) $crawler->filter('[data-live-results-messages-value]')->attr('data-live-results-messages-value'), true, flags: JSON_THROW_ON_ERROR);
        assert(is_array($messages));
        self::assertSame('/native/browser/open?to=' . $page, $messages['openInBrowserUrl'] ?? null);

        foreach ([NativeChromeTest::IOS_1_0_0, NativeChromeTest::WEB] as $userAgent) {
            $browser->request('GET', $page, server: ['HTTP_USER_AGENT' => $userAgent]);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('openInBrowserUrl', (string) $browser->getResponse()->getContent());
        }
    }

    public function testAskingForATicketKeepsThePlayersLanguage(): void
    {
        $browser = self::createClient();
        $connection = $browser->getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE player SET locale = 'cs' WHERE id = :id", ['id' => PlayerFixture::PLAYER_REGULAR]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $this->askTicket($browser, '/en/export-puzzler-data/' . PlayerFixture::PLAYER_REGULAR . '/download/csv', NativeChromeTest::ios());
        self::assertResponseIsSuccessful();

        self::assertSame('cs', $connection->fetchOne('SELECT locale FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]));
    }

    public function testAPublicPageOpensAtItsOwnAddressAndAnotherPlayersExportStaysClosed(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // A venue display needs no session: its own URL, so a reload or a copied address keeps working
        $display = '/display/' . str_repeat('1', 22);
        $this->askTicket($browser, $display, NativeChromeTest::ios());
        self::assertResponseIsSuccessful();
        self::assertSame($display, $this->answeredUrl($browser));

        // My ticket for somebody else's export is minted (the list check passes) but the export refuses me
        $this->askTicket($browser, '/en/export-puzzler-data/' . PlayerFixture::PLAYER_PRIVATE . '/download/csv', NativeChromeTest::ios());
        $ticketUrl = $this->answeredUrl($browser);
        $browser->getCookieJar()->clear();
        $browser->request('GET', $ticketUrl, server: ['HTTP_USER_AGENT' => NativeChromeTest::WEB]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testALinkPreviewsHeadDoesNotBurnTheTicket(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->askTicket($browser, '/en/export-puzzler-data/' . PlayerFixture::PLAYER_REGULAR . '/download/csv', NativeChromeTest::ios());
        $ticketUrl = $this->answeredUrl($browser);
        $browser->getCookieJar()->clear();

        $browser->request('HEAD', $ticketUrl, server: ['HTTP_USER_AGENT' => NativeChromeTest::WEB]);
        self::assertResponseStatusCodeSame(405);

        $browser->request('GET', $ticketUrl, server: ['HTTP_USER_AGENT' => NativeChromeTest::WEB]);
        self::assertResponseIsSuccessful();
    }

    public function testAUsedTicketSaysSoInTheBrowsersLanguage(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/native/browser/t/' . str_repeat('a', 64), server: ['HTTP_ACCEPT_LANGUAGE' => 'cs-CZ']);

        self::assertResponseStatusCodeSame(410);
        self::assertSelectorTextContains('h1', 'Tento odkaz už byl použit');
    }

    public function testTheBrowserOpensOnlyPagesOfThisSite(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/native/browser/open?to=' . rawurlencode('/en/hub'));
        self::assertResponseRedirects('/en/hub');

        $browser->request('GET', '/native/browser/open?to=' . rawurlencode('//evil.example.com'));
        self::assertResponseRedirects('/');
    }

    private function askTicket(KernelBrowser $browser, string $url, string $userAgent): void
    {
        $browser->request('POST', '/native/browser-ticket', server: [
            'HTTP_USER_AGENT' => $userAgent,
            'HTTP_' . str_replace('-', '_', strtoupper(NativeBrowserTicketController::HEADER)) => '1',
            'CONTENT_TYPE' => 'application/json',
        ], content: (string) json_encode(['url' => $url]));
    }

    private function answeredUrl(KernelBrowser $browser): string
    {
        $answer = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        assert(is_array($answer) && is_string($answer['url'] ?? null));

        return $answer['url'];
    }

    /**
     * The value the shells take for `$property` at `$url`: the last matching rule wins (as in both libraries).
     *
     * @param array{rules: list<array{patterns: list<string>, properties: array<string, mixed>}>} $configuration
     */
    private function property(array $configuration, string $url, string $property): mixed
    {
        $value = null;

        foreach ($configuration['rules'] as $rule) {
            foreach ($rule['patterns'] as $pattern) {
                if (preg_match('~' . str_replace('~', '\~', $pattern) . '~u', $url) === 1 && array_key_exists($property, $rule['properties'])) {
                    $value = $rule['properties'][$property];
                }
            }
        }

        return $value;
    }
}
