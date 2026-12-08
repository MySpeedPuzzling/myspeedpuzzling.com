<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * docs/features/galleries.md §6.4, §6.5 - the real photo viewer controller (assets/controllers/
 * photo_viewer_controller.js, real Stimulus, lightGallery stubbed) in jsdom (tests/photo-viewer-items-harness.mjs):
 * "Add to gallery" for the viewer's own finishes, and per photo its own result / add / report URLs - an item's empty
 * one hides the entry, an item with none at all hides the menu, and a masked item carries no player id.
 */
final class PhotoViewerItemsScriptTest extends TestCase
{
    public function testTheViewersOwnFinishOffersAddToGalleryInTheModal(): void
    {
        ['album' => $facts, 'others' => $others] = $this->scenarios(['album', 'others']);

        self::assertSame(['button' => true, 'entries' => ['result' => '/en/result/r1', 'add' => '/en/add-to-gallery?results=r1']], $facts['opened']);
        self::assertSame('Add to gallery', $facts['label']);
        self::assertSame('modal-frame', $facts['frame']);

        // Somebody else's: no Add; Report names the photo shown (the second)
        self::assertSame(['button' => true, 'entries' => ['result' => '/en/result/r2', 'report' => '/en/report/result/r2?photo=2']], $others['opened']);
    }

    public function testEachPhotoOfAMixedPageHasItsOwnEntries(): void
    {
        ['mixed' => $facts] = $this->scenarios(['mixed']);

        self::assertSame(['button' => true, 'entries' => ['result' => '/en/result/r3', 'add' => '/en/add-to-gallery?results=r3', 'report' => '/en/report/result/r3?photo=1']], $facts['result']);
        self::assertSame(['button' => true, 'entries' => ['result' => null, 'add' => null, 'report' => '/en/report/event_photo/u1']], $facts['upload']);
        self::assertSame(['button' => false, 'entries' => ['result' => null, 'add' => null, 'report' => null]], $facts['masked'], 'Nothing to offer: no menu');

        $html = $facts['html'];
        self::assertIsString($html);
        self::assertStringNotContainsString('player', $html, 'No player id or link in the viewer\'s items or menu');
    }

    /**
     * @param list<string> $names
     * @return array<string, array<string, mixed>>
     */
    private function scenarios(array $names): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/photo-viewer-items-harness.mjs']);
        $process->setInput((string) json_encode($names, JSON_THROW_ON_ERROR));
        $process->setTimeout(60);
        $process->mustRun();

        /** @var list<array<string, mixed>> $answers */
        $answers = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(count($names), $answers);

        foreach ($answers as $index => $answer) {
            $crashed = $answer['crashed'] ?? null;
            self::assertNull($crashed, $names[$index] . ': ' . (is_string($crashed) ? $crashed : ''));
        }

        return array_combine($names, $answers);
    }
}
