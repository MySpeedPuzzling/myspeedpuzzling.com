<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The real controller of the crop window (assets/controllers/image_editor_controller.js, real Stimulus) in jsdom
 * (tests/image-editor-harness.mjs): one opened window gives one photo, to the field that opened it.
 */
final class ImageEditorScriptTest extends TestCase
{
    public function testOneOpenedWindowGivesOnePhoto(): void
    {
        $facts = $this->scenarios();

        foreach (['twoTapsAtOnce', 'tapWhileItFades'] as $scenario) {
            self::assertSame(['taken' => ['row:row.jpg'], 'errors' => []], $facts[$scenario], $scenario);
        }

        self::assertSame(['taken' => ['first:first.jpg', 'second:second.jpg'], 'errors' => []], $facts['openedAgain']);
        self::assertSame(
            ['before' => ['taken' => [], 'closing' => 0], 'taken' => ['row:row.jpg'], 'errors' => []],
            $facts['noPicture'],
            'No picture from the browser: the window stays and the next tap tries again',
        );
        self::assertSame(['taken' => ['next:next.jpg'], 'errors' => []], $facts['cancelledMeanwhile']);
        self::assertSame(
            ['boxes' => ['image-editor-container'], 'beforeItIsBuilt' => 0, 'after' => 1, 'watchedWhenClosed' => 0, 'taken' => ['row:row.jpg'], 'errors' => []],
            $facts['boxGrows'],
            'A turned phone: the picture fits its box again',
        );
        self::assertSame(['names' => ['Zu', 'Links', 'Rechts'], 'taken' => [], 'errors' => []], $facts['names'], 'The buttons without a word are named in the page\'s language');
        self::assertSame(
            ['croppers' => [1, 1], 'cropped' => [1, 1], 'names' => ['field-0.jpg', 'field-1.jpg'], 'taken' => [], 'errors' => []],
            $facts['twoFields'],
            'Two fields of a page share the window: only the one that opened it is cropped',
        );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function scenarios(): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/image-editor-harness.mjs']);
        $process->setTimeout(60);
        $process->mustRun();

        /** @var array<string, array<string, mixed>> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $facts;
    }
}
