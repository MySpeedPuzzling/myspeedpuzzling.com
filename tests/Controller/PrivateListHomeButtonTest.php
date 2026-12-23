<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OwnIconFinder;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "This list is private": the button with the house opens Home, as on the 404 page (it once opened the MSP Rating
 * leaderboard).
 */
final class PrivateListHomeButtonTest extends WebTestCase
{
    public function testTheHomeButtonOpensHome(): void
    {
        $browser = self::createClient();

        foreach (['wish-list', 'solved-puzzles', 'unsolved-puzzles', 'puzzle-collection'] as $list) {
            $crawler = $browser->request('GET', '/en/' . $list . '/' . PlayerFixture::PLAYER_REGULAR);

            self::assertResponseIsSuccessful($list);
            // The lock tells the private page from the list itself
            self::assertCount(1, $crawler->filter('i.ci-lock.fs-1'), $list);
            $house = OwnIconFinder::find($crawler->filter('a.btn-primary'), 'home');
            self::assertCount(1, $house, $list);
            self::assertSame('/', $house->closest('a')?->attr('href'), $list);
        }
    }
}
