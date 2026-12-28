<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Native;

use SpeedPuzzling\Web\Services\Native\NativeAppLinks;
use SpeedPuzzling\Web\Services\Native\NativeConfigurationCache;
use SpeedPuzzling\Web\Services\Native\NativePathConfiguration;
use SpeedPuzzling\Web\Services\OnlineEventPages;
use SpeedPuzzling\Web\Value\Platform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;

/**
 * The apps' configuration kept in the build directory is exactly what a fresh build gives, belongs to the release whose
 * directory it is in, and is not kept at all with debug on. Every request of the other tests runs with debug on, so
 * the kept file is covered here.
 */
final class NativeConfigurationCacheTest extends KernelTestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/native-configuration-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/old', recursive: true);
        mkdir($this->directory . '/new');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);

        parent::tearDown();
    }

    public function testTheKeptAnswersEqualAFreshBuild(): void
    {
        $router = self::getContainer()->get(RouterInterface::class);
        $appLinks = new NativeAppLinks($router);
        $pathConfiguration = new NativePathConfiguration($router, $appLinks, new OnlineEventPages($router));

        // Warmed up into the directory it is given, not its own (`cache:clear` builds in a temporary one)
        $this->cache($router, 'old')->warmUp($this->directory . '/unused', $this->directory . '/new');
        self::assertFileDoesNotExist($this->file('old'));
        self::assertFileExists($this->file('new'));

        // Read by a service without any routes: nothing is built on a request
        $kept = $this->cache($this->routerWith(new RouteCollection()), 'new');

        foreach ([Platform::Ios, Platform::Android] as $platform) {
            self::assertSame(self::json($pathConfiguration->for($platform)), self::json($kept->pathConfiguration($platform)), $platform->value);
        }

        self::assertStringStartsWith('{"settings":{},"rules":[', self::json($kept->pathConfiguration(Platform::Ios)));
        self::assertNotSame(self::json($kept->pathConfiguration(Platform::Ios)), self::json($kept->pathConfiguration(Platform::Android)));
        self::assertSame(self::json($appLinks->appleComponents()), self::json($kept->appleComponents()));
    }

    public function testEachReleaseServesItsOwnRoutes(): void
    {
        $old = $this->cache($this->routerWith(self::routes('/en/puzzle/{puzzleId}')), 'old');
        $new = $this->cache($this->routerWith(self::routes('/en/jigsaw/{puzzleId}')), 'new');

        // Side by side during a deploy, in any order - the first request writes the file when no warmup did
        foreach ([1, 2] as $round) {
            self::assertSame(['/en/puzzle/????????-????-????-????-????????????'], array_column($old->appleComponents(), '/'), "round {$round}");
            self::assertSame(['/en/jigsaw/????????-????-????-????-????????????'], array_column($new->appleComponents(), '/'), "round {$round}");
        }

        self::assertFileExists($this->file('old'));
        self::assertFileExists($this->file('new'));
    }

    public function testNothingIsKeptWithDebugOn(): void
    {
        $routes = self::routes('/en/puzzle/{puzzleId}');
        $cache = $this->cache($this->routerWith($routes), 'old', debug: true);
        $cache->warmUp($this->directory . '/old', $this->directory . '/old');
        $cache->pathConfiguration(Platform::Ios);
        $cache->appleComponents();

        $routes->add('player_profile', new Route('/en/player/{playerId}'));

        self::assertCount(2, $cache->appleComponents(), 'A changed route shows at once');
        self::assertFileDoesNotExist($this->file('old'));
    }

    private static function routes(string $puzzlePath): RouteCollection
    {
        $routes = new RouteCollection();
        $routes->add('puzzle_detail', new Route($puzzlePath));

        return $routes;
    }

    private function routerWith(RouteCollection $routes): RouterInterface
    {
        $router = self::createStub(RouterInterface::class);
        $router->method('getRouteCollection')->willReturn($routes);

        return $router;
    }

    private function cache(RouterInterface $router, string $release, bool $debug = false): NativeConfigurationCache
    {
        $appLinks = new NativeAppLinks($router);

        return new NativeConfigurationCache(new NativePathConfiguration($router, $appLinks, new OnlineEventPages($router)), $appLinks, $this->directory . '/' . $release, $debug);
    }

    private function file(string $release): string
    {
        return $this->directory . '/' . $release . '/' . NativeConfigurationCache::FILE;
    }

    private static function json(mixed $data): string
    {
        return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
