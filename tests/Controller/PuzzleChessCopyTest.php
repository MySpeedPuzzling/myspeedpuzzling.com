<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * What the service worker keeps of puzzle chess for a moment without a signal (docs/features/puzzle-chess.md)
 */
final class PuzzleChessCopyTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string COPY = '/en/puzzle-chess-copy';
    private const int GZIP_BUDGET_BYTES = 30_000; // 26 KB on 2026-12-31

    public function testOnlyOnceThePageIsOpenToEverybody(): void
    {
        foreach (['nobody', 'admins', 'typo'] as $setting) {
            $browser = $this->browser($setting);
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
            $browser->request('GET', self::COPY);

            self::assertResponseStatusCodeSame(404, $setting);
        }
    }

    public function testItIsTheSameForEverybodyAndHoldsNobody(): void
    {
        $browser = $this->browser('everybody');
        $page = $browser->request('GET', self::COPY);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');
        self::assertSame([], $browser->getResponse()->headers->getCookies());
        self::assertSame('{}', $page->filter('.puzzle-chess')->attr('data-puzzle-chess-player-value'));
        self::assertSame('', $page->filter('#puzzle-chess-name-0')->attr('value'));
        self::assertNull($page->filter('.puzzle-chess')->attr('data-puzzle-chess-copy-value'), 'it does not ask for itself');
        self::assertCount(1, $page->filter('.puzzle-chess-game'));
        self::assertCount(0, $page->filter('meta[name="msp-rendered-at"]'));

        $nobody = (string) $browser->getResponse()->getContent();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $signedIn = $browser->request('GET', '/en/puzzle-chess');
        self::assertSame('en', $signedIn->filter('.puzzle-chess')->attr('data-puzzle-chess-copy-value'), 'the page asks for its copy');

        $browser->request('GET', self::COPY);
        self::assertSame([], $browser->getResponse()->headers->getCookies());
        self::assertSame($nobody, $browser->getResponse()->getContent());
    }

    public function testItListsEveryFileItLoads(): void
    {
        $page = $this->browser('everybody')->request('GET', self::COPY);
        /** @var list<string> $listed */
        $listed = json_decode($page->filter('#msp-live-shell-assets')->text(), true, flags: JSON_THROW_ON_ERROR);

        $loaded = [
            ...$page->filter('script[src]')->each(static fn ($node): string => (string) $node->attr('src')),
            ...$page->filter('link[rel="stylesheet"]')->each(static fn ($node): string => (string) $node->attr('href')),
        ];

        self::assertNotSame([], preg_grep('~/build/puzzle_chess_copy\b~', $loaded));
        self::assertNotSame([], preg_grep('~/build/app\b.*\.css~', $loaded));
        self::assertSame([], array_diff($loaded, $listed));
    }

    /**
     * One source for both pages, and nothing that comes later: a lazy file would be missing without a signal. The apps' bridge
     * is asked for in the apps only, which run no service worker.
     */
    public function testItsBundleIsThePagesOwnScriptInOneFile(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/../live-entry-bundle.mjs', 'assets/puzzle_chess_copy.js']);
        $process->mustRun();

        /** @var array{modules: list<string>, packages: list<string>, dynamicImports: list<string>, gzipBytes: int} $bundle */
        $bundle = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertContains('assets/controllers/puzzle_chess_controller.js', $bundle['modules']);
        self::assertSame(['@hotwired/stimulus', 'bootstrap'], $bundle['packages']);
        self::assertSame(['assets/native_bridge.js'], $bundle['dynamicImports']);
        self::assertLessThanOrEqual(self::GZIP_BUDGET_BYTES, $bundle['gzipBytes']);
    }

    private function browser(string $setting): KernelBrowser
    {
        $this->overrideFeatureFlagEnvValue('PUZZLE_CHESS', $setting);
        self::ensureKernelShutdown();

        return self::createClient();
    }
}
