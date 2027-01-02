<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\PersonToChoose;
use SpeedPuzzling\Web\Services\StopwatchPeopleSuggestions;
use SpeedPuzzling\Web\Tests\Controller\Native\NativeChromeTest;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\PuzzleChessGameSeeding;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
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
        // Theirs is the way to an account, back to this page. "Our games" would be a sign-in
        self::assertSame(['/register?return=/en/puzzle-chess', '/login?return=/en/puzzle-chess'], $page->filter('[data-face="guest"] a')->each(static fn (Crawler $way): string => urldecode((string) $way->attr('href'))));
        self::assertCount(0, $page->filter('.puzzle-chess-setup a[href$="/games"]'));
        self::assertCount(0, $page->filter('.puzzle-chess[data-controller~="native-leave-guard"]'));
        self::assertStringNotContainsString('puzzle-chess-people', $page->filter('.puzzle-chess')->outerHtml());

        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, __DIR__ . '/../puzzle-chess-page-harness.mjs'], input: $page->filter('.puzzle-chess')->outerHtml(), timeout: 60);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertGreaterThanOrEqual(34, count($results));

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

    /**
     * The people of "Who is solving with you?" under both names, by the same rules, on the real page and the real list
     */
    public function testThePeopleOnePuzzlesWithAreOfferedOnBothSides(): void
    {
        $browser = $this->browser('everybody', PlayerFixture::PLAYER_REGULAR);
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET favorite_players = ? WHERE id = ?', [json_encode([PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_PRIVATE], JSON_THROW_ON_ERROR), PlayerFixture::PLAYER_REGULAR]);
        PuzzleChessGameSeeding::withoutTheBlockOfThePrivatePlayer(self::getContainer()->get(Connection::class));
        $page = $browser->request('GET', '/en/puzzle-chess');
        $list = $browser->request('GET', (string) $page->filter('[data-puzzle-chess-people-url-value]')->attr('data-puzzle-chess-people-url-value'));
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');
        $offered = self::getContainer()->get(StopwatchPeopleSuggestions::class)->forPlayer(PlayerFixture::PLAYER_REGULAR, [], [])->people;
        $named = array_filter($offered, static fn (PersonToChoose $person): bool => $person->isHidden === false);
        self::assertContains(PlayerFixture::PLAYER_WITH_STRIPE, array_column($named, 'playerId'));
        self::assertGreaterThan(count($named), count($offered), 'Nobody hidden is offered on the stopwatch - no proof.');
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $list->html());
        self::assertSame(
            array_values(array_map(static fn (PersonToChoose $person): array => [$person->label, $person->playerId], $named)),
            $list->filter('button')->each(static fn (Crawler $row): array => [$row->attr('data-name'), $row->attr('data-player-id')]),
        );

        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, __DIR__ . '/../puzzle-chess-people-harness.mjs'], input: json_encode(['page' => $page->filter('.puzzle-chess')->outerHtml(), 'me' => PlayerFixture::PLAYER_REGULAR], JSON_THROW_ON_ERROR), timeout: 60);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(11, $results);

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }

    public function testThePeopleAreForWhoeverIsSignedInAndOnlyWithTheSwitch(): void
    {
        $this->browser('everybody')->request('GET', '/en/puzzle-chess-people');
        self::assertResponseRedirects();
        $this->browser('admins', PlayerFixture::PLAYER_REGULAR)->request('GET', '/en/puzzle-chess-people');
        self::assertResponseStatusCodeSame(404);
        $this->browser('admins')->request('GET', '/en/puzzle-chess-people');
        self::assertResponseStatusCodeSame(404);
    }

    public function testInTheAppsBackStopsTheClocksFirst(): void
    {
        $page = $this->browser('everybody')->request('GET', '/en/puzzle-chess', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('leave-guard')]);

        self::assertCount(1, $page->filter('.puzzle-chess[data-controller~="native-leave-guard"][data-action="native-leave-guard:back->puzzle-chess#back"]'));
        self::assertCount(1, $page->filter('.puzzle-chess-game[data-native-prevent-pull-to-refresh]'));
    }

    /**
     * Android shows it over the whole screen (NativePathConfiguration::ANDROID_FULL_SCREEN_ROUTES): nothing in its bar but the way
     * out, and room over the phone's own buttons. On the iPhone it is an ordinary page with the app's buttons
     */
    public function testOnlyTheAndroidAppShowsItOverTheWholeScreen(): void
    {
        $browser = $this->browser('everybody');
        $shells = [
            'android' => [NativeChromeTest::android('button top-bar leave-guard'), 1, 0],
            'ios' => [NativeChromeTest::ios('button top-bar leave-guard'), 0, 1],
        ];

        foreach ($shells as $shell => [$userAgent, $whole, $search]) {
            $page = $browser->request('GET', '/en/puzzle-chess', server: ['HTTP_USER_AGENT' => $userAgent]);

            self::assertResponseIsSuccessful();
            self::assertCount($whole, $page->filter('.puzzle-chess.is-whole-screen'), $shell);
            self::assertSame($whole === 1, str_contains($page->filter('.puzzle-chess')->html(), "classList.add('is-over-bar')"), $shell);
            // The windows too: they lie on the edge of the screen, "Done" stood under the phone's buttons (_window.scss)
            self::assertSame($whole === 1, str_contains($page->filter('.puzzle-chess')->html(), "classList.add('windows-over-bar')"), $shell);
            self::assertCount($search, $page->filter('[data-testid="native-nav-buttons"] [data-id="search"]'), $shell);
        }

        $page = $browser->request('GET', '/en/puzzle-chess', server: ['HTTP_USER_AGENT' => 'Mozilla/5.0 (Linux; Android 16) Chrome/143.0.0.0']);
        self::assertCount(0, $page->filter('.puzzle-chess.is-whole-screen'));
        self::assertStringNotContainsString('is-over-bar', $page->filter('.puzzle-chess')->html());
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
