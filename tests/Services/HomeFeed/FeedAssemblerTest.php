<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\HomeFeed;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\HomeFeed\FeedCard;
use SpeedPuzzling\Web\Results\HomeFeed\FeedMember;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPreferences;
use SpeedPuzzling\Web\Results\HomeFeed\FeedRow;
use SpeedPuzzling\Web\Results\HomeFeed\FeedViewerSets;
use SpeedPuzzling\Web\Services\HomeFeed\FeedAssembler;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Value\FeedChip;
use SpeedPuzzling\Web\Value\FeedEventKind;
use SpeedPuzzling\Web\Value\FeedFacts;
use SpeedPuzzling\Web\Value\FeedMoment;
use SpeedPuzzling\Web\Value\FeedWeight;

/**
 * Home's feed cards outside the All chip's plan (the plan: FeedPlannerTest): relax solves are never "fastest", a photo
 * earns a card unless "Finish photos" is off, the one caught-up marker, a group's rows per player and per puzzle.
 */
final class FeedAssemblerTest extends TestCase
{
    private const string VIEWER = '018d0000-0000-0000-0000-0000000000f1';

    public function testRelaxIsNeverFastestAndPhotosEarnACard(): void
    {
        $relax = self::row(minute: 5, actor: '018d0000-0000-0000-0000-0000000000c1', seconds: null);
        $timed = self::row(minute: 4, actor: '018d0000-0000-0000-0000-0000000000c2', seconds: 4000);
        $card = new FeedCard(type: FeedCard::MORE, domId: 'x', at: $relax->occurredAt, rows: [$relax, $timed]);
        self::assertSame($timed, $card->fastest());

        $photo = self::row(minute: 6, actor: '018d0000-0000-0000-0000-0000000000c3', photos: ['p.jpg']);
        self::assertSame(FeedWeight::CARD, FeedAssembler::effectiveWeight($photo, new FeedPreferences()));
        self::assertSame(FeedWeight::PLAIN, FeedAssembler::effectiveWeight($photo, new FeedPreferences(kinds: ['photos' => false])));
    }

    public function testARecordWithRecordsOffIsAPlainFinish(): void
    {
        $record = self::row(minute: 1, actor: '018d0000-0000-0000-0000-0000000000d1', weight: FeedWeight::RARE, facts: new FeedFacts(rank: 1, of: 40, puzzleRecord: true));

        self::assertSame(FeedWeight::RARE, FeedAssembler::effectiveWeight($record, new FeedPreferences()));
        self::assertSame(FeedWeight::PLAIN, FeedAssembler::effectiveWeight($record, new FeedPreferences(kinds: ['records' => false])));
    }

    #[DataProvider('provideMoments')]
    public function testWhichFinishIsABigMoment(null|FeedMoment $expected, FeedRow $row, FeedPreferences $preferences = new FeedPreferences()): void
    {
        self::assertSame($expected, FeedAssembler::momentOf($row, $preferences));
    }

    /**
     * @return iterable<string, array{0: null|FeedMoment, 1: FeedRow, 2?: FeedPreferences}>
     */
    public static function provideMoments(): iterable
    {
        $actor = '018d0000-0000-0000-0000-0000000000d1';
        $record = new FeedFacts(rank: 1, of: 10, puzzleRecord: true, recordPrevious: 3700);
        $best = new FeedFacts(rank: 40, of: 90, pbPrevious: 4000);
        $recordsOff = new FeedPreferences(kinds: ['records' => false]);

        yield 'the fastest of ten' => [FeedMoment::Record, self::row(1, $actor, facts: $record)];
        yield 'the fastest of nine' => [null, self::row(1, $actor, facts: new FeedFacts(rank: 1, of: 9, puzzleRecord: true))];
        yield 'a tie with the record' => [null, self::row(1, $actor, facts: new FeedFacts(rank: 1, of: 40))];
        yield 'the record holder again, slower (an older row)' => [null, self::row(1, $actor, facts: new FeedFacts(rank: 1, of: 40, puzzleRecord: true, prevBestSeconds: 3500))];
        yield 'their own record beaten' => [FeedMoment::Record, self::row(1, $actor, facts: new FeedFacts(rank: 1, of: 40, puzzleRecord: true, prevBestSeconds: 3700))];
        yield 'a personal best' => [FeedMoment::PersonalBest, self::row(1, $actor, facts: $best)];
        yield 'both: the record leads' => [FeedMoment::Record, self::row(1, $actor, facts: new FeedFacts(rank: 1, of: 40, puzzleRecord: true, pbPrevious: 4000))];
        yield 'beat their own time on the puzzle only' => [null, self::row(1, $actor, facts: new FeedFacts(rank: 5, of: 40, ownBestPrevious: 4000))];
        yield 'second of many' => [null, self::row(1, $actor, facts: new FeedFacts(rank: 2, of: 400))];
        yield 'a milestone alone' => [null, self::row(1, $actor, facts: new FeedFacts(nthResult: 100))];
        yield 'a relax solve' => [null, self::row(1, $actor, seconds: null, facts: $best)];
        yield 'a record without a picture (the low card)' => [FeedMoment::Record, self::row(1, $actor, facts: $record, image: null)];
        yield 'a record with photos' => [null, self::row(1, $actor, facts: $record, photos: ['p.jpg'])];
        yield 'a record with Records off' => [null, self::row(1, $actor, facts: $record), $recordsOff];
        yield 'a personal best with Records off' => [null, self::row(1, $actor, facts: $best), $recordsOff];
        yield 'a pair' => [FeedMoment::Record, self::row(1, $actor, facts: $record, type: 'duo')];
    }

