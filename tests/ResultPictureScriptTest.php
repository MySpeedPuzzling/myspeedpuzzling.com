<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The picture editor in a browser (docs/features/result-picture.md "Rules"): whatever picture is missing it starts with
 * what is there or leads to the share sheet, every way out works on its own platform, and a photo that joins the result
 * never stands in the way of sharing (tests/result-picture-harness.mjs runs the real scripts).
 */
final class ResultPictureScriptTest extends TestCase
{
    /** @var null|array<string, array<string, mixed>> */
    private static null|array $results = null;

    public function testItStartsWithWhatIsThere(): void
    {
        self::assertSame('on_box', self::scenario('ownPhoto')['style'], 'the label with the box on the own photo');
        self::assertSame(['28:20', 'Old Harbour', '500 pieces   Ravensburger', 'Personal best', 'Anna', 'MySpeedPuzzling.com'], self::scenario('ownPhoto')['words'], 'the place is shown only when asked for');
        self::assertSame('full', self::scenario('boxOnly')['style']);
        self::assertNotContains('both', (array) self::scenario('boxOnly')['styles'], 'no photo to put beside the box');
        self::assertSame('on_box', self::scenario('brokenPhoto')['style'], 'the next photo');
        self::assertSame('on_card', self::scenario('noBox')['style']);
        self::assertNotContains('on_box', (array) self::scenario('noBox')['styles']);
        self::assertContains('312 / 500', (array) self::scenario('unfinished')['words']);
        self::assertNotContains('digits', (array) self::scenario('unfinished')['styles'], 'no time to show big');
        self::assertContains('1:13:08', (array) self::scenario('bigTime')['words'], 'hours, minutes and seconds in one line');

        foreach (['ownPhoto', 'boxOnly', 'brokenPhoto', 'noBox', 'unfinished', 'brokenMemory'] as $name) {
            self::assertSame([false, false, false], [self::scenario($name)['broken'], self::scenario($name)['loading'], self::scenario($name)['fallback']], $name);
        }
    }

    public function testWithoutAnythingToDrawItLeadsToTheShareSheet(): void
    {
        self::assertTrue(self::scenario('latePictures')['waiting']);

        foreach (['nothingToDraw', 'noCanvas', 'latePictures'] as $name) {
            self::assertSame([true, false, true, 1], [self::scenario($name)['broken'], self::scenario($name)['loading'], self::scenario($name)['fallback'], self::scenario($name)['reported']], $name);
        }
    }

    public function testEveryStyleIsDrawnAndEveryChoiceIsObeyed(): void
    {
        $drawn = self::scenario('everyStyle')['drawn'];
        self::assertIsArray($drawn);
        self::assertCount(19, $drawn);
        self::assertNotContains(false, $drawn);

        // The stamp has room for one fact: what the player is proud of, not the event. "faster" compares two times, no facts
        $competition = self::scenario('competition');
        self::assertIsArray($competition['drawn']);
        self::assertSame(['on_stamp' => 1, 'faster' => 0], array_filter($competition['drawn'], static fn(mixed $said): bool => $said !== 3));
        self::assertFalse($competition['without'], 'switched off');

        $facts = self::scenario('factsAndUndo');
        self::assertSame([true, false, true, false, true], [$facts['before'], $facts['without'], $facts['after'], $facts['rememberedName'], $facts['undoIsOver']]);
        self::assertSame([false, 'square'], [self::scenario('rememberedChoice')['name'], self::scenario('rememberedChoice')['format']]);
        self::assertSame([true, 0], [self::scenario('ownWords')['written'], self::scenario('ownWords')['elements']], 'own words are drawn, never markup');
    }

    /**
     * Every style with a picture of every shape, with few facts, with all of them, without a time and with the longest texts
     * there are: the picture is whole and never written over, nothing is cut, the time stays in one line, hours too, and the
     * stopwatch lights its bars
     */
    public function testThePictureIsWholeAndTheTimeInOneLine(): void
    {
        self::assertSame(['drawn' => 1110, 'wrong' => []], self::scenario('places'));
    }

    public function testColourAndLettersBelongToTheStyleInHand(): void
    {
        $letters = self::scenario('letters');
        self::assertSame([['modern', 'auto'], ['tall', 'night'], ['auto'], ['tall', 'night']], [$letters['start'], $letters['chosen'], $letters['next'], $letters['undone']]);
        self::assertSame(8, $letters['looks'], 'every filter shows the photo with it on');

        // Drawn with what was chosen, the high letters only where they are large, and nothing left for the next picture
        self::assertSame(['wrong' => [], 'leaks' => []], self::scenario('lettersDrawn'));
    }

    public function testEveryFilterChangesThePhotoItsOwnWay(): void
    {
        $seen = self::scenario('filters')['seen'];
        self::assertIsArray($seen);
        self::assertSame(['original', 'bright', 'warm', 'cool', 'vivid', 'soft', 'retro', 'mono'], array_keys($seen));
        self::assertNull($seen['original']);
        self::assertCount(8, array_unique($seen, SORT_REGULAR));
    }

    public function testTheStripSaysWhatEachGroupIsFor(): void
    {
        $strip = self::scenario('strip');
        self::assertSame([
            ['text photo', ['on_box', 'on_sticker', 'on_card', 'on_stamp', 'on_clear', 'on_bib', 'on_note', 'full']],
            ['text whole', ['all', 'faster', 'mosaic', 'news', 'digits', 'timer', 'poster', 'letter', 'instant', 'box', 'both']],
        ], $strip['own']);
        self::assertSame(['text whole', 'text box'], $strip['box'], 'the box itself is shown whole first');
    }

