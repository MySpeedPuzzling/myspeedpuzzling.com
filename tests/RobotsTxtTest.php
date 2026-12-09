<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * public/robots.txt keeps crawlers out of URLs that only burn crawl budget (docs/features/seo/
 * research-2026-09.md §5 T2/T3): the QR code modal, editing a collection comment, player statistics
 * with its endless ?month=&year= periods, the compare page, and the sign-in pages.
 *
 * Its rules are hand-written path prefixes, so renaming one of those routes would silently reopen
 * it. Every locale path is therefore built from the router here and checked against the rules of
 * the "User-agent: *" group, matched the way Google matches them: a rule is a prefix of path +
 * query, "*" stands for any run of characters, a trailing "$" anchors the end, non-ASCII characters
 * of a rule are compared percent-encoded, the longest matching rule wins and Allow wins a tie.
 */
final class RobotsTxtTest extends KernelTestCase
{
    private const string ROBOTS_TXT = __DIR__ . '/../public/robots.txt';

    private const array LOCALES = ['cs', 'de', 'en', 'es', 'fr', 'ja'];

    private const string SAMPLE_ID = '0199a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b';

    /**
     * @return array<string, array{string, array<string, string>}>
     */
    public static function provideCrawlWasteRoutes(): array
    {
        return [
            'QR code modal' => ['puzzle_qr_code_modal', ['puzzleId' => self::SAMPLE_ID]],
            'edit collection item comment' => ['edit_collection_item_comment', ['collectionItemId' => self::SAMPLE_ID]],
            'player statistics' => ['player_statistics', ['playerId' => self::SAMPLE_ID]],
            // The Players page's player card (docs/features/players-page/README.md)
            'player card' => ['player_card', ['playerId' => self::SAMPLE_ID]],
            // The MSP Rating card on the ladder (docs/features/msp-rating-history.md)
            'MSP rating card' => ['msp_rating_card', ['playerId' => self::SAMPLE_ID]],
            // The old 1:1 compare page, now a redirect to the compare page (docs/features/player-comparison.md)
            'old compare page' => ['compare_players', ['opponentPlayerId' => self::SAMPLE_ID]],
        ];
    }

    /**
     * @param array<string, string> $parameters
     */
    #[DataProvider('provideCrawlWasteRoutes')]
    public function testEveryLocalePathIsDisallowed(string $routeName, array $parameters): void
    {
        foreach ($this->pathInEveryLocale($routeName, $parameters) as $locale => $path) {
            self::assertFalse(
                $this->isAllowed($path),
                sprintf('robots.txt must disallow %s (%s, %s)', rawurldecode($path), $routeName, $locale),
            );
            self::assertFalse(
                $this->isAllowed($path . '?month=6&year=2024'),
                sprintf('robots.txt must disallow %s with a query string', rawurldecode($path)),
            );
        }
    }

    /**
     * The analytics studio's JSON (docs/features/competitions-management/analytics-studio.md §1.2): data, never content.
     */
    public function testTheAnalyticsStudioJsonIsDisallowed(): void
    {
        $router = $this->router();

        foreach (['analytics_studio_state', 'analytics_studio_analytics', 'analytics_studio_predictions', 'analytics_studio_round_predictions'] as $routeName) {
            $path = $router->generate($routeName, ['roundId' => self::SAMPLE_ID]);
            self::assertFalse($this->isAllowed($path), sprintf('robots.txt must disallow %s', $path));
        }

        $path = $router->generate('analytics_studio_entrant', ['roundId' => self::SAMPLE_ID, 'entryId' => self::SAMPLE_ID]);
        self::assertFalse($this->isAllowed($path), sprintf('robots.txt must disallow %s', $path));
    }

    public function testQrCodeImageIsDisallowed(): void
    {
        $path = $this->router()->generate('puzzle_qr_code_image', ['puzzleId' => self::SAMPLE_ID]);

        self::assertFalse($this->isAllowed($path), sprintf('robots.txt must disallow %s', $path));
    }

