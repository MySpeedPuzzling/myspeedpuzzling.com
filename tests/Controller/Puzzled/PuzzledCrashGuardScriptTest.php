<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Puzzled;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\Controller\Native\NativeChromeTest;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\Puzzled\YearRecapSeeding;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The story's crash guard (docs/features/puzzled-2026.md "When the story dies"): a story that ended its own page opens
 * calm, then as a plain page - never again and again; every ordinary way of leaving and opening it keeps the full one.
 * The inline script runs exactly as the page rendered it (tests/puzzled-crash-guard-harness.mjs).
 */
final class PuzzledCrashGuardScriptTest extends WebTestCase
{
    public function testAStoryThatDiedOpensCalmThenPlainAndAnOrdinaryOpeningIsNeverTouched(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $playerId = YearRecapSeeding::player($database, 'storyguard');
        YearRecapSeeding::result($database, $playerId, PuzzleFixture::PUZZLE_500_01, '2026-02-02 10:00:00');
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $app = $browser->request('GET', '/en/puzzled/2026?as=storyguard', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios()]);
        self::assertResponseIsSuccessful();
        $script = self::guard($app);

        // Decided before the first slide is parsed
        self::assertSame(1, $app->filter('body > script[data-puzzled-crash-guard] ~ .pz-stage')->count());
        // The covers wait for that decision: none is loaded by the markup itself
        self::assertSame(0, $app->filter('[data-testid="puzzled-slide-intro"] image[href]')->count());
        self::assertSame(1, $app->filter('[data-testid="puzzled-slide-intro"] script[data-puzzled-intro-covers]')->count());

        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, dirname(__DIR__, 2) . '/puzzled-crash-guard-harness.mjs']);
        $process->setInput((string) json_encode(['script' => $script]));
        $process->mustRun();

        /** @var array<string, mixed> $did */
        $did = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $reported = $did['reported'];
        unset($did['reported']);

        self::assertSame([
            'diesAgainAndAgain' => ['full', 'calm', 'off'],
            'reloads' => 1,
            'afterTryAgain' => 'calm',
            'laterThatDay' => 'calm',
            'twoDaysLater' => 'full',
            'reloadedAtOnce' => 'full',
            'closedAndOpenedAtOnce' => 'full',
            'diedAfterItSettled' => 'full',
            'anOldNote' => 'full',
            'appQuitAndOpened' => 'full',
            'neverShown' => 'full',
            'diedOnceShown' => 'calm',
            'turboRunsItAgain' => 'full',
            'withoutStorage' => 'full',
        ], $did);

        $beacon = ['url' => '/native/js-error', 'kind' => 'error', 'message' => '', 'file' => '', 'line' => 0, 'column' => 0, 'path' => '/en/puzzled/2026'];
        self::assertSame([
            ['message' => 'Puzzled story ended by itself, opened calm'] + $beacon,
            ['message' => 'Puzzled story ended by itself, opened as the plain page'] + $beacon,
        ], array_map(static fn (array $sent): array => ['message' => $sent['message']] + $sent, is_array($reported) ? array_filter($reported, 'is_array') : []));

        // The beacon answers the apps only
        $web = $browser->request('GET', '/en/puzzled/2026?as=storyguard');
        self::assertStringNotContainsString('sendBeacon', self::guard($web));
    }

    private static function guard(Crawler $crawler): string
    {
        $script = $crawler->filter('script[data-puzzled-crash-guard]');
        self::assertCount(1, $script);

        return $script->text(normalizeWhitespace: false);
    }
}
