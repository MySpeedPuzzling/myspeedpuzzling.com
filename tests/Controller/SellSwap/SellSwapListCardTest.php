<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\SellSwap;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A card on the seller's own list (templates/sell-swap/_item_card.html.twig) for each viewer, and the card the reserve /
 * remove reservation streams put in its place. The marketplace's card: MarketplaceListingCardTest.
 */
final class SellSwapListCardTest extends WebTestCase
{
    private const string LIST = '/en/sell-swap-list/' . PlayerFixture::PLAYER_WITH_STRIPE;
    private const string OFFER = '/en/sell-swap/' . SellSwapListItemFixture::SELLSWAP_01;

    public function testAGuestSeesTheOffersAndNoActions(): void
    {
        $browser = self::createClient();
        $crawler = $browser->request('GET', self::LIST);
        self::assertResponseIsSuccessful();

        $sale = $this->card($crawler, PuzzleFixture::PUZZLE_500_01);
        $this->assertTheSale($sale);
        $this->assertNone($sale, 'listing-message');
        $this->assertNone($sale, 'listing-own-menu');
        $this->assertNone($sale, 'listing-reserved');

        // The page is the seller's: no card repeats who sells
        self::assertCount(0, $crawler->filter('[data-testid="listing-seller"]'));
        // Reserved, but for whom is the seller's business
        self::assertGreaterThan(0, $crawler->filter('[data-testid="listing-reserved"]')->count());
        self::assertCount(0, $crawler->filter('[data-testid="listing-reserved-for"]'));
    }

    public function testAPriceNeedsNoCurrency(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $settings = 'UPDATE player SET sell_swap_list_settings = :settings WHERE id = :id';

        // A seller who never opened the list's settings, and one who chose their own currency and typed none
        foreach ([null, '{"currency": "custom", "customCurrency": null}'] as $value) {
            $connection->executeStatement($settings, ['settings' => $value, 'id' => PlayerFixture::PLAYER_WITH_STRIPE]);

            $sale = $this->card($browser->request('GET', self::LIST), PuzzleFixture::PUZZLE_500_01);
            self::assertResponseIsSuccessful();
            self::assertSame('25', $this->text($sale, 'listing-price'));
        }
    }

    public function testAVisitorCanWriteAndReport(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $sale = $this->card($browser->request('GET', self::LIST), PuzzleFixture::PUZZLE_500_01);

        $this->assertTheSale($sale);
        self::assertSame('Message', $this->text($sale, 'listing-message'));
        self::assertCount(1, $sale->filter('[data-testid="report-listing"]'));
        $this->assertNone($sale, 'listing-own-menu');
    }

    public function testReservedForTheVisitorIsAboutThem(): void
    {
        $browser = self::createClient();

        foreach ([PlayerFixture::PLAYER_ADMIN => true, PlayerFixture::PLAYER_REGULAR => false] as $visitor => $isForThem) {
            TestingLogin::asPlayer($browser, $visitor);
            // Reserved for the admin
            $card = $this->card($browser->request('GET', self::LIST), PuzzleFixture::PUZZLE_500_03);

            $said = $card->filter('[data-testid^="listing-reserved"]');
            self::assertSame([$isForThem ? 'Reserved for you' : 'Reserved'], $said->each(static fn (Crawler $element): string => $element->text()));
            self::assertCount($isForThem ? 1 : 0, $said->filter('.label-pill--you'));
            self::assertCount($isForThem ? 0 : 1, $card->filter('.grayscale'));
        }
    }

