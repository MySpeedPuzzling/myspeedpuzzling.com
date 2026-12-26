<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Marketplace;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\MarketplaceEventFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * What a marketplace card says in each of its states (templates/marketplace/_listing_card.html.twig), one page per
 * viewer: a guest, a buyer, a seller - and the card the reserve / remove reservation streams put in its place.
 * The event labels are in MarketplaceAtEventsTest, the wishlist filter in MarketplaceListingWishlistFilterTest.
 */
final class MarketplaceListingCardTest extends WebTestCase
{
    private const string LONG_COMMENT = 'All pieces are there, the box has a small tear in one corner and it comes from a home without pets.';

    public function testAnOfferTakenOffTheListLeavesTheMarketplaceAtOnce(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $form = $this->card($browser->request('GET', '/en/marketplace'), SellSwapListItemFixture::SELLSWAP_01)->filter('form[action$="/remove"]')->form();

        $browser->request('POST', $form->getUri(), $form->getPhpValues(), server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('<turbo-stream action="remove" target="marketplace-listing-' . SellSwapListItemFixture::SELLSWAP_01 . '">', (string) $browser->getResponse()->getContent());
        self::assertCount(0, $browser->request('GET', '/en/marketplace')->filter('#marketplace-listing-' . SellSwapListItemFixture::SELLSWAP_01));
    }

    public function testAGuestSeesWhatIsOfferedAndByWhom(): void
    {
        $browser = self::createClient();
        $this->givenEveryState($browser);

        $crawler = $browser->request('GET', '/en/marketplace');
        self::assertResponseIsSuccessful();

        // For sale, with the seller's currency
        $sale = $this->card($crawler, SellSwapListItemFixture::SELLSWAP_01);
        self::assertSame('£25', $this->text($sale, 'listing-price'));
        // A price says "for sale" by itself
        $this->assertNone($sale, 'listing-type');
        self::assertSame('Like New', $this->text($sale, 'listing-condition'));
        self::assertSame('Perfect condition, only solved once', $this->text($sale, 'listing-comment'));
        // Two facts, the dot between them is drawn (.facts-line--auto)
        self::assertSame(["500\u{a0}pieces", 'Ravensburger'], $sale->filter('.offer-meta.facts-line--auto > *')->each(static fn (Crawler $fact): string => $fact->text()));

        // Swap only: no price at all
        $swap = $this->card($crawler, SellSwapListItemFixture::SELLSWAP_02);
        $this->assertNone($swap, 'listing-price');
        self::assertSame('Swap', $this->text($swap, 'listing-type'));
        $this->assertNone($swap, 'listing-comment');

        // Sell or swap, reserved for nobody named
        $both = $this->card($crawler, SellSwapListItemFixture::SELLSWAP_03);
        self::assertSame('£45', $this->text($both, 'listing-price'));
        self::assertSame('Swap too', $this->text($both, 'listing-type'));
        self::assertSame('Reserved', $this->text($both, 'listing-reserved'));

        // Sell or swap without a price
        $noPrice = $this->card($crawler, SellSwapListItemFixture::SELLSWAP_06);
        self::assertSame('Price not defined', $this->text($noPrice, 'listing-price'));
        self::assertSame('Swap too', $this->text($noPrice, 'listing-type'));
        self::assertSame('Missing Pieces', $this->text($noPrice, 'listing-condition'));
        $this->assertNone($noPrice, 'listing-reserved');

        // Free
        $free = $this->card($crawler, SellSwapListItemFixture::SELLSWAP_07);
        $this->assertNone($free, 'listing-price');
        self::assertSame('Free', $this->text($free, 'listing-type'));

        // A currency the seller typed is text, never markup; a price with decimals, no comma between the thousands
        $custom = $this->card($crawler, SellSwapListItemFixture::SELLSWAP_08);
        self::assertSame("1250.50\u{00A0}<b>beans</b>", $this->text($custom, 'listing-price'));
        self::assertCount(0, $custom->filter('[data-testid="listing-price"] b'));

        // A long comment is cut, the whole of it is one tap away
        $longComment = $this->card($crawler, SellSwapListItemFixture::SELLSWAP_13)->filter('[data-testid="listing-comment"]');
        self::assertSame(mb_substr(self::LONG_COMMENT, 0, 77) . '... Show more', $longComment->filter('.js-comment-short')->text());
        self::assertSame(self::LONG_COMMENT . ' Show less', $longComment->filter('.js-comment-full[hidden]')->text());

        // A short one is whole; the browser adds "Show more" where it does not fit on one line
        $shortComment = $sale->filter('[data-testid="listing-comment"]');
        self::assertSame('offer-comment', $shortComment->attr('data-controller'));
        self::assertSame('Show more', $shortComment->attr('data-offer-comment-more-value'));
        self::assertSame('Show less', $shortComment->attr('data-offer-comment-less-value'));

        // "Reserved" makes the price two lines high: only then it floats, and so comes before the name
        self::assertSame(['offer-price', 'offer-name'], $both->filter('.offer-top--reserved')->children()->extract(['class']));
        self::assertSame(['offer-name', 'offer-price'], $sale->filter('.offer-top:not(.offer-top--reserved)')->children()->extract(['class']));

        // Who sells it: the name leads to their list, the rating to their ratings; without one they are new
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE_NAME, $this->text($sale, 'listing-seller'));
        // The name is one line, the whole of it in the title
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE_NAME, $sale->filter('[data-testid="listing-seller"]')->attr('title'));
        self::assertStringStartsWith(
            '/en/sell-swap-list/' . PlayerFixture::PLAYER_WITH_STRIPE . '?return=',
            (string) $sale->filter('[data-testid="listing-seller"]')->attr('href'),
        );
        $rating = $sale->filter('[data-testid="listing-rating"]');
        self::assertSame('4.9 (12)', $rating->text());
        self::assertSame('modal-frame', $rating->attr('data-turbo-frame'));
        $this->assertNone($custom, 'listing-rating');
        self::assertSame('New seller', $this->text($custom, 'listing-new-seller'));

