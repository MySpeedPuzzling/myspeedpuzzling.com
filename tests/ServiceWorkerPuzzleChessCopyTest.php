<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Symfony\Component\Routing\RouterInterface;

/**
 * Puzzle chess without a signal in the real public/service-worker.js (docs/features/puzzle-chess.md), run by the harness of the
 * live result entry's copy (ServiceWorkerLiveShellTest, which has the cases both share).
 *
 * @phpstan-type Step array{body: null|string, status: null|int, messages: list<array{type: string, locale: string}>, networkFetches: list<array{path: string, credentials: null|string}>, cacheReads: list<string>, cacheWrites: list<string>}
 * @phpstan-type Scenario array{name: string, steps: list<Step>, caches: array<string, list<string>>}
 */
final class ServiceWorkerPuzzleChessCopyTest extends KernelTestCase
{
    private const string COPIES = 'puzzle-chess-copy-v8';
    private const string STATIC = 'static-v8';
    private const array FILES = ['/build/runtime.1.js', '/build/puzzle_chess_copy.2.js', '/build/app.3.css'];
    private const array NEW_FILES = ['/build/runtime.7.js', '/build/puzzle_chess_copy.8.js', '/build/app.9.css'];
    private const array PREPARE = ['message' => ['type' => 'puzzle-chess-copy:prepare', 'locale' => 'en']];
    private const string PAGE = '/en/puzzle-chess';
    private const string COPY = '/en/puzzle-chess-copy';

    /** @var null|array<string, Scenario> */
    private static null|array $results = null;

    public function testItIsStoredAfterItsFilesAndFetchedWithoutCookies(): void
    {
        $result = $this->ran('stored');
        $step = $result['steps'][0];

        self::assertSame('puzzle-chess-copy:ready', $step['messages'][0]['type']);
        self::assertSame(self::COPY, $step['networkFetches'][0]['path']);
        self::assertSame('omit', $step['networkFetches'][0]['credentials']);
        self::assertSame([
            ...array_map(static fn (string $file): string => self::STATIC . ' ' . $file, self::FILES),
            self::COPIES . ' ' . self::COPY,
            self::COPIES . ' /__puzzle-chess-copy/en.json',
        ], $step['cacheWrites']);
        self::assertArrayNotHasKey('live-shell-v8', $result['caches'], 'the referees\' copy has a place of its own');
    }

    public function testWithASignalThePageItselfAndNothingIsStoredOfIt(): void
    {
        $step = $this->ran('online')['steps'][1];

        self::assertSame('FRESH', $step['body']);
        self::assertSame([], $step['cacheReads']);
        self::assertSame([], $step['cacheWrites']);
    }

    public function testWithoutASignalEveryAddressOfThePageGetsTheCopyAndNoOtherOne(): void
    {
        $steps = array_slice($this->ran('offline')['steps'], 2);
        $paths = $this->paths();

        self::assertCount(6, array_unique($paths));

        foreach ($paths as $index => $path) {
            self::assertSame('COPY', $steps[$index]['body'], $path);
        }

        foreach (array_slice($steps, count($paths)) as $step) {
            self::assertSame('OFFLINE', $step['body']);
        }
    }

    public function testASilentNetworkGetsTheCopyToo(): void
    {
        self::assertSame('COPY', $this->ran('silent')['steps'][1]['body']);
    }

    /**
     * The switch: the page answers 404, or its copy does
     */
    public function testAPageThatIsGoneTakesItsCopyWithIt(): void
    {
        $page = $this->ran('page gone');
        self::assertSame(404, $page['steps'][1]['status']);
        self::assertSame([], $page['caches'][self::COPIES] ?? []);
        self::assertSame('OFFLINE', $page['steps'][3]['body']);

        self::assertArrayNotHasKey(self::COPIES, $this->ran('copy gone')['caches']);
    }

    public function testAnotherAnswerThanA404LeavesTheCopy(): void
    {
        $result = $this->ran('server in trouble');

        self::assertSame(503, $result['steps'][1]['status']);
        self::assertContains(self::COPY, $result['caches'][self::COPIES]);
    }

    /**
     * After a deploy: the old set stays whole until the new one is there whole
     */
    public function testAnOldCopyStaysWithItsFilesUntilTheNewOneIsComplete(): void
    {
        $result = $this->ran('new one not complete');

        self::assertSame('puzzle-chess-copy:failed', $result['steps'][0]['messages'][0]['type']);
        self::assertSame('OLD', $result['steps'][3]['body']);

        foreach (self::FILES as $file) {
            self::assertContains($file, $result['caches'][self::STATIC], 'the prune leaves the files of the copy that is there');
        }

        $result = $this->ran('new one complete');
        self::assertSame('NEW', $result['steps'][3]['body']);
        self::assertSame([...self::sorted(self::NEW_FILES), '/offline.html'], $result['caches'][self::STATIC]);
    }

