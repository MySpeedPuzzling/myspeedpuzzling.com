<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\LoadsAsTheBrowser;
use SpeedPuzzling\Web\Tests\RememberedFiltersRequests;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\RememberedLists;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "Remember my filters" in a cookie (docs/design-system/filters.md): only for whoever they were kept for. What a list does with them:
 * RememberedListsTest, RememberedBoardsTest, RememberedResultsTest and RememberedPagesTest; which cookie counts: Value\RememberedFiltersCookieTest.
 */
final class RememberedFiltersCookieTest extends WebTestCase
{
    use LoadsAsTheBrowser;
    use RememberedFiltersRequests;

    /** list => address, what is kept */
    private const array LISTS = [
        'results' => ['/en/player-results/' . PlayerFixture::PLAYER_WITH_STRIPE, 'sort=fastest'],
        'marketplace' => ['/en/marketplace', 'listingType=sell'],
        'puzzles' => ['/en/puzzle', 'pieces=500'],
        'times' => ['/en/puzzle/' . PuzzleFixture::PUZZLE_500_01, 'first_try=1'],
        'rating' => ['/en/msp-rating', 'country=cz'],
        'players' => ['/en/puzzlers/all', 'scope=cz&active=1'],
        'records' => ['/en/ladder/solo/500-pieces', 'first_try=1'],
        'level' => ['/en/ladder/level', 'country=cz'],
        'achievement-points' => ['/en/ladder/achievement-points', 'country=cz'],
        'karma' => ['/en/ladder/karma', 'country=cz'],
    ];

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testAGuestsPageIsTheSameForTheSharedCache(): void
    {
        self::assertSame(['insights'], array_values(array_diff(array_keys(RememberedLists::FILTERS), array_keys(self::LISTS))), 'All but one\'s own Insights');

        foreach (self::LISTS as $list => [$url, $chosen]) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            $without = $this->client->getResponse();
            self::assertStringContainsString('s-maxage=', (string) $without->headers->get('Cache-Control'), $list);

            // Signed out, and the cookie is still there
            $this->loadedByTheBrowser($this->client, $url, $list, $this->entry($chosen));
            self::assertResponseIsSuccessful();
            $with = $this->client->getResponse();
            self::assertSame($without->headers->get('Cache-Control'), $with->headers->get('Cache-Control'), $list);
            self::assertSame($without->headers->get('Vary'), $with->headers->get('Vary'), $list);
            self::assertSame(self::withoutWhatChangesAlways((string) $without->getContent()), self::withoutWhatChangesAlways((string) $with->getContent()), $list);
        }
    }

    public function testSomebodyElseSignedInInThisBrowserGetsTheirOwnPage(): void
    {
        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_REGULAR);

        foreach (['marketplace', 'players'] as $list) {
            [$url, $chosen] = self::LISTS[$list];
            $state = $this->loadedByTheBrowser($this->client, $url, $list, $this->entry($chosen))->filter('[data-state]')->attr('data-state');
            self::assertStringContainsString('"chosen":""', (string) $state, $list);
            $cacheControl = (string) $this->client->getResponse()->headers->get('Cache-Control');
            self::assertStringContainsString('private', $cacheControl, $list);
            self::assertStringNotContainsString('s-maxage', $cacheControl, $list);
        }
    }

    private static function withoutWhatChangesAlways(string $html): string
    {
        return (string) preg_replace(['/<meta name="msp-rendered-at"[^>]*>/', '/live-\d+(-\d+)?/', '/&quot;checksum&quot;:&quot;[^&]*&quot;/'], '', $html);
    }
}
