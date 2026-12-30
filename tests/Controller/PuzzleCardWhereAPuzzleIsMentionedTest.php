<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\EventDetailFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\MarketplaceEventFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\EventCollectionSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Events, leagues and messages, where a puzzle is only mentioned: a tap opens its card (docs/features/puzzle-card.md "One tap, one
 * meaning"). Each row says the shape the viewer's card has, the page has what stands in it meanwhile, and a picture that is
 * still a secret leads nowhere.
 */
final class PuzzleCardWhereAPuzzleIsMentionedTest extends WebTestCase
{
    private const string MEMBER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string FREE = PlayerFixture::PLAYER_REGULAR;

    /**
     * @return iterable<string, array{0: string, 1: list<string>}>
     */
    public static function pages(): iterable
    {
        yield 'an event with rounds' => ['/en/events/' . EventDetailFixture::COMPETITION_HILLTOP_WEEKEND_SLUG, ['.ev-round-puzzles a.puzzle-row-name']];
        yield 'a round\'s results' => ['/en/events/results-cup/results/group-a', ['.round-puzzle-picture', '.round-puzzle a.puzzle-row-name']];
        yield 'the World Championship' => ['/en/world-jigsaw-puzzle-championship', ['[data-wjpc-edition-puzzles] a.puzzle-row-name']];
        yield 'a league' => ['/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, ['a.lg-puzzle-image', 'a.lg-puzzle-name']];
    }

    /**
     * @param list<string> $links
     */
    #[DataProvider('pages')]
    public function testAPuzzleOpensItsCard(string $address, array $links): void
    {
        $browser = self::createClient();
        // Announced before the round starts
        $this->database()->executeStatement('UPDATE competition_round_puzzle SET hide_until_round_starts = false WHERE id = :id', ['id' => EventDetailFixture::ROUND_PUZZLE_HILLTOP_SAT]);
        $guest = $browser->request('GET', $address);
        self::assertResponseIsSuccessful();
        $this->assertCards($guest, $links);
        self::assertCount(0, $guest->filter('[data-card-box]'), 'A guest has no box');

        foreach ([self::MEMBER, self::FREE] as $viewer) {
            TestingLogin::asPlayer($browser, $viewer);
            $page = $browser->request('GET', $address);
            $this->assertCards($page, $links);
            $this->assertShapes($browser, $page);
        }

        $this->database()->executeStatement('UPDATE puzzle SET hide_image_until = ' . TestClock::SQL_NOW . " + INTERVAL '3 days'");
        $page = $browser->request('GET', $address);
        self::assertResponseIsSuccessful();

        // A secret picture: where nothing leads to the puzzle, no card does. The World Championship names it as before
        foreach ($page->filter('[data-opens-puzzle-card]') as $row) {
            self::assertInstanceOf(\DOMElement::class, $row);
            self::assertStringContainsString('world-jigsaw', $address);
            self::assertStringContainsString('/puzzle/', $row->getAttribute('href'));
        }
    }

    public function testThePuzzlesPeopleBringToAnEvent(): void
    {
        $browser = self::createClient();
        $collection = EventCollectionSeeding::ofEvent($this->database(), MarketplaceEventFixture::COMPETITION_SWAP_FAIR);

        foreach ([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_1000_01] as $puzzle) {
            EventCollectionSeeding::entry($this->database(), $collection, self::MEMBER, $puzzle);
        }

        TestingLogin::asPlayer($browser, self::FREE);

        foreach (['/en/events/' . MarketplaceEventFixture::COMPETITION_SWAP_FAIR_SLUG, '/en/event-puzzles/' . $collection] as $address) {
            $page = $browser->request('GET', $address);
            $this->assertCards($page, ['.ec-card a.puzzle-row-name']);
            $this->assertShapes($browser, $page);
        }
    }

    public function testThePuzzleAndThePersonOfAConversation(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::MEMBER);
        $page = $browser->request('GET', '/en/messages/' . ConversationFixture::CONVERSATION_MARKETPLACE);
        $this->assertCards($page, ['.conversation-context a.puzzle-row-name']);
        $this->assertShapes($browser, $page);
        self::assertSame('/en/puzzler-card/' . PlayerFixture::PLAYER_WITH_FAVORITES, $page->filter('.conversation-name a')->attr('data-player-card'));

        $this->database()->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_FAVORITES]);
        $private = $browser->request('GET', '/en/messages/' . ConversationFixture::CONVERSATION_MARKETPLACE)->filter('.conversation-name a');
        self::assertCount(1, $private);
        self::assertNull($private->attr('data-player-card'), 'Their card would say that they are not available');

        // The site's own line goes to both people as it is: nobody's box in it
        $line = $browser->request('GET', '/en/messages/' . ConversationFixture::CONVERSATION_MARKETPLACE_COMPLETED)->filter('.chat-site-card a.stretched-link');
        self::assertStringEndsWith(PuzzleFixture::PUZZLE_500_01, (string) $line->attr('data-opens-puzzle-card'));
        self::assertNull($line->attr('data-card-box'));

        // Requests and what was ignored, also when the list comes again by itself
        foreach (['requests' => 'pending', 'ignored' => 'ignored'] as $tab => $status) {
            $this->database()->executeStatement('UPDATE conversation SET status = :status WHERE id = :id', ['status' => $status, 'id' => ConversationFixture::CONVERSATION_MARKETPLACE]);
            $page = $browser->request('GET', '/en/messages?tab=' . $tab);
            $this->assertCards($page, ['.conversation-cards a.puzzle-row-name']);
            $this->assertShapes($browser, $page);
        }
    }

    /**
     * @param list<string> $links
     */
    private function assertCards(Crawler $page, array $links): void
    {
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('template#puzzle-card-waiting'));

        foreach ($links as $link) {
            self::assertGreaterThan(0, $page->filter($link)->count(), $link);
            self::assertGreaterThan(0, $page->filter($link . '[data-opens-puzzle-card]')->count(), $link);
        }
    }

    private function assertShapes(KernelBrowser $browser, Crawler $page): void
    {
        $says = [];

        foreach ($page->filter('[data-opens-puzzle-card]:not(.stretched-link)') as $row) {
            self::assertInstanceOf(\DOMElement::class, $row);
            $says[$row->getAttribute('data-opens-puzzle-card')] = $row->getAttribute('data-card-box');
        }

        $has = [];

        foreach ($says as $card => $said) {
            $shape = PuzzleCardControllerTest::shape($browser->request('GET', $card, server: ['HTTP_TURBO_FRAME' => 'puzzle-card']));
            // Nobody has solved it: these lists do not know that (PuzzleCardShape::expected())
            $has[$card] = $shape === 'none' ? $said : $shape;
        }

        self::assertNotSame([], $says);
        self::assertSame($has, $says);
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
