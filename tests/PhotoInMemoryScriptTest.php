<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * docs/features/photo-uploads/README.md "A photo the phone cannot read": the feedback form's pictures and the plain drop area
 * ("Suggest a change" and others) read a picked photo into memory too, with the real controllers (tests/photo-in-memory-harness.mjs).
 * The add form, the photo row, the scanner, a copy's and an event's photos have harnesses of their own.
 */
final class PhotoInMemoryScriptTest extends TestCase
{
    public function testThePhotoIsSentFromMemoryAndOneThatCannotBeReadIsSaidAtOnce(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, '--no-warnings', __DIR__ . '/photo-in-memory-harness.mjs']);
        $process->setTimeout(60);
        $process->mustRun();

        $copy = static fn (string $name): array => ['another' => true, 'name' => $name, 'type' => 'image/jpeg', 'date' => true, 'size' => 10];
        $read = ['files' => 1, 'notes' => [], 'words' => 'b.jpg', 'held' => $copy('b.jpg')];

        self::assertSame([
            'feedback' => [
                'pictures' => 1,
                'said' => 'UNREADABLE',
                'sent' => [$copy('a.jpg')],
                'reports' => [['photo_dropped', 'unreadable', 'feedback', 'NotReadableError: The requested file [file] could not be read']],
            ],
            // The note goes with the next photo
            'suggestion' => ['stuck' => ['files' => 0, 'notes' => ['UNREADABLE'], 'words' => 'Drop it here', 'still' => false], 'read' => $read],
            // The organisers' forms of an online event say nothing new: the photo stays, as before
            'onlineEvent' => ['stuck' => ['files' => 1, 'notes' => [], 'words' => 'stuck.jpg', 'still' => true], 'read' => $read],
            // The add form reads its photos itself
            'notAsked' => [
                'stuck' => ['files' => 1, 'notes' => [], 'words' => 'stuck.jpg', 'still' => true],
                'read' => [...$read, 'held' => [...$copy('b.jpg'), 'another' => false]],
            ],
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
