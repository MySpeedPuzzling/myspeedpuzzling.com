<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

final class FeatureRequestListTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    public function testFiltersThatLeaveNothingAreClearedTogether(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $component = $this->createLiveComponent('FeatureRequestList', ['status' => 'declined', 'my' => true, 'sort' => 'newest'], $browser);
        $component->setRouteLocale('en');
        $empty = $component->render()->crawler()->filter('.nothing-here');

        self::assertSame('No request fits both filters', $empty->filter('.nothing-here-title')->text());
        self::assertSame('Clear all', $empty->filter('button[data-live-action-param="clearFilters"]')->text());

        $component->call('clearFilters');
        $crawler = $component->render()->crawler();

        self::assertCount(0, $crawler->filter('.nothing-here'));
        self::assertGreaterThan(0, $crawler->filter('.card')->count());
        self::assertSame('Newest', $crawler->filter('#feature-requests-sort .filter-sort-words')->text(), 'The order is no filter');
        self::assertSame($crawler->filter('.card')->count() . ' requests', $crawler->filter('#feature-requests-count')->text());
    }

    public function testMyRequestsAndTheOrderAreOneTapEach(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $component = $this->createLiveComponent('FeatureRequestList', ['sort' => 'nonsense'], $browser);
        $component->setRouteLocale('en');
        $crawler = $component->render()->crawler();
        self::assertSame('false', $crawler->filter('#filter-my')->attr('aria-pressed'));
        self::assertSame('Most Votes', $crawler->filter('#feature-requests-sort .filter-sort-words')->text());

        $component->call('toggleFilter', ['filter' => 'my']);
        $component->call('sortBy', ['sort' => 'oldest']);
        $crawler = $component->render()->crawler();
        self::assertSame('true', $crawler->filter('#filter-my')->attr('aria-pressed'));
        self::assertSame('Oldest', $crawler->filter('#feature-requests-sort .filter-sort-words')->text());

        $component->call('toggleFilter', ['filter' => 'my']);
        $component->call('sortBy', ['sort' => 'nonsense']);
        $crawler = $component->render()->crawler();
        self::assertSame('false', $crawler->filter('#filter-my')->attr('aria-pressed'));
        self::assertSame('Oldest', $crawler->filter('#feature-requests-sort .filter-sort-words')->text());
    }

    public function testMyRequestsIsNoFilterForAGuest(): void
    {
        $component = $this->createLiveComponent('FeatureRequestList', ['status' => 'declined', 'my' => true], self::createClient());
        $component->setRouteLocale('en');

        $crawler = $component->render()->crawler();
        self::assertSame('No request fits this filter', $crawler->filter('.nothing-here-title')->text());
        self::assertCount(0, $crawler->filter('#filter-my'));
    }
}
