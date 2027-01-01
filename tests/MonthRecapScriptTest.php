<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The month recap in a browser (docs/features/month-recap.md): it opens whatever pictures are missing, says only what the
 * server sent, and every way out works on its own platform (tests/month-recap-harness.mjs runs the real scripts).
 */
final class MonthRecapScriptTest extends TestCase
{
    /** @var null|array<string, array<string, mixed>> */
    private static null|array $results = null;

    public function testEveryMonthOpensWithAReadySet(): void
    {
        $opened = self::scenario('months')['opened'];
        self::assertSame(
            [
                'one' => ['cover', 'favourite', 'receipt'],
                'oneWithPhoto' => ['cover', 'favourite', 'words'],
                'two' => ['cover', 'favourite', 'receipt'],
                'eight' => ['cover', 'numbers', 'favourite', 'tough'],
                'noPicture' => ['cover', 'numbers'],
            ],
            is_array($opened) ? array_map(static fn (mixed $month): mixed => is_array($month) ? $month['pages'] : null, $opened) : null,
        );

        foreach ((array) $opened as $name => $month) {
            self::assertIsArray($month);
            self::assertSame([false, false, false, 0], [$month['loading'], $month['broken'], $month['fallback'], $month['reported']], (string) $name);
        }
    }

    public function testTheButtonsSayTheirLastWordBeforeThePicturesAreHere(): void
    {
        // Told, the main button's words and icon, "This page", the apps' "Save"
        $rows = [
            'computer' => [true, 'save 4', 'bi bi-download', true],
            'phone' => [true, 'share 4', 'bi bi-share', true],
            'app' => [true, 'share 4', 'bi bi-share', false, true],
            'appWithoutSave' => [true, 'share 4', 'bi bi-share', false, false],
        ];

        foreach ($rows as $name => $row) {
            $seen = self::scenario('actions')[$name];
            self::assertIsArray($seen);
            self::assertIsArray($seen['opening']);
            self::assertIsArray($seen['opened']);
            self::assertSame([true, ...$row], array_slice($seen['opening'], 0, count($row) + 1), $name);
            self::assertSame([false, ...$row], array_slice($seen['opened'], 0, count($row) + 1), $name);
            self::assertSame(4, $seen['pages'], $name);
        }

        // Only a picture that fails can still take a page away: another number, the same buttons
        $row = static fn (string $words): array => [true, $words, 'bi bi-download', true, true];
        self::assertSame(
            [
                'one' => [$row('save 3'), $row('save 2')],
                'two' => [$row('save 3'), $row('save 2')],
                'three' => [$row('save 4'), $row('save 2')],
                'eight' => [$row('save 4'), $row('save 4')],
            ],
            self::scenario('actions')['failed'],
        );
    }

    public function testNoPageHasAWordOfItsOwn(): void
    {
        self::assertSame([], self::scenario('everyPage')['strange'], 'a word the server did not send would be the same in every language');
        self::assertGreaterThan(100, self::scenario('everyPage')['count']);
    }

    public function testTheAddressGoesWithTheName(): void
    {
        $address = self::scenario('address');
        self::assertSame([true, false, false], [$address['named'], $address['unnamed'], $address['old']]);
    }

    public function testAPictureThatDoesNotComeIsNoneOfItsBusiness(): void
    {
        $pictures = self::scenario('pictures');
        self::assertIsArray($pictures['withoutOne']);
        self::assertSame(['c0', 'c2', 'c3', 'c4', 'c5', 'c6', 'c7'], $pictures['withoutOne']['covers']);
        self::assertSame(0, $pictures['withoutOne']['reported']);
        self::assertSame(['c1', 'c7'], $pictures['tough'], 'the slowest for its pieces, of the pictures that came');
        self::assertSame(['cover', 'numbers', 'favourite'], $pictures['relaxed'], 'one time is not a comparison');
        self::assertSame([true, false], [$pictures['before'], $pictures['opened']]);
        self::assertSame(8, $pictures['small'], 'each asked for once');
        self::assertLessThan(8, $pictures['large'], 'the large ones only for the pages that show them large');

        self::assertGreaterThan(4, self::scenario('atOnce')['large']);
        self::assertSame(4, self::scenario('atOnce')['most'], 'each is a request our server works on');

        $broken = self::scenario('noCanvas');
        self::assertSame([true, false, true, 1], [$broken['broken'], $broken['loading'], $broken['fallback'], $broken['reported']], 'a browser that can not draw is led to Statistics');
    }