    /**
     * Live components answer at /{_locale}/_components/... for every locale - Czech has a prefix there too,
     * unlike its pages.
     */
    public function testLiveComponentsAreDisallowedInEveryLocale(): void
    {
        $router = $this->router();

        foreach (self::LOCALES as $locale) {
            $path = $router->generate('ux_live_component', [
                '_locale' => $locale,
                '_live_component' => 'PuzzleTimes',
                'props' => '{"puzzleId":"' . self::SAMPLE_ID . '"}',
            ]);

            self::assertFalse($this->isAllowed($path), sprintf('robots.txt must disallow %s', $path));
        }
    }

    /**
     * The compare page (docs/features/player-comparison.md) is personal and every filter is another URL: it lives at
     * /{_locale}/compare for every locale - Czech has a prefix there too - and its search endpoint below it.
     */
    public function testComparePageIsDisallowedInEveryLocale(): void
    {
        $router = $this->router();

        foreach (self::LOCALES as $locale) {
            $paths = [
                $router->generate('comparison', ['_locale' => $locale]),
                $router->generate('comparison', ['_locale' => $locale, 'kind' => 'pairs', 'with' => 'p-' . self::SAMPLE_ID]),
                $router->generate('comparison_team_search', ['_locale' => $locale, 'kind' => 'teams']),
            ];

            foreach ($paths as $path) {
                self::assertFalse($this->isAllowed($path), sprintf('robots.txt must disallow %s', rawurldecode($path)));
            }
        }
    }

    /**
     * The web You page (phase 1b, YouController): personal, noindex - and its short paths are anchored, so /en/me does
     * not take /en/methodology or /en/membership-free pages along
     */
    public function testTheYouPageIsDisallowedAndItsPathsTakeNothingElse(): void
    {
        foreach ($this->pathInEveryLocale('you', []) as $locale => $path) {
            self::assertFalse($this->isAllowed($path), sprintf('robots.txt must disallow %s (%s)', rawurldecode($path), $locale));
        }

        self::assertTrue($this->isAllowed($this->router()->generate('methodology', ['_locale' => 'en'])), '/en/me must not disallow /en/methodology');
    }

    public function testSignInIsDisallowed(): void
    {
        $router = $this->router();

        $paths = [
            $router->generate('login'),
            $router->generate('login', ['return' => '/en/puzzle/' . self::SAMPLE_ID]),
            $router->generate('sign_in_link_request'),
        ];

        foreach ($paths as $path) {
            self::assertFalse($this->isAllowed($path), sprintf('robots.txt must disallow %s', $path));
        }
    }

    /**
     * The rules above are "*" patterns and bare prefixes right next to the pages that matter most;
     * none of them may catch a page we want crawled.
     *
     * @return array<string, array{string, array<string, string>}>
     */
    public static function provideCrawlableRoutes(): array
    {
        return [
            'puzzle detail' => ['puzzle_detail', ['puzzleId' => self::SAMPLE_ID]],
            'player profile' => ['player_profile', ['playerId' => self::SAMPLE_ID]],
            'collection detail' => ['collection_detail', ['collectionId' => self::SAMPLE_ID]],
            // Entry point of the QR codes printed from the modal - must keep working for crawlers too
            'printed QR code' => ['puzzle_detail_qr', ['puzzleId' => self::SAMPLE_ID]],
            // The catalogue pages the footer, breadcrumbs and cards link to
            'brand hub' => ['brand_puzzles', ['slug' => 'ravensburger']],
            'brand × pieces page' => ['brand_pieces_puzzles', ['slug' => 'ravensburger', 'pieces' => '500']],
            'pieces hub' => ['pieces_puzzles', ['pieces' => '750']],
            'brand directory' => ['puzzle_brands', []],
            'event' => ['event_detail', ['slug' => 'world-jigsaw-puzzle-championship-2025']],
            // docs/features/organizations/README.md - both indexable while public
            'organization' => ['organization_detail', ['slug' => 'riverbend-jigsaw-association']],
            'organizations directory' => ['organizations', []],
        ];
    }

