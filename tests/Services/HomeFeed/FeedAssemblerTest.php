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
use SpeedPuzzling\Web\Services\HomeFeed\FeedAssembler;
use SpeedPuzzling\Web\Value\FeedEventKind;
use SpeedPuzzling\Web\Value\FeedFacts;
use SpeedPuzzling\Web\Value\FeedWeight;

/**
 * The hour budget of Home's feed (D-volume, D-singletons): own and followed finishes and rare moments always their own
 * card; at most 2 best of everyone, 1 group, exactly one "N more" with every other leftover - a weak finish never gets a
 * card of its own; relax solves are never "fastest".
 */
final class FeedAssemblerTest extends TestCase
{
    private const string VIEWER = '018d0000-0000-0000-0000-0000000000f1';
    private const string FOLLOWED = '018d0000-0000-0000-0000-0000000000f2';

    public function testABusyHourStaysWithinItsBudget(): void
    {
        $rows = [];

        // 30 plain finishes of 30 people, 3 of them on one puzzle
        for ($i = 0; $i < 30; $i++) {
            $rows[] = self::row(minute: 59 - $i, actor: sprintf('018d0000-0000-0000-0000-%012d', 100 + $i), puzzle: $i < 3 ? 'shared' : 'p' . $i);
        }

        $rows[] = self::row(minute: 50, actor: self::FOLLOWED);
        $rows[] = self::row(minute: 40, actor: self::VIEWER);
        $rows[] = self::row(minute: 30, actor: '018d0000-0000-0000-0000-0000000000a1', weight: FeedWeight::BIG);
        $rows[] = self::row(minute: 29, actor: '018d0000-0000-0000-0000-0000000000a2', weight: FeedWeight::BIG);
        $rows[] = self::row(minute: 28, actor: '018d0000-0000-0000-0000-0000000000a3', weight: FeedWeight::BIG);
        $rows[] = self::row(minute: 10, actor: '018d0000-0000-0000-0000-0000000000a4', weight: FeedWeight::RARE, facts: new FeedFacts(nthResult: 500));
        usort($rows, static fn (FeedRow $a, FeedRow $b): int => $b->occurredAt <=> $a->occurredAt);

        $cards = (new FeedAssembler())->hour('2026-10-14 11', $rows, self::VIEWER, [self::FOLLOWED], new FeedPreferences());
        $byType = array_count_values(array_map(static fn (FeedCard $card): string => $card->type . ':' . $card->reason, $cards));

        self::assertSame(1, $byType['finish:own'] ?? 0);
        self::assertSame(1, $byType['finish:followed'] ?? 0);
        self::assertSame(1, $byType['finish:rare'] ?? 0);
        self::assertSame(2, $byType['finish:best'] ?? 0, 'At most 2 best of everyone');
        self::assertSame(1, $byType['puzzle_group:'] ?? 0, 'One group (≥ 3 people on one puzzle)');
        self::assertSame(1, $byType['more:'] ?? 0, 'Exactly one "N more"');
        self::assertCount(7, $cards);

        // Every row is somewhere, once
        $shown = 0;

        foreach ($cards as $card) {
            $shown += $card->row !== null ? 1 : count($card->rows);
        }

        self::assertSame(count($rows), $shown);
    }

    public function testASingleWeakFinishIsAOneRowMoreCardNeverItsOwn(): void
    {
        $cards = (new FeedAssembler())->hour('2026-10-14 11', [self::row(minute: 5, actor: '018d0000-0000-0000-0000-0000000000b1')], null, [], new FeedPreferences());

        self::assertCount(1, $cards);
        self::assertSame(FeedCard::MORE, $cards[0]->type);
    }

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

    public function testTheSeenMarkerSitsWhereTheViewerLeftOff(): void
    {
        $assembler = new FeedAssembler();
        $rows = [self::row(minute: 50, actor: self::VIEWER), self::row(minute: 20, actor: self::VIEWER)];
        $cards = $assembler->hour('2026-10-14 11', $rows, self::VIEWER, [], new FeedPreferences());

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

    /**
     * @param list<string> $photos
     */
    private static function row(int $minute, string $actor, string $puzzle = 'p', int $weight = FeedWeight::PLAIN, null|FeedFacts $facts = null, null|int $seconds = 3600, array $photos = []): FeedRow
    {
        return new FeedRow(
            id: Uuid::uuid7()->toString(),
            kind: FeedEventKind::Finish,
            occurredAt: new DateTimeImmutable(sprintf('2026-10-14 11:%02d:00', $minute), new DateTimeZone('UTC')),
            weight: $weight,
            facts: $facts ?? new FeedFacts(relax: $seconds === null),
            actorId: $actor,
            actor: new FeedMember($actor, 'Name', 'code', null, 'cz', false),
            participantIds: [$actor],
            piecesCount: 1000,
            puzzleId: $puzzle,
            puzzleName: 'Puzzle ' . $puzzle,
            timeId: Uuid::uuid7()->toString(),
            seconds: $seconds,
            puzzlingType: 'solo',
            photos: $photos,
        );
    }
}
