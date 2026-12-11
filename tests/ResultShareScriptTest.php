<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A result's share sheet (docs/features/home-feed/phase-3-reactions-share.md "The share sheet", Jan 2026-12-11): the
 * real result_share_controller.js in jsdom (tests/result-share-harness.mjs) - the messages the shells get (`share`,
 * `image-actions` copy / save, every image a site path), what the page says for each answer of the shell, the format
 * pick, and the web's fallbacks.
 */
final class ResultShareScriptTest extends TestCase
{
    public function testTheAppsGetSitePathsOfTheChosenCard(): void
    {
        $facts = $this->facts();

        self::assertSame([
            ['share', 'share', '/en/result-image/0193?v=2&e=k'],
            ['image-actions', 'copy', '/en/result-image/0193?v=2&e=k'],
            ['image-actions', 'copy', '/en/result-image/0193?v=2&e=k'],
            ['image-actions', 'save', '/en/result-image/0193?v=2&e=k'],
            ['image-actions', 'save', '/en/result-image/0193?v=2&e=k'],
            // Story picked: its signed URL goes as the site's path, as the shells download from the site only
            ['share', 'share', '/en/result/0193/story/sig.jpg?l=en'],
            ['image-actions', 'save', '/en/result/0193/story/sig.jpg?l=en'],
        ], array_map(static fn (array $message): array => [$message['component'], $message['event'], $message['imageUrl']], $facts['sent']));
        self::assertSame('My finish of London - MySpeedPuzzling', $facts['sent'][1]['title']);
    }

    public function testThePageSaysWhatTheShellAnswered(): void
    {
        $facts = $this->facts();

        // Android 13+ confirms a copy itself: no second confirmation
        self::assertSame([], $facts['toastsAfterConfirmedCopy']);
        self::assertSame(['Image copied', 'Image saved', 'Allow photos'], $facts['toastsInApp']);
        // Android 9 cannot save: the button goes, Share still can
        self::assertTrue($facts['saveHiddenAfterUnsupported']);
    }

    public function testAPickedFormatIsUsedEverywhereAndRemembered(): void
    {
        $facts = $this->facts();

        self::assertSame('msp_share_format=story', $facts['cookie']);
        self::assertFalse($facts['noteHidden']);
        self::assertSame(['src' => 'https://myspeedpuzzling.test/en/result/0193/story/sig.jpg?l=en', 'width' => 1080, 'alt' => 'Story'], $facts['preview']);
    }

    public function testTheWebWithoutFileSharingSavesInSharesPlace(): void
    {
        $facts = $this->facts();

        self::assertSame(['copyImageHidden' => false, 'saveClass' => 'btn btn-primary', 'saveFollowsShare' => 'save', 'toasts' => ['Link copied']], $facts['web']);
        // No image clipboard in the browser: no Copy image
        self::assertTrue($facts['webWithoutClipboard']['copyImageHidden']);
    }

    /**
     * @return array{sent: list<array{component: string, event: string, imageUrl: null|string, title: null|string}>, toastsAfterConfirmedCopy: list<string>, toastsInApp: list<string>, saveHiddenAfterUnsupported: bool, cookie: string, noteHidden: bool, preview: array<string, mixed>, web: array<string, mixed>, webWithoutClipboard: array{copyImageHidden: bool}, crashed?: string}
     */
    private function facts(): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/result-share-harness.mjs']);
        $process->setTimeout(60);
        $process->mustRun();

        /** @var array{sent: list<array{component: string, event: string, imageUrl: null|string, title: null|string}>, toastsAfterConfirmedCopy: list<string>, toastsInApp: list<string>, saveHiddenAfterUnsupported: bool, cookie: string, noteHidden: bool, preview: array<string, mixed>, web: array<string, mixed>, webWithoutClipboard: array{copyImageHidden: bool}, crashed?: string} $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        $crashed = $facts['crashed'] ?? null;
        self::assertNull($crashed, is_string($crashed) ? $crashed : '');

        return $facts;
    }
}
