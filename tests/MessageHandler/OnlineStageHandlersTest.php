<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Exceptions\OnlineStageRefused;
use SpeedPuzzling\Web\Message\AddOnlineSlides;
use SpeedPuzzling\Web\Message\ArrangeOnlineSlides;
use SpeedPuzzling\Web\Message\ChangeOnlineStageSettings;
use SpeedPuzzling\Web\Message\RegenerateProgramToken;
use SpeedPuzzling\Web\Message\HoldOnlineSlide;
use SpeedPuzzling\Web\Message\PruneOnlineSlides;
use SpeedPuzzling\Web\Message\RecordOnlineSlides;
use SpeedPuzzling\Web\Message\RemoveOnlineSlide;
use SpeedPuzzling\Web\Message\SetOnlineStage;
use SpeedPuzzling\Web\MessageHandler\RecordOnlineSlidesHandler;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\EventsPageFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\StageAct;
use SpeedPuzzling\Web\Value\StageKind;
use SpeedPuzzling\Web\Value\StageRefusal;
use SpeedPuzzling\Web\Value\StageSwitch;
use SpeedPuzzling\Web\Value\StageSwitches;
use SpeedPuzzling\Web\Value\StageScene;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The stage's writes (docs/features/online-competitions/venue-parts.md §3): two hosts' clicks never fight (a click on an
 * older state is refused), a held-back slide never goes on air before the day's start, one screen at a time, Next / Back
 * through the deck, the slides' limit, order, removal and their 30 days.
 */
final class OnlineStageHandlersTest extends KernelTestCase
{
    private const string HOST = PlayerFixture::PLAYER_ADMIN;
    private const string CO_HOST = PlayerFixture::PLAYER_REGULAR;
    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;

