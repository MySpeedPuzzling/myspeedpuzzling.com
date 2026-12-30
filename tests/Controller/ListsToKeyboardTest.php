<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Services\ListsToKeyboard;
use SpeedPuzzling\Web\Tests\Controller\Native\NativeChromeTest;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Who gets the lists that go down to a phone's keyboard, on the website and in the apps (docs/features/feature_flags.md
 * "LISTS_TO_KEYBOARD"). What the scripts do with it: ListOverKeyboardScriptTest, NativeKeyboardKeepScriptTest.
 */
final class ListsToKeyboardTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    public function testTheSwitchSaysWhoHasIt(): void
    {
        foreach (['nobody' => [false, false], 'admins' => [false, true], 'everybody' => [true, true], 'yes' => [false, false]] as $setting => $expected) {
            foreach ([null, PlayerFixture::PLAYER_ADMIN] as $i => $player) {
                $this->overrideFeatureFlagEnvValue('LISTS_TO_KEYBOARD', $setting);
                self::ensureKernelShutdown();
                $browser = self::createClient();

                if ($player !== null) {
                    TestingLogin::asPlayer($browser, $player);
                }

                // The website and an app with the same page
                foreach ([[], ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state', 'top-bar')]] as $server) {
                    $page = $browser->request('GET', '/en/faq', server: $server);
                    self::assertResponseIsSuccessful();
                    self::assertCount($expected[$i] ? 1 : 0, $page->filter('body.lists-to-keyboard[data-list-close="Close"]'), $setting . ' ' . $player);
                    self::assertCount($expected[$i] ? 0 : 1, $page->filter('body:not(.lists-to-keyboard):not([data-list-close])'), $setting . ' ' . $player);
                }
            }
        }
    }

    public function testThePagesOfOnlineEventsStayAsTheyAre(): void
    {
        $this->overrideFeatureFlagEnvValue('LISTS_TO_KEYBOARD', 'everybody');
        self::bootKernel();
        $requests = self::getContainer()->get(RequestStack::class);
        $lists = self::getContainer()->get(ListsToKeyboard::class);

        foreach (['puzzle_add' => true, 'online_lounge' => false, 'compete_link' => false] as $route => $expected) {
            $requests->push(new Request(attributes: ['_route' => $route]));
            self::assertSame($expected, $lists->isOn(), $route);
            $requests->pop();
        }
    }
}
