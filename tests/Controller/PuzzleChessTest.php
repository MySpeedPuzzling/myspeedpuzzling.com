<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\Controller\Native\NativeChromeTest;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Puzzle chess (docs/features/puzzle-chess.md): who has the page, and the whole game on it with the real controller
 * (tests/puzzle-chess-page-harness.mjs).
 */
final class PuzzleChessTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    public function testTheSwitchSaysWhoHasIt(): void
    {
        foreach (['nobody' => [404, 404], 'admins' => [404, 200], 'everybody' => [200, 200], 'off' => [404, 404]] as $setting => $expected) {
            foreach ([null, PlayerFixture::PLAYER_ADMIN] as $i => $player) {
                $browser = $this->browser($setting, $player);
                $browser->request('GET', '/en/puzzle-chess');
                self::assertResponseStatusCodeSame($expected[$i], $setting . ' ' . $player);
            }
        }
    }

    public function testAGuestPlaysTheWholeGame(): void
    {
        $page = $this->browser('everybody')->request('GET', '/en/puzzle-chess');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');
        self::assertCount(1, $page->filter('meta[name="robots"][content^="noindex"]'));
        self::assertSame('', $page->filter('#puzzle-chess-name-0')->attr('value'));
        // Nothing is kept on the server yet, so nothing says it is
        self::assertStringNotContainsString('Save', $page->filter('.puzzle-chess')->text());
        self::assertCount(0, $page->filter('.puzzle-chess[data-controller~="native-leave-guard"]'));

        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, __DIR__ . '/../puzzle-chess-page-harness.mjs'], input: $page->filter('.puzzle-chess')->outerHtml(), timeout: 60);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertGreaterThanOrEqual(22, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }

    public function testWhoIsSignedInStandsOnTheBlueSide(): void
    {
        $page = $this->browser('everybody', PlayerFixture::PLAYER_REGULAR)->request('GET', '/en/puzzle-chess');
        $me = json_decode((string) $page->filter('.puzzle-chess')->attr('data-puzzle-chess-player-value'), true, flags: JSON_THROW_ON_ERROR);

        self::assertIsArray($me);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $me['id']);
        self::assertSame($me['name'], $page->filter('#puzzle-chess-name-0')->attr('value'));
    }

    public function testInTheAppsBackStopsTheClocksFirst(): void
    {
        $page = $this->browser('everybody')->request('GET', '/en/puzzle-chess', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('leave-guard')]);

        self::assertCount(1, $page->filter('.puzzle-chess[data-controller~="native-leave-guard"][data-action="native-leave-guard:back->puzzle-chess#back"]'));
        self::assertCount(1, $page->filter('.puzzle-chess-game[data-native-prevent-pull-to-refresh]'));
    }

    private function browser(string $setting, null|string $player = null): KernelBrowser
    {
        $this->overrideFeatureFlagEnvValue('PUZZLE_CHESS', $setting);
        self::ensureKernelShutdown();
        $browser = self::createClient();

        if ($player !== null) {
            TestingLogin::asPlayer($browser, $player);
        }

        return $browser;
    }
}