    private Connection $connection;
    private MessageBusInterface $bus;
    private string $scope;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->bus = self::getContainer()->get(MessageBusInterface::class);
        // The round starts in an hour (TestClock 12:00 UTC)
        $this->connection->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 13:00:00', stopwatch_status = NULL, stopwatch_started_at = NULL, stopwatch_stopped_at = NULL WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $this->scope = LiveVideoScope::hall(self::getContainer()->get(CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO))->value;
    }

    /**
     * The Broadcast's scenes and Go live (venue-parts.md §3 "As built: A0" - only the Broadcast has them, only while it
     * is on)
     */
    public function testAClickOnAnOlderStateIsRefusedAndChangesNothing(): void
    {
        self::assertSame(StageRefusal::BroadcastOff, $this->refusal(StageAct::GoLive, 0, kind: StageKind::Broadcast));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM online_stage'), 'a refused act makes no row');
        $this->switches(new StageSwitches(broadcastEnabled: true));

        self::assertNull($this->refusal(StageAct::GoLive, 0, kind: StageKind::Broadcast));
        self::assertSame(1, $this->version());

        // The other host clicked on the state before: refused, the stage stays as the first host left it
        self::assertSame(StageRefusal::Outdated, $this->refusal(StageAct::Scene, 0, scene: StageScene::Break, player: self::CO_HOST, kind: StageKind::Broadcast));
        self::assertSame(['scene' => 'host', 'live' => true, 'version' => 1], $this->stageRow());

        self::assertNull($this->refusal(StageAct::Scene, 1, scene: StageScene::Break, player: self::CO_HOST, kind: StageKind::Broadcast));
        self::assertSame(['scene' => 'break', 'live' => true, 'version' => 2], $this->stageRow());

        // Off air
        self::assertNull($this->refusal(StageAct::OffAir, 2, kind: StageKind::Broadcast));
        self::assertFalse($this->stageRow()['live']);
        self::assertSame('broadcast', $this->string('SELECT kind FROM online_stage'));
    }

    /**
     * The Stage has no scenes and no Go live: joining is going on air. Its rows and the Broadcast's of the same day never
     * meet
     */
    public function testTheStageRefusesScenesAndGoLiveAndKeepsItsOwnRow(): void
    {
        $this->switches(new StageSwitches(broadcastEnabled: true));

        foreach ([StageAct::Scene, StageAct::GoLive, StageAct::OffAir] as $act) {
            self::assertSame(StageRefusal::SceneRetired, $this->refusal($act, 0, scene: StageScene::Break), $act->value);
        }

        self::assertSame(0, $this->int('SELECT COUNT(*) FROM online_stage'));

        self::assertNull($this->refusal(StageAct::Join, 0));
        self::assertNull($this->refusal(StageAct::GoLive, 0, kind: StageKind::Broadcast));
        self::assertSame(
            [['kind' => 'broadcast', 'live' => true], ['kind' => 'stage', 'live' => false]],
            $this->connection->fetchAllAssociative('SELECT kind, live FROM online_stage ORDER BY kind'),
            'the Stage never stores live: it is derived from who joined and is there',
        );
    }

    /**
     * Slide off (the Stage's, after a slide): the call again; the slide stays chosen for Next / Back
     */
    public function testSlideOffShowsTheCallAgain(): void
    {
        $slide = $this->slide(0, false);
        self::assertNull($this->refusal(StageAct::Slide, 0, slideId: $slide));
        self::assertSame('presentation', $this->stageRow()['scene']);

        self::assertNull($this->refusal(StageAct::SlideOff, 1));
        self::assertSame(['scene' => 'host', 'live' => false, 'version' => 2], $this->stageRow());
        self::assertSame($slide, $this->shownSlide());
    }

    /**
     * A commentator's seat goes on the Broadcast only - a seat of that day, not removed; never on the Stage
     */
    public function testASeatGoesOnTheBroadcastOnly(): void
    {
        $this->switches(new StageSwitches(broadcastEnabled: true));
        $seat = $this->seat('2026-10-14');
        $otherDay = $this->seat('2026-10-15');

        self::assertSame(StageRefusal::NotForThisStage, $this->refusalOf(new SetOnlineStage(self::COMPETITION, $this->scope, self::HOST, StageAct::SeatOn, 0, seatId: $seat)));
        self::assertSame(StageRefusal::NotForThisStage, $this->refusalOf(new SetOnlineStage(self::COMPETITION, $this->scope, self::HOST, StageAct::SeatOn, 0, kind: StageKind::Broadcast, seatId: $otherDay)));
        self::assertSame(StageRefusal::NotForThisStage, $this->refusalOf(new SetOnlineStage(self::COMPETITION, $this->scope, self::HOST, StageAct::SeatOn, 0, kind: StageKind::Broadcast, seatId: 'not-a-seat')));

        self::assertNull($this->refusalOf(new SetOnlineStage(self::COMPETITION, $this->scope, self::HOST, StageAct::SeatOn, 0, kind: StageKind::Broadcast, seatId: $seat)));
        self::assertSame([$seat], $this->onAir());
        self::assertNull($this->refusalOf(new SetOnlineStage(self::COMPETITION, $this->scope, self::HOST, StageAct::SeatOff, 1, kind: StageKind::Broadcast, seatId: $seat)));
        self::assertSame([], $this->onAir());
    }

    /**
     * The switches: made on the first change, Broadcast on records since when, off drops the program link; Screen share
     * off takes a screen on the Stage off at once. The program link comes only while the Broadcast is on
     */
    public function testTheSwitchesAndTheProgramLink(): void
    {
        self::assertSame(StageRefusal::BroadcastOff, $this->refusalOf(new RegenerateProgramToken(self::COMPETITION, self::HOST, str_repeat('a', 64))));

        $this->switches(new StageSwitches(broadcastEnabled: true, stageScreenShare: true));
        $settings = $this->connection->fetchAssociative('SELECT broadcast_enabled, stage_screen_share, spectators_allowed, broadcast_enabled_at, changed_by_id FROM online_stage_settings');
        self::assertIsArray($settings);
        self::assertSame([true, true, false, self::HOST], [(bool) $settings['broadcast_enabled'], (bool) $settings['stage_screen_share'], (bool) $settings['spectators_allowed'], $settings['changed_by_id']]);
        self::assertNotNull($settings['broadcast_enabled_at']);

        self::assertNull($this->refusalOf(new RegenerateProgramToken(self::COMPETITION, self::HOST, str_repeat('a', 64))));
        self::assertSame(str_repeat('a', 64), $this->string('SELECT program_token_hash FROM online_stage_settings'));

        self::assertNull($this->refusal(StageAct::Share, 0));
        self::assertNotNull($this->connection->fetchOne('SELECT screen FROM online_stage'));

        $this->switches(StageSwitches::allOff());
        self::assertNull($this->connection->fetchOne('SELECT program_token_hash FROM online_stage_settings'), 'Broadcast off: the program link is dead');
        self::assertNull($this->connection->fetchOne('SELECT screen FROM online_stage'), 'Screen share off: the screen leaves the Stage');
        self::assertSame(StageRefusal::ScreenShareOff, $this->refusal(StageAct::Share, 1));
        self::assertSame(1, $this->int('SELECT COUNT(*) FROM online_stage_settings'), 'one row per event');

        // Two hosts, two switches, pages opened before either change: each change names its own switch only - both stay
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->bus->dispatch(new ChangeOnlineStageSettings(self::COMPETITION, self::HOST, StageSwitch::Spectators, true));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->bus->dispatch(new ChangeOnlineStageSettings(self::COMPETITION, self::CO_HOST, StageSwitch::ScreenShare, true));
        $both = $this->connection->fetchAssociative('SELECT spectators_allowed, broadcast_enabled, stage_screen_share FROM online_stage_settings');
        self::assertSame(['spectators_allowed' => true, 'broadcast_enabled' => false, 'stage_screen_share' => true], $both);
    }

    public function testJoiningPutsTheHostFirstAndLeavingTakesThemOff(): void
    {
        self::assertNull($this->refusal(StageAct::Join, 0));
        self::assertNull($this->refusal(StageAct::Join, 1, player: self::CO_HOST));
        self::assertSame([self::CO_HOST, self::HOST], $this->onAir(), 'who joins last speaks');

        self::assertNull($this->refusal(StageAct::Leave, 2, player: self::CO_HOST));
        self::assertSame([self::HOST], $this->onAir());
    }

    public function testAHeldBackSlideWaitsForEveryRoundOfTheDayToStart(): void
    {
        [$open, $held] = [$this->slide(0, false), $this->slide(1, true)];

        self::assertSame(StageRefusal::NotBeforeStart, $this->refusal(StageAct::Slide, 0, slideId: $held));
        self::assertNull($this->refusal(StageAct::Slide, 0, slideId: $open), 'a refused click writes nothing, not even the stage');
        // Next from the open slide would be the held one: refused too
        self::assertSame(StageRefusal::NotBeforeStart, $this->refusal(StageAct::Next, 1));
        self::assertSame($open, $this->shownSlide());

        $this->connection->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 11:50:00', stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::assertNull($this->refusal(StageAct::Next, 1));
        self::assertSame($held, $this->shownSlide());
        // At the end Next stays, Back goes one back
        self::assertNull($this->refusal(StageAct::Next, 2));
        self::assertSame($held, $this->shownSlide());
        self::assertNull($this->refusal(StageAct::Back, 3));
        self::assertSame($open, $this->shownSlide());
    }

    /**
     * Jan's rule (2026-12-19, kept 2026-12-21): a held-back slide goes on air on a day once the **first online round of
     * that day** has started - the stage is the day's. On a two-day event day 1's start frees it on day 1 (also while a
     * later round of day 1 waits), and on day 2 it waits for day 2's own first start
     */
    public function testAHeldBackSlideIsFreeOnADayOnceItsFirstRoundStarted(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $first = $entityManager->find(CompetitionRound::class, OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::assertNotNull($first);
        $later = new CompetitionRound(id: Uuid::uuid7(), competition: $first->competition, name: 'Day 1, later', minutesLimit: 60, startsAt: new DateTimeImmutable('2026-10-14 15:00:00'));
        $tomorrow = new CompetitionRound(id: Uuid::uuid7(), competition: $first->competition, name: 'Day 2', minutesLimit: 60, startsAt: new DateTimeImmutable('2026-10-15 13:00:00'));

        foreach ([$later, $tomorrow] as $round) {
            $entityManager->persist($round);
            $entityManager->persist(new OnlineRound(Uuid::uuid7(), $round, new DateTimeImmutable('2026-10-07 12:00:00'), null));
        }

        $entityManager->flush();
        $entityManager->clear();
        $dayTwo = LiveVideoScope::hall($tomorrow)->value;
        self::assertNotSame($this->scope, $dayTwo);
        $onDayTwo = fn (string $slideId): null|StageRefusal => $this->refusalOf(new SetOnlineStage(self::COMPETITION, $dayTwo, self::HOST, StageAct::Slide, 0, null, $slideId));

        $held = $this->slide(0, true);
        self::assertSame(StageRefusal::NotBeforeStart, $this->refusal(StageAct::Slide, 0, slideId: $held), 'nothing of day 1 has started');

        // Day 1's first round runs, its later one waits
        $this->connection->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 11:50:00', stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::assertNull($this->refusal(StageAct::Slide, 0, slideId: $held), 'day 1 has started');
        self::assertSame(StageRefusal::NotBeforeStart, $onDayTwo($held), 'day 2 has not');

        // The next day, its round running
        /** @var ClockInterface $clock the test kernel's MockClock */
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(MockClock::class, $clock);
        $clock->modify('2026-10-15 13:30:00');
        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-15 13:00:00' WHERE id = :id",
            ['id' => $tomorrow->id->toString()],
        );
        self::assertNull($onDayTwo($held), 'day 2 has started');
    }

    public function testAStaleOrderNeverUnholdsASlideAnotherHostHeld(): void
    {
        [$first, $secret] = [$this->slide(0, false), $this->slide(1, false)];

        // Host A holds the secret slide; host B, on a view from before that, moves it up
        $this->bus->dispatch(new HoldOnlineSlide(self::COMPETITION, self::HOST, $secret, true));
        $this->bus->dispatch(new ArrangeOnlineSlides(self::COMPETITION, self::HOST, [$secret, $first]));

        self::assertSame([$secret, 1], [$this->string('SELECT id FROM online_slide ORDER BY position LIMIT 1'), $this->int('SELECT COUNT(*) FROM online_slide WHERE id = :id AND not_before_start', ['id' => $secret])]);
        self::assertSame(StageRefusal::NotBeforeStart, $this->refusal(StageAct::Slide, 0, slideId: $secret), 'Show still waits for the start');

        // Taking the mark off is the same one-slide act; another event's or an unknown id changes nothing
        $this->bus->dispatch(new HoldOnlineSlide(self::COMPETITION, self::HOST, $secret, false));
        $this->bus->dispatch(new HoldOnlineSlide('018d0000-0000-0000-0000-000000000999', self::HOST, $first, true));
        $this->bus->dispatch(new HoldOnlineSlide(self::COMPETITION, self::HOST, 'not-an-id', true));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM online_slide WHERE not_before_start'));
    }

    public function testOneScreenAtATimeUnlessTheHostTakesItOver(): void
    {
        self::assertSame(StageRefusal::ScreenShareOff, $this->refusal(StageAct::Share, 0), 'the Stage shares a screen only with its switch on');
        $this->switches(new StageSwitches(stageScreenShare: true));
        self::assertNull($this->refusal(StageAct::Share, 0));
        self::assertSame(StageRefusal::ScreenTaken, $this->refusal(StageAct::Share, 1, player: self::CO_HOST));
        self::assertNull($this->refusal(StageAct::Share, 1, player: self::CO_HOST, replace: true));
        self::assertEquals(['kind' => 'host', 'id' => self::CO_HOST], json_decode($this->string('SELECT screen FROM online_stage'), true));
        self::assertNull($this->refusal(StageAct::StopShare, 2));
        self::assertNull($this->connection->fetchOne('SELECT screen FROM online_stage'));
    }

    public function testSlidesKeepTheirLimitOrderAndGoOffTheStageWhenRemoved(): void
    {
        $slides = [];

        for ($i = 0; $i < RecordOnlineSlidesHandler::MAX_SLIDES - 1; $i++) {
            $slides[] = ['id' => Uuid::uuid7()->toString(), 'path' => "private/online-slides/test/{$i}.jpg", 'bytes' => 10, 'width' => 16, 'height' => 9];
        }

        $this->bus->dispatch(new RecordOnlineSlides(self::COMPETITION, self::HOST, $slides));
        // A resend of the same ids adds nothing
        $this->bus->dispatch(new RecordOnlineSlides(self::COMPETITION, self::HOST, [$slides[0]]));
        self::assertSame(RecordOnlineSlidesHandler::MAX_SLIDES - 1, $this->slideCount());

        $two = [['id' => Uuid::uuid7()->toString(), 'path' => 'private/online-slides/test/a.jpg', 'bytes' => 1, 'width' => 1, 'height' => 1], ['id' => Uuid::uuid7()->toString(), 'path' => 'private/online-slides/test/b.jpg', 'bytes' => 1, 'width' => 1, 'height' => 1]];
        self::assertSame(StageRefusal::TooManySlides, $this->refusalOf(new RecordOnlineSlides(self::COMPETITION, self::HOST, $two)));
        self::assertSame(RecordOnlineSlidesHandler::MAX_SLIDES - 1, $this->slideCount(), 'all or nothing');

        // The last one first, held back
        $last = $slides[array_key_last($slides)]['id'];
        $this->bus->dispatch(new ArrangeOnlineSlides(self::COMPETITION, self::HOST, [$last]));
        $this->bus->dispatch(new HoldOnlineSlide(self::COMPETITION, self::HOST, $last, true));
        self::assertSame([$last, 1], [$this->connection->fetchOne('SELECT id FROM online_slide ORDER BY position LIMIT 1'), $this->int('SELECT COUNT(*) FROM online_slide WHERE not_before_start')]);

        // On air, then removed: off the stage at once, a new number
        self::assertNull($this->refusal(StageAct::Slide, 0, slideId: $slides[0]['id']));
        $this->bus->dispatch(new RemoveOnlineSlide(self::COMPETITION, self::HOST, $slides[0]['id']));
        self::assertNull($this->shownSlide());
        self::assertSame(2, $this->version());
    }

    public function testAnUploadNobodyRecordsLeavesNoFile(): void
    {
        $filesystem = self::getContainer()->get(Filesystem::class);
        $before = iterator_to_array($filesystem->listContents('private/online-slides', true)->map(static fn ($item): string => $item->path()));
        $picture = tempnam(sys_get_temp_dir(), 'slide_') . '.jpg';
        $image = imagecreatetruecolor(64, 36);
        assert($image !== false);
        imagejpeg($image, $picture);

        $this->bus->dispatch(new AddOnlineSlides(self::COMPETITION, self::HOST, [new UploadedFile($picture, 'slide.jpg', 'image/jpeg', null, true)], [Uuid::uuid7()->toString()]));
        self::assertSame(1, $this->slideCount());
        $path = $this->string('SELECT path FROM online_slide');
        self::assertStringStartsWith('private/online-slides/' . strtolower(self::COMPETITION) . '/', $path);
        self::assertTrue($filesystem->fileExists($path));

        // Over the limit: refused, and the picture it stored is deleted again
        for ($i = 1; $i < RecordOnlineSlidesHandler::MAX_SLIDES; $i++) {
            $this->connection->executeStatement(
                "INSERT INTO online_slide (id, competition_id, position, not_before_start, path, bytes, width, height, added_at) VALUES (gen_uuid_v7(), :c, :p, false, 'x', 1, 1, 1, '2026-10-14 12:00:00')",
                ['c' => self::COMPETITION, 'p' => $i],
            );
        }

        imagejpeg($image, $picture);
        self::assertSame(StageRefusal::TooManySlides, $this->refusalOf(new AddOnlineSlides(self::COMPETITION, self::HOST, [new UploadedFile($picture, 'slide.jpg', 'image/jpeg', null, true)], [Uuid::uuid7()->toString()])));
        $after = iterator_to_array($filesystem->listContents('private/online-slides', true)->filter(static fn ($item): bool => $item->isFile())->map(static fn ($item): string => $item->path()));
        self::assertSame([$path], array_values(array_diff($after, $before)), 'only the recorded picture stays');
    }

    public function testARepeatedOrForeignSlideIdAddsNothingAndKeepsNoFile(): void
    {
        $filesystem = self::getContainer()->get(Filesystem::class);
        $files = static fn (): array => iterator_to_array($filesystem->listContents('private/online-slides', true)->filter(static fn ($item): bool => $item->isFile())->map(static fn ($item): string => $item->path()), false);
        $before = $files();
        $id = Uuid::uuid7()->toString();

        // The same id twice in one upload: one slide, one file
        $this->bus->dispatch(new AddOnlineSlides(self::COMPETITION, self::HOST, [$this->picture(), $this->picture()], [$id, $id]));
        self::assertSame(1, $this->slideCount());
        $kept = array_values(array_diff($files(), $before));
        self::assertCount(1, $kept);

        // A resend: nothing stored, nothing added
        $this->bus->dispatch(new AddOnlineSlides(self::COMPETITION, self::HOST, [$this->picture()], [strtoupper($id)]));
        self::assertSame([1, $kept], [$this->slideCount(), array_values(array_diff($files(), $before))]);

        // Another event's slide id: refused cleanly (never a key clash), nothing stored - also when it reaches the record
        $foreign = Uuid::uuid7()->toString();
        $this->connection->executeStatement(
            "INSERT INTO online_slide (id, competition_id, position, not_before_start, path, bytes, width, height, added_at) VALUES (:id, :c, 0, false, 'private/online-slides/other/x.jpg', 1, 1, 1, '2026-10-14 12:00:00')",
            ['id' => $foreign, 'c' => CompetitionFixture::COMPETITION_WJPC_2024],
        );
        self::assertSame(StageRefusal::SlideNotAdded, $this->refusalOf(new AddOnlineSlides(self::COMPETITION, self::HOST, [$this->picture()], [$foreign])));
        $row = static fn (string $slideId): array => ['id' => $slideId, 'path' => 'private/online-slides/test/' . $slideId . '.jpg', 'bytes' => 1, 'width' => 1, 'height' => 1];
        self::assertSame(StageRefusal::SlideNotAdded, $this->refusalOf(new RecordOnlineSlides(self::COMPETITION, self::HOST, [$row($foreign)])));
        self::assertSame([1, $kept], [$this->int('SELECT COUNT(*) FROM online_slide WHERE competition_id = :c', ['c' => self::COMPETITION]), array_values(array_diff($files(), $before))]);

        // The record answers the files of the rows it added: any other file (an id another request recorded meanwhile)
        // is the caller's to delete
        $new = Uuid::uuid7()->toString();
        $kept = $this->bus->dispatch(new RecordOnlineSlides(self::COMPETITION, self::HOST, [$row($id), $row($new), ['path' => 'twice.jpg'] + $row($new)]))->last(HandledStamp::class)?->getResult();
        self::assertSame([$row($new)['path']], $kept);
    }

    private function picture(): UploadedFile
    {
        $picture = tempnam(sys_get_temp_dir(), 'slide_') . '.jpg';
        $image = imagecreatetruecolor(64, 36);
        assert($image !== false);
        imagejpeg($image, $picture);

        return new UploadedFile($picture, 'slide.jpg', 'image/jpeg', null, true);
    }

    public function testSlidesAndStagesGoThirtyDaysAfterTheEvent(): void
    {
        $this->slide(0, false);
        self::assertNull($this->refusal(StageAct::Join, 0));

        $this->bus->dispatch(new PruneOnlineSlides());
        self::assertSame(1, $this->slideCount(), 'the event is not over');

        // The round ended 31 days ago
        $this->connection->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-09-12 10:00:00' WHERE competition_id = :id",
            ['id' => self::COMPETITION],
        );
        $this->connection->executeStatement("UPDATE competition SET date_to = '2026-09-12', date_from = '2026-09-12' WHERE id = :id", ['id' => self::COMPETITION]);
        $this->bus->dispatch(new PruneOnlineSlides());
        self::assertSame(0, $this->slideCount());
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM online_stage'));
    }

    /**
     * An event without a round and without a date has no end of its own: its deck goes 30 days after it was last touched -
     * the newest slide added, the stage last changed (docs/TODO.md: such slides were kept for ever)
     */
    public function testSlidesOfAnEventWithoutRoundsAndDatesGoThirtyDaysAfterTheStageWasLastTouched(): void
    {
        $undated = EventsPageFixture::COMPETITION_ENDLESS_RELAY;
        $insert = "INSERT INTO online_slide (id, competition_id, position, not_before_start, path, bytes, width, height, added_at) VALUES (gen_uuid_v7(), :c, :p, false, :path, 1, 16, 9, :at)";
        $this->connection->executeStatement($insert, ['c' => $undated, 'p' => 0, 'path' => 'private/online-slides/undated/a.jpg', 'at' => '2026-09-01 10:00:00']);
        $this->connection->executeStatement($insert, ['c' => $undated, 'p' => 1, 'path' => 'private/online-slides/undated/b.jpg', 'at' => '2026-09-20 10:00:00']);
        $count = fn (): int => $this->int('SELECT COUNT(*) FROM online_slide WHERE competition_id = :c', ['c' => $undated]);

        $this->bus->dispatch(new PruneOnlineSlides());
        self::assertSame(2, $count(), 'the newest slide is 24 days old');

        $this->connection->executeStatement("UPDATE online_slide SET added_at = added_at - INTERVAL '10 days' WHERE competition_id = :c", ['c' => $undated]);
        // A stage changed 20 days ago (left from rounds deleted since: a stage is made only on a day of an online round)
        $this->connection->executeStatement(
            "INSERT INTO online_stage (id, competition_id, day, changed_at) VALUES (gen_uuid_v7(), :c, '2026-09-24', '2026-09-24 18:00:00')",
            ['c' => $undated],
        );
        $this->bus->dispatch(new PruneOnlineSlides());
        self::assertSame(2, $count(), 'the newest slide is 34 days old, the stage changed 20 days ago');

        $this->connection->executeStatement("UPDATE online_stage SET changed_at = changed_at - INTERVAL '20 days' WHERE competition_id = :c", ['c' => $undated]);
        $this->bus->dispatch(new PruneOnlineSlides());
        self::assertSame(0, $count(), '34 days since the deck was last touched');
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM online_stage WHERE competition_id = :c', ['c' => $undated]));
    }

    private function refusal(StageAct $act, int $version, null|StageScene $scene = null, null|string $slideId = null, string $player = self::HOST, bool $replace = false, StageKind $kind = StageKind::Stage): null|StageRefusal
    {
        return $this->refusalOf(new SetOnlineStage(self::COMPETITION, $this->scope, $player, $act, $version, $scene, $slideId, $replace, kind: $kind));
    }

    /**
     * The card turns one switch per POST: the three of them one after another
     */
    private function switches(StageSwitches $switches): void
    {
        foreach (
            [
            [StageSwitch::Spectators, $switches->spectatorsAllowed],
            [StageSwitch::Broadcast, $switches->broadcastEnabled],
            [StageSwitch::ScreenShare, $switches->stageScreenShare],
            ] as [$switch, $on]
        ) {
            self::getContainer()->get(EntityManagerInterface::class)->clear();
            $this->bus->dispatch(new ChangeOnlineStageSettings(self::COMPETITION, self::HOST, $switch, $on));
        }
    }

    /**
     * A commentator's seat of the event on `$day` (B3 makes them; A0 only reads them)
     */
    private function seat(string $day): string
    {
        $id = Uuid::uuid7()->toString();
        $this->connection->executeStatement(
            "INSERT INTO online_broadcast_seat (id, competition_id, day, label, public_id, created_at) VALUES (:id, :c, :day, 'Commentator', :public, '2026-10-14 12:00:00')",
            ['id' => $id, 'c' => self::COMPETITION, 'day' => $day, 'public' => bin2hex(random_bytes(8))],
        );

        return $id;
    }

    private function refusalOf(object $message): null|StageRefusal
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        try {
            $this->bus->dispatch($message);
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            if ($previous instanceof OnlineStageRefused) {
                return $previous->refusal;
            }

            throw $failed;
        }

        return null;
    }

    private function slide(int $position, bool $held): string
    {
        $id = Uuid::uuid7()->toString();
        $this->connection->executeStatement(
            "INSERT INTO online_slide (id, competition_id, position, not_before_start, path, bytes, width, height, added_at) VALUES (:id, :c, :p, :held, :path, 1, 16, 9, '2026-10-14 12:00:00')",
            ['id' => $id, 'c' => self::COMPETITION, 'p' => $position, 'held' => $held ? 'true' : 'false', 'path' => 'private/online-slides/test/' . $id . '.jpg'],
        );

        return $id;
    }

    /**
     * @return array{scene: string, live: bool, version: int}
     */
    private function stageRow(): array
    {
        /** @var array{scene: string, live: bool, version: int} $row */
        $row = $this->connection->fetchAssociative('SELECT scene, live, version FROM online_stage');

        return ['scene' => $row['scene'], 'live' => (bool) $row['live'], 'version' => (int) $row['version']];
    }

    private function version(): int
    {
        return $this->int('SELECT version FROM online_stage');
    }

    private function shownSlide(): null|string
    {
        $slide = $this->connection->fetchOne('SELECT slide_id FROM online_stage');

        return is_string($slide) ? $slide : null;
    }

    /**
     * @return list<string>
     */
    private function onAir(): array
    {
        /** @var list<array{id: string}> $onAir */
        $onAir = json_decode($this->string('SELECT on_air FROM online_stage'), true);

        return array_map(static fn (array $source): string => $source['id'], $onAir);
    }

    private function slideCount(): int
    {
        return $this->int('SELECT COUNT(*) FROM online_slide');
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function int(string $sql, array $parameters = []): int
    {
        $value = $this->connection->fetchOne($sql, $parameters);
        self::assertIsNumeric($value);

        return (int) $value;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function string(string $sql, array $parameters = []): string
    {
        $value = $this->connection->fetchOne($sql, $parameters);
        self::assertIsString($value);

        return $value;
    }
}
