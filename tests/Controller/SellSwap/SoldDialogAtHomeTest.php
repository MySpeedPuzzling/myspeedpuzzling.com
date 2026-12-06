<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\SellSwap;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The sold dialog knows the copies (docs/features/collections/home-collection/README.md "Selling and swapping"): more
 * than one = "N-1 stay"; exactly one = "Also remove it from my collection" (on by default); a "Sell or swap" listing
 * asks what happened. Answering keeps the card on a collection page when the puzzle stays.
 *
 * Fixtures: PLAYER_WITH_STRIPE - SELLSWAP_01 (PUZZLE_500_01, sell; ITEM_01 in COLLECTION_PUBLIC), SELLSWAP_02
 * (PUZZLE_500_02, swap; ITEM_02, ITEM_18, ITEM_23), SELLSWAP_03 (PUZZLE_1000_01, sell or swap; ITEM_03).
 */
final class SoldDialogAtHomeTest extends WebTestCase
{
    private const string SELLER = PlayerFixture::PLAYER_WITH_STRIPE;

    public function testTheLastCopyOffersTheSwitchOnByDefault(): void
    {
        $crawler = $this->signedIn()->request('GET', $this->url(SellSwapListItemFixture::SELLSWAP_01), server: ['HTTP_TURBO_FRAME' => 'modal-frame']);

        $this->assertResponseIsSuccessful();
        $switch = $crawler->filter('[data-testid="sold-remove-switch"]');
        self::assertCount(1, $switch);
        self::assertNotNull($switch->attr('checked'));
        self::assertSame('switch', $switch->attr('role'));
        self::assertCount(1, $crawler->filter('input[type="hidden"][name="remove_from_collection"][value="0"]'), 'Unticked still says so');
        self::assertCount(0, $crawler->filter('[data-testid="sold-copies-line"]'));
        self::assertCount(0, $crawler->filter('[data-testid="sold-how"]'), 'A sell listing does not ask');
    }

    public function testMoreCopiesSayHowManyStay(): void
    {
        $browser = $this->signedIn();
        $this->setCopies(CollectionItemFixture::ITEM_02, 3);

        $crawler = $browser->request('GET', $this->url(SellSwapListItemFixture::SELLSWAP_02));

        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('You have 3 copies - 2 stay in your collection.', $crawler->filter('[data-testid="sold-copies-line"]')->text());
        self::assertCount(0, $crawler->filter('[data-testid="sold-remove-switch"]'));
    }

    public function testASellOrSwapListingAsksWhatHappened(): void
    {
        $crawler = $this->signedIn()->request('GET', $this->url(SellSwapListItemFixture::SELLSWAP_03));

        $this->assertResponseIsSuccessful();
        self::assertSame(['sold', 'swapped'], $crawler->filter('[data-testid="sold-how"] input[name="how"]')->extract(['value']));
        self::assertNotNull($crawler->filter('[data-testid="sold-how"] input[value="sold"]')->attr('checked'));
        self::assertNull($crawler->filter('[data-testid="sold-how"] input[value="swapped"]')->attr('checked'));
    }

    public function testSwitchedOffOnACollectionPageTheCardStays(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', $this->url(SellSwapListItemFixture::SELLSWAP_01) . '?context=collection-detail&collection_id=' . CollectionFixture::COLLECTION_PUBLIC);
        $values = $crawler->selectButton('Confirm')->form()->getPhpValues();
        $values['remove_from_collection'] = '0';

        $browser->request('POST', $this->url(SellSwapListItemFixture::SELLSWAP_01), $values, server: [
            'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html',
            'HTTP_TURBO_FRAME' => 'modal-frame',
            'HTTP_ORIGIN' => 'http://localhost',
        ]);

        $this->assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('action="replace" target="library-collection-' . PuzzleFixture::PUZZLE_500_01 . '"', $content);
        self::assertStringNotContainsString('action="remove" target="library-collection-', $content);
        self::assertStringContainsString('The puzzle stays in your collection.', $content);
        self::assertSame(1, $this->database()->fetchOne('SELECT COUNT(*) FROM collection_item WHERE id = :id', ['id' => CollectionItemFixture::ITEM_01]));
        self::assertSame(0, $this->database()->fetchOne('SELECT COUNT(*) FROM previously_owned_puzzle WHERE player_id = :seller', ['seller' => self::SELLER]));
    }

