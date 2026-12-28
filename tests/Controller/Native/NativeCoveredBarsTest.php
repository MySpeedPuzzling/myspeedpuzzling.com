<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use PHPUnit\Framework\Attributes\TestWith;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The bars that change with an open window (docs/features/mobile-apps/native-chrome.md "The bars and an open window") need two
 * things: an app with the name `bars`, and the switch of its phone (COVERED_BARS_IOS, COVERED_BARS_ANDROID). With only one of them
 * the page is today's, byte for byte. With both the first answer says it, so the page never paints its strips under the bars.
 */
final class NativeCoveredBarsTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    #[TestWith(['iOS'])]
    #[TestWith(['Android'])]
    public function testItNeedsTheNameAndTheSwitchOfThisPhone(string $phone): void
    {
        $switch = 'COVERED_BARS_' . strtoupper($phone);
        // An iPhone has no `overlay` today, Android's Back lives on it
        $today = $this->page($phone, $phone === 'iOS' ? '' : 'overlay');
        self::assertFalse($this->isCovered($today));
        self::assertSame($phone === 'Android', str_contains($today, 'data-controller="native-overlay"'));

        // Nobody has it until it is switched on
        self::assertSame($today, $this->page($phone, 'overlay bars'));

        $this->overrideFeatureFlagEnvValue($phone === 'iOS' ? 'COVERED_BARS_ANDROID' : 'COVERED_BARS_IOS', 'everybody');
        self::assertSame($today, $this->page($phone, 'overlay bars'), 'the switch of the other phone');

        $this->overrideFeatureFlagEnvValue($switch, 'yes');
        self::assertSame($today, $this->page($phone, 'overlay bars'), 'a word nobody knows');

        $this->overrideFeatureFlagEnvValue($switch, 'everybody');
        self::assertSame($today, $this->page($phone, 'overlay'), 'an app without the name');
        self::assertSame($today, $this->page($phone, 'overlay top-bars'), 'a name that only ends like it');
        self::assertTrue($this->isCovered($this->page($phone, 'overlay bars')));
    }

    public function testAdminsAloneAndNeverInAPageThatIsShared(): void
    {
        $this->overrideFeatureFlagEnvValue('COVERED_BARS_IOS', 'admins');

        self::assertFalse($this->isCovered($this->page('iOS', 'overlay bars')), 'a guest');
        self::assertFalse($this->isCovered($this->page('iOS', 'overlay bars', PlayerFixture::PLAYER_REGULAR)));

        $browser = $this->browser(PlayerFixture::PLAYER_ADMIN);
        self::assertTrue($this->isCovered($this->read($browser, 'iOS', 'overlay bars')));
        self::assertTrue($browser->getResponse()->headers->hasCacheControlDirective('private'));

        // A guest's page in an app goes into no shared cache either (AnonymousCacheHeadersSubscriber), whatever the switch says
        $this->overrideFeatureFlagEnvValue('COVERED_BARS_IOS', 'everybody');
        $browser = $this->browser();
        self::assertTrue($this->isCovered($this->read($browser, 'iOS', 'overlay bars')));
        self::assertFalse($browser->getResponse()->headers->hasCacheControlDirective('public'));
        self::assertFalse($browser->getResponse()->headers->hasCacheControlDirective('s-maxage'));
    }

    private function page(string $phone, string $components, null|string $playerId = null): string
    {
        return $this->read($this->browser($playerId), $phone, $components);
    }

    private function browser(null|string $playerId = null): KernelBrowser
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();

        if ($playerId !== null) {
            TestingLogin::asPlayer($browser, $playerId);
        }

        return $browser;
    }

    private function read(KernelBrowser $browser, string $phone, string $components): string
    {
        $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => "MySpeedPuzzling {$phone}/1.4.0; Hotwire Native {$phone}; Turbo Native {$phone}; bridge-components: [button {$components}]"]);
        self::assertResponseIsSuccessful();

        // Only the second it was drawn in is another one
        return (string) preg_replace('/(name="msp-rendered-at" content=")\d+/', '$1', (string) $browser->getResponse()->getContent());
    }

    /** Both places or none: the mark on <html> for the styles, the value for the messages */
    private function isCovered(string $page): bool
    {
        $marked = preg_match('/<html[^>]* class="[^"]*\bnative-cover\b/', $page) === 1;
        self::assertSame($marked, str_contains($page, '<div hidden data-controller="native-overlay" data-native-overlay-cover-value="true"></div>'));

        return $marked;
    }
}
