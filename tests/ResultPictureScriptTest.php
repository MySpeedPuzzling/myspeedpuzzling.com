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
        self::assertSame(['28:20', 'Old Harbour', '500 pieces   Ravensburger', 'Personal best', 'Anna', 'MySpeedPuzzling.com', '/@anna'], self::scenario('ownPhoto')['words'], 'the place is shown only when asked for');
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

    /**
     * "/@anna" stands behind the site's name only while the player's name is in the picture: a code says who it is as well
     */
    public function testTheAddressGoesWithTheName(): void
    {
        self::assertSame(['missing' => [], 'nameOff' => 0, 'noShortLink' => 0, 'stamp' => ['full' => false, 'overlap' => false], 'besideALongName' => []], self::scenario('address'));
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

    public function testTheSamePictureIsHandedToTheAppAgainOnlyWhileItsAddressIsGood(): void
    {
        $counts = static fn(string $case): array => [count((array) self::scenario($case)['sent']), count((array) self::scenario($case)['posts']), self::scenario($case)['messages']];
        self::assertSame([2, 1, []], $counts('appAgain-200'));
        self::assertSame([2, 2, []], $counts('appAgain-404'), 'made again');
        self::assertSame([1, 1, ['danger: failed']], $counts('appAgain-offline'), 'said, not handed to a shell that would give up without a word');
    }

    public function testAndroidsSystemButtonsDoNotLieOverShare(): void
    {
        self::assertSame([true, false, true, false], self::scenario('appBar-android')['bar'], 'no room over the keyboard, nor once the WebView says how much');
        self::assertSame([false, false, false, false], self::scenario('appBar-ios')['bar']);
    }

    public function testTheirRoomIsThereBeforeAnythingIsDrawn(): void
    {
        self::assertSame(
            ['133 says 0px' => true, '143 says 0px' => true, '143 says 24px' => false, '144 says 0px' => false, '150 says 48px' => false, ' says 0px' => false],
            self::scenario('roomAtOnce'),
            'a WebView from 144 on says the height itself, sometimes a moment later: nothing is guessed there',
        );
    }

    public function testWhileAnIphoneOpensTheEditorItsRoomIsWhatThePageHasGrownBy(): void
    {
        self::assertSame(
            ['0px' => ['is-growing 705px', '', 2000], '34px' => ['', '', null]],
            self::scenario('growsAfterwards'),
            'a page that is told of the strip at once is as high as it will be',
        );
    }

    public function testTheButtonsSayTheirLastWordsWhileThePicturesAreOnTheirWay(): void
    {
        $rows = [
            'computer' => ['save', ['label'], 'story'],
            'phone' => ['share', ['save'], 'story'],
            'app' => ['share', ['save'], 'story'],
            'oldApp' => ['share', [], 'story'],
            'appWithStories' => ['share', ['save', 'story'], 'story'],
            'appWithoutSave' => ['share', [], 'story'],
            'postLastTime' => ['share', ['save'], 'post'],
            'nonsenseLastTime' => ['save', ['label'], 'story'],
        ];

        foreach ($rows as $name => [$does, $small, $format]) {
            $scenario = self::scenario('opens-' . $name);
            $row = ['told' => true, 'does' => $does, 'small' => $small, 'format' => $format, 'shape' => $format === 'post' ? 0.75 : 0.5625];
            self::assertSame([['loading' => true] + $row, ['loading' => false] + $row], [$scenario['opening'], $scenario['opened']], $name);
        }
    }

    public function testInTheAppsPhotosJoinOnlyOnceThePictureIsSaved(): void
    {
        self::assertSame([['a', 'b'], ['[a!]', 'b!', '/mine!']], [self::scenario('app-saved')['sent'], self::scenario('app-saved')['shown']]);
        $left = self::scenario('appLeft-saved');
        self::assertSame([[], true, ['a', 'slower-b', 'slower-c'], 1], [$left['before'], $left['stillToCome'], $left['sent'], $left['openedAfter']], 'the rest still follows after the page was left');

        foreach (['denied', 'failed'] as $result) {
            $app = self::scenario('app-' . $result);
            self::assertSame([[], ['[a+]', 'b+', '/mine!']], [$app['sent'], $app['shown']], $result);
            self::assertContains('danger: ' . $result, (array) $app['messages']);
            self::assertSame([[], 0], [self::scenario('appLeft-' . $result)['sent'], self::scenario('appLeft-' . $result)['openedAfter']], $result . ': nothing sent, no more photos opened');
        }

        foreach (['main', 'save'] as $button) {
            $app = self::scenario('appClosedAtOnce-' . $button);
            self::assertSame([['a', 'b'], '/keep'], [$app['sent'], $app['told']], $button . ': closed before the picture had its address');
        }

        $android = self::scenario('appLeftBeforeAddress');
        self::assertSame([['a', 'b'], []], [$android['photos'], $android['sent']], 'no share window opens over the next page');

        foreach (['hidden', 'silent'] as $way) {
            $app = self::scenario('appNoAnswer-' . $way);
            self::assertSame([['sent' => [], 'busy' => true], ['a', 'b'], false], [$app['before'], $app['sent'], $app['busy']], $way . ': no answer keeps no photo back');
        }

        // "share" gets no answer from the app: handed over is as far as we know
        self::assertSame(['a', 'b'], self::scenario('appShared')['sent']);
    }

    /** docs/features/mobile-apps/share-studio.md: an app from 1.2.0 takes the picture itself, nothing is uploaded for it */
    public function testANewerAppTakesThePictureItselfAndSaysWhatCameOfIt(): void
    {
        // What is said about the photos that join is the same as everywhere
        $app = static fn (string $name): array => [
            self::scenario('direct-' . $name)['asked'],
            self::scenario('direct-' . $name)['photos'],
            array_values(array_filter((array) self::scenario('direct-' . $name)['messages'], static fn (mixed $said): bool => !in_array($said, ['info: text together', 'success: kept 2', 'success: kept 1', 'success: text kept'], true))),
            self::scenario('direct-' . $name)['busy'],
        ];
        $shared = [['share', [['image/jpeg', 'picture']]]];
        $saved = [['save', [['image/jpeg', 'picture']]]];

        self::assertSame([[], false], self::scenario('direct-completed')['open'], 'the window is open: nothing joins yet, the button is free');
        self::assertSame([$shared, ['a', 'b'], [], false], $app('completed'));
        self::assertSame([$shared, [], [], false], $app('cancelled'), 'they changed their mind: nothing joins, not a word');
        self::assertSame(['[a+]', 'b+', '/mine!'], self::scenario('direct-cancelled')['shown'], 'the photos keep their ticks');
        self::assertSame([$shared, [], [], false], $app('open'), 'a window open for a minute is still no answer');
        self::assertSame([[], $shared, ['a', 'b']], [self::scenario('direct-hidden-completed')['hidden'], ...array_slice($app('hidden-completed'), 0, 2)], 'the phone locked at the window, then shared: sent once');
        self::assertSame([[], $shared, []], [self::scenario('direct-hidden-cancelled')['hidden'], ...array_slice($app('hidden-cancelled'), 0, 2)], 'the phone locked at the window, then closed: nothing is sent');
        self::assertSame(['a', 'b'], self::scenario('direct-hiddenAndroid')['photos'], 'an app that never tells: as before, and once');
        self::assertSame([], self::scenario('direct-closedAtTheWindow')['photos'], 'the editor gone while the window was open: nobody knows, nothing joins');
        self::assertSame([$shared, ['a', 'b'], [], false], $app('android'), 'Android never says: handed over counts');
        self::assertSame([$shared, [], ['danger: failed'], false], $app('shareFailed'));
        self::assertSame([$shared, [], ['danger: failed'], false], $app('silent'));
        self::assertSame([$saved, ['a', 'b'], ['success: saved'], false], $app('saved'));
        self::assertSame([$saved, [], ['danger: denied'], false], $app('denied'));
        self::assertSame([$saved, [], ['danger: failed'], false], $app('unsupported'));
        self::assertSame([['url' => '/address', 'fields' => ['_token', 'picture']]], self::scenario('direct-refused')['posts'], 'refused: the older way still works');
        self::assertSame([['share', 'share']], self::scenario('direct-refused')['old']);
        self::assertSame([[], ['a']], [self::scenario('direct-left')['asked'], self::scenario('direct-left')['photos']], 'left meanwhile: nothing opens over the next page, the photos join');
        self::assertSame(['save' => false, 'story' => false], self::scenario('direct-cannotSave')['buttons']);

        foreach (['completed', 'saved', 'android'] as $name) {
            $posts = self::scenario('direct-' . $name)['posts'];
            self::assertIsArray($posts);
            self::assertNotContains('/address', array_column($posts, 'url'), $name);
        }
    }

    /** The app holds one batch: two at once would both be refused. Instagram's two pictures take longer to draw, so Save goes first */
    public function testASecondWayOutWaitsForTheFirst(): void
    {
        $asked = static fn (string $name): array => array_column((array) self::scenario('direct-' . $name)['asked'], 0);

        foreach (['shareThenSave' => ['share', 'save'], 'saveThenShare' => ['save', 'share'], 'storyThenSave' => ['save', 'story'], 'storyThenShare' => ['story'], 'shareThenStory' => ['share']] as $name => $expected) {
            $scenario = self::scenario('direct-' . $name);
            self::assertSame([$expected, false, true], [$asked($name), $scenario['mixed'], $scenario['free']], $name);
            self::assertSame(in_array('save', $expected, true) ? ['success: saved'] : [], $scenario['messages'], $name . ': never "did not work"');
        }

        self::assertSame([['share', 'save'], ['danger: failed', 'success: saved']], [$asked('failedThenSave'), self::scenario('direct-failedThenSave')['messages']], 'after a failure');
        $silent = self::scenario('direct-silentThenSave');
        self::assertSame([1, ['share', 'save'], false, true, ['danger: failed', 'success: saved']], [$silent['before'], $asked('silentThenSave'), $silent['mixed'], $silent['free'], $silent['messages']], 'after the app stayed silent');
        self::assertSame(['share'], $asked('afterLeft'), 'the editor before it was left without an answer');
    }

    public function testInstagramGetsThePhotoAndTheLabelAsTwoLayers(): void
    {
        $story = self::scenario('direct-story');
        self::assertSame(['story' => true, 'post' => false, 'square' => false], $story['seen'], 'only a picture in the shape of a story');
        self::assertSame([
            ['story', [['image/jpeg', 'picture'], ['image/png', 'picture']]],
            ['story', [['image/jpeg', 'picture']]],
        ], $story['asked'], 'a style without a label goes as one picture');
        self::assertSame('123', $story['appId']);

        foreach (['storyNoApp', 'storyNoInstagram'] as $name) {
            self::assertSame(['story' => false, 'post' => false, 'square' => false], self::scenario('direct-' . $name)['seen'], $name);
        }

        self::assertSame(['danger: failed'], self::scenario('direct-storyGone')['messages']);
    }

    public function testANewPhotoJoinsTheResultBesideThePicture(): void
    {
        $kept = [['url' => '/keep', 'fields' => ['_token', 'photo_token', 'photo']]];

        self::assertSame('joins 1', self::scenario('added')['note'], 'the player is told before');
        self::assertSame($kept, self::scenario('added')['posts'], 'once, however often the picture is saved');
        self::assertSame($kept, self::scenario('addedOffline')['posts']);
        self::assertSame(['success: downloaded', 'danger: text notKept'], self::scenario('addedOffline')['messages'], 'the picture is saved all the same');

        foreach (['addedNotKept', 'addedFull', 'addedNotMine', 'phoneClosed'] as $name) {
            self::assertSame([], self::scenario($name)['posts'], $name);
        }

        self::assertNull(self::scenario('addedNotMine')['note']);
    }

    public function testSeveralPhotosComeOneAfterAnother(): void
    {
        $several = self::scenario('several');
        self::assertSame(['[a+]', 'b+', 'c+', '/mine!'], $several['shown'], 'the first one is in hand, the others in the order they were picked; the old one is in the result already');
        self::assertSame(1, $several['opened'], 'never two photos open at once');
        self::assertTrue($several['sameStyle']);
        self::assertSame(['info: text together'], $several['hint']);
        self::assertSame(['joins 3', 'joins 3'], [$several['atOnce'], $several['told']], 'told by the number picked, also while they are coming');
        self::assertSame('text keep', $several['beside'], 'not said twice');
        self::assertSame(['text keep: text new 1', 'text keep: text new 2', 'text keep: text new 3'], $several['ticks']);

        // Saved twice: sent once, in order, never two at a time, and one word about it. Then they carry the mark of the others
        self::assertSame([['a', 'b', 'c'], 1], [$several['sent'], $several['mostSending']]);
        self::assertSame([['[a!]', 'b!', 'c!', '/mine!'], null, 'text keeptext kept'], $several['after']);
        self::assertCount(1, array_keys((array) $several['messages'], 'success: kept 3', true));

        $hurry = self::scenario('severalInAHurry');
        self::assertSame([['[c!]', 'a!', 'b!', '/mine!'], ['a', 'b', 'c']], [$hurry['shown'], $hurry['sent']]);
        self::assertEqualsCanonicalizing(['mine.jpg', 'mine-2.jpg', 'a.jpg', 'b.jpg'], array_map(static fn(mixed $from): string => ltrim(is_string($from) ? $from : '', '/'), (array) self::scenario('severalTogether')['drawn']));
        self::assertSame([], self::scenario('severalTogether')['messages'], 'they are in the picture of all photos already');
    }

    public function testOnlyAsManyPhotosAsTheResultHolds(): void
    {
        // Two places left: the first two that can be opened, one word about the broken ones and one about the rest
        $tooMany = self::scenario('severalTooMany');
        self::assertSame(['joins 2', ['[b+]', 'd+', '/1!', '/2!', '/3!'], ['b', 'd']], [$tooMany['atOnce'], $tooMany['shown'], $tooMany['sent']]);
        self::assertSame(['danger: text failedSome', 'info: text leftOut'], array_slice((array) $tooMany['messages'], 0, 2));
        self::assertNotContains('info: text together', (array) $tooMany['messages']);

        // No place left: the first one, for the picture alone
        self::assertSame(['[a-]', [], [null, null]], [((array) self::scenario('severalFull')['shown'])[0] ?? null, self::scenario('severalFull')['posts'], self::scenario('severalFull')['told']]);
        self::assertSame(['info: text onlyFirst', 'success: downloaded'], self::scenario('severalFull')['messages']);
        self::assertContains('info: text full', (array) self::scenario('addedFull')['messages']);

        // An event's own result takes no photos, the picture still does
        $notMine = self::scenario('severalNotMine');
        self::assertSame([['[a]', 'b', 'c', 'd', 'e', '/mine!'], [], null, false], [$notMine['shown'], $notMine['posts'], $notMine['told'], $notMine['note']]);
        $broken = self::scenario('severalBroken');
        self::assertSame([['[/mine!]'], null, false, ['danger: text failedSome']], [$broken['shown'], $broken['told'], $broken['waits'], $broken['messages']]);
    }

    public function testEachPhotoHasItsChoiceAndOneThatFailsStopsNoOther(): void
    {
        $choice = self::scenario('severalChoice');
        self::assertSame([['[a+]', 'b-', 'c+', '/1!', '/2!'], 'joins 2', 'text keep'], $choice['off'], 'the tick switches its photo, the one in hand stays');
        self::assertSame('text keeptext onlyHere', $choice['inHand']);
        self::assertSame(['[d+]', 'a+', 'b-', 'c+', '/1!', '/2!'], $choice['full'], 'no sixth photo');
        self::assertContains('info: text full', (array) $choice['messages']);
        self::assertSame([['d-', 'a+', 'b-', 'c+', '[/1!]', '/2!'], 'joins 2', true], $choice['told'], 'also told with another photo in hand');
        self::assertSame('photo', $choice['opens'], 'the line leads to the photos');
        self::assertSame(['a', 'c'], $choice['sent']);

        // The next saving sends only the one that failed
        $fails = self::scenario('severalOneFails');
        self::assertSame(['a', 'b', 'c', 'b'], $fails['sent']);
        self::assertContains('danger: text notKeptSome', (array) $fails['first']);
        self::assertContains('success: text kept', (array) $fails['messages']);

        // One the server refuses for good loses its tick and is not sent again, one it was too busy for is
        $refused = self::scenario('severalOneRefused');
        self::assertSame([['[a!]', 'b-', 'c!', '/mine!'], ['a', 'b', 'c', 'c']], [$refused['shown'], $refused['sent']]);
    }

    public function testAPhotoTakenBackDoesNotJoinTheResult(): void
    {
        $undone = self::scenario('severalUndone');
        self::assertSame([['a-', 'b-', '[/mine!]'], null], $undone['undone']);
        self::assertSame([[], ['a+', 'b-', '[/mine!]']], [$undone['posts'], $undone['after']]);

        // Those that were still coming neither
        $coming = self::scenario('undoneWhileComing');
        self::assertSame([['[a+]', '/mine!'], 'joins 2'], $coming['before']);
        self::assertSame([[['a-', 'slow-b-', '[/mine!]'], null], []], [$coming['after'], $coming['posts']]);

        self::assertSame(['a!', '[/mine!]'], self::scenario('undoneAfterSaving')['shown'], 'in the result it stays');
    }

    public function testWhoeverSavesAndLeavesGetsAllThePhotosIntoTheResult(): void
    {
        $left = self::scenario('leftAfterSaving');
        self::assertSame([['a', 'slow-b', 'slow-d'], true], [$left['sent'], $left['untouched']]);
        // Four were picked, three saved: no more is claimed
        self::assertSame(['success: downloaded', 'danger: text failedSome', 'success: kept 3'], $left['messages']);

        $without = self::scenario('leftWithoutSaving');
        self::assertSame([[], [], 1], [$without['sent'], $without['messages'], $without['opened']], 'nothing saved: nothing sent, no more photos opened');
    }

    /**
     * Snow, the sea and a night sky are as calm as a table: only a table seen on both sides of the puzzle, under one straight
     * edge, may lie under the words
     */
    public function testWordsNeverLieOnACalmPartOfThePuzzle(): void
    {
        $foot = self::scenario('calmFoot');
        self::assertSame(['wood', 'woodTurned', 'table', 'crookedTable'], array_keys(array_filter($foot, static fn(mixed $one): bool => is_array($one) && $one['wide'] === true)));

        foreach ($foot as $name => $one) {
            self::assertIsArray($one);
            self::assertLessThan(in_array($name, ['wood', 'woodTurned', 'table', 'crookedTable'], true) ? 0.31 : 0.01, $one['covered'], $name);
        }
    }

    public function testAnUprightPhotoIsLargeInAPostAndNothingGoesOverItsTop(): void
    {
        self::assertSame([['high' => 885, 'beside' => true, 'least' => true], ['high' => 885, 'beside' => true, 'least' => true]], self::scenario('upright')['besideInPost']);
        self::assertSame([true, true, true, true], self::scenario('upright')['underTheTop']);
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
