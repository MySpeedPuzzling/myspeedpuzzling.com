<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Home's feed in the browser (tests/home-feed-new-items-harness.mjs, the real Stimulus):
 * - "↑ N new" (docs/features/home-feed/ranking.md; Jan 2026-12-09: "I clicked and nothing displayed because the
 *   algorithm put it under the post that was on 1st position"): the new cards go on the very top, tinted for 1.5 s, the
 *   list below keeps its order, a card a merged session replaces leaves;
 * - infinite scroll (Jan 2026-12-09: "going to the end does not load more" - the controller called a fetchText() that
 *   did not exist): the sentinel near the viewport loads the next page, then the one after; a failed page shows its
 *   "Show more" for a retry;
 * - a chip whose list does not come: the rows of the chip before never stand under it.
 */
final class HomeFeedNewItemsScriptTest extends TestCase
{
    public function testNewItemsGoOnTopEvenAboveALiftedFollowedCard(): void
    {
        $result = $this->harness([]);

        self::assertSame(['feed-card-new-1', 'feed-busy-new-2', 'feed-card-followed', 'feed-card-old-1', 'feed-card-old-2'], $result['ids']);
        self::assertSame(['feed-card-new-1', 'feed-busy-new-2'], $result['highlighted']);
        self::assertSame([], $result['highlightedLater'], 'The tint goes after 1.5 s');
        self::assertSame('TOP2', $result['top']);
        self::assertSame(['smooth'], $result['scrolls']);
        /** @var list<string> $fetched */
        $fetched = $result['fetched'];
        self::assertStringContainsString('after=TOP1', $fetched[0]);
    }

    public function testAMergedSessionTakesItsOldCardsOffTheList(): void
    {
        $result = $this->harness(['replaces' => ['feed-card-old-1', 'feed-busy-old-1'], 'reducedMotion' => true]);

        self::assertSame(['feed-card-new-1', 'feed-busy-new-2', 'feed-card-followed', 'feed-card-old-2'], $result['ids']);
        self::assertSame(['instant'], $result['scrolls'], 'Reduced motion: no smooth scroll');
    }

    public function testShownAgainAsksForTheNewCountOnce(): void
    {
        $result = $this->harness(['shownAgain' => true]);

        self::assertSame('visible', $result['visibility']);
        // visibilitychange + msp:shown-again + the morph's msp:page-refreshed arrive together (refresh_coalesce.js)
        self::assertSame(1, $result['asked']);
    }

    public function testScrollingToTheEndLoadsTheNextPagesOneAfterAnother(): void
    {
        $result = $this->harness(['scroll' => true]);

        self::assertSame(['/en/hub/feed?chip=all&cursor=C2&page=2'], $result['observedAtConnect'], 'The sentinel is watched from the start');
        /** @var array{ids: list<string>, fetched: list<string>, observed: list<string>} $first */
        $first = $result['afterFirst'];
        self::assertSame(['/en/hub/feed?chip=all&cursor=C2&page=2'], $first['fetched']);
        self::assertSame(['feed-card-followed', 'feed-card-old-1', 'feed-card-old-2', 'feed-card-p2-1', 'feed-card-p2-2'], $first['ids']);
        self::assertSame(['/en/hub/feed?chip=all&cursor=C3&page=3'], $first['observed'], 'The new page\'s sentinel is watched');
        /** @var array{ids: list<string>, fetched: list<string>, sentinels: int} $second */
        $second = $result['afterSecond'];
        self::assertSame('/en/hub/feed?chip=all&cursor=C3&page=3', $second['fetched'][1]);
        self::assertCount(7, $second['ids']);
        self::assertSame(1, $second['sentinels']);
    }

    public function testAFailedPageShowsItsShowMore(): void
    {
        $result = $this->harness(['scroll' => true, 'failNext' => true]);

        self::assertSame(['manual' => 'true', 'button' => 'btn btn-outline-primary hf-show-more', 'skeleton' => false, 'room' => true], $result['failed']);
    }

    /**
     * The grey shapes used to stay for as long as the server took
     */
    public function testAPageWithoutAnAnswerShowsItsShowMoreAfterFifteenSeconds(): void
    {
        $result = $this->harness(['scroll' => true, 'silentNext' => true]);

        self::assertSame(['manual' => 'false', 'skeleton' => true, 'shown' => true], $result['waiting']);
        self::assertSame(['manual' => 'true', 'button' => 'btn btn-outline-primary hf-show-more', 'skeleton' => false, 'room' => true], $result['failed']);
    }

    public function testAnotherChipDropsThePageOnItsWayAndTheNewListLoadsItsOwn(): void
    {
        $result = $this->harness(['scroll' => true, 'otherChip' => true]);

        self::assertTrue($result['dropped']);
        self::assertSame(['feed-card-photo-1'], $result['ids']);
        self::assertSame(['/en/hub/feed?chip=photos&cursor=P2&page=2'], $result['observed'], 'The new list\'s end is watched');
        self::assertSame([
            '/en/hub/feed?chip=all&cursor=C2&page=2',
            'https://msp.test/en/hub/feed?chip=photos&seen=done',
            '/en/hub/feed?chip=photos&cursor=P2&page=2',
        ], $result['fetched']);
        self::assertSame(['feed-card-photo-1', 'feed-card-p2-1', 'feed-card-p2-2'], $result['then'], 'The new list does not wait for the old one\'s page');
        self::assertSame('false', $result['isBusy']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, null|string, int, bool}>
     */
    public static function tapsOnShowMore(): iterable
    {
        yield 'the cards come' => [['failNext' => true, 'tapped' => 'comes'], null, 2, true];
        yield 'after fifteen seconds of nothing the cards come' => [['silentNext' => true, 'tapped' => 'comes'], null, 2, true];
        yield 'it fails again' => [['failNext' => true, 'tapped' => 'fails'], 'This did not load.Try again', 2, false];
        yield 'no answer, then "Try again"' => [['failNext' => true, 'tapped' => 'silent'], 'This takes longer than usual.Try again', 3, true];
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('tapsOnShowMore')]
    public function testATappedShowMoreHasTheRingAndTheWordsOfEveryOther(array $input, null|string $says, int $asked, bool $come): void
    {
        /** @var array{ring: bool, limits: int, says: null|string, asked: int, end: array{ids: list<string>, asked: int, words: int, ring: int, room: bool}} $tapped */
        $tapped = $this->harness(['scroll' => true] + $input)['tapped'];

        self::assertTrue($tapped['ring']);
        self::assertSame(0, $tapped['limits'], 'Who tapped is told after ten seconds, the question goes on.');
        self::assertSame(2, $tapped['asked'], 'A second tap asks nothing.');
        self::assertSame($says, $tapped['says']);
        self::assertSame($asked, $tapped['end']['asked']);
        self::assertSame(0, $tapped['end']['ring']);
        self::assertCount($come ? 5 : 3, $tapped['end']['ids']);
        self::assertSame($come ? 0 : 1, $tapped['end']['words']);
        self::assertSame(!$come, $tapped['end']['room'], 'The place keeps its height until the cards come.');
    }

    public function testAListThatDoesNotComeNeverLeavesTheRowsOfAnotherChip(): void
    {
        /**
         * @var array<string, array{
         *     rows: list<string>, words: null|string, chip: string, said: list<string>, errors: list<string>, busy: bool,
         *     address?: string, watched?: int, polled?: int, sameLine?: bool, focus?: null|string, pill?: bool, works?: bool, stays?: bool, asked?: list<string>,
         * }> $states
         */
        $states = $this->harness(['lostList' => true]);
        $words = 'This did not load.Try again';
        $seen = static fn (string $state): array => array_intersect_key($states[$state], ['rows' => 1, 'words' => 1, 'chip' => 1, 'said' => 1, 'errors' => 1, 'busy' => 1]);
        $is = static fn (string $chip, array $rows, null|string $words = null, array $said = [], array $errors = []): array => [
            'rows' => $rows, 'words' => $words, 'chip' => $chip, 'said' => $said, 'errors' => $errors, 'busy' => false,
        ];

        self::assertSame($is('photos', [], $words), $seen('lost'), 'No connection: the words, and nothing for Sentry.');
        self::assertSame('?chip=photos', $states['lost']['address'] ?? null, 'The chosen chip stays chosen.');
        self::assertSame(0, $states['lost']['watched'] ?? null, 'The end of the list before is gone.');
        self::assertSame(0, $states['lost']['polled'] ?? null, 'No "N new" above the words.');

        self::assertSame($is('photos', [], $words) + ['asked' => ['photos']], $states['askedAgain']);
        self::assertSame($is('photos', [], $words), $seen('again503'));
        self::assertTrue($states['again503']['sameLine'] ?? null, 'Failed again: the line does not blink.');
        self::assertSame('ls-again', $states['again503']['focus'] ?? null);
        self::assertSame($is('photos', ['photo-1']), $seen('comes'));
        self::assertSame('feed', $states['comes']['focus'] ?? null, 'The focus is not lost with the pressed button.');

        self::assertSame($is('photos', ['photo-1']), $seen('olderFails'), 'The latest tap wins.');
        self::assertSame($is('photos', ['photo-1']), $seen('olderRefused'));

        self::assertSame($is('photos', ['photo-1'], said: ['This did not load.']), $seen('sameChip'), 'Rows that are right stay.');
        self::assertSame($is('photos', ['photo-1'], said: ['This did not load.']), $seen('pill'));
        self::assertTrue($states['pill']['pill'] ?? null, 'The pill stays for another tap.');

        self::assertSame($is('photos', ['photo-1'], said: ['This did not load.']) + ['pill' => true], $states['silentPill'], 'Fifteen seconds without an answer are a failure.');
        self::assertSame($is('all', [], $words), $states['silentChip']);

        foreach (['cardLost' => '/fewer', 'undoLost' => '/undo', 'card503' => '/fewer', 'undo503' => '/undo'] as $state => $address) {
            self::assertSame($is('photos', ['photo-1'], said: ['Check if it worked.']) + ['asked' => [$address], 'works' => true, 'stays' => true], $states[$state], $state);
        }

        self::assertSame($is('all', [], $words, errors: ['Not loaded (404)']), $seen('notFound'), 'A wrong address is still reported.');
        self::assertCount(1, $states['scriptError']['errors'], 'An error of the script is still reported.');
        self::assertNull($states['scriptError']['words']);

        self::assertSame($is('photos', ['photo-1']) + ['asked' => []], $states['backToAGoodList']);
        self::assertSame($is('all', []) + ['asked' => []], $states['preview']);
        self::assertSame($is('all', []) + ['asked' => ['all']], $states['backToTheWords'], 'A kept copy asks again, its old words are gone.');
        self::assertSame($is('all', ['all-1']), $states['backAndThere']);
        self::assertSame(['photos'], $states['backInBetween']['asked'] ?? null, 'Left before the rows came: asked again.');
        self::assertSame($is('photos', ['photo-1']), $states['backInBetweenThere']);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function harness(array $input): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/home-feed-new-items-harness.mjs']);
        $process->setInput(json_encode((object) $input, JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var array<string, mixed> $result */
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $result;
    }
}
