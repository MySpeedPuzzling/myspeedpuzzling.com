<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use SpeedPuzzling\Web\Value\Platform;
use Symfony\Component\Config\ConfigCache;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;

/**
 * What the apps read from the routes - both path configurations and the app links of apple-app-site-association -
 * built once per release instead of on every request (docs/features/mobile-apps/native-chrome.md "Path configuration
 * file"). Building needs the whole route collection (~340 ms the first time in every PHP worker, 14 MB kept there)
 * and ~70 ms of matching on top each time.
 *
 * One PHP file in the build directory next to the router's own compiled routes, written by `cache:clear` while the
 * image is built, so it lives and dies with the code it was built from: no key, no lifetime, no shared cache an old and
 * a new release could both read. That is right only while the content depends on nothing but code - the routes (Symfony
 * refuses environment variables in them) and constants. Never put anything of a request, a setting or the clock into
 * NativePathConfiguration or NativeAppLinks.
 *
 * With debug on (dev, tests) nothing is kept: every request builds afresh, a changed route shows at once.
 *
 * @phpstan-type PathConfiguration array{settings: object, rules: list<array{patterns: list<string>, properties: array<string, bool|string>}>}
 * @phpstan-type AppleComponents list<array{'/': string, comment: string}>
 * @phpstan-type Kept array{ios: PathConfiguration, android: PathConfiguration, appleComponents: AppleComponents}
 */
final readonly class NativeConfigurationCache implements CacheWarmerInterface
{
    public const string FILE = 'native_configuration.php';

    public function __construct(
        private NativePathConfiguration $pathConfiguration,
        private NativeAppLinks $appLinks,
        #[Autowire('%kernel.build_dir%')]
        private string $buildDir,
        #[Autowire('%kernel.debug%')]
        private bool $debug,
    ) {
    }

    /**
     * @return PathConfiguration
     */
    public function pathConfiguration(Platform $platform): array
    {
        if ($this->debug || !$platform->isNativeApp()) {
            return $this->pathConfiguration->for($platform);
        }

        return $this->kept()[$platform === Platform::Android ? 'android' : 'ios'];
    }

    /**
     * @return AppleComponents
     */
    public function appleComponents(): array
    {
        return $this->debug ? $this->appLinks->appleComponents() : $this->kept()['appleComponents'];
    }

    public function isOptional(): bool
    {
        return true;
    }

    public function warmUp(string $cacheDir, null|string $buildDir = null): array
    {
        // `cache:clear` builds in a temporary directory and moves it into place: write where it says
        if ($buildDir !== null && !$this->debug) {
            $this->write(new ConfigCache($buildDir . '/' . self::FILE, false));
        }

        return [];
    }

    /**
     * @return Kept
     */
    private function kept(): array
    {
        $cache = new ConfigCache($this->buildDir . '/' . self::FILE, false);

        // Only when the cache was warmed without the optional warmers: the first request writes it, like the router does
        if (!$cache->isFresh()) {
            $this->write($cache);
        }

        /** @var Kept $kept */
        $kept = require $cache->getPath();

        return $kept;
    }

    private function write(ConfigCache $cache): void
    {
        $cache->write('<?php return ' . var_export([
            'ios' => $this->pathConfiguration->for(Platform::Ios),
            'android' => $this->pathConfiguration->for(Platform::Android),
            'appleComponents' => $this->appLinks->appleComponents(),
        ], true) . ";\n");
    }
}
