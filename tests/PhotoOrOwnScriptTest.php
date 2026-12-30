<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "Photo of the box" beside "Use my picture as this photo" (docs/features/data-import/unlisted-puzzles.md): only one of
 * the two is sent, and a photo put aside by the tick is back without it. The real controller in jsdom
 * (tests/photo-or-own-harness.mjs); both sent without scripts is AddUnlistedPuzzleToCatalogueTest's.
 *
 * And "Who can see it?" of "Only a puzzle", in the same harness: the answer's own form is shown, what was typed and the photo
 * go along to it, and the line under the photo says who will see it.
 */
final class PhotoOrOwnScriptTest extends TestCase
{
    private const array EMPTY = ['files' => [], 'tick' => false, 'token' => null, 'note' => false, 'preview' => false, 'words' => 'Drop it here'];

    public function testThePhotoAndTheTickTakeEachOtherAwayAndNothingIsLost(): void
    {
        [$chosen, $kept, $nothing] = $this->scenarios(['chosen', 'kept', 'nothing']);

        self::assertSame([...self::EMPTY, 'tick' => true], $chosen['ticked']);
        self::assertSame(['box.jpg'], self::state($chosen, 'unticked')['files']);
        self::assertSame(1, $chosen['heard'], 'the preview is drawn by the field\'s own event');
        self::assertSame(['other.jpg'], self::state($chosen, 'other')['files']);
        self::assertFalse(self::state($chosen, 'other')['tick'], 'a photo picked takes the tick away');
        self::assertSame(['other.jpg'], self::state($chosen, 'otherIsBack')['files'], 'the last photo comes back, not the first');

        self::assertSame([...self::EMPTY, 'tick' => true, 'token' => ''], $kept['ticked']);
        self::assertSame(['files' => [], 'tick' => false, 'token' => 'the-token', 'note' => true, 'preview' => true, 'words' => 'kept.jpg'], $kept['unticked']);

        self::assertSame([...self::EMPTY, 'tick' => true], $nothing['ticked']);
        self::assertSame(self::EMPTY, $nothing['unticked']);
    }

    public function testTheOtherAnswerTakesWhatWasTypedAndThePhotoAlong(): void
    {
        [$who, $kept, $reloaded] = $this->scenarios(['who', 'whoKept', 'whoReloaded']);

        $everybodys = ['shown' => true, 'name' => '', 'ean' => '', 'photo' => 'catalogue[photo]', 'id' => 'catalogue_photo', 'required' => true, 'hint' => 'Everybody sees it', 'mark' => null, 'token' => null];
        $mine = ['shown' => false, 'name' => '', 'ean' => null, 'photo' => 'own_puzzle[photo]', 'id' => 'own_puzzle_photo', 'required' => false, 'hint' => 'Only you see it', 'mark' => null, 'token' => null];
        self::assertSame(['everybody' => $everybodys, 'me' => $mine], $who['start']);

        // The file moved, each form keeps its field's name and its own line about who sees the photo
        $typed = ['name' => 'Zq Orchard'];
        $everybodysTyped = [...$typed, 'ean' => '4005556999972'];
        self::assertSame(['everybody' => [...$everybodys, ...$everybodysTyped, 'shown' => false], 'me' => [...$mine, ...$typed, 'shown' => true, 'mark' => 'the file']], $who['me']);
        self::assertSame(['everybody' => [...$everybodys, ...$everybodysTyped, 'mark' => 'the file'], 'me' => [...$mine, ...$typed]], $who['back']);

        // A kept photo is a token beside an empty field, which the browser must not ask for
        self::assertSame(['everybody' => [...$everybodys, 'shown' => false, 'required' => false], 'me' => [...$mine, 'shown' => true, 'token' => 'the-token']], $kept['me']);
        self::assertSame(['everybody' => [...$everybodys, 'required' => false, 'token' => 'the-token'], 'me' => $mine], $kept['back']);

        self::assertSame(['everybody' => [...$everybodys, 'shown' => false], 'me' => [...$mine, 'shown' => true]], $reloaded, 'the form follows the chosen circle');
    }

    /**
     * @param array<string, mixed> $facts
     * @return array<mixed>
     */
    private static function state(array $facts, string $moment): array
    {
        self::assertIsArray($facts[$moment]);

        return $facts[$moment];
    }

    /**
     * @param list<string> $names
     * @return list<array<string, mixed>>
     */
    private function scenarios(array $names): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/photo-or-own-harness.mjs']);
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

        return $answers;
    }
}
