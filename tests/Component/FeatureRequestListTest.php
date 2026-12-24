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
        self::assertSame('newest', $crawler->filter('select[data-model="sort"] option[selected]')->attr('value'), 'The order is no filter');
    }

    public function testMyRequestsIsNoFilterForAGuest(): void
    {
        $component = $this->createLiveComponent('FeatureRequestList', ['status' => 'declined', 'my' => true], self::createClient());
        $component->setRouteLocale('en');

        self::assertSame('No request fits this filter', $component->render()->crawler()->filter('.nothing-here-title')->text());
    }
}
