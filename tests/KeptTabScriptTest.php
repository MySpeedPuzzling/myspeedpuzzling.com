<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Back shows the tab that was open on a player's profile and on the lent and borrowed list (kept_tab_controller.js), with
 * the rows the server has now; a link opens the first one. The real Turbo, Stimulus and Bootstrap over the server's pages.
 *
 * `back` is the first picture after Back, `atRest` the page a moment later; nothing after `kept` when Back is a full page load.
 *
 * @phpstan-type State array{tab: list<string>, selected: list<string>, outOfTabOrder: list<string>, panels: list<string>, answer: int, copy: bool}
 * @phpstan-type Page array{opened: State, tapped: State, kept: int, back: State, atRest: State, firstAgain: State, linked: State}
 */
final class KeptTabScriptTest extends WebTestCase
{
    private const string IOS = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MySpeedPuzzling iOS/1.0.0; build/1159; Hotwire Native iOS; Turbo Native iOS; bridge-components: [auth-state button top-bar nav-badges share haptic system-browser]';

    private const string PROFILE = '/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE;

    private const string LENT = '/en/lend-borrow-list/' . PlayerFixture::PLAYER_WITH_STRIPE;

    public function testBackInTheAppsShowsTheTabThatWasOpen(): void
    {
        [$profile, $lent, $withoutCopy] = $this->walk(app: true, switch: false);

        $this->assertTheTabComesBack($profile, 'recent-activity', 'info');
        $this->assertTheTabComesBack($withoutCopy, 'recent-activity', 'info');
        $this->assertTheTabComesBack($lent, 'lent', 'borrowed');
        // The profile is shown from the app's copy, then refreshed under the open tab; it is loaded anew once the app let go of
        // the copy (ten minutes, or something was saved), the list always
        self::assertSame([true, false, false], [$profile['back']['copy'], $withoutCopy['back']['copy'], $lent['back']['copy']]);
        self::assertSame($profile['tapped']['answer'], $profile['back']['answer']);
        self::assertGreaterThan($profile['tapped']['answer'], $profile['atRest']['answer']);
        self::assertGreaterThan($lent['tapped']['answer'], $lent['back']['answer']);
    }

    public function testBackOnTheWebShowsTheTabThatWasOpen(): void
    {
        [$profile, $lent] = $this->walk(app: false, switch: true);

        $this->assertTheTabComesBack($profile, 'recent-activity', 'info');
        $this->assertTheTabComesBack($lent, 'lent', 'borrowed');

        foreach ([$profile, $lent] as $page) {
            self::assertFalse($page['back']['copy']);
            self::assertGreaterThan($page['tapped']['answer'], $page['back']['answer'], 'never old rows');
        }
    }

    /**
     * docs/features/feature_flags.md "Back on the web": nothing changes on production while the switch is off
     */
    public function testNothingIsKeptOnTheWebWithoutTheSwitch(): void
    {
        foreach ($this->walk(app: false, switch: false) as $page) {
            self::assertSame(0, $page['kept']);
            self::assertNotSame($page['opened']['tab'], $page['tapped']['tab']);
        }
    }

    /**
     * @param Page $page
     */
    private function assertTheTabComesBack(array $page, string $first, string $second): void
    {
        $panel = static fn (string $tab): string => $tab === 'lent' || $tab === 'borrowed' ? "{$tab}-pane" : $tab;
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
     * @return list<Page>
     */
    private function walk(bool $app, bool $switch): array
    {
        $browser = self::createClient(server: $app ? ['HTTP_USER_AGENT' => self::IOS] : []);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $pages = [];

        foreach ([self::PROFILE, self::LENT] as $path) {
            $browser->request('GET', $path);
            self::assertResponseIsSuccessful();
            $pages[$path] = (string) $browser->getResponse()->getContent();
        }

        $process = new Process([new ExecutableFinder()->find('node') ?? 'node', 'tests/kept-tab-harness.mjs'], dirname(__DIR__), input: json_encode([
            'app' => $app,
            'switch' => $switch,
            'pages' => $pages,
            'walk' => [
                ['path' => self::PROFILE, 'tab' => 'info-tab'],
                ['path' => self::LENT, 'tab' => 'borrowed-tab'],
                ...($app ? [['path' => self::PROFILE, 'tab' => 'info-tab', 'dropped' => true]] : []),
            ],
        ], JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var list<Page> $result */
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $result;
    }
}
