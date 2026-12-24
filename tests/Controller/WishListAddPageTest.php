<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class WishListAddPageTest extends WebTestCase
{
    public function testAPuzzleOnTheWishListSaysSoAndOffersToTakeItOff(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $page = '/en/wishlist/' . PuzzleFixture::PUZZLE_500_02 . '/add';

        $browser->request('POST', $page);
        $browser->request('GET', $page);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('.card-body p', 'This puzzle is already in your wish list.');
        self::assertSelectorTextContains('.card-body .btn-delete', 'Remove from Wish List');
    }

    /**
     * Turbo asks for a stream, which changes badges on a page with the puzzle on it. This page has none: it stayed and went on
     * saying what was not true any more
     */
    public function testAfterAddingAndRemovingThePageGoesOnToThePuzzle(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $turbo = ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml'];

        foreach (['main .form-end-main:not(.btn-delete)', 'main .btn-delete'] as $button) {
            $page = $browser->request('GET', '/en/wishlist/' . PuzzleFixture::PUZZLE_500_02 . '/add');
            $browser->submit($page->filter($button)->form(), serverParameters: $turbo);
            self::assertResponseRedirects('/en/puzzle/' . PuzzleFixture::PUZZLE_500_02);
            $browser->followRedirect();
            self::assertSelectorExists('[data-flash="success"]');
        }
    }
}