    /**
     * @return Scenario
     */
    private function ran(string $name): array
    {
        if (self::$results === null) {
            $node = new ExecutableFinder()->find('node');
            self::assertIsString($node, 'node is required to execute the service worker - it is part of the base image');

            $process = new Process([$node, __DIR__ . '/service-worker-live-harness.js']);
            $process->setInput((string) json_encode($this->scenarios()));
            $process->mustRun();

            /** @var list<Scenario> $results */
            $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::$results = array_column($results, null, 'name');
        }

        return self::$results[$name];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function scenarios(): array
    {
        $network = self::network(self::FILES, 'COPY');
        $offlinePage = [self::STATIC => ['/offline.html' => 'OFFLINE']];
        $gone = ['status' => 404, 'body' => 'no', 'contentType' => 'text/html'];
        $old = [
            self::STATIC => ['/offline.html' => 'OFFLINE', ...array_fill_keys(self::FILES, 'old')],
            self::COPIES => [self::COPY => self::html(self::FILES, 'OLD'), '/__puzzle-chess-copy/en.json' => ['locale' => 'en', 'assets' => self::FILES, 'storedAt' => 1]],
        ];
        $new = self::network(self::NEW_FILES, 'NEW');
        $afterDeploy = [self::PREPARE, ['prune' => true], ['offline' => true], ['navigate' => self::PAGE]];
        $build = ['entrypoints' => ['app' => ['js' => self::NEW_FILES]]];

        return [
            ['name' => 'stored', 'network' => $network, 'steps' => [self::PREPARE]],
            ['name' => 'online', 'network' => $network, 'steps' => [self::PREPARE, ['navigate' => self::PAGE]]],
            ['name' => 'offline', 'network' => $network, 'caches' => $offlinePage, 'steps' => [
                self::PREPARE,
                ['offline' => true],
                ...array_map(static fn (string $path): array => ['navigate' => $path], [...$this->paths(), self::COPY, '/en/hub', '/en/live-results/018d0020-0000-0000-0000-000000000101']),
            ]],
            ['name' => 'silent', 'network' => [...$network, self::PAGE => ['slow' => true]], 'steps' => [self::PREPARE, ['navigate' => self::PAGE]]],
            ['name' => 'page gone', 'network' => [...$network, self::PAGE => $gone], 'caches' => $offlinePage, 'steps' => [self::PREPARE, ['navigate' => self::PAGE], ['offline' => true], ['navigate' => self::PAGE]]],
            ['name' => 'copy gone', 'network' => [self::COPY => $gone], 'caches' => $old, 'steps' => [self::PREPARE]],
            ['name' => 'server in trouble', 'network' => [...$network, self::PAGE => ['status' => 503, 'body' => 'no', 'contentType' => 'text/html']], 'steps' => [self::PREPARE, ['navigate' => self::PAGE]]],
            ['name' => 'new one not complete', 'network' => [...$new, self::NEW_FILES[1] => ['status' => 404]], 'entrypoints' => $build, 'caches' => $old, 'steps' => $afterDeploy],
            ['name' => 'new one complete', 'network' => $new, 'entrypoints' => $build, 'caches' => $old, 'steps' => $afterDeploy],
        ];
    }

    /**
     * @param list<string> $files
     * @return array<string, mixed>
     */
    private static function network(array $files, string $marker): array
    {
        return [
            ...array_fill_keys($files, ['contentType' => 'application/octet-stream']),
            self::COPY => ['body' => self::html($files, $marker), 'contentType' => 'text/html; charset=UTF-8'],
        ];
    }

    /**
     * @param list<string> $files
     */
    private static function html(array $files, string $marker): string
    {
        return '<html><head><script type="application/json" id="msp-live-shell-assets">' . json_encode($files) . '</script></head><body>' . $marker . '</body></html>';
    }

    /**
     * @param list<string> $files
     * @return list<string>
     */
    private static function sorted(array $files): array
    {
        sort($files);

        return $files;
    }

    /**
     * @return list<string>
     */
    private function paths(): array
    {
        $router = self::getContainer()->get(RouterInterface::class);

        return array_map(static fn (string $locale): string => $router->generate('puzzle_chess', ['_locale' => $locale]), ['en', 'cs', 'es', 'ja', 'fr', 'de']);
    }
}
