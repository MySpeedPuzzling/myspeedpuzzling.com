<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Runs the apps' inline JS error beacon of base.html.twig, exactly as an app page rendered it, in a fake WebView
 * (tests/native-js-error-harness.js) - a mistake in it would otherwise be silent: no report ever comes.
 */
final class NativeJsErrorScriptTest extends WebTestCase
{
    public function testTheBeaconReportsAtMostFivePerPageOnceEachWithOneListener(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios()]);
        self::assertSame(
            1,
            preg_match('~<script data-native-js-error-beacon>(.*?)</script>~s', (string) $browser->getResponse()->getContent(), $matches),
        );

        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, dirname(__DIR__, 2) . '/native-js-error-harness.js']);
        $process->setInput((string) json_encode(['script' => $matches[1]]));
        $process->mustRun();

        /** @var array{firstPage: int, beacons: list<array{url: string, type: string, payload: array<string, mixed>}>, listeners: array{error: int, unhandledrejection: int}} $did */
        $did = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(['error' => 1, 'unhandledrejection' => 1], $did['listeners'], 'Turbo re-runs the script: still one listener each');
        self::assertSame(5, $did['firstPage'], 'At most 5 per page, the same error once, skipped noise not counted');
        self::assertCount(7, $did['beacons'], 'A new page has a fresh budget');

        $first = $did['beacons'][0];
        self::assertSame('/native/js-error', $first['url']);
        self::assertSame('application/json', $first['type']);
        self::assertSame(
            ['kind' => 'error', 'message' => 'Uncaught TypeError: a is undefined', 'file' => 'store_subscription_controller.abc12345.js', 'line' => 1, 'column' => 7, 'path' => '/en/membership'],
            $first['payload'],
        );
        self::assertSame('Uncaught TypeError: e2', $did['beacons'][1]['payload']['message']);

        self::assertSame(
            ['kind' => 'unhandledrejection', 'message' => 'SyntaxError: Bad answer', 'file' => 'app.0123abcd.js', 'line' => 12, 'column' => 34, 'path' => '/en/membership'],
            $did['beacons'][5]['payload'],
        );
        self::assertSame(['kind' => 'unhandledrejection', 'message' => 'plain text', 'file' => '', 'line' => 0, 'column' => 0, 'path' => '/en/membership'], $did['beacons'][6]['payload']);
    }
}
