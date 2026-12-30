<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ListingRequest;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\EventCollectionSeeding;
use SpeedPuzzling\Web\Tests\ListingRequestSeeding;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A puzzle a round hides after somebody asked a seller for it (docs/features/marketplace/12-listing-requests.md "Kept secret after
 * it was asked for"): the deal goes on - answered, reserved, sold, withdrawn. As on the marketplace, the seller reads their own
 * listing and the buyer what they offer in exchange; the other side reads "Secret puzzle".
 */
final class ListingRequestRevealTest extends WebTestCase
{
    use ListingRequestSeeding;

    private KernelBrowser $browser;
    private string $buyer;
    private string $seller;
    private string $requestId;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->buyer = $this->seedPlayer('Jana', userId: 'test|reveal-buyer');
        $this->seller = $this->seedPlayer('Anna', userId: 'test|reveal-seller');
        $lighthouse = $this->seedPuzzle(1000, 'Lighthouse at Dusk', ManufacturerFixture::MANUFACTURER_RAVENSBURGER, image: 'lighthouse-box.jpg');
        $offered = $this->seedPuzzle(500, 'Meadow to Swap', ManufacturerFixture::MANUFACTURER_TREFL, image: 'meadow-box.jpg');
        $listings = [$this->seedListing($this->seller, $lighthouse), $this->seedListing($this->seller, $this->seedPuzzle(500, 'Old Harbour'))];

        foreach ($listings as $listing) {
            $this->seedListingType($listing, 'both');
        }

        $this->askFor($this->buyer, [$this->seller => $listings], offersBySeller: [$this->seller => [$this->seedListing($this->buyer, $offered)]]);
        $this->requestId = $this->requestIdOf($this->buyer, $this->seller);

        foreach ([$this->buyer, $this->seller] as $player) {
            self::assertSame(['Lighthouse at Dusk', 'Old Harbour', 'Meadow to Swap'], $this->names($this->pageOf($player)));
        }

        foreach ([$lighthouse, $offered] as $puzzle) {
            EventCollectionSeeding::keepSecret($this->borrowDatabase(), $puzzle);
            $this->borrowDatabase()->executeStatement(
                "INSERT INTO competition_round_puzzle (id, round_id, puzzle_id, hide_until_round_starts, reveal_mode, hides_everywhere) VALUES (:id, :round, :puzzle, true, 'manual', true)",
                ['id' => Uuid::uuid7()->toString(), 'round' => CompetitionRoundFixture::ROUND_WJPC_FINAL, 'puzzle' => $puzzle],
            );
        }
    }

    public function testTheSellerFinishesTheDealAndTheBuyerIsNotToldThePuzzle(): void
    {
        $page = $this->pageOf($this->seller);
        self::assertSame(['Lighthouse at Dusk', 'Old Harbour', 'Secret puzzle'], $this->names($page));
        $offer = $page->filter('ul.puzzle-rows-compact .puzzle-row');
        self::assertCount(1, $offer);
        self::assertSame('Secret puzzle Like New', $offer->text(), 'Neither pieces nor brand');
        self::assertCount(0, $offer->filter('img, a'));

        $answers = [];

        foreach ($page->filter('input[type="radio"][value="yes"]')->each(static fn (Crawler $yes): string => (string) $yes->attr('name')) as $name) {
            $answers[(string) preg_replace('/^answers\[(.+)]$/', '$1', $name)] = 'yes';
        }

        self::assertCount(2, $answers);
        $this->post('/en/sell-swap-requests/' . $this->requestId, ['answers' => $answers]);
        self::assertSame(['yes', 'yes'], $this->statuses());

        // The first message of the chat is written now, for the buyer
        $message = $this->borrowDatabase()->fetchOne('SELECT content FROM chat_message WHERE sender_id = :seller', ['seller' => $this->seller]);
        self::assertIsString($message);
        self::assertStringContainsString('Secret puzzle, Old Harbour', $message);
        self::assertStringNotContainsString('Lighthouse', $message);

        // Reserved by the yes, sold from the same page
        $sold = $this->pageOf($this->seller)->filter('[data-testid="listing-request-item"]')->eq(0)->filter('form[action*="mark-sold-to-player"]')->attr('action');
        self::assertIsString($sold);
        $this->post($sold, []);
        self::assertSame(['sold', 'yes'], $this->statuses());
    }

    public function testTheBuyerReadsTheirRequestAndWithdrawsIt(): void
    {
        $page = $this->pageOf($this->buyer);
        self::assertSame(['Old Harbour', 'Secret puzzle', 'Meadow to Swap'], $this->names($page));
        $secret = $page->filter('[data-testid="listing-request-item"]')->eq(1);
        self::assertCount(0, $secret->filter('img, a'));
        self::assertStringNotContainsString('1000', $secret->text());
        self::assertStringNotContainsString('Ravensburger', $secret->text());

        $this->post('/en/sell-swap-requests/' . $this->requestId . '/withdraw', ['itemId' => $secret->filter('input[name="itemId"]')->attr('value')]);
        self::assertSame(['waiting', 'withdrawn'], $this->statuses());
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function post(string $url, array $fields): void
    {
        $this->browser->request('POST', $url, ['_token' => 'csrf-token', ...$fields], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects();
    }

    private function pageOf(string $playerId): Crawler
    {
        $this->browser->getCookieJar()->clear();
        TestingLogin::asPlayer($this->browser, $playerId);
        $page = $this->browser->request('GET', '/en/sell-swap-requests/' . $this->requestId);
        self::assertResponseIsSuccessful();

        return $page;
    }

    /**
     * @return list<string>
     */
    private function names(Crawler $page): array
    {
        return $page->filter('.puzzle-row-name')->each(static fn (Crawler $name): string => $name->text());
    }

    /**
     * @return list<mixed>
     */
    private function statuses(): array
    {
        return $this->borrowDatabase()->fetchFirstColumn('SELECT status FROM listing_request_item WHERE request_id = :id ORDER BY status', ['id' => $this->requestId]);
    }
}