    public function testOneCopyLessOnACollectionPageShowsTheCardWithItsCopies(): void
    {
        $browser = $this->signedIn();
        $this->setCopies(CollectionItemFixture::ITEM_02, 3);
        $crawler = $browser->request('GET', $this->url(SellSwapListItemFixture::SELLSWAP_02) . '?context=collection-detail&collection_id=' . CollectionFixture::COLLECTION_PUBLIC);

        $browser->request('POST', $this->url(SellSwapListItemFixture::SELLSWAP_02), $crawler->selectButton('Confirm')->form()->getPhpValues(), server: [
            'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html',
            'HTTP_TURBO_FRAME' => 'modal-frame',
            'HTTP_ORIGIN' => 'http://localhost',
        ]);

        $this->assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('action="replace" target="library-collection-' . PuzzleFixture::PUZZLE_500_02 . '"', $content);
        self::assertStringContainsString('Marked as sold/swapped. 2 copies stay in your collection.', $content);
    }

    public function testKeptOnTheUnsolvedPageTheCardStays(): void
    {
        // SELLSWAP_07 = PUZZLE_1000_03: one copy at home, not solved by the seller - a card on their unsolved page
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', $this->url(SellSwapListItemFixture::SELLSWAP_07) . '?context=unsolved-detail');
        $values = $crawler->selectButton('Confirm')->form()->getPhpValues();
        $values['remove_from_collection'] = '0';

        $browser->request('POST', $this->url(SellSwapListItemFixture::SELLSWAP_07), $values, server: [
            'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html',
            'HTTP_TURBO_FRAME' => 'modal-frame',
            'HTTP_ORIGIN' => 'http://localhost',
        ]);

        $this->assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('action="replace" target="library-unsolved-' . PuzzleFixture::PUZZLE_1000_03 . '"', $content);
        self::assertStringNotContainsString('action="remove" target="library-unsolved-', $content);
        self::assertStringContainsString('The puzzle stays in your collection.', $content);
    }

    public function testTheDefaultTakesTheLastCopyIntoPreviouslyOwned(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', $this->url(SellSwapListItemFixture::SELLSWAP_01));

        $browser->submit($crawler->selectButton('Confirm')->form());

        $this->assertResponseRedirects('/en/sell-swap-list/' . self::SELLER);
        $browser->followRedirect();
        self::assertStringContainsString('taken out of your collections. Its comment, your fields and its photos are kept in Previously owned (My data).', (string) $browser->getResponse()->getContent());
        self::assertSame(0, $this->database()->fetchOne('SELECT COUNT(*) FROM collection_item WHERE id = :id', ['id' => CollectionItemFixture::ITEM_01]));
        self::assertSame(1, $this->database()->fetchOne('SELECT COUNT(*) FROM previously_owned_puzzle WHERE player_id = :seller', ['seller' => self::SELLER]));
    }

    public function testTheChosenWayIsKept(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', $this->url(SellSwapListItemFixture::SELLSWAP_03));
        $values = $crawler->selectButton('Confirm')->form()->getPhpValues();
        $values['how'] = 'swapped';

        $browser->request('POST', $this->url(SellSwapListItemFixture::SELLSWAP_03), $values, server: ['HTTP_ORIGIN' => 'http://localhost']);

        $this->assertResponseRedirects();
        self::assertSame('swapped', $this->database()->fetchOne('SELECT how FROM previously_owned_puzzle WHERE player_id = :seller', ['seller' => self::SELLER]));
    }

    private function signedIn(): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::SELLER);

        return $browser;
    }

    private function url(string $listingId): string
    {
        return '/en/sell-swap/' . $listingId . '/mark-sold';
    }

    private function setCopies(string $itemId, int $copies): void
    {
        $this->database()->executeStatement('UPDATE collection_item SET copies = :copies WHERE id = :id', ['copies' => $copies, 'id' => $itemId]);
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