    public function testEveryChangeIsObeyedAndTakenBack(): void
    {
        $changes = self::scenario('changes');
        self::assertSame(['cover', 'numbers', 'moments', 'favourite', 'words'], $changes['set']);
        self::assertSame(['c0', 'c1', 'c4'], $changes['pictures']);
        self::assertNull($changes['undone']);
        self::assertSame([true, 0], [$changes['words'], $changes['markup']], 'own words are drawn, never markup');
        self::assertSame(['numbers', 'cover', 'moments', 'favourite', 'words'], $changes['moved']);
        self::assertSame(['numbers', 'cover', 'receipt', 'moments', 'favourite', 'words'], $changes['added']);
        self::assertSame(1, $changes['left'], 'one page stays');
        self::assertContains('info: keepPage', (array) $changes['kept']);
        self::assertSame(['cover', 'numbers', 'favourite', 'tough'], $changes['first']);
        self::assertTrue($changes['nameGone']);
        self::assertFalse(self::scenario('private')['name'], 'a private player\'s name only when they ask for it');
    }

    public function testWordsStayOnThePageTheyWereWrittenOn(): void
    {
        $typing = self::scenario('typing');
        self::assertTrue($typing['kept'], 'a picture that comes never takes the field from under a finger');
        self::assertSame([1, true, true, ''], $typing['left'], 'the next page has a field of its own, empty and not yet tapped');
        self::assertSame(['one more', 'two', null, null], $typing['texts']);
    }

    public function testMyTimesOffMeansNone(): void
    {
        $times = self::scenario('timesOff');
        self::assertGreaterThan(6, $times['on'], 'with them on they are seen');
        self::assertSame([], $times['off']);
        self::assertSame(['puzzles', 'pieces', 'days', 'streak', 'firsts', 'bests'], $times['offered']);
    }

    public function testThePagesWaitForTheirOwnPicturesOnly(): void
    {
        $slow = self::scenario('slow');
        self::assertGreaterThan(0, $slow['unused']);
        self::assertSame([true, 1, 'save 4'], $slow['others'], 'the rest of the month is still on its way');
        self::assertSame([0, 'loading'], $slow['waiting']);
        self::assertSame([1, 'save 4', ['success: downloaded'], false], $slow['without'], 'after the longest wait without it');
        self::assertSame([2, true], $slow['whole'], 'made anew once it is here');
        self::assertSame([1, true, 'save 4'], $slow['inTime']);
    }

    public function testTheNewestPagesGoOut(): void
    {
        $typed = self::scenario('typedAndShared');
        self::assertSame(4, $typed['ahead'], 'the pages were made ahead of the tap');
        self::assertSame([[4, true]], $typed['went'], 'a word written in the moment of the tap is on them');

        $changed = self::scenario('changedWhileWaiting');
        self::assertSame([1, true, 0, []], $changed['typed'], 'one wait for all the changes, and no number of them is a failure');
        self::assertSame([1, 0, 'save 5'], $changed['then'], 'the new pages do not wait for a picture of the old ones');
    }

    public function testNoPageGoesOutBroken(): void
    {
        $without = self::scenario('without');
        self::assertSame([0, ['wall'], ['myspeedpuzzling-2026-12-01-wall.jpg'], ['success: downloaded'], 0], $without['wall']);
        self::assertSame([['c2'], ['c4']], $without['chosen'], 'the chosen picture did not come: the one the page shows by itself');
    }

    public function testTheFavouriteIsNotTheOneThatFoughtBack(): void
    {
        $favourite = self::scenario('favourite');
        self::assertSame([['c4', 'c3'], ['c5', 'c3'], ['c3', 'c1']], [$favourite['another'], $favourite['twice'], $favourite['other']]);
    }

    public function testTheServerIsToldAgainOnlyWhenItDidNotKeepIt(): void
    {
        self::assertSame([1, 2], self::out('told', 'kept', 'refused'));
    }

    public function testAMonthFullOfPuzzlesFillsTheWall(): void
    {
        $walls = array_diff_key(self::scenario('fullWall'), ['failures' => true]);
        self::assertCount(12, $walls, 'four looks in three shapes');
        self::assertSame(array_fill_keys(array_keys($walls), 120), $walls, 'every picture stands on the page, large enough to be seen');
    }

    public function testEveryBrowserHasItsWayOut(): void
    {
        $files = ['myspeedpuzzling-2026-12-01-cover.jpg', 'myspeedpuzzling-2026-12-02-numbers.jpg', 'myspeedpuzzling-2026-12-03-favourite.jpg', 'myspeedpuzzling-2026-12-04-tough.jpg'];
        $told = [['/shared', 'token']];
        self::assertSame(['share 4', [$files], [], $told, ['success: stays']], self::out('phone', 'main', 'shared', 'downloads', 'posts', 'messages'));
        self::assertSame([[], [], ['info: ready']], self::out('phoneTooLate', 'downloads', 'posts', 'messages'));
        self::assertSame([[], [], []], self::out('phoneChangedTheirMind', 'downloads', 'posts', 'messages'));
        self::assertSame(['save 4', [], ['myspeedpuzzling-2026-12.zip', $files[0]], $told], self::out('computer', 'main', 'shared', 'downloads', 'posts'));
        self::assertSame([[], [], ['danger: failed']], self::out('noBlob', 'downloads', 'posts', 'messages'));

        // One file any computer opens, the pages in their order
        $zip = tempnam(sys_get_temp_dir(), 'month');
        self::assertIsString($zip);
        $content = self::scenario('computer')['zip'];
        self::assertIsString($content);
        file_put_contents($zip, base64_decode($content, true));
        $archive = new \ZipArchive();
        self::assertTrue($archive->open($zip, \ZipArchive::CHECKCONS));
        self::assertSame($files, array_map($archive->getNameIndex(...), range(0, $archive->count() - 1)));
        self::assertSame('picture', $archive->getFromIndex(3));
        $archive->close();
        unlink($zip);
    }