    public function testReservingAndTakingItBackPutTheCardInPlace(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $form = $browser->request('GET', self::OFFER . '/reserve?context=list', server: ['HTTP_TURBO_FRAME' => 'modal-frame'])
            ->selectButton('Confirm Reservation')
            ->form(['mark_as_reserved_form[reservedForInput]' => '#player1']);
        $browser->submit($form, serverParameters: ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);
        self::assertResponseIsSuccessful();

        $card = $this->streamedCard($browser);
        $this->assertTheSale($card);
        self::assertSame('Reserved', $this->text($card, 'listing-reserved'));
        self::assertSame(['offer-price', 'offer-name'], $card->filter('.offer-top--reserved')->children()->extract(['class']));
        self::assertSame(PlayerFixture::PLAYER_REGULAR_NAME, $this->text($card, 'listing-reserved-for'));
        self::assertCount(1, $card->filter('[data-testid="listing-own-menu"] form[action="' . self::OFFER . '/unreserve"]'));

        $browser->request('POST', self::OFFER . '/unreserve', ['context' => 'list'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);
        self::assertResponseIsSuccessful();

        $card = $this->streamedCard($browser);
        $this->assertTheSale($card);
        $this->assertNone($card, 'listing-reserved');
        $this->assertNone($card, 'listing-reserved-for');
        self::assertCount(1, $card->filter('[data-testid="listing-own-menu"] a[href="' . self::OFFER . '/reserve?context=list"]'));
    }

    /**
     * Somebody without an account: written down for the seller, who alone reads it - "Reserved" is all anybody else is told
     */
    public function testANameTheSellerWroteIsForTheirEyesOnly(): void
    {
        $name = 'Zdenka <b>from</b> the library';
        $puzzle = '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01;
        $window = ['HTTP_TURBO_FRAME' => 'modal-frame'];
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $form = $browser->request('GET', self::OFFER . '/reserve?context=list', server: $window)->selectButton('Confirm Reservation')->form();
        $browser->submit($form, ['mark_as_reserved_form[reservedForInput]' => str_repeat('a', 256)], $window);
        self::assertResponseStatusCodeSame(422);

        $browser->submit($form, ['mark_as_reserved_form[reservedForInput]' => $name], $window + ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);
        self::assertResponseIsSuccessful();

        // From the marketplace: the card that comes back in its place has it at once
        $form = $browser->request('GET', self::OFFER . '/reserve?context=marketplace', server: $window)->selectButton('Confirm Reservation')->form();
        $browser->submit($form, ['mark_as_reserved_form[reservedForInput]' => $name], $window + ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);
        self::assertMatchesRegularExpression('/target="marketplace-listing-.*listing-reserved-for.*Zdenka/s', (string) $browser->getResponse()->getContent());

        $ofTheList = $this->card($browser->request('GET', self::LIST), PuzzleFixture::PUZZLE_500_01);
        $ofTheMarketplace = $browser->request('GET', '/en/marketplace')->filter('[data-testid="listing-reserved-for"]')->reduce(static fn (Crawler $said): bool => trim($said->text()) === $name);
        self::assertCount(1, $ofTheMarketplace);

        foreach ([$ofTheList->filter('[data-testid="listing-reserved-for"]'), $ofTheMarketplace] as $said) {
            self::assertSame($name, trim($said->text()));
            // Nobody to write to
            self::assertSame('div', $said->nodeName());
        }

        self::assertStringContainsString($name, $ofTheList->filter('form[action="' . self::OFFER . '/unreserve"]')->text());
        self::assertStringContainsString($name, $browser->request('GET', $puzzle)->filter('form[action="' . self::OFFER . '/unreserve"]')->first()->text());
        self::assertSame($name, $browser->request('GET', self::OFFER . '/mark-sold', server: $window)->filter('[name="mark_as_sold_swapped_form[buyerInput]"]')->attr('value'));

        foreach ([null, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN] as $visitor) {
            $visitor === null ? $browser->restart() : TestingLogin::asPlayer($browser, $visitor);

            foreach ([self::LIST, '/en/marketplace', $puzzle] as $page) {
                $browser->request('GET', $page);
                self::assertResponseIsSuccessful();
                self::assertStringNotContainsString('Zdenka', (string) $browser->getResponse()->getContent(), $page);
            }
        }
    }

    private function assertTheSale(Crawler $card): void
    {
        self::assertSame('£25', $this->text($card, 'listing-price'));
        self::assertSame('Like New', $this->text($card, 'listing-condition'));
        self::assertSame('Perfect condition, only solved once', $this->text($card, 'listing-comment'));
        self::assertCount(1, $card->filter('[data-testid="listing-on-marketplace"]'));
        $this->assertNone($card, 'listing-type');
    }

    private function card(Crawler $crawler, string $puzzleId): Crawler
    {
        $card = $crawler->filter('#library-sell-swap-' . $puzzleId);
        self::assertCount(1, $card);

        return $card;
    }

    private function streamedCard(KernelBrowser $browser): Crawler
    {
        $content = (string) $browser->getResponse()->getContent();
        self::assertSame(1, preg_match('~<turbo-stream action="replace" target="library-sell-swap-' . PuzzleFixture::PUZZLE_500_01 . '">\s*<template>(.*?)</template>~s', $content, $matches));

        return $this->card(new Crawler('<body>' . $matches[1] . '</body>', 'http://localhost/'), PuzzleFixture::PUZZLE_500_01);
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
