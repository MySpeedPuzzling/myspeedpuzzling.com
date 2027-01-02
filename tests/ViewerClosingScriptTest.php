<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * After a photo was pulled away. Who scrolled on at once: the viewer, still closing, took the finger for another pull, and the whole
 * page went black for a moment. Who opened it again: the first swipe to the next photo did
 * nothing (the real lightGallery in tests/viewer-closing-harness.mjs).
 */
final class ViewerClosingScriptTest extends TestCase
{
    /** @var array<string, mixed>|null */
    private static null|array $facts = null;

    public function testAClosingViewerTakesNoPullAndNeverTurnsDarkAgain(): void
    {
        ['rules' => $rules, 'ours' => $ours, 'without' => $without] = self::facts();
        $asEver = ['pulled' => [true, true], 'letGo' => 1];

        self::assertSame([
            'rules' => 2,
            'ours' => [
                ...$asEver,
                // A second tap presses nothing on the page
                'onTheViewer' => true,
                // Not held by the viewer, and not dark
                'scrollsOn' => [false, false],
                'closed' => [false, 0],
                'fingerWasThere' => false,
                'openAgain' => 1,
            ],
            // The library alone. Once it asks whether it is closing, our two rules can go
            'without' => [
                ...$asEver,
                'onTheViewer' => true,
                'scrollsOn' => [true, true],
                'closed' => [false, 0],
                'fingerWasThere' => true,
                'openAgain' => 1,
            ],
        ], ['rules' => $rules, 'ours' => $ours, 'without' => $without]);
    }

    public function testTheFirstSwipeAfterAPhotoWasPulledAwayShowsTheNextOne(): void
    {
        self::assertSame([
            'ours' => ['first' => 1, 'isClosed' => true, 'again' => 1, 'then' => 2],
            // The library alone: the photo stays, only the second swipe works. Once it does not, viewer_swipe.js can go
            'without' => ['first' => 1, 'isClosed' => true, 'again' => 0, 'then' => 1],
        ], self::facts()['swipes']);

        foreach (['gallery', 'photo_viewer'] as $viewer) {
            self::assertStringContainsString(' swipesAnew(gallery);', (string) file_get_contents(__DIR__ . '/../assets/controllers/' . $viewer . '_controller.js'));
        }
    }

    public function testAMouseAloneHasTheViewerAsItWas(): void
    {
        $styles = (string) file_get_contents(__DIR__ . '/../assets/styles/components/_gallery.scss');

        self::assertMatchesRegularExpression('/^@media \(any-pointer: coarse\) \{\n  \.lg-container\.lg-show:not\(\.lg-show-in\) \.lg-inner \{ pointer-events: none; \}\n\}$/m', $styles);
        self::assertSame(1, substr_count($styles, 'pointer-events'));
    }

    /**
     * @return array<string, mixed>
     */
    private static function facts(): array
    {
        if (self::$facts !== null) {
            return self::$facts;
        }

        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/viewer-closing-harness.mjs']);
        $process->setTimeout(60);
        $process->mustRun();

        /** @var array<string, mixed> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return self::$facts = $facts;
    }
}
