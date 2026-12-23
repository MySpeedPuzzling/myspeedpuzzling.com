<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OneThingPageAssertions;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * "This list is private": a page that says one thing, its one button opens the owner's profile (it once opened the MSP
 * Rating leaderboard behind a house, then Home).
 */
final class PrivateListPageTest extends WebTestCase
{
    use OneThingPageAssertions;

    private const string IOS = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.3.1; Hotwire Native iOS; Turbo Native iOS; bridge-components: []';

    public function testTheOneButtonOpensTheProfile(): void
    {
        $browser = self::createClient();
        $pages = [
            '/en/wish-list/' . PlayerFixture::PLAYER_REGULAR => 'This wish list is private',
            '/en/solved-puzzles/' . PlayerFixture::PLAYER_REGULAR => 'This list of solved puzzles is private',
            '/en/unsolved-puzzles/' . PlayerFixture::PLAYER_REGULAR => 'This list of unsolved puzzles is private',
            '/en/puzzle-collection/' . PlayerFixture::PLAYER_REGULAR => 'This collection is private',
            '/en/collection/' . CollectionFixture::COLLECTION_PRIVATE => 'This collection is private',
        ];

        foreach ([[], ['HTTP_USER_AGENT' => self::IOS]] as $server) {
            foreach ($pages as $url => $title) {
                $page = $browser->request('GET', $url, server: $server);

                self::assertResponseIsSuccessful($url);
                self::assertSelectorExists('meta[name="robots"][content="noindex, follow"]');
                self::assertSaysOneThing($page, 'private-list', $title, '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);
            }
        }
    }

    /** Lent and borrowed keeps the player's header, the message below is the same */
    public function testLentAndBorrowedSaysItBelowThePlayersHeader(): void
    {
        $browser = self::createClient();
        $page = $browser->request('GET', '/en/lend-borrow-list/' . PlayerFixture::PLAYER_REGULAR);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('.player-header'));
        self::assertSame(['This list is private'], $page->filter('h1')->each(static fn (Crawler $heading): string => trim($heading->text())));
        self::assertCount(1, $page->filter('.one-thing .btn'));
        self::assertSame('/en/player-profile/' . PlayerFixture::PLAYER_REGULAR, $page->filter('.one-thing .btn')->attr('href'));
    }

    /** The name somebody gave a private collection can say what is in it: it stays with the owner */
    public function testAPrivateCollectionKeepsItsName(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/collection/' . CollectionFixture::COLLECTION_PRIVATE);

        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Completed Favorites', (string) $browser->getResponse()->getContent());
    }
}
