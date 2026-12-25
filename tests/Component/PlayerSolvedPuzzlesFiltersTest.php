<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use Doctrine\DBAL\Connection;
use ReflectionClass;
use SpeedPuzzling\Web\Component\PlayerSolvedPuzzles;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\LeaderboardSeeding;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\FilterPill;
use SpeedPuzzling\Web\Value\PlacingFilter;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * The filters above a profile's results (docs/design-system/filters.md): the pills, what an address may switch on and for whom
 */
final class PlayerSolvedPuzzlesFiltersTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use LeaderboardSeeding;

    private const string PROFILE = '/en/player-profile/';

    public function testAnAddressBringsTheFiltersBack(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_WITH_STRIPE);
        $page = $browser->request('GET', self::PROFILE . PlayerFixture::PLAYER_WITH_STRIPE . '?brand=Ravensburger&first_try=1&from=2020-01-01&to=2020-02-03&speed=12.5&than=slower&unit=min&sort=oldest');

        self::assertSame(
            ['Ravensburger', '1 Jan – 3 Feb 2020', 'Slower than 12.5 min', 'First tries'],
            $page->filter('.filter-place:has(#solved-puzzles-filters) .filter-pill-remove, .filter-place:has(#solved-puzzles-filters) .filter-pill[aria-pressed="true"]')
                ->each(static fn (Crawler $pill): string => $pill->attr('aria-pressed') === null ? trim((string) $pill->ancestors()->first()->filter('.filter-pill-words')->text()) : $pill->text()),
        );
        self::assertSame('4', $page->filter('.filter-place:has(#solved-puzzles-filters) .filter-pill-count')->text());
        self::assertSame('Oldest', $page->filter('.filter-place:has(#solved-puzzles-filters) .filter-sort-words')->text());

        // The average-time card above the results has filters of its own
        $ids = $page->filter('.filter-place [id]')->each(static fn (Crawler $element): string => (string) $element->attr('id'));
        self::assertContains('average-time-filter-all', $ids);
        self::assertContains('filter-all', $ids);
        self::assertSame([], array_keys(array_filter(array_count_values($ids), static fn (int $times): bool => $times > 1)));
    }

    /**
     * Somebody who only puzzles in a pair does not open on an empty Solo - unless the address or a filter names a kind
     */
    public function testTheResultsOpenOnTheFirstKindThatHasSome(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $this->seedPairs(PuzzleFixture::PUZZLE_500_01, 1);
        $player = $database->fetchOne("SELECT id FROM player WHERE code = 'leaderpair1a'");
        self::assertIsString($player);
        $opensOn = static fn (string $query = ''): array => $browser->request('GET', self::PROFILE . $player . $query)
            ->filter('.puzzle-category-types .active')->extract(['data-live-category-param']);

        self::assertSame(['duo'], $opensOn());
        self::assertCount(1, $browser->getCrawler()->filter('#solved-puzzles-rows .result-row'));
        self::assertSame(['duo'], $opensOn('?category=nonsense'));
        self::assertSame(['solo'], $opensOn('?category=solo'));
        self::assertSame(['group'], $opensOn('?category=group'));
        self::assertSame(['solo'], $opensOn('?placing=' . PlacingFilter::cases()[0]->value), 'Placings exist for solo results only');

        $database->executeStatement("UPDATE puzzle_solving_time SET puzzlers_count = 3, puzzling_type = 'team' WHERE player_id = :id", ['id' => $player]);
        self::assertSame(['group'], $opensOn());

        $this->seedSoloTime(PuzzleFixture::PUZZLE_500_02, $player, 4000);
        self::assertSame(['solo'], $opensOn());

        $database->executeStatement('DELETE FROM puzzle_solving_time WHERE player_id = :id', ['id' => $player]);
        self::assertSame([], $opensOn(), 'Nothing at all: no switch');
        self::assertSame('solo', $this->component($this->createLiveComponent(PlayerSolvedPuzzles::class, ['playerId' => $player], $browser))->category);
    }

    /**
     * Whose collection it is and what they noted about a result is private: an address is sent on and logged
     */
    public function testTheOwnersCollectionAndFieldsAreNeverInTheAddress(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_WITH_STRIPE);
        $page = $browser->request('GET', self::PROFILE . PlayerFixture::PLAYER_WITH_STRIPE . '?collection=' . CollectionFixture::COLLECTION_STRIPE_TREFL . '&own[x]=none');

        self::assertCount(1, $page->filter('#filter-collection'), 'Offered, not chosen');
        self::assertCount(1, $page->filter('#filter-own'));

        $mapped = [];

        foreach (new ReflectionClass(PlayerSolvedPuzzles::class)->getProperties() as $property) {
            foreach ($property->getAttributes(LiveProp::class) as $attribute) {
                if (($attribute->getArguments()['url'] ?? false) !== false) {
                    $mapped[] = $property->getName();
                }
            }
        }

        self::assertContains('manufacturer', $mapped);
        self::assertSame([], array_intersect(['collection', 'own', 'ownFieldsOpen'], $mapped));
    }

    public function testAnAddressGivesNobodyTheMembersFilters(): void
    {
        $address = self::PROFILE . PlayerFixture::PLAYER_WITH_STRIPE;
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR);
        $all = $this->rowIds($browser->request('GET', $address));
        $page = $browser->request('GET', $address . '?first_try=1&unboxed=1&relax=1&from=2020-01-01&to=2020-02-03&speed=500&difficulty[]=6');

        self::assertNotSame([], $all);
        self::assertSame($all, $this->rowIds($page));
        self::assertCount(0, $page->filter('.filter-place:has(#solved-puzzles-filters) .filter-pill-count'));

        foreach (['first', 'unboxed', 'relax', 'period', 'difficulty', 'speed'] as $filter) {
            self::assertCount(1, $page->filter('#solved-puzzles-filters [data-testid="filter-locked-' . $filter . '"]'), $filter);
            self::assertCount(0, $page->filter('#solved-puzzles-filters [data-filter-part="' . $filter . '"]'), $filter);
        }
    }

    public function testWhatThePlayerDoesNotHaveIsNoFilter(): void
    {
        $component = $this->results(self::createClient(), PlayerFixture::PLAYER_REGULAR);
        $component->set('manufacturer', '<b>No such brand</b>');
        $component->set('team', '018d0000-0000-0000-0000-0000000000ff');
        $component->set('dateFrom', '31.12.2025');
        $component->render();
        $results = $this->component($component);

        // Never null: the pickers have "" for "Any", and with null the browser shows their first name and sends it
        self::assertSame(['', ''], [$results->manufacturer, $results->artist]);
        self::assertSame([null, null], [$results->team, $results->dateFrom]);
        self::assertSame(0, $results->getActiveFiltersCount());
    }

    public function testEachPillIsTakenAwayByItsCross(): void
    {
        $component = $this->results($this->signedIn(PlayerFixture::PLAYER_WITH_STRIPE), PlayerFixture::PLAYER_WITH_STRIPE);

        foreach (
            [
                'manufacturer' => 'Ravensburger', 'collection' => PlayerSolvedPuzzles::COLLECTION_MAIN, 'piecesCountRange' => '500', 'placing' => 'top10',
                'dateFrom' => '2020-01-01', 'speedValue' => 1.0, 'difficulty' => ['2', '3'],
            ] as $property => $value
        ) {
            $component->set($property, $value);
        }

        $component->call('toggleFilter', ['filter' => 'first']);
        $component->render();
        self::assertSame(['pieces', 'brand', 'collection', 'placing', 'period', 'difficulty', 'difficulty', 'speed', 'first'], $this->on($component));

        $component->call('removeFilter', ['filter' => 'difficulty', 'value' => '2']);
        $component->render();
        self::assertSame(['3'], $this->component($component)->difficulty);

        foreach (['pieces', 'brand', 'collection', 'placing', 'period', 'speed'] as $filter) {
            $component->call('removeFilter', ['filter' => $filter]);
        }

        $component->call('toggleFilter', ['filter' => 'first']);
        $component->render();
        self::assertSame(['difficulty'], $this->on($component));

        $component->call('resetFilters');
        $component->render();
        self::assertSame([], $this->on($component));
    }

    /**
     * PLAYER_ADMIN has no result unboxed: not offered, but an address can switch it on, and then it can be switched off
     */
    public function testAChosenFilterIsThereEvenWhereItWouldNotBeOffered(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_WITH_STRIPE);
        $address = self::PROFILE . PlayerFixture::PLAYER_ADMIN;

        self::assertCount(0, $browser->request('GET', $address)->filter('#filter-unboxed'));
        $page = $browser->request('GET', $address . '?unboxed=1');
        self::assertCount(1, $page->filter('#filter-unboxed[aria-pressed="true"]'));
        self::assertCount(1, $page->filter('.result-rows-empty button[data-live-action-param="resetFilters"]'));
    }

    public function testAPairsTabHasNoPlacingAndTheSoloTabNoPairs(): void
    {
        $component = $this->results(self::createClient(), PlayerFixture::PLAYER_REGULAR);
        $component->set('category', 'group');
        $page = $component->render()->crawler();

        self::assertSame([0, 1], [$page->filter('#filter-placing')->count(), $page->filter('#filter-team')->count()]);

        $component->set('category', 'solo');
        $page = $component->render()->crawler();
        self::assertSame([1, 0], [$page->filter('#filter-placing')->count(), $page->filter('#filter-team')->count()]);
        self::assertSame($page->filter('.puzzle-category-types .active')->text(), 'Solo ' . (int) $page->filter('#solved-puzzles-count')->text());
    }

    private function results(KernelBrowser $browser, string $playerId): TestLiveComponent
    {
        $component = $this->createLiveComponent('PlayerSolvedPuzzles', ['playerId' => $playerId], $browser);
        $component->setRouteLocale('en');

        return $component;
    }

    private function component(TestLiveComponent $component): PlayerSolvedPuzzles
    {
        $results = $component->component();
        self::assertInstanceOf(PlayerSolvedPuzzles::class, $results);

        return $results;
    }

    /**
     * @return list<string>
     */
    private function on(TestLiveComponent $component): array
    {
        return array_values(array_map(
            static fn (FilterPill $pill): string => $pill->key,
            array_filter($this->component($component)->getFilterPills(), static fn (FilterPill $pill): bool => $pill->isOn),
        ));
    }

    /**
     * @return list<string>
     */
    private function rowIds(Crawler $page): array
    {
        return $page->filter('#solved-puzzles-rows .result-row')->each(static fn (Crawler $row): string => (string) $row->attr('id'));
    }

    private function signedIn(string $playerId): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $playerId);

        return $browser;
    }
}