        // Nothing here is for a guest to press
        foreach (['listing-message', 'listing-own-menu', 'listing-select', 'report-listing', 'listing-wished', 'listing-reserved-for'] as $signedInOnly) {
            self::assertCount(0, $crawler->filter('[data-testid="' . $signedInOnly . '"]'), $signedInOnly);
        }
    }

    public function testABuyerCanWriteTickAndReport(): void
    {
        $browser = self::createClient();
        $this->givenEveryState($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/marketplace');
        self::assertResponseIsSuccessful();

        $sale = $this->card($crawler, SellSwapListItemFixture::SELLSWAP_08);
        $message = $sale->filter('[data-testid="listing-message"]');
        // A link: while listings are being ticked, a tap on it ticks the card too (listing_selection_controller.js)
        self::assertSame('a', $message->nodeName());
        self::assertSame('/en/messages/new/offer/' . SellSwapListItemFixture::SELLSWAP_08, $message->attr('href'));
        self::assertSame('modal-frame', $message->attr('data-turbo-frame'));
        self::assertSame('Message', $message->text());
        self::assertSame('Contact seller', $message->attr('title'));
        self::assertCount(1, $sale->filter('[data-testid="listing-select"]'));
        self::assertCount(1, $sale->filter('[data-testid="report-listing"]'));
        // Never inside the link to the puzzle: a link in a link breaks the outer one
        self::assertCount(0, $sale->filter('a a, a button, a label'));

        // On the buyer's wishlist, and one that is not
        self::assertStringContainsString('On your wishlist', $this->text($sale, 'listing-wished'));
        $this->assertNone($this->card($crawler, SellSwapListItemFixture::SELLSWAP_02), 'listing-wished');

        // Reserved for somebody else: said, can be written to, cannot be ticked
        $reserved = $this->card($crawler, SellSwapListItemFixture::SELLSWAP_04);
        self::assertSame('Reserved', $this->text($reserved, 'listing-reserved'));
        $this->assertNone($reserved, 'listing-reserved-for');
        $this->assertNone($reserved, 'listing-select');
        self::assertCount(1, $reserved->filter('[data-testid="listing-message"]'));
        self::assertStringNotContainsString('Admin User', $reserved->text());
        self::assertCount(1, $reserved->filter('.grayscale'));
        $this->assertNone($reserved, 'listing-reserved-for-you');

        // Reserved for this buyer: can be ticked
        $mine = $this->card($crawler, SellSwapListItemFixture::SELLSWAP_12);
        self::assertStringStartsWith('Reserved for you · Puzzle Swap Fair · ', $this->text($mine, 'listing-reserved-for-you'));
        $this->assertNone($mine, 'listing-reserved');
        self::assertCount(1, $mine->filter('[data-testid="listing-select"]'));

        self::assertCount(0, $crawler->filter('[data-testid="listing-own-menu"]'));
    }

    public function testASellerManagesTheirOwnCards(): void
    {
        $browser = self::createClient();
        $this->givenEveryState($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/marketplace');
        self::assertResponseIsSuccessful();

        $own = $this->card($crawler, SellSwapListItemFixture::SELLSWAP_08);
        $menu = $own->filter('[data-testid="listing-own-menu"] .dropdown-menu');
        self::assertSame(
            ['Edit', 'Mark as Reserved', 'Mark as Sold/Swapped', 'Remove from Sell/Swap List'],
            $menu->filter('.dropdown-item')->each(static fn (Crawler $item): string => $item->text()),
        );
        self::assertCount(1, $menu->filter('a[href="/en/sell-swap/' . SellSwapListItemFixture::SELLSWAP_08 . '/reserve?context=marketplace"][data-turbo-frame="modal-frame"]'));

        // Nothing to do with one's own offer but manage it
        foreach (['listing-message', 'listing-select', 'report-listing', 'listing-ask-to-bring'] as $forBuyers) {
            $this->assertNone($own, $forBuyers);
        }

        // Reserved for somebody named: their name writes to them, the menu takes the reservation back
        $reserved = $this->card($crawler, SellSwapListItemFixture::SELLSWAP_12);
        self::assertStringStartsWith('Reserved', $this->text($reserved, 'listing-reserved'));
        $reservedFor = $reserved->filter('[data-testid="listing-reserved-for"]');
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $reservedFor->text());
        self::assertSame('/en/messages/new/offer/' . SellSwapListItemFixture::SELLSWAP_12, $reservedFor->attr('href'));
        self::assertCount(1, $reserved->filter('[data-testid="listing-own-menu"] form[action="/en/sell-swap/' . SellSwapListItemFixture::SELLSWAP_12 . '/unreserve"]'));

        // Somebody else's, reserved for this seller, is a buyer's card
        $elses = $this->card($crawler, SellSwapListItemFixture::SELLSWAP_04);
        $this->assertNone($elses, 'listing-own-menu');
        self::assertCount(1, $elses->filter('[data-testid="listing-select"]'));
        self::assertCount(1, $elses->filter('[data-testid="listing-message"]'));
        // No event to pick it up at: about them all the same, nothing grey
        self::assertSame('Reserved for you', $this->text($elses, 'listing-reserved-for-you'));
        $this->assertNone($elses, 'listing-reserved');
        self::assertCount(0, $elses->filter('.grayscale'));
    }

    public function testReservingAndTakingItBackPutTheCardInPlace(): void
    {
        $browser = self::createClient();
        $this->givenEveryState($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $path = '/en/sell-swap/' . SellSwapListItemFixture::SELLSWAP_01;
        $form = $browser->request('GET', $path . '/reserve?context=marketplace', server: ['HTTP_TURBO_FRAME' => 'modal-frame'])
            ->selectButton('Confirm Reservation')
            ->form(['mark_as_reserved_form[reservedForInput]' => '#player1']);

        $browser->submit($form, serverParameters: ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);
        self::assertResponseIsSuccessful();

        // The streams hand over the listing alone: the card stands without difficulty, estimate, event or return address
        $card = $this->streamedCard($browser, SellSwapListItemFixture::SELLSWAP_01);
        self::assertStringStartsWith('Reserved', $this->text($card, 'listing-reserved'));
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $this->text($card, 'listing-reserved-for'));
        $this->assertTheSaleOfItsOwner($card);
        self::assertCount(1, $card->filter('[data-testid="listing-own-menu"] form[action="' . $path . '/unreserve"]'));

        $browser->request('POST', $path . '/unreserve', ['context' => 'marketplace'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);
        self::assertResponseIsSuccessful();

        $card = $this->streamedCard($browser, SellSwapListItemFixture::SELLSWAP_01);
        $this->assertNone($card, 'listing-reserved');
        $this->assertNone($card, 'listing-reserved-for');
        $this->assertTheSaleOfItsOwner($card);
        self::assertCount(1, $card->filter('[data-testid="listing-own-menu"] a[href="' . $path . '/reserve?context=marketplace"]'));
    }

    private function assertTheSaleOfItsOwner(Crawler $card): void
    {
        self::assertSame('£25', $this->text($card, 'listing-price'));
        self::assertSame('Like New', $this->text($card, 'listing-condition'));
        self::assertSame('Perfect condition, only solved once', $this->text($card, 'listing-comment'));
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE_NAME, $this->text($card, 'listing-seller'));
        self::assertSame('4.9 (12)', $this->text($card, 'listing-rating'));
        $this->assertNone($card, 'listing-message');
        $this->assertNone($card, 'listing-select');
        $this->assertNone($card, 'difficulty-corner');
    }

    /**
     * The states no fixture has, on top of the listings of SellSwapListItemFixture: free, no price, a price with
     * decimals in a currency the seller typed, a long comment, a rated seller, reserved for the buyer who picks it up
     * at an event
     */
    private function givenEveryState(KernelBrowser $browser): void
    {
        $database = $browser->getContainer()->get(Connection::class);

        $listings = [
            SellSwapListItemFixture::SELLSWAP_06 => ['price' => null],
            SellSwapListItemFixture::SELLSWAP_07 => ['price' => null, 'listing_type' => 'free'],
            SellSwapListItemFixture::SELLSWAP_08 => ['price' => 1250.5],
            SellSwapListItemFixture::SELLSWAP_12 => ['reserved_for_player_id' => PlayerFixture::PLAYER_REGULAR],
            SellSwapListItemFixture::SELLSWAP_13 => ['comment' => self::LONG_COMMENT],
        ];

        foreach ($listings as $id => $values) {
            self::assertSame(1, $database->update('sell_swap_list_item', $values, ['id' => $id]));
        }

        $database->insert('sell_swap_list_item_event', [
            'sell_swap_list_item_id' => SellSwapListItemFixture::SELLSWAP_12,
            'competition_id' => MarketplaceEventFixture::COMPETITION_SWAP_FAIR,
            'added_at' => '2024-01-01 00:00:00',
        ]);
        $database->update('player', ['rating_count' => 12, 'average_rating' => '4.90'], ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);
        $database->update('player', [
            'sell_swap_list_settings' => json_encode(['currency' => 'custom', 'custom_currency' => '<b>beans</b>'], JSON_THROW_ON_ERROR),
        ], ['id' => PlayerFixture::PLAYER_ADMIN]);
    }

    private function card(Crawler $crawler, string $listingId): Crawler
    {
        $card = $crawler->filter('#marketplace-listing-' . $listingId);
        self::assertCount(1, $card, $listingId);

        return $card;
    }

    /**
     * The card inside the stream's <template>, with the id the next stream looks for
     */
    private function streamedCard(KernelBrowser $browser, string $listingId): Crawler
    {
        $content = (string) $browser->getResponse()->getContent();
        self::assertSame(1, preg_match('~<turbo-stream action="replace" target="marketplace-listing-' . $listingId . '">\s*<template>(.*?)</template>~s', $content, $matches));

        return $this->card(new Crawler('<body>' . ($matches[1] ?? '') . '</body>', 'http://localhost/'), $listingId);
    }

    private function text(Crawler $card, string $testId): string
    {
        $element = $card->filter('[data-testid="' . $testId . '"]');
        self::assertCount(1, $element, $testId);

        return $element->text();
    }

    private function assertNone(Crawler $card, string $testId): void
    {
        self::assertCount(0, $card->filter('[data-testid="' . $testId . '"]'), $testId);
    }
}
