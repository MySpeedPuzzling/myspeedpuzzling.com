<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * docs/features/mobile-apps/native-chrome.md WP13 `share`: the shells download a shared image only from a path of the
 * app's own site (android ShareComponent.kt, ios ShareComponent.swift). The story card and the Puzzled card are built
 * as absolute URLs, and the shells dropped them without a word - Share did nothing in both apps (Android tester,
 * 2026-12-11). The real sendToNative() of assets/native_bridge.js in jsdom (tests/native-bridge-share-harness.mjs).
 */
final class NativeBridgeShareScriptTest extends TestCase
{
    public function testAnImageOfThisSiteGoesToTheShellAsItsPath(): void
    {
        $facts = $this->facts();

        self::assertSame([
            '/en/result/0193/story.jpg?l=en&s=abc%2B1',
            '/en/result-image/0193?v=2',
            // Another site's picture stays as it was - the shell refuses it, as it always did
            'https://elsewhere.test/picture.jpg',
            null,
        ], $facts['imageUrls']);
        self::assertSame(['My finish', 'Card', null, 'A puzzle'], $facts['titles']);
        self::assertSame('https://myspeedpuzzling.test/en/added-time/0193', $facts['metadata']);
    }

    public function testALinkToShareIsLeftAsAWholeAddress(): void
    {
        $facts = $this->facts();

        self::assertSame([null, null, null, 'https://myspeedpuzzling.test/en/puzzle/1?return=/en/hub'], $facts['links']);
    }

    public function testMessagesKeepTheirOrderAndLeaveAtOnceOnceTheLibraryIsThere(): void
    {
        $facts = $this->facts();

        self::assertSame(0, $facts['whileWaiting']);
        self::assertSame(['first', 'second', 'third'], $facts['order']);
    }

    public function testNothingGoesToAComponentTheShellDoesNotHave(): void
    {
        $facts = $this->facts();

        self::assertFalse($facts['notAdvertised']);
        self::assertSame(4, $facts['sentAfterRefusal']);
        self::assertSame('', $facts['empty']);
        self::assertNull($facts['notString']);
        self::assertSame('https://myspeedpuzzling.test:8443/x.jpg', $facts['otherPort']);
    }

    /**
     * @return array<string, mixed>
     */
    private function facts(): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/native-bridge-share-harness.mjs']);
        $process->setTimeout(60);
        $process->mustRun();

        /** @var array<string, mixed> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        $crashed = $facts['crashed'] ?? null;
        self::assertNull($crashed, is_string($crashed) ? $crashed : '');

        return $facts;
    }
}
