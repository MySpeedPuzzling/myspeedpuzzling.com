<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\BottomSheetEdgeTest;
use SpeedPuzzling\Web\Tests\Controller\Native\NativeChromeTest;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Which page has `.bottom-edge`, the strip behind the iPhone app's glass menu and Safari's bar (_window.scss). What it looks
 * like: {@see BottomSheetEdgeTest}
 */
final class BottomEdgeTest extends WebTestCase
{
    public function testWhoHasTheStripBehindTheBarAtTheBottom(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $android = NativeChromeTest::android('button', 'auth-state', 'top-bar');
        $iphone = NativeChromeTest::ios('button', 'auth-state', 'top-bar');
        $online = '/en/online-rounds/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '/control';
        $desk = '/en/manage-round-results/' . OfficialResultsFixture::ROUND_GROUP_B;
        $participants = '/en/participants-sheet/' . CompetitionFixture::COMPETITION_WJPC_2024;

        foreach (
            [
                // [address, user agent, strips of the page, strips in the site's question]
                'a page in a browser' => ['/en/faq', null, 1, 1],
                'the iPhone app, which asks with the system\'s box' => ['/en/faq', $iphone, 1, 0],
                'the Android app' => ['/en/faq', $android, 0, 0],
                // These keep every pixel in a browser until March 2027 (docs/TODO.md)
                'an online event' => [$online, null, 0, 0],
                'the Results desk' => [$desk, null, 0, 0],
                'the participants sheet' => [$participants, null, 0, 0],
                'the Results desk in the iPhone app, as before' => [$desk, $iphone, 1, 0],
            ] as $case => [$address, $userAgent, $page, $question]
        ) {
            $crawler = $browser->request('GET', $address, server: $userAgent === null ? [] : ['HTTP_USER_AGENT' => $userAgent]);
            self::assertResponseIsSuccessful($case);
            self::assertCount($page, $crawler->filter('body > .bottom-edge'), $case);
            self::assertCount($question, $crawler->filter('dialog#question > .bottom-edge'), $case);
            self::assertCount($userAgent === null ? 1 : 0, $crawler->filter('dialog#question'), $case);
        }
    }
}