    public function testTheCardIsWholeWithoutItsLetters(): void
    {
        $card = self::scenario('card');
        self::assertSame([true, true], $card['drawn']);
        self::assertSame([true, false], $card['bare'], 'no picture at all: the letters in one colour');
        self::assertSame([true, true, true], $card['without'], 'the lazy part did not come: the title and its link stay');
        self::assertSame([true, [['/hidden', 'token']], ['info: hidden']], $card['hidden']);
        self::assertSame([false, ['danger: failed']], $card['notKept'], 'a × the server did not keep is not shown as kept, and said');
        self::assertSame([true, true], $card['shared'], 'the month shared in the editor over Home: its card goes, another month\'s stays');
    }

    /** docs/features/mobile-apps/share-studio.md: an app from 1.2.0 takes every page at once and says what came of it */
    public function testAnAppTakesAllThePagesAndSaysWhatCameOfThem(): void
    {
        $told = [['/shared', 'token']];
        $app = static fn (string $name): array => self::out('app-' . $name, 'asked', 'posts', 'messages', 'told', 'busy');
        $shared = [['share', 4, 'image/jpeg']];

        self::assertSame(['share 4', false, true], self::out('app-completed', 'main', 'one', 'save'), 'all of them, saved or shared');
        self::assertSame([0, false], self::scenario('app-completed')['open'], 'the window is open: nothing is known yet, the button is free');
        self::assertSame([$shared, $told, ['success: stays'], true, false], $app('completed'), 'the card leaves Home: where the month stays');
        self::assertSame([$shared, [], [], false, false], $app('cancelled'), 'they changed their mind: the card stays, not a word');
        self::assertSame([$shared, [], [], false, false], $app('android'), 'Android never says what came of it: the card stays, not a word');
        self::assertSame([$shared, [], ['danger: failed'], false, false], $app('failed'));
        self::assertSame([$shared, [], ['danger: failed'], false, false], $app('silent'));
        self::assertSame([[], [], ['danger: failed'], false, false], $app('refused'));
        self::assertSame([[['save', 4, 'image/jpeg']], $told, ['success: saved 4'], true, false], $app('saved'));
        self::assertSame([[['save', 4, 'image/jpeg']], [], ['danger: denied'], false, false], $app('denied'));
        self::assertFalse(self::scenario('app-cannotSave')['save'], 'a phone that cannot save offers no Save');
    }

    /** The app holds one batch: two at once would both be refused */
    public function testASecondWayOutWaitsForTheFirst(): void
    {
        $saved = ['success: saved 4'];

        foreach (['shareThenSave' => [['share', 'save'], 2, $saved], 'saveThenShare' => [['save', 'share'], 2, $saved], 'failedThenSave' => [['share', 'save'], 2, ['danger: failed', ...$saved]], 'silentThenSave' => [['share', 'save'], 1, ['danger: failed', ...$saved]], 'silentSaveThenShare' => [['save', 'share'], 1, []]] as $name => [$expected, $before, $messages]) {
            $scenario = self::scenario('app-' . $name);
            self::assertSame([$expected, $before, $messages, false, true], [array_column((array) $scenario['asked'], 0), $scenario['before'], $scenario['messages'], $scenario['mixed'], $scenario['free']], $name);
        }

        self::assertSame([['share', 4, 'image/jpeg']], self::scenario('app-afterLeft')['asked'], 'the editor before it was left without an answer');
    }

    /**
     * @return list<mixed>
     */
    private static function out(string $name, string ...$keys): array
    {
        return array_values(array_map(static fn (string $key): mixed => self::scenario($name)[$key], $keys));
    }

    /**
     * @return array<string, mixed>
     */
    private static function scenario(string $name): array
    {
        if (self::$results === null) {
            $node = new ExecutableFinder()->find('node');
            self::assertNotNull($node, 'This test runs the real scripts in Node.js.');
            $process = new Process([$node, __DIR__ . '/month-recap-harness.mjs'], timeout: 60);
            $process->mustRun();
            /** @var array<string, array<string, mixed>> $results */
            $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::$results = $results;
        }

        self::assertSame([], self::$results[$name]['failures'], $name);

        return self::$results[$name];
    }
}
