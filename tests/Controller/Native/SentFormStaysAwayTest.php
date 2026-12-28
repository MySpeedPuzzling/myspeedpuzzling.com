<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\HiddenResults\HiddenResultScenario;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * In the apps a page that comes after a sent form takes its place (`data-turbo-action="replace"`), so Back leads to where
 * the player came from and never to a form that was sent. The website keeps its markup.
 */
final class SentFormStaysAwayTest extends WebTestCase
{
    use HiddenResultScenario;

    public function testTheseFormsAreReplacedByWhatComesAfterThem(): void
    {
        $browser = self::createClient();
        $hidden = $this->saveHidden(playerId: PlayerFixture::PLAYER_WITH_STRIPE);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $forms = [
            '/en/feature-requests/new' => 1,
            '/en/add-organization' => 1,
            '/en/hidden-results/' . $hidden . '/edit' => 1,
            '/en/hidden-results/' . $hidden . '/change-time' => 1,
            // The link to a Google sheet and the file
            '/en/import/new' => 2,
        ];

        foreach ($forms as $url => $count) {
            $app = $browser->request('GET', $url, server: ['HTTP_USER_AGENT' => NativeChromeTest::android('button', 'top-bar')]);
            self::assertResponseIsSuccessful($url);
            self::assertCount($count, $app->filter('main form[method="post"][data-turbo-action="replace"]'), $url);

            $web = $browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertCount($count, $web->filter('main form[method="post"]'), $url . ' has no other form, so none was forgotten');
            self::assertCount(0, $web->filter('main form[data-turbo-action]'), $url);
        }
    }
}
