<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\VoteForFeatureRequest;
use SpeedPuzzling\Web\Tests\DataFixtures\FeatureRequestFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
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

    /**
     * Votes are counted without a new page, so the list itself asks how many are left whenever it is drawn again
     */
    public function testAFilterAfterTheLastVoteBringsNoButtonBack(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM feature_request_vote WHERE voter_id = :player', ['player' => PlayerFixture::PLAYER_WITH_STRIPE]);

        $component = $this->createLiveComponent('FeatureRequestList', ['votesUsed' => 0], $browser);
        $component->setRouteLocale('en');
        self::assertGreaterThan(0, $component->render()->crawler()->filter('form.vote-action')->count());

        for ($i = 0; $i < 3; $i++) {
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new VoteForFeatureRequest(PlayerFixture::PLAYER_WITH_STRIPE, FeatureRequestFixture::FEATURE_REQUEST_NEW));
        }

        $component->call('sortBy', ['sort' => 'newest']);
        self::assertCount(0, $component->render()->crawler()->filter('form.vote-action'));
    }
}
