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
}