    public function testThePhotosTogetherNeedMoreThanOne(): void
    {
        $photos = self::scenario('onePhoto');
        self::assertSame([false, true, 'mosaic'], [$photos['before'], $photos['after'], $photos['kept']]);

        // They come only when the style is chosen, then all of them with the one filter, the photo in hand never the smallest
        $gallery = self::scenario('gallery');
        self::assertSame(0, $gallery['before']);
        self::assertSame([['/mine.jpg', null], ['/mine-2.jpg', null], ['/mine-3.jpg', null]], $gallery['plain']);
        self::assertIsArray($gallery['mono']);
        self::assertSame(['/mine.jpg', '/mine-2.jpg', '/mine-3.jpg'], array_column($gallery['mono'], 0));
        self::assertNotContains(null, array_column($gallery['mono'], 1));
        self::assertCount(1, array_unique(array_column($gallery['mono'], 1), SORT_REGULAR));
        self::assertSame([], self::scenario('chosenPhoto')['small']);

        // Too few came: the style before and a word about it. It stays in the strip for another try
        $broken = self::scenario('brokenSecondPhoto');
        self::assertSame(['on_box', ['danger: text failed']], [$broken['style'], $broken['messages']]);
        self::assertContains('mosaic', (array) $broken['styles']);
        self::assertNotContains('timer', (array) self::scenario('unfinished')['styles']);
    }

    public function testAPhotoThatFailedGetsAnotherChance(): void
    {
        $chance = self::scenario('secondChance');
        self::assertSame([true, false, true, false], $chance['signs'], 'the sign of loading goes with another style and comes back');
        self::assertSame(['style' => 'on_card', 'offered' => true], $chance['failed']);
        self::assertSame(['style' => 'mosaic', 'photos' => 2], $chance['again'], 'a new tap asks for it again');

        // Saved while the photos failed: no picture in another style went out, only the second one
        self::assertSame(['myspeedpuzzling-story.jpg'], $chance['downloads']);
        self::assertSame(['danger: text failed', 'success: downloaded'], $chance['messages']);

        self::assertSame([2, 3], [self::scenario('photoReturns')['before'], self::scenario('photoReturns')['after']]);
    }

    public function testEveryPlatformHasItsWayOut(): void
    {
        self::assertSame(['save', ['myspeedpuzzling-story.jpg'], ['success: downloaded']], self::out('computer', 'downloads'));
        self::assertSame(['share', ['myspeedpuzzling-story.jpg'], []], self::out('phone', 'shared'));
        self::assertSame(['share', ['myspeedpuzzling-story.jpg'], ['info: ready']], self::out('phoneTooLate', 'shared'));

        // The shells take a picture only from an address of this site - asked for once, good for both
        $sent = static fn(string $component, string $event): array => ['component' => $component, 'event' => $event, 'imageUrl' => '/shared-picture/a.jpg'];
        self::assertSame(['share', [$sent('share', 'share'), $sent('share', 'share'), $sent('image-actions', 'save')], ['success: saved']], self::out('app', 'sent'));
        self::assertSame([['url' => '/address', 'fields' => ['_token', 'picture']]], self::scenario('app')['posts']);
        self::assertSame(['share', [], ['danger: failed']], self::out('appRefused', 'sent'));
        self::assertSame(['save', [], ['danger: failed']], self::out('noPictureMade', 'downloads'));
        self::assertTrue(self::scenario('noPictureMade')['usable'], 'it can be tried again');
    }

    public function testANewPhotoJoinsTheResultBesideThePicture(): void
    {
        $kept = [['url' => '/keep', 'fields' => ['_token', 'photo_token', 'photo']]];

        self::assertTrue(self::scenario('added')['note'], 'the player is told before');
        self::assertSame($kept, self::scenario('added')['posts'], 'once, however often the picture is saved');
        self::assertSame($kept, self::scenario('addedOffline')['posts']);
        self::assertSame(['success: downloaded', 'danger: text notKept'], self::scenario('addedOffline')['messages'], 'the picture is saved all the same');

        foreach (['addedNotKept', 'addedFull', 'addedNotMine', 'phoneClosed'] as $name) {
            self::assertSame([], self::scenario($name)['posts'], $name);
        }

        self::assertFalse(self::scenario('addedNotMine')['note']);
    }

    /**
     * @return array{mixed, mixed, mixed}
     */
    private static function out(string $name, string $way): array
    {
        return [self::scenario($name)['does'], self::scenario($name)[$way], self::scenario($name)['messages']];
    }

    /**
     * @return array<string, mixed>
     */
    private static function scenario(string $name): array
    {
        if (self::$results === null) {
            $node = new ExecutableFinder()->find('node');
            self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
            $process = new Process([$node, __DIR__ . '/result-picture-harness.mjs']);
            $process->mustRun();

            /** @var array{results: array<string, array<string, mixed>>, failures: list<string>} $output */
            $output = json_decode(str_replace("\u{00A0}", ' ', $process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([], $output['failures']);
            self::$results = $output['results'];
        }

        self::assertArrayHasKey($name, self::$results);

        return self::$results[$name];
    }
}
