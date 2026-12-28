<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Component\PuzzleTimes;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\LeaderboardSeeding;
use SpeedPuzzling\Web\Tests\LiveComponentBrowserRequests;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\FilterPill;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * The filters above a puzzle's times as pills (docs/design-system/filters.md)
 */
final class PuzzleTimesFiltersTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use LeaderboardSeeding;
    use LiveComponentBrowserRequests;

    /**
     * @return iterable<string, array{null|string}>
     */
    public static function provideViewersWithoutMembership(): iterable
    {
        yield 'guest' => [null];
        yield 'player without a membership' => [PlayerFixture::PLAYER_REGULAR];
    }

    #[DataProvider('provideViewersWithoutMembership')]
    public function testWithoutMembershipAFilterSentByHandIsDropped(null|string $viewer): void
    {
        $client = self::createClient();

        if ($viewer !== null) {
            TestingLogin::asPlayer($client, $viewer);
        }

        $this->seedSoloSolvers(PuzzleFixture::PUZZLE_500_01, 5);
        $component = $this->mount($client);
        $everybody = self::rows($component->render()->crawler());

        $crawler = $component
            ->set('onlyFirstTries', true)
            ->set('onlyUnboxed', true)
            ->set('onlyFavoritePlayers', true)
            ->set('country', 'de')
            ->render()
            ->crawler();

        self::assertSame($everybody, self::rows($crawler));
        self::assertNull(self::times($component)->country);
        self::assertFalse(self::times($component)->onlyFirstTries);
        // One locked "Filters" for a player, none at all for a guest
        self::assertCount($viewer === null ? 0 : 1, $crawler->filter('.filter-bar .filter-pill'));
        self::assertCount($viewer === null ? 0 : 1, $crawler->filter('[data-testid="filters-locked"]'));
        self::assertCount(0, $crawler->filter('.filter-sheet, #times-country'));
    }

    public function testAChosenCountryIsAPillAndItsCrossBringsEverybodyBack(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $component = $this->mount($client);
        $everybody = self::rows($component->render()->crawler());

        $crawler = $component->set('country', 'cz')->render()->crawler();
        self::assertLessThan(count($everybody), count(self::rows($crawler)));
        self::assertSame('Czechia', trim($crawler->filter('#filter-country-on .filter-pill-words')->text()));
        self::assertSame('cz', $crawler->filter('#times-country option[selected]')->attr('value'));

        $crawler = $component->call('removeFilter', ['filter' => 'country'])->render()->crawler();
        self::assertSame($everybody, self::rows($crawler));
        self::assertCount(0, $crawler->filter('.filter-pill--chosen, #times-country option[selected]'));
    }

    public function testClearAllEmptiesTheCountryToo(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $component = $this->mount($client);
        $everybody = self::rows($component->render()->crawler());

        $component->set('country', 'cz')->call('toggleFilter', ['filter' => 'first']);
        self::assertSame(['first', 'country'], self::keysOn($component));

        $crawler = $component->call('resetFilters')->render()->crawler();

        self::assertSame($everybody, self::rows($crawler));
        self::assertSame([], self::keysOn($component));
        self::assertCount(0, $crawler->filter('#times-country option[selected], .filter-line-switch[checked]'));
    }

    public function testTheCountryHasItsGermanNameOnTheGermanPage(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $this->mount($client)->setRouteLocale('de')->set('country', 'cz')->render()->crawler();

        self::assertSame('Tschechien', trim($crawler->filter('#filter-country-on .filter-pill-words')->text()));
        self::assertMatchesRegularExpression('/^Tschechien \(\d+\)$/', trim($crawler->filter('#times-country option[selected]')->text()));
    }

    /**
     * Back asks for the page at the address a filter wrote. An address can be sent or typed too: a member who gets one has the
     * filters with favorites of their own, everybody else none, and nonsense is no filter
     */
    public function testTheFiltersAreInTheAddressAndAMemberAloneHasThemFromIt(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->seedSoloSolvers(PuzzleFixture::PUZZLE_500_01, 5);
        $url = '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01;
        $page = fn (string $query): Crawler => $client->request('GET', $url . $query)->filter('[data-live-name-value="PuzzleTimes"]');
        $all = $page('');
        $everybody = self::rows($all);

        // The browser says its address and gets the new one
        $client->setServerParameter('HTTP_X_LIVE_URL', $url);
        $filtered = $this->browserLiveRequest($client, $all, 'toggleFilter', updated: ['country' => 'cz'], args: ['filter' => 'first']);
        $address = (string) $client->getResponse()->headers->get('X-Live-Url');
        self::assertStringContainsString('country=cz', $address);
        self::assertStringContainsString('first_try=1', $address);

        $back = $page('?' . parse_url($address, PHP_URL_QUERY));
        self::assertSame(self::rows($filtered), self::rows($back));
        self::assertLessThan(count($everybody), count(self::rows($back)));
        self::assertSame(['First tries', 'Czechia'], $back->filter('.filter-pill[aria-pressed="true"], .filter-pill--chosen')->each(static fn (Crawler $pill): string => trim($pill->text())));

        self::assertCount(1, self::rows($page('?favorites=1')), 'No favorites yet: the member alone');
        self::assertSame($everybody, self::rows($page('?country=nowhere&first_try=0&unboxed=&mine=1')));
        self::assertSame($everybody, self::rows($page('?country[]=cz')));

        $sent = '?country=cz&first_try=1&unboxed=1&favorites=1&mine=1';
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);
        self::assertCount(count($everybody), self::rows($page($sent)), 'Without a membership');
        $client->getCookieJar()->clear();
        $guest = $page($sent);
        self::assertCount(count($everybody), self::rows($guest));
        self::assertCount(0, $guest->filter('.filter-pill[aria-pressed="true"], .filter-pill--chosen, .times-bar--filtered'));
    }

    private function mount(KernelBrowser $client): TestLiveComponent
    {
        $component = $this->createLiveComponent('PuzzleTimes', [
            'puzzleId' => PuzzleFixture::PUZZLE_500_01,
            'piecesCount' => 500,
            'category' => 'solo',
        ], $client);
        $component->setRouteLocale('en');

        return $component;
    }

    private static function times(TestLiveComponent $component): PuzzleTimes
    {
        $times = $component->component();
        self::assertInstanceOf(PuzzleTimes::class, $times);

        return $times;
    }

    /**
     * @return list<string>
     */
    private static function keysOn(TestLiveComponent $component): array
    {
        $on = array_filter(self::times($component)->getFilterPills(), static fn (FilterPill $pill): bool => $pill->isOn);

        return array_values(array_map(static fn (FilterPill $pill): string => $pill->key, $on));
    }

    /**
     * @return list<string>
     */
    private static function rows(Crawler $crawler): array
    {
        return $crawler->filter('tr[id^="leaderboard-row-"]')->each(static fn (Crawler $row): string => (string) $row->attr('id'));
    }
}
