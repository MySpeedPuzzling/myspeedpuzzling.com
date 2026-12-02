<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The path configuration both shells bundle is the first-launch fallback (no network, or before the server copy
 * arrives): it must be exactly what the server serves, or a first launch offline opens the sign-in funnel as ordinary
 * pushed pages instead of sheets (V1-PLAN.md WP1). Nothing refreshes the bundled files on its own - this test fails
 * when they drift from NativePathConfiguration (a route added to MODAL_ROUTES, a renamed path, ...).
 *
 * Regenerate after a deliberate change: run this test with UPDATE_BUNDLED_PATH_CONFIGURATION=1 and commit both files.
 */
final class BundledPathConfigurationTest extends WebTestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function bundledFiles(): iterable
    {
        yield 'android' => ['android', 'android/app/src/main/assets/json/path-configuration.json'];
        yield 'ios' => ['ios', 'ios/MySpeedPuzzling/path-configuration.json'];
    }

    #[DataProvider('bundledFiles')]
    public function testTheBundledCopyIsWhatTheServerServes(string $platform, string $file): void
    {
        $browser = self::createClient();
        $browser->request('GET', "/native/path-configuration/{$platform}_v1.json");
        self::assertResponseIsSuccessful();

        $served = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $path = self::ROOT . '/' . $file;

        if (getenv('UPDATE_BUNDLED_PATH_CONFIGURATION') === '1') {
            file_put_contents($path, json_encode($served, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
        }

        self::assertFileExists($path);
        $bundled = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(
            $served,
            $bundled,
            sprintf('%s is not what /native/path-configuration/%s_v1.json serves. Regenerate it: run this test with UPDATE_BUNDLED_PATH_CONFIGURATION=1 and commit the file.', $file, $platform),
        );
    }
}