    /**
     * @param array<string, string> $parameters
     */
    #[DataProvider('provideCrawlableRoutes')]
    public function testCrawlablePagesStayAllowed(string $routeName, array $parameters): void
    {
        foreach ($this->pathInEveryLocale($routeName, $parameters) as $locale => $path) {
            self::assertTrue(
                $this->isAllowed($path),
                sprintf('robots.txt must not disallow %s (%s, %s)', rawurldecode($path), $routeName, $locale),
            );
        }
    }

    public function testHomepageAndShortQrCodeLinkStayAllowed(): void
    {
        $shortQrCodeLink = $this->router()->generate('puzzle_qr_redirect', ['puzzleId' => self::SAMPLE_ID]);

        self::assertTrue($this->isAllowed($shortQrCodeLink), sprintf('robots.txt must not disallow %s', $shortQrCodeLink));
        self::assertTrue($this->isAllowed('/'), 'robots.txt must not disallow the homepage');
    }

    /**
     * Crawlers kept out completely: Meta's AI-training and AI-search
     * crawlers and ShapBot - production 2026-11-09: ~2,500 requests/hour from Meta's indexers on /login, /feedback
     * and social sign-in, ~100/hour from ShapBot on noindex result pages. The bot blocker middleware refuses
     * them by user agent too; this is the polite half.
     *
     * @return array<string, array{string}>
     */
    public static function provideBlockedCrawlers(): array
    {
        return [
            'Meta AI training crawler' => ['meta-externalagent'],
            'Meta AI search indexer' => ['meta-webindexer'],
            'ShapBot' => ['ShapBot'],
        ];
    }

    #[DataProvider('provideBlockedCrawlers')]
    public function testBlockedCrawlerIsKeptOutOfEverything(string $crawler): void
    {
        $router = $this->router();
        $paths = [
            '/',
            $router->generate('puzzle_detail', ['puzzleId' => self::SAMPLE_ID, '_locale' => 'en']),
            $router->generate('puzzle_result_detail', ['timeId' => self::SAMPLE_ID, '_locale' => 'en']),
            $router->generate('result_image', ['timeId' => self::SAMPLE_ID]),
            $router->generate('login'),
        ];

        foreach ($paths as $path) {
            self::assertFalse($this->isAllowed($path, $crawler), sprintf('robots.txt must disallow %s for %s', $path, $crawler));
        }
    }

    /**
     * Facebook's link-preview fetchers render the preview (og:image = /result-image/...) when a player shares a
     * result: they must never get a group of their own that shuts them out, and follow the "*" rules.
     *
     * @return array<string, array{string}>
     */
    public static function provideLinkPreviewFetchers(): array
    {
        return [
            'Facebook link previews' => ['facebookexternalhit'],
            'Facebot' => ['Facebot'],
        ];
    }

    #[DataProvider('provideLinkPreviewFetchers')]
    public function testLinkPreviewFetcherMayFetchSharedPages(string $crawler): void
    {
        $router = $this->router();
        $paths = [
            '/',
            $router->generate('puzzle_detail', ['puzzleId' => self::SAMPLE_ID, '_locale' => 'en']),
            $router->generate('puzzle_result_detail', ['timeId' => self::SAMPLE_ID, '_locale' => 'en']),
            $router->generate('result_image', ['timeId' => self::SAMPLE_ID]),
            $router->generate('player_profile', ['playerId' => self::SAMPLE_ID, '_locale' => 'en']),
        ];

        foreach ($paths as $path) {
            self::assertTrue($this->isAllowed($path, $crawler), sprintf('robots.txt must allow %s for %s', $path, $crawler));
        }
    }

    /**
     * @param array<string, string> $parameters
     * @return array<string, string> locale => generated path (percent-encoded, as a request carries it)
     */
    private function pathInEveryLocale(string $routeName, array $parameters): array
    {
        $router = $this->router();
        $paths = [];

        foreach ($router->getRouteCollection() as $route) {
            $locale = $route->getDefault('_locale');

            if ($route->getDefault('_canonical_route') !== $routeName || !is_string($locale)) {
                continue;
            }

            $paths[$locale] = $router->generate($routeName, [...$parameters, '_locale' => $locale]);
        }

        ksort($paths);
        self::assertSame(self::LOCALES, array_keys($paths), sprintf('%s must exist in every locale', $routeName));

        return $paths;
    }

