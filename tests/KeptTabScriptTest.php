<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Back shows the tab that was open on the lent and borrowed list (kept_tab_controller.js), with the rows the server has now; a link opens the first one. The real Turbo, Stimulus and Bootstrap over the server's pages.
 *
 * `back` is the first picture after Back, `atRest` the page a moment later; nothing after `kept` when Back is a full page load.
 *
 * @phpstan-type State array{tab: list<string>, selected: list<string>, outOfTabOrder: list<string>, panels: list<string>, answer: int, copy: bool}
 * @phpstan-type Page array{opened: State, tapped: State, kept: int, back: State, atRest: State, firstAgain: State, linked: State}
 */
final class KeptTabScriptTest extends WebTestCase
{
    private const string IOS = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MySpeedPuzzling iOS/1.0.0; build/1159; Hotwire Native iOS; Turbo Native iOS; bridge-components: [auth-state button top-bar nav-badges share haptic system-browser]';

    private const string LENT = '/en/lend-borrow-list/' . PlayerFixture::PLAYER_WITH_STRIPE;

    public function testBackInTheAppsShowsTheTabThatWasOpen(): void
    {
        $this->assertBackAsksTheServer($this->walk(app: true, switch: false));
    }

    public function testBackOnTheWebShowsTheTabThatWasOpen(): void
    {
        $this->assertBackAsksTheServer($this->walk(app: false, switch: true));
    }

    /**
     * docs/features/feature_flags.md "Back on the web": nothing changes on production while the switch is off
     */
    public function testNothingIsKeptOnTheWebWithoutTheSwitch(): void
    {
        $page = $this->walk(app: false, switch: false);

        self::assertSame(0, $page['kept']);
        self::assertNotSame($page['opened']['tab'], $page['tapped']['tab']);
    }

    /**
     * @param Page $page
     */
    private function assertBackAsksTheServer(array $page): void
    {
        $this->assertTheTabComesBack($page, 'lent', 'borrowed');
        self::assertFalse($page['back']['copy']);
        self::assertGreaterThan($page['tapped']['answer'], $page['back']['answer'], 'never old rows');
    }

    /**
     * @param Page $page
     */
    private function assertTheTabComesBack(array $page, string $first, string $second): void
    {
        $panel = static fn (string $tab): string => "{$tab}-pane";
        $open = static fn (string $tab, string $other): array => ["{$tab}-tab", "{$tab}-tab", "{$other}-tab", $panel($tab)];
        /** @param State $state */
        $seen = static fn (array $state): array => [...$state['tab'], ...$state['selected'], ...$state['outOfTabOrder'], ...$state['panels']];

        self::assertSame(["{$first}-tab"], $page['opened']['tab']);
        self::assertSame($open($second, $first), $seen($page['tapped']));
        self::assertSame($open($second, $first), $seen($page['back']), 'from the first picture on');
        self::assertSame($open($second, $first), $seen($page['atRest']));
        self::assertSame($open($first, $second), $seen($page['firstAgain']));
        self::assertSame(["{$first}-tab"], $page['linked']['tab'], 'a link opens the first one');
        self::assertSame([$panel($first)], $page['linked']['panels']);
    }

    /**
     * @return Page
     */
    private function walk(bool $app, bool $switch): array
    {
        $browser = self::createClient(server: $app ? ['HTTP_USER_AGENT' => self::IOS] : []);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('GET', self::LENT);
        self::assertResponseIsSuccessful();

        $process = new Process([new ExecutableFinder()->find('node') ?? 'node', 'tests/kept-tab-harness.mjs'], dirname(__DIR__), input: json_encode([
            'app' => $app,
            'switch' => $switch,
            'pages' => [self::LENT => (string) $browser->getResponse()->getContent()],
            'walk' => [['path' => self::LENT, 'tab' => 'borrowed-tab']],
        ], JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var list<Page> $result */
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $result[0] ?? self::fail('The walk brought no page');
    }
}
