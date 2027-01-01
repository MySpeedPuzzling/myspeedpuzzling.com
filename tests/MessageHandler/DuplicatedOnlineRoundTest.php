<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Message\DuplicateCompetition;
use SpeedPuzzling\Web\Message\UpdateOnlineRoundSettings;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\OnlineDetectionMode;
use SpeedPuzzling\Web\Value\OnlineMissingPieceRule;
use SpeedPuzzling\Web\Value\OnlineUnfinishedMeasure;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * What a duplicated event does with every column of `online_round` (OnlineRound::copyTo(), docs/features/
 * online-competitions/venue-parts.md "As built: season"): the settings come along, whatever belongs to the one event does
 * not. A new column fails here until somebody has decided - in copyTo(), in this list and in the doc's table.
 */
final class DuplicatedOnlineRoundTest extends KernelTestCase
{
    /** The same in the copy */
    private const array COPIED = [
        'camera_mode', 'confirmation', 'publishes_itself', 'asks_ready', 'unofficial_days', 'join_closes', 'detection_mode',
        'video_enabled', 'participants_see_each_other', 'studio_enabled', 'recording_enabled', 'unfinished_measure',
        'missing_piece_rule', 'advance_access', 'advance_limit', 'advance_after_days', 'extra_minutes', 'calls_while_puzzling',
    ];

    /** Follows from what is copied: true when the copy allows it, whatever the first event once did */
    private const array WORKED_OUT = ['advance_ever_allowed'];

    /** The copy has its own */
    private const array ITS_OWN = ['id', 'round_id', 'enabled_at', 'enabled_by_id', 'advance_token', 'advance_from', 'calls_while_puzzling_since'];

    /** It belongs to the one event: back to nothing */
    private const array LEFT_BEHIND = ['join_open' => false, 'youtube_url' => null, 'reference_image' => null];

    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;

    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testEveryColumnIsDecidedAndWrittenDown(): void
    {
        $metadata = self::getContainer()->get(EntityManagerInterface::class)->getClassMetadata(OnlineRound::class);
        $columns = $metadata->getColumnNames();

        foreach ($metadata->getAssociationNames() as $association) {
            $columns[] = $metadata->getSingleAssociationJoinColumnName($association);
        }

        $decided = [...self::COPIED, ...self::WORKED_OUT, ...self::ITS_OWN, ...array_keys(self::LEFT_BEHIND)];
        sort($columns);
        sort($decided);

        self::assertSame($columns, $decided, 'Does a duplicated event take this column along? Decide in OnlineRound::copyTo(), here and in venue-parts.md "As built: season".');

        $doc = (string) file_get_contents(__DIR__ . '/../../docs/features/online-competitions/venue-parts.md');

        foreach ($columns as $column) {
            self::assertStringContainsString('`' . $column . '`', $doc, 'The table of venue-parts.md "As built: season"');
        }
    }

    public function testTheSettingsComeAlongAndNothingOfTheOneEvent(): void
    {
        // Every column away from its default, so a forgotten one shows
        $this->database->executeStatement(
            "UPDATE online_round SET camera_mode = 'required', confirmation = 'automatic', publishes_itself = true, asks_ready = false, unofficial_days = 21, extra_minutes = 15,
                join_open = true, join_closes = 'round_end', detection_mode = 'shadow', video_enabled = true, participants_see_each_other = true, calls_while_puzzling = 'second_screen', calls_while_puzzling_since = '2026-01-01 10:00:00',
                studio_enabled = true, recording_enabled = true, unfinished_measure = 'placed', missing_piece_rule = 'penalty_5s',
                advance_access = 'link', advance_limit = 12, advance_after_days = 7, advance_ever_allowed = true, advance_token = 'TheAddressOfTheFirst', advance_from = '2031-04-28',
                youtube_url = 'https://www.youtube.com/watch?v=first', reference_image = 'private/reference/first.jpg'
             WHERE id = :id",
            ['id' => OnlineRoundsFixture::ONLINE_ROUND_SOLO],
        );
        $this->database->executeStatement("UPDATE competition SET date_from = '2031-05-01', date_to = '2031-05-01', online_join_token = 'TheJoinLinkOfTheFirst' WHERE id = :id", ['id' => self::COMPETITION]);
        $source = $this->onlineRounds(self::COMPETITION)[0];

        $copyId = $this->duplicate(new DateTimeImmutable('2031-06-05'));

        $copies = $this->onlineRounds($copyId);
        self::assertCount(1, $copies);
        $copy = $copies[0];

        foreach (self::COPIED as $column) {
            self::assertSame($source[$column], $copy[$column], $column);
        }

        foreach (self::LEFT_BEHIND as $column => $value) {
            self::assertSame($value, $copy[$column], $column);
        }

        foreach (self::ITS_OWN as $column) {
            self::assertNotSame($source[$column] ?? null, $copy[$column], $column);
        }

        // A private address of its own, and the first day for it as far ahead as before
        self::assertIsString($copy['advance_token']);
        self::assertSame('2031-06-02', $copy['advance_from']);
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $copy['enabled_by_id']);
        self::assertTrue($copy['advance_ever_allowed']);

