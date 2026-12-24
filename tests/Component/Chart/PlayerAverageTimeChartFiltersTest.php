<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component\Chart;

use SpeedPuzzling\Web\Component\Chart\PlayerAverageTimeChart;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * The filters of a profile's average-time card (docs/design-system/filters.md): pills with their sheet, nothing at all while
 * the player has no times to filter.
 */
final class PlayerAverageTimeChartFiltersTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    public function testAMemberFiltersTheChartAndClearsIt(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        // Two brands with 500 and with 1000 pieces
        $component = $this->mount($client, PlayerFixture::PLAYER_PRIVATE);

        $crawler = $component->render()->crawler();
        self::assertSame(['average-time-filter-pieces', 'average-time-filter-brand', 'average-time-filter-first', 'average-time-filter-period'], self::pills($crawler));
        self::assertCount(0, $crawler->filter('.filter-pill--chosen, [data-testid="average-time-empty"]'));
        self::assertSame('500', $crawler->filter('input[name="average-time-pieces"][checked]')->attr('value'));
        self::assertCount(1, $crawler->filter('canvas'));

        $crawler = $component
            ->set('pieces', 1000)
            ->set('brand', ManufacturerFixture::MANUFACTURER_TREFL)
            ->set('interval', 'week')
            ->call('toggleFilter', ['filter' => 'first'])
            ->render()
            ->crawler();
        self::assertSame(['average-time-filter-pieces-on', 'average-time-filter-brand-on', 'average-time-filter-first', 'average-time-filter-period-on'], self::pills($crawler));
        self::assertStringContainsString('1000 pieces average time per week', $crawler->filter('h2')->first()->text());

        // One × takes its own choice only
        $crawler = $component->call('removeFilter', ['filter' => 'brand'])->render()->crawler();
        self::assertCount(1, $crawler->filter('#average-time-filter-brand, #average-time-filter-brand-on'));
        self::assertCount(0, $crawler->filter('#average-time-filter-brand-on'));
        self::assertCount(1, $crawler->filter('#average-time-filter-pieces-on'));

        $crawler = $component->call('clearFilters')->render()->crawler();
        self::assertCount(0, $crawler->filter('.filter-pill--chosen, .filter-pill[aria-pressed="true"]'));
        $chart = $component->component();
        self::assertInstanceOf(PlayerAverageTimeChart::class, $chart);
        self::assertSame(500, $chart->pieces);
    }

    public function testNothingToFilterMeansNoFilters(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        // Not one solved puzzle
        $crawler = $this->mount($client, '018d0000-0000-0000-0000-0000000fffff')->render()->crawler();

        self::assertCount(0, $crawler->filter('.filter-place, .filter-pill, select, canvas'));
        self::assertSame('Not enough times for this chart yet.', trim($crawler->filter('[data-testid="average-time-empty"]')->text()));
    }

    public function testFiltersThatLeaveNothingCanBeCleared(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        // 300 pieces are Ravensburger's only
        $crawler = $this->mount($client, PlayerFixture::PLAYER_REGULAR)
            ->set('pieces', 300)
            ->set('brand', ManufacturerFixture::MANUFACTURER_TREFL)
            ->render()
            ->crawler();

        self::assertCount(1, $crawler->filter('#average-time-filter-pieces-on'));
        self::assertSame('clearFilters', $crawler->filter('[data-testid="average-time-empty"] button')->attr('data-live-action-param'));
    }

    public function testNobodyElseGetsTheFilters(): void
    {
        $client = self::createClient();
        $crawler = $this->mount($client, PlayerFixture::PLAYER_REGULAR)->render()->crawler();

        self::assertCount(0, $crawler->filter('.filter-place, .filter-pill, select, canvas'));
        self::assertCount(1, $crawler->filter('[data-testid="average-time-locked"]'));
    }

    private function mount(KernelBrowser $client, string $playerId): TestLiveComponent
    {
        $component = $this->createLiveComponent(PlayerAverageTimeChart::class, ['playerId' => $playerId], $client);
        $component->setRouteLocale('en');

        return $component;
    }

    /**
     * @return list<string>
     */
    private static function pills(Crawler $crawler): array
    {
        return $crawler->filter('.filter-bar > .filter-pill:not(#average-time-filter-all)')->each(static fn (Crawler $pill): string => (string) $pill->attr('id'));
    }
}