    public function testEveryChipsCardsHaveTheirMomentAndTheViewersOwnTime(): void
    {
        $other = '018d0000-0000-0000-0000-0000000000d1';
        $sets = new FeedViewerSets(['italy' => 2472]);
        $rows = [
            self::row(30, $other, 'italy', facts: new FeedFacts(pbPrevious: 4000)),
            self::row(20, $other, 'other'),
            self::row(10, self::VIEWER, 'italy'),
        ];
        $assembler = new FeedAssembler();

        $cards = $assembler->plain($rows, self::VIEWER, [], FeedChip::Records, new FeedPreferences(), $sets);
        self::assertSame([FeedMoment::PersonalBest, null, null], array_map(static fn (FeedCard $card): null|FeedMoment => $card->moment, $cards));
        // On somebody else's finish of a puzzle the viewer solved - never on their own
        self::assertSame([['viewer_seconds' => 2472], [], []], array_map(static fn (FeedCard $card): array => $card->extra, $cards));

        $guest = $assembler->plain($rows, null, [], FeedChip::Records, new FeedPreferences(), new FeedViewerSets());
        self::assertSame([[], [], []], array_map(static fn (FeedCard $card): array => $card->extra, $guest));
        self::assertSame(FeedMoment::PersonalBest, $guest[0]->moment);
    }

    public function testASessionOfOnePuzzleSaysTheViewersOwnTimeToo(): void
    {
        $other = '018d0000-0000-0000-0000-0000000000d1';
        $sets = new FeedViewerSets(['italy' => 2472, 'other' => 3000]);
        $again = [self::row(30, $other, 'italy'), self::row(20, $other, 'italy'), self::row(10, $other, 'italy')];

        self::assertSame(['viewer_seconds' => 2472], FeedAssembler::viewerSecondsOfSession($again, self::VIEWER, $sets));
        self::assertSame([], FeedAssembler::viewerSecondsOfSession($again, null, $sets));
        // Two puzzles have no one time to compare; a session the viewer took part in is their own
        self::assertSame([], FeedAssembler::viewerSecondsOfSession([...$again, self::row(5, $other, 'other')], self::VIEWER, $sets));
        self::assertSame([], FeedAssembler::viewerSecondsOfSession([...$again, self::row(5, $other, 'italy', with: self::VIEWER)], self::VIEWER, $sets));
    }

    public function testTheSeenMarkerSitsWhereTheViewerLeftOff(): void
    {
        $assembler = new FeedAssembler();
        $rows = [self::row(minute: 50, actor: self::VIEWER), self::row(minute: 20, actor: self::VIEWER)];
        $cards = array_map(static fn (FeedRow $row): FeedCard => new FeedCard(type: FeedCard::FINISH, domId: 'feed-card-' . $row->id, at: $row->occurredAt, row: $row, reason: FeedCard::REASON_OWN), $rows);

        $placed = $assembler->placeSeenMarker($cards, new DateTimeImmutable('2026-10-14 11:30:00', new DateTimeZone('UTC')));
        self::assertSame([FeedCard::FINISH, FeedCard::CAUGHT_UP, FeedCard::FINISH], array_map(static fn (FeedCard $card): string => $card->type, $placed['cards']));
        self::assertTrue($placed['settled']);

        // Nothing new above it: no marker on top of the first page - and none later either
        $top = $assembler->placeSeenMarker($cards, new DateTimeImmutable('2026-10-14 11:55:00', new DateTimeZone('UTC')));
        self::assertSame($cards, $top['cards']);
        self::assertTrue($top['settled']);

        // A next page whose first card is at or under the mark (the pages before were all newer): on top of it
        $next = $assembler->placeSeenMarker($cards, new DateTimeImmutable('2026-10-14 11:55:00', new DateTimeZone('UTC')), firstPage: false);
        self::assertSame([FeedCard::CAUGHT_UP, FeedCard::FINISH, FeedCard::FINISH], array_map(static fn (FeedCard $card): string => $card->type, $next['cards']));

        // The mark is under every card of this page: not yet
        $later = $assembler->placeSeenMarker($cards, new DateTimeImmutable('2026-10-14 11:05:00', new DateTimeZone('UTC')));
        self::assertSame($cards, $later['cards']);
        self::assertFalse($later['settled']);
    }