    private function isAllowed(string $pathWithQuery, string $crawler = '*'): bool
    {
        $longestMatch = -1;
        $allowed = true;

        foreach ($this->rulesFor($crawler) as [$directive, $pattern]) {
            if (!$this->ruleMatches($pattern, $pathWithQuery)) {
                continue;
            }

            $length = strlen($pattern);

            if ($length > $longestMatch || ($length === $longestMatch && $directive === 'allow')) {
                $longestMatch = $length;
                $allowed = $directive === 'allow';
            }
        }

        return $allowed;
    }

    private function ruleMatches(string $pattern, string $pathWithQuery): bool
    {
        $anchored = str_ends_with($pattern, '$');

        if ($anchored) {
            $pattern = substr($pattern, 0, -1);
        }

        $literals = [];

        foreach (explode('*', $pattern) as $literal) {
            $literals[] = preg_quote($literal, '~');
        }

        return preg_match('~^' . implode('.*', $literals) . ($anchored ? '$' : '') . '~', $pathWithQuery) === 1;
    }

    /**
     * Rules a crawler obeys, picked the way Google (RFC 9309) does: the groups naming the crawler's own product
     * token (case-insensitive) when there are any - and then ONLY those, the "*" group no longer applies to it -
     * otherwise the "*" groups. Non-ASCII bytes are percent-encoded, as Google's parser does.
     *
     * @return list<array{string, string}> [directive, path pattern]
     */
    private function rulesFor(string $crawler): array
    {
        $groups = $this->robotsGroups();
        $own = array_filter(
            $groups,
            static fn (array $group): bool => $crawler !== '*' && in_array(strtolower($crawler), $group['agents'], true),
        );
        $obeyed = $own !== [] ? $own : array_filter(
            $groups,
            static fn (array $group): bool => in_array('*', $group['agents'], true),
        );

        $rules = [];

        foreach ($obeyed as $group) {
            foreach ($group['rules'] as $rule) {
                $rules[] = $rule;
            }
        }

        self::assertNotEmpty($rules, sprintf('robots.txt has no rules for "User-agent: %s"', $crawler));

        return $rules;
    }

    /**
     * @return list<array{agents: list<string>, rules: list<array{string, string}>}>
     */
    private function robotsGroups(): array
    {
        $content = file_get_contents(self::ROBOTS_TXT);
        self::assertIsString($content);

        $groups = [];
        /** @var list<string> $agents */
        $agents = [];
        /** @var list<array{string, string}> $rules */
        $rules = [];
        $readingAgents = false;

        foreach (explode("\n", $content) as $line) {
            $comment = strpos($line, '#');

            if ($comment !== false) {
                $line = substr($line, 0, $comment);
            }

            $colon = strpos($line, ':');

            if ($colon === false) {
                continue;
            }

            $field = strtolower(trim(substr($line, 0, $colon)));
            $value = trim(substr($line, $colon + 1));

            // Consecutive User-agent lines share the group that follows them
            if ($field === 'user-agent') {
                if ($readingAgents === false) {
                    if ($agents !== []) {
                        $groups[] = ['agents' => $agents, 'rules' => $rules];
                    }

                    $agents = [];
                    $rules = [];
                }

                $agents[] = strtolower($value);
                $readingAgents = true;

                continue;
            }

            $readingAgents = false;

            if (($field !== 'allow' && $field !== 'disallow') || $value === '' || $agents === []) {
                continue;
            }

            $encoded = '';

            foreach (str_split($value) as $byte) {
                $encoded .= ord($byte) > 0x7F ? sprintf('%%%02X', ord($byte)) : $byte;
            }

            $rules[] = [$field, $encoded];
        }

        if ($agents !== []) {
            $groups[] = ['agents' => $agents, 'rules' => $rules];
        }

        return $groups;
    }

    private function router(): RouterInterface
    {
        return self::getContainer()->get(RouterInterface::class);
    }
}
