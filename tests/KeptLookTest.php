<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Process\Process;
use Symfony\WebpackEncoreBundle\Asset\EntrypointLookup;

/**
 * A page made before another look was chosen - kept for Back, or in a second tab - turns in place and is then the page the
 * server sends now, to the letter, so Turbo loads nothing again (templates/_kept_look.html.twig, docs/features/dark-mode.md).
 * The scenarios are in tests/kept-look-harness.mjs.
 */
final class KeptLookTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string SCRIPT = 'msp:look-turned';

    private const string APP = 'MySpeedPuzzling iOS/1.4.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [appearance button search top-bar]';

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    public function testAPageFromBeforeTheChoiceTurnsInPlace(): void
    {
        $browser = $this->browser();
        $pages = [];

        foreach (['auto', 'light', 'dark'] as $look) {
            // Three logos and one of our drawings
            $pages[$look] = $this->page($browser, '/_error/404', $look);
        }

        self::assertStringContainsString(self::SCRIPT, $pages['auto']);
        self::assertStringContainsString(self::SCRIPT, $pages['dark']);
        // A light page has nothing to take out: not one byte for it
        self::assertStringNotContainsString(self::SCRIPT, $pages['light']);

        $process = new Process(['node', __DIR__ . '/kept-look-harness.mjs']);
        $process->setInput(json_encode(['pages' => $pages], JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(6, $results);

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }

    /**
     * The apps' page is always automatic, whatever their cookie says: the shell turns the web view
     */
    public function testTheAppsHaveNoneOfIt(): void
    {
        $browser = $this->browser();
        $browser->setServerParameter('HTTP_USER_AGENT', self::APP);
        $page = $this->page($browser, '/en/faq', 'light');

        // An app from before the purple bars: the dark look in coral
        self::assertStringContainsString('/build/dark-coral.test.css', $page);
        self::assertStringNotContainsString(self::SCRIPT, $page);
    }

    private function browser(): KernelBrowser
    {
        $this->overrideFeatureFlagEnvValue('DARK_MODE', 'everybody');
        $browser = self::createClient();
        // The stand-in for the build's sheets lives as long as this kernel
        $browser->disableReboot();
        $file = sys_get_temp_dir() . '/' . uniqid('entrypoints', true) . '.json';
        file_put_contents($file, json_encode(['entrypoints' => [
            'app' => ['css' => ['/build/app.test.css'], 'js' => ['/build/app.test.js']],
            'dark' => ['css' => ['/build/dark.test.css']],
            'dark-coral' => ['css' => ['/build/dark-coral.test.css']],
        ]], JSON_THROW_ON_ERROR));
        $sheets = new EntrypointLookup($file);
        $sheets->getCssFiles('dark');
        $sheets->getCssFiles('dark-coral');
        $sheets->reset();
        unlink($file);
        self::getContainer()->set('webpack_encore.entrypoint_lookup[_default]', $sheets);

        return $browser;
    }

    private function page(KernelBrowser $browser, string $address, string $look): string
    {
        $browser->getCookieJar()->set(new Cookie('msp_look', $look));
        $browser->request('GET', $address);

        return (string) $browser->getResponse()->getContent();
    }
}
