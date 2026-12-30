<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Collections;

use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Tests\Controller\Native\NativeChromeTest;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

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
        self::assertSame(['/en/membership', '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_01], $page->filter('main .form-end > a')->each(static fn (Crawler $link): string => (string) $link->attr('href')));
    }

    /** Back is at the top of an app, so its pages have no Cancel; where nothing is sold either, no empty row is left */
    public function testTheAppsHaveNoCancel(): void
    {
        $move = '/move?sourceCollectionId=' . Collection::SYSTEM_ID;
        $pages = [
            'a form to move it' => [PlayerFixture::PLAYER_ADMIN, PuzzleFixture::PUZZLE_1000_01 . $move, 1],
            'a form to add it' => [PlayerFixture::PLAYER_ADMIN, PuzzleFixture::PUZZLE_1000_01 . '/add', 1],
            'nowhere to move it' => [PlayerFixture::PLAYER_WITH_FAVORITES, PuzzleFixture::PUZZLE_1000_01 . $move, 0],
            'it is in the only one' => [PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_03 . '/add', 0],
        ];

        foreach ($pages as $case => [$player, $address, $ends]) {
            foreach ([NativeChromeTest::ios('button'), NativeChromeTest::android(), NativeChromeTest::WEB] as $device) {
                $browser = self::createClient(server: ['HTTP_USER_AGENT' => $device]);
                TestingLogin::asPlayer($browser, $player);
                $page = $browser->request('GET', '/en/collections/' . $address);
                $isWeb = $device === NativeChromeTest::WEB;

                self::assertResponseIsSuccessful();
                self::assertCount($isWeb ? 1 : 0, $page->filter('main .form-end > .form-end-cancel'), $case);
                self::assertCount($isWeb ? 1 : $ends, $page->filter('main .form-end'), $case);
                self::ensureKernelShutdown();
            }
        }
    }
}