        // Nobody and nothing of the people: no join link, no participant, so no personal link and no entry
        self::assertNull($this->database->fetchOne('SELECT online_join_token FROM competition WHERE id = :id', ['id' => $copyId]));
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM competition_participant WHERE competition_id = :id', ['id' => $copyId]));
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM online_advance_permission p JOIN competition_round r ON r.id = p.round_id WHERE r.competition_id = :id', ['id' => $copyId]));
        // The first keeps everything
        self::assertSame($source, $this->onlineRounds(self::COMPETITION)[0]);
    }

    /**
     * The rehearsal's case (before #1102 a copy had no online timing at all): a camera round with live video and automatic
     * results, set the way its settings page sets it (UpdateOnlineRoundSettings), not by SQL - and duplicated
     */
    public function testACameraRoundWithLiveVideoAndAutomaticResultsSetOnItsPageComesAlong(): void
    {
        $this->messageBus->dispatch(new UpdateOnlineRoundSettings(
            roundId: OnlineRoundsFixture::ROUND_ONLINE_SOLO,
            detectionMode: OnlineDetectionMode::Off,
            videoEnabled: true,
            participantsSeeEachOther: true,
            studioEnabled: false,
            recordingEnabled: false,
            unfinishedMeasure: OnlineUnfinishedMeasure::PiecesLeft,
            missingPieceRule: OnlineMissingPieceRule::CompleteRequired,
            cameraMode: OnlineCameraMode::Required,
            confirmation: OnlineConfirmation::Automatic,
            publishesItself: true,
            unofficialDays: 14,
        ));
        $source = $this->onlineRounds(self::COMPETITION)[0];
        self::assertSame('required', $source['camera_mode']);
        self::assertSame('automatic', $source['confirmation']);
        self::assertTrue($source['video_enabled']);

        $copies = $this->onlineRounds($this->duplicate(new DateTimeImmutable('2031-06-05')));

        self::assertCount(1, $copies);
        self::assertSame('required', $copies[0]['camera_mode']);
        self::assertSame('automatic', $copies[0]['confirmation']);
        self::assertTrue($copies[0]['video_enabled']);
        self::assertTrue($copies[0]['participants_see_each_other']);
        self::assertTrue($copies[0]['publishes_itself']);
        self::assertSame(14, $copies[0]['unofficial_days']);
    }

    public function testASimpleTimerRoundStaysOneAndARoundWithoutOnlineTimingStaysWithout(): void
    {
        // Solving in advance was allowed once and is off again: nobody could have used it in the copy
        $this->database->executeStatement("UPDATE online_round SET camera_mode = 'none', confirmation = 'automatic', advance_access = 'off', advance_ever_allowed = true WHERE id = :id", ['id' => OnlineRoundsFixture::ONLINE_ROUND_SOLO]);
        $this->database->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, category) VALUES (:id, :competition, 'Plain round', 45, '2031-05-02 18:00:00', 'plain-round', 'solo')",
            ['id' => Uuid::uuid7()->toString(), 'competition' => self::COMPETITION],
        );

        $copies = $this->onlineRounds($this->duplicate(new DateTimeImmutable('2031-06-05')));

        self::assertCount(1, $copies);
        self::assertSame('none', $copies[0]['camera_mode']);
        self::assertSame('automatic', $copies[0]['confirmation']);
        self::assertFalse($copies[0]['advance_ever_allowed']);
    }

    /**
     * The slide deck belongs to the event and comes along (venue-parts.md §3 "Showing something to everybody"): every
     * slide in its order, held back as it was, its picture copied to the copy's own folder - never the same file, so
     * either event deletes its deck without touching the other's. Nothing of the stage itself (what was on air) comes along
     */
    public function testTheSlideDeckComesAlongWithItsOwnFiles(): void
    {
        $filesystem = self::getContainer()->get(Filesystem::class);
        $insert = 'INSERT INTO online_slide (id, competition_id, position, not_before_start, path, bytes, width, height, added_at) VALUES (gen_uuid_v7(), :c, :p, :held, :path, :bytes, 1280, 720, :at)';

        foreach ([[0, false, 'welcome'], [1, true, 'puzzle'], [2, false, 'gone']] as [$position, $held, $name]) {
            $path = 'private/online-slides/' . self::COMPETITION . '/' . $name . '.jpg';
            $this->database->executeStatement($insert, ['c' => self::COMPETITION, 'p' => $position, 'held' => $held ? 'true' : 'false', 'path' => $path, 'bytes' => 100 + $position, 'at' => '2026-10-01 10:00:00']);

            if ($name !== 'gone') {
                $filesystem->write($path, 'jpeg of ' . $name);
            }
        }

        $copyId = $this->duplicate(new DateTimeImmutable('2031-06-05'));

        $slides = $this->database->fetchAllAssociative('SELECT * FROM online_slide WHERE competition_id = :c ORDER BY position', ['c' => $copyId]);
        self::assertSame([[0, false, 100], [1, true, 101]], array_map(static fn (array $slide): array => [$slide['position'], $slide['not_before_start'], $slide['bytes']], $slides), 'a slide whose picture is gone stays behind');

        foreach ($slides as $index => $slide) {
            self::assertIsString($slide['path']);
            self::assertStringStartsWith('private/online-slides/' . $copyId . '/', $slide['path']);
            self::assertSame('jpeg of ' . ['welcome', 'puzzle'][$index], $filesystem->read($slide['path']));
        }

        self::assertSame(3, $this->database->fetchOne('SELECT COUNT(*) FROM online_slide WHERE competition_id = :c', ['c' => self::COMPETITION]), 'the first keeps its deck');
        self::assertTrue($filesystem->fileExists('private/online-slides/' . self::COMPETITION . '/welcome.jpg'));
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM online_stage WHERE competition_id = :c', ['c' => $copyId]));
    }

    /**
     * The Stage's switches come along (venue-parts.md §3 "As built: A0"), never the broadcast's program link
     */
    public function testTheStageSwitchesComeAlongWithoutTheProgramLink(): void
    {
        $this->database->executeStatement(
            "INSERT INTO online_stage_settings (id, competition_id, spectators_allowed, broadcast_enabled, stage_screen_share, broadcast_enabled_at, program_token_hash, program_token_created_at, changed_at) VALUES (gen_uuid_v7(), :c, true, true, false, '2026-10-01 10:00:00', :hash, '2026-10-01 10:00:00', '2026-10-01 10:00:00')",
            ['c' => self::COMPETITION, 'hash' => str_repeat('b', 64)],
        );

        $copyId = $this->duplicate(new DateTimeImmutable('2026-11-14'));

        $copy = $this->database->fetchAssociative('SELECT spectators_allowed, broadcast_enabled, stage_screen_share, program_token_hash FROM online_stage_settings WHERE competition_id = :c', ['c' => $copyId]);
        self::assertSame(['spectators_allowed' => true, 'broadcast_enabled' => true, 'stage_screen_share' => false, 'program_token_hash' => null], $copy);
    }

    /**
     * A lounge closed before the event began was not wanted: closed in the copy too, on the day its rounds moved to. A
     * second day's lounge, closed once a round had started, was the end of that evening: open in the copy, its chat as set
     */
    public function testALoungeClosedBeforeTheEventStaysClosedAndOneClosedDuringItOpensAgain(): void
    {
        $this->database->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, category, timezone, stopwatch_status, stopwatch_started_at, stopwatch_first_started_at)
             VALUES (:id, :competition, 'Second day', 45, '2026-11-05 18:00:00', 'second-day', 'solo', 'Europe/Prague', 'running', '2026-11-05 18:03:00', '2026-11-05 18:03:00')",
            ['id' => $secondDay = Uuid::uuid7()->toString(), 'competition' => self::COMPETITION],
        );
        $this->database->executeStatement(
            "INSERT INTO online_round (id, round_id, enabled_at, detection_mode, video_enabled, participants_see_each_other, studio_enabled, recording_enabled, unfinished_measure, missing_piece_rule)
             SELECT gen_uuid_v7(), :round, enabled_at, detection_mode, video_enabled, participants_see_each_other, studio_enabled, recording_enabled, unfinished_measure, missing_piece_rule FROM online_round WHERE id = :id",
            ['round' => $secondDay, 'id' => OnlineRoundsFixture::ONLINE_ROUND_SOLO],
        );
        // The first day's planned start had passed, but nobody had started it: still closed beforehand
        $this->lounge('2026-11-04', chat: 'open', closedAt: '2026-11-04 18:20:00');
        $this->lounge('2026-11-05', chat: 'slow', closedAt: '2026-11-05 20:00:00');

        $copyId = $this->duplicate(new DateTimeImmutable('2031-06-05'));

        $lounges = $this->database->fetchAllAssociativeIndexed('SELECT scope, chat, closed_at IS NOT NULL AS closed, kept_open FROM online_lounge WHERE competition_id = :id ORDER BY scope', ['id' => $copyId]);
        self::assertSame([
            'hall:' . $copyId . ':2031-06-05' => ['chat' => 'open', 'closed' => true, 'kept_open' => false],
            'hall:' . $copyId . ':2031-06-06' => ['chat' => 'slow', 'closed' => false, 'kept_open' => false],
        ], $lounges);
        self::assertSame(2, $this->database->fetchOne('SELECT COUNT(*) FROM online_lounge WHERE competition_id = :id AND closed_at IS NOT NULL', ['id' => self::COMPETITION]), 'the first keeps its own');
    }

    /**
     * No door of its own = the venue's door, whatever it is later: the copy must not freeze today's
     */
    public function testAnEventWithoutItsOwnDoorGivesACopyWithoutOne(): void
    {
        self::assertNull($this->database->fetchOne('SELECT online_door FROM competition WHERE id = :id', ['id' => self::COMPETITION]));

        $copyId = $this->duplicate(new DateTimeImmutable('2031-06-05'));

        self::assertSame(['online_door' => null], $this->database->fetchAssociative('SELECT online_door FROM competition WHERE id = :id', ['id' => $copyId]));
    }

    public function testALoungeNobodyChangedOrOnlyReopenedLeavesNothingInTheCopy(): void
    {
        $this->lounge('2026-11-04', chat: 'open', closedAt: null, keptOpen: true);

        $copyId = $this->duplicate(new DateTimeImmutable('2031-06-05'));

        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM online_lounge WHERE competition_id = :id', ['id' => $copyId]));
    }

    private function lounge(string $day, string $chat, null|string $closedAt, bool $keptOpen = false): void
    {
        $this->database->executeStatement(
            'INSERT INTO online_lounge (id, competition_id, scope, chat, hands_forced, closed_at, kept_open) VALUES (gen_uuid_v7(), :c, :scope, :chat, false, :closed, :kept)',
            ['c' => self::COMPETITION, 'scope' => 'hall:' . self::COMPETITION . ':' . $day, 'chat' => $chat, 'closed' => $closedAt, 'kept' => $keptOpen ? 'true' : 'false'],
        );
    }

    private function duplicate(DateTimeImmutable $dateFrom): string
    {
        $this->database->executeStatement(
            'INSERT INTO competition_maintainer (competition_id, player_id) VALUES (:competition, :player)',
            ['competition' => self::COMPETITION, 'player' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
        $copyId = Uuid::uuid7();
        $this->messageBus->dispatch(new DuplicateCompetition(
            newCompetitionId: $copyId,
            sourceCompetitionId: self::COMPETITION,
            actingPlayerId: PlayerFixture::PLAYER_WITH_STRIPE,
            dateFrom: $dateFrom,
        ));

        return $copyId->toString();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function onlineRounds(string $competitionId): array
    {
        return $this->database->fetchAllAssociative(
            'SELECT online_round.* FROM online_round JOIN competition_round r ON r.id = online_round.round_id WHERE r.competition_id = :id ORDER BY r.starts_at',
            ['id' => $competitionId],
        );
    }
}
