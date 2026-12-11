<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * docs/features/mobile-apps/native-chrome.md "Image menu": in an Android app with the `image-menu` component a long
 * press on a picture of the site outside a link asks the shell for Share / Save / Copy image - the real controller
 * (assets/controllers/native_image_menu_controller.js, real Stimulus) in jsdom (tests/native-image-menu-harness.mjs).
 */
final class NativeImageMenuScriptTest extends TestCase
{
    public function testALongPressOnAPictureOfTheSiteAsksTheShellForItsMenu(): void
    {
        $facts = $this->facts();

        self::assertSame([
            'component' => 'image-menu',
            'event' => 'show',
            // A path, as the shell downloads only from the site's own paths; no description = the page's title
            'data' => ['imageUrl' => '/en/result-image/0193?v=2&e=k', 'title' => 'Added time - MySpeedPuzzling'],
        ], $facts['sent'][0]);
        self::assertSame(['imageUrl' => '/img/a.jpg', 'title' => 'Costco, the Treasure Hunt'], $facts['sent'][1]['data']);
        // Another host's picture goes as its URL: the shell downloads from the images host only, else shows nothing
        self::assertSame(['imageUrl' => 'https://img.elsewhere.test/a.jpg', 'title' => 'x'], $facts['sent'][2]['data']);
        self::assertTrue($facts['prevented']['card']);
        self::assertTrue($facts['prevented']['described']);
        self::assertTrue($facts['prevented']['elsewhere']);
    }

    public function testAnythingElseIsLeftToTheWebView(): void
    {
        $facts = $this->facts();

        // A picture in a link (the link menu's), an opted-out one, one not loaded yet, an inline data: one, text
        foreach (['linked', 'off', 'loading', 'inline', 'text'] as $id) {
            self::assertFalse($facts['prevented'][$id], $id);
        }
        self::assertCount(3, $facts['sent']);
        // Pressed again: one more menu; the same press heard twice: still one
        self::assertSame(4, $facts['sentAfterRepeat']);
    }

    /**
     * @return array{prevented: array<string, bool>, sent: list<array{component: string, event: string, data: array<string, string>}>, sentAfterRepeat: int, crashed?: string}
     */
    private function facts(): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/native-image-menu-harness.mjs']);
        $process->setTimeout(60);
        $process->mustRun();

        /** @var array{prevented: array<string, bool>, sent: list<array{component: string, event: string, data: array<string, string>}>, sentAfterRepeat: int, crashed?: string} $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertArrayNotHasKey('crashed', $facts, $facts['crashed'] ?? '');

        return $facts;
    }
}
