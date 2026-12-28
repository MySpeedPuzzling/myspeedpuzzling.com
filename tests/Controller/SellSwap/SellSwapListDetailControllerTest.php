<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\SellSwap;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class SellSwapListDetailControllerTest extends WebTestCase
{
    public function testAnonymousUserCanAccessPage(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/sell-swap-list/' . PlayerFixture::PLAYER_WITH_STRIPE);

        $this->assertResponseIsSuccessful();
    }

    public function testLoggedInUserCanAccessPage(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $page = $browser->request('GET', '/en/sell-swap-list/' . PlayerFixture::PLAYER_WITH_STRIPE);

        $this->assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('.page-head a[href*="sold-swapped-history"]'));
    }

    public function testTheOwnersHistoryIsAButtonOnAComputerAndALineBehindTheMoreButtonBelowThat(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $page = $browser->request('GET', '/en/sell-swap-list/' . PlayerFixture::PLAYER_WITH_STRIPE);

        $history = '/en/sold-swapped-history/' . PlayerFixture::PLAYER_WITH_STRIPE;
        self::assertSame($history, $page->filter('.page-head-fold--computer a.btn')->attr('href'));
        self::assertSame($history, $page->filter('.page-head .dropdown-menu > li.d-lg-none a')->attr('href'));
    }

    /**
     * Turbo asks for a stream. The puzzle's own sell/swap page has no list to change: it stayed and still said it was listed
     */
    public function testRemovingOnThePageOfThePuzzleGoesOnToThePuzzle(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $page = $browser->request('GET', '/en/sell-swap/' . PuzzleFixture::PUZZLE_500_01 . '/add');
        $browser->submit($page->filter('main .btn-delete')->form(), serverParameters: [
            'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml',
        ]);

        self::assertResponseRedirects('/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);
        $browser->followRedirect();
        self::assertSelectorExists('[data-flash="success"]');
    }
}