    public function testOnePuzzleFinishedSeveralTimesIsOneRowWithItsTimesBestFirst(): void
    {
        $card = new FeedCard(type: FeedCard::BUSY, domId: 'feed-busy', at: new DateTimeImmutable('2026-10-14 11:00:00'), rows: [
            self::row(50, 'sharon', 'italy', seconds: 437),
            self::row(40, 'sharon', 'other', seconds: 900),
            self::row(30, 'sharon', 'italy', seconds: 396),
            self::row(20, 'sharon', 'italy', seconds: null),
            self::row(10, 'sharon', 'italy', seconds: 614),
        ]);

        $puzzles = $card->puzzles();

        self::assertCount(2, $puzzles);
        self::assertSame('italy', $puzzles[0]['row']->puzzleId);
        // The best first, a relax finish (no time) last
        self::assertSame([396, 437, 614, null], array_map(static fn (FeedRow $row): null|int => $row->seconds, $puzzles[0]['rows']));
        self::assertSame('other', $puzzles[1]['row']->puzzleId);
        // One player's four finishes of one puzzle are one person, never "4 puzzlers"
        self::assertSame(1, $card->peopleCount());
    }

    public function testASessionOfOnePuzzleIsAboutItsFastestResultAndHasNothingToOpen(): void
    {
        $rows = [
            self::row(50, 'sharon', 'italy', seconds: 437),
            self::row(40, 'sharon', 'italy', seconds: 396),
            self::row(30, 'sharon', 'italy', seconds: null),
            self::row(20, 'sharon', 'italy', seconds: 614),
        ];
        $card = static fn (string $type, array $rows): FeedCard => new FeedCard(type: $type, domId: 'feed-busy', at: new DateTimeImmutable('2026-10-14 11:00:00'), rows: $rows);

        $again = $card(FeedCard::BUSY, $rows);
        self::assertTrue($again->isOnePuzzleAgain());
        self::assertFalse($again->opensLater(), 'Its times are on the card, no frame asks for them');
        self::assertSame($rows[1], $again->result());

        self::assertSame([396, 437, 614, null], array_map(static fn (FeedRow $row): null|int => $row->seconds, $again->timesShown()));
        // Five all stand there, of six four and "+2" - never "+1"
        $times = static fn (int $count): array => array_map(static fn (int $minute): FeedRow => self::row($minute, 'sharon', 'italy'), range(1, $count));
        self::assertCount(5, $card(FeedCard::BUSY, $times(5))->timesShown());
        self::assertCount(4, $card(FeedCard::BUSY, $times(6))->timesShown());

        // Two puzzles are a session with a list; several people on one puzzle are a puzzle group
        $mixed = $card(FeedCard::BUSY, [...$rows, self::row(10, 'sharon', 'other')]);
        self::assertFalse($mixed->isOnePuzzleAgain());
        self::assertTrue($mixed->opensLater());
        self::assertNull($mixed->result());
        self::assertFalse($card(FeedCard::PUZZLE_GROUP, $rows)->isOnePuzzleAgain());
    }

