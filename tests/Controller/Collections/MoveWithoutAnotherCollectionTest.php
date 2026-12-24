<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Collections;

use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** The page "Move puzzle" (the window without scripts) of somebody whose only collection is the one the puzzle is in. */
final class MoveWithoutAnotherCollectionTest extends WebTestCase
{
    private const string URL = '/en/collections/' . PuzzleFixture::PUZZLE_1000_01 . '/move?sourceCollectionId=' . Collection::SYSTEM_ID;

    public function testAMemberTypesTheNameOfANewOne(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $page = $browser->request('GET', self::URL);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('main form [name="collection_puzzle_action_form[collection]"]'));
        self::assertStringNotContainsString('no_move_target', $page->filter('main')->text());
    }

    public function testWithoutAMembershipThePageSaysThereIsNoOther(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $page = $browser->request('GET', self::URL);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('No available collections', $page->filter('main .notice.is-info')->text());
        self::assertCount(0, $page->filter('main form [name="collection_puzzle_action_form[collection]"]'));
    }
}