    public function testASessionOfOnePuzzleNamesThePairOnlyWhenThePairDidEveryOne(): void
    {
        $card = static fn (FeedRow ...$rows): FeedCard => new FeedCard(type: FeedCard::BUSY, domId: 'feed-busy', at: new DateTimeImmutable('2026-10-14 11:00:00'), rows: array_values($rows));
        $names = static fn (FeedCard $card): array => array_map(static fn (FeedMember $member): null|string => $member->playerId, $card->sessionPeople());

        self::assertSame(['sharon', 'pia'], $names($card(self::row(50, 'sharon', with: 'pia'), self::row(40, 'sharon', with: 'pia'), self::row(30, 'sharon', with: 'pia'))));
        self::assertSame(['sharon'], $names($card(self::row(50, 'sharon', with: 'pia'), self::row(40, 'sharon'), self::row(30, 'sharon', with: 'pia'))));
        self::assertSame(['sharon'], $names($card(self::row(50, 'sharon', with: 'pia'), self::row(40, 'sharon', with: 'ciara'), self::row(30, 'sharon', with: 'pia'))));
        self::assertSame(['sharon'], $names($card(self::row(50, 'sharon'), self::row(40, 'sharon'), self::row(30, 'sharon'))));
    }

    public function testAGroupsRowsArePerPlayerInTheOrderOfTheirLatestFinish(): void
    {
        $private = new FeedRow(
            id: Uuid::uuid7()->toString(),
            kind: FeedEventKind::Finish,
            occurredAt: new DateTimeImmutable('2026-10-14 11:20:00', new DateTimeZone('UTC')),
            weight: FeedWeight::PLAIN,
            facts: new FeedFacts(),
            actorId: 'hidden',
            actor: FeedMember::masked(),
            participantIds: ['hidden'],
            piecesCount: 500,
        );
        // Newest first, as the assembler hands them over
        $card = new FeedCard(type: FeedCard::MORE, domId: 'feed-more', at: new DateTimeImmutable('2026-10-14 11:00:00'), rows: [
            self::row(50, 'pia', 'a'),
            self::row(45, 'ciara', 'b'),
            self::row(40, 'pia', 'c'),
            $private,
            self::row(10, 'pia', 'd'),
        ]);

        $blocks = $card->byPlayer();

        self::assertCount(3, $blocks);
        self::assertSame('pia', $blocks[0]['member']?->playerId);
        self::assertSame(['Puzzle a', 'Puzzle c', 'Puzzle d'], array_map(static fn (FeedRow $row): null|string => $row->puzzleName, $blocks[0]['rows']));
        self::assertSame('ciara', $blocks[1]['member']?->playerId);
        // A masked finish is a block of its own, never grouped (it has no id to group by)
        self::assertNull($blocks[2]['member']?->playerId);
        self::assertSame(3, $card->puzzlerCount());
    }

    public function testAPuzzleGroupOpensFastestFirstWithRelaxFinishesLast(): void
    {
        // Newest first, as the assembler hands them over
        $card = new FeedCard(type: FeedCard::PUZZLE_GROUP, domId: 'feed-group', at: new DateTimeImmutable('2026-10-14 11:00:00'), rows: [
            self::row(50, 'pia', seconds: 4795),
            self::row(45, 'ciara', seconds: null),
            self::row(40, 'vane', seconds: 2154),
            self::row(35, 'kristy', seconds: 4200),
            self::row(30, 'ann', seconds: 2154),
        ]);

        self::assertSame(
            ['ann', 'vane', 'kristy', 'pia', 'ciara'],
            array_map(static fn (FeedRow $row): null|string => $row->actorId, $card->rowsFastestFirst()),
            'fastest first, an equal time by the earlier finish, relax last',
        );
    }

    /**
     * @param list<string> $photos
     */
    private static function row(int $minute, string $actor, string $puzzle = 'p', int $weight = FeedWeight::PLAIN, null|FeedFacts $facts = null, null|int $seconds = 3600, array $photos = [], null|string $image = 'puzzle.jpg', string $type = 'solo', null|string $with = null): FeedRow
    {
        return new FeedRow(
            id: Uuid::uuid7()->toString(),
            kind: FeedEventKind::Finish,
            occurredAt: new DateTimeImmutable(sprintf('2026-10-14 11:%02d:00', $minute), new DateTimeZone('UTC')),
            weight: $weight,
            facts: $facts ?? new FeedFacts(relax: $seconds === null),
            actorId: $actor,
            actor: new FeedMember($actor, 'Name', 'code', null, 'cz', false),
            participantIds: $with === null ? [$actor] : [$actor, $with],
            piecesCount: 1000,
            puzzleId: $puzzle,
            puzzleName: 'Puzzle ' . $puzzle,
            puzzleImage: $image,
            timeId: Uuid::uuid7()->toString(),
            seconds: $seconds,
            puzzlingType: $with === null ? $type : 'duo',
            members: $with === null ? [] : [new FeedMember($actor, 'Name', 'code', null, 'cz', false), new FeedMember($with, 'Name', 'code', null, 'cz', false)],
            photos: $photos,
        );
    }
}
