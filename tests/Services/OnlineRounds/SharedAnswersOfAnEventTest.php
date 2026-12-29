<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\OnlineRounds;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Fiber;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeVenue;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Services\OnlineVenue\PartnersOfEvent;
use SpeedPuzzling\Web\Services\Stage\OnlineStageView;
use SpeedPuzzling\Web\Tests\ConcurrentRequestsCache;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineStage\OnlineStageScene;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\LoungeDay;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Every shared answer of an online event, read while somebody writes (SharedAnswers): whoever asks after the write was
 * committed and forgotten gets an answer with it - also when a request that read the database before the write is still
 * building its answer. Their pages read once after a signal and keep what they got for half a minute.
 */
final class SharedAnswersOfAnEventTest extends KernelTestCase
{
    private const string EVENT = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string PERSON = OnlineRoundsFixture::PARTICIPANT_CONNECTED;

    private ConcurrentRequestsCache $cache;
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->cache = new ConcurrentRequestsCache();
        self::getContainer()->set('cache.app', $this->cache);
        $this->connection = self::getContainer()->get(Connection::class);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function answers(): iterable
    {
        yield 'the lounge: a camera' => ['lounge'];
        yield 'the lounge: a round starts' => ['lounge at a start'];
        yield 'the live board: a round starts' => ['board'];
        yield 'the people' => ['people'];
        yield 'the stage' => ['stage'];
        yield 'the partners: a host answered' => ['partners'];
        yield 'the partners: a check-in that tells nobody' => ['partners, untold'];
        yield 'the partners: their round starts' => ['partners at a start'];
        yield 'a link: another device' => ['link'];
        yield 'a link: a round starts' => ['link at a start'];
    }

    /**
     * Several people write at the same moment. Two requests that read before the last write are still building (one answer
     * is worked out within another, or on another server: Symfony's lock does not keep them apart); the one who asks after it
     * finds the answer of the first, throws it away - and must not take the second's, which comes in right then
     */
    #[DataProvider('answers')]
    public function testAnOlderAnswerComingInForTheOneThrownAwayIsNeverTaken(string $answer): void
    {
        $this->seed($answer);
        $this->cache->locks = false;
        $first = $this->requestThatStopsBeforeStoring($answer);
        $second = $this->requestThatStopsBeforeStoring($answer);

        $this->write($answer);
        $this->forget($answer);
        $first->resume();
        $this->cache->at = static function (string $moment) use ($second): void {
            if ($moment === 'deleted' && $second->isSuspended()) {
                $second->resume();
            }
        };

        self::assertSame('after', $this->read($answer));
        self::assertSame('after', $this->read($answer), 'and so does the next one');
    }

    /**
     * Symfony's lock: who finds nothing stored waits for the request that builds it and takes its answer - not when that
     * one read the database before the write
     */
    #[DataProvider('answers')]
    public function testTheAnswerWaitedForIsNotTheOneFromBeforeTheWrite(string $answer): void
    {
        $this->seed($answer);
        $earlier = $this->requestThatStopsBeforeStoring($answer);

        $this->write($answer);
        $this->forget($answer);
        $this->cache->at = static function (string $moment) use ($earlier): void {
            if ($moment === 'waiting' && $earlier->isSuspended()) {
                $earlier->resume();
            }
        };

        self::assertSame('after', $this->read($answer));
        self::assertSame('after', $this->read($answer), 'and so does the next one');
    }

    /**
     * A slow request stores what it read before the write only after everything else is over
     */
    #[DataProvider('answers')]
    public function testAnOlderAnswerStoredLateIsNeverBelieved(string $answer): void
    {
        $this->seed($answer);
        $earlier = $this->requestThatStopsBeforeStoring($answer);

        $this->write($answer);
        $this->forget($answer);
        $earlier->resume();

        self::assertSame('after', $this->read($answer));
    }

    /**
     * A request that asks in the middle of a forget knows nothing of "nobody wrote lately": an answer from the middle of
     * the forget before would look as new as its own
     */
    #[DataProvider('answers')]
    public function testARequestInTheMiddleOfAForgetBelievesNoAnswerOfTheForgetBefore(string $answer): void
    {
        $this->seed($answer);
        $slow = null;
        $this->cache->at = function () use (&$slow, $answer): void {
            $this->cache->at = null;
            $slow = $this->requestThatStopsBeforeStoring($answer);
        };
        $this->forget($answer);
        self::assertInstanceOf(Fiber::class, $slow);
        $slow->resume();

        $this->write($answer);
        $inTheMiddle = null;
        $this->cache->at = function (string $moment, string $key) use (&$inTheMiddle, $answer): void {
            // From its first change of the generation on (a look changes nothing, the round's hashes are no generation)
            if ($moment === 'read' || str_starts_with($key, OnlineAccessLight::ROUND_HASH_KEY_PREFIX)) {
                return;
            }

            $this->cache->at = null;
            $inTheMiddle = $this->read($answer);
        };
        $this->forget($answer);

        self::assertSame('after', $inTheMiddle);
        self::assertSame('after', $this->read($answer));
    }

    /**
     * The request's own rows: the day (its rounds, their clocks, the lounge's switches) was read before the write, the
     * lounge asked after the forget - what it works out is for itself, never for those who ask after the write
     */
    public function testADayReadBeforeARoundsStartIsNotSharedAfterIt(): void
    {
        $this->seed('lounge at a start');
        $day = $this->day();

        $this->write('lounge at a start');
        $this->forget('lounge at a start');
        self::getContainer()->get(LoungeVenue::class)->of($day);

        self::assertSame('after', $this->read('lounge at a start'));
    }

    public function testAClosedLoungeIsClosedForEverybodyWhoAsksAfterIt(): void
    {
        $this->seed('lounge');
        $day = $this->day();

        $this->connection->executeStatement(
            "INSERT INTO online_lounge (id, competition_id, scope, chat, hands_forced, closed_at, kept_open) VALUES (gen_uuid_v7(), :competition, :scope, 'open', false, '2026-10-14 12:00:00', false)",
            ['competition' => self::EVENT, 'scope' => $day->scope],
        );
        $this->forget('lounge');
        self::assertTrue(self::getContainer()->get(LoungeVenue::class)->of($day)['open'], 'what that request knows');

        self::assertFalse(self::getContainer()->get(LoungeVenue::class)->of($this->day())['open']);
    }

    /**
     * The stage: a slide held back until the start is nobody's again once the round was reset, whatever the answer from
     * before the reset says (a clock is no write of the stage, nothing forgets it)
     */
    public function testASlideHeldBackUntilTheStartGoesWithTheClockItDependsOn(): void
    {
        $this->seed('stage');
        $slide = '018d0050-0000-0000-0000-00000000f00d';
        $this->connection->executeStatement(
            "INSERT INTO online_slide (id, competition_id, position, not_before_start, path, bytes, width, height, added_at) VALUES (:id, :competition, 1, true, 'slides/a.jpg', 1, 1600, 900, '2026-10-14 11:00:00')",
            ['id' => $slide, 'competition' => self::EVENT],
        );
        $this->connection->executeStatement("UPDATE online_stage SET scene = 'presentation', slide_id = :slide WHERE competition_id = :id", ['slide' => $slide, 'id' => self::EVENT]);
        $this->write('board');
        $stage = self::getContainer()->get(OnlineStageView::class);
        $running = $stage->of($this->day());

        $this->connection->executeStatement('UPDATE competition_round SET stopwatch_status = NULL, stopwatch_started_at = NULL WHERE id = :id', ['id' => self::ROUND]);
        $reset = $stage->of($this->day());

        self::assertSame([$slide, null], [$running['slide']['id'] ?? null, $reset['slide']['id'] ?? null]);
        self::assertNotNull($reset);
    }

    /**
     * The lounge is made of two other answers: who still solves comes from the people (with their rounds) and the boards.
     * Written there, the lounge asked next is right - also when only that inner answer was forgotten, and whoever is still
     * building the lounge from before
     */
    #[DataProvider('innerAnswers')]
    public function testTheLoungeFollowsTheAnswersItIsMadeOf(bool $somebodyComesIn): void
    {
        $this->rows('lounge');
        $this->write('board');
        $cameras = function (): int {
            return count(self::getContainer()->get(LoungeVenue::class)->of($this->day())['cameras']);
        };
        $entry = OnlineRoundsFixture::ENTRY_CONNECTED;

        if ($somebodyComesIn) {
            $this->connection->executeStatement('UPDATE competition_participant_round SET participant_id = :other WHERE id = :id', ['other' => OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN, 'id' => $entry]);
        }

        $before = $cameras();
        $this->cache->clear();
        $earlier = $this->requestThatStopsBeforeStoring('lounge');

        if ($somebodyComesIn) {
            $this->connection->executeStatement('UPDATE competition_participant_round SET participant_id = :person WHERE id = :id', ['person' => self::PERSON, 'id' => $entry]);
            self::getContainer()->get(OnlinePeopleDirectory::class)->forget(self::EVENT);
        } else {
            $this->connection->executeStatement('UPDATE competition_participant_round SET result_seconds = 60 WHERE id = :id', ['id' => $entry]);
            self::getContainer()->get(OnlineBoard::class)->forget(self::ROUND);
        }

        $earlier->resume();

        self::assertSame($somebodyComesIn ? [1, 0] : [0, 1], [$before, $cameras()]);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function innerAnswers(): iterable
    {
        yield 'the people: somebody put into the round that runs is out of the lounge' => [true];
        yield 'the board: somebody done is in it again' => [false];
    }

    /**
     * One request asks for the lounge several times (ApiVenueController). A camera turned off in between: the second time
     * the rows are read again, not taken from what the request holds already - its answer is everybody's
     */
    public function testARequestAskingTwiceSharesTheRowsAsTheyAreNow(): void
    {
        $this->seed('lounge');
        $day = $this->day();
        $venue = self::getContainer()->get(LoungeVenue::class);
        self::assertCount(1, $venue->of($day)['cameras']);

        $this->write('lounge');
        $this->forget('lounge');
        self::assertSame([], $venue->of($day)['cameras']);

        self::assertSame('after', $this->read('lounge'));
    }

    /**
     * One request sees one stage: the phone's read asks for it for the picture and again for the hosts' voices
     * (ApiStageController). Its second may pass in between on a loaded server - built again, the voices could be of a newer
     * stage than the picture, and the request pays the build twice
     */
    public function testOneRequestSeesOneStageAlsoAfterItsSecondPassed(): void
    {
        $this->rows('stage');
        $builds = 0;
        $this->cache->at = static function (string $moment, string $where) use (&$builds): void {
            if ($moment === 'built' && str_starts_with($where, OnlineStageView::KEY_PREFIX)) {
                $builds++;
            }
        };
        $container = self::getContainer();
        $clock = $container->get(ClockInterface::class);
        $view = $container->get(OnlineStageView::class);
        $view->reset();
        $day = $this->day();

        $picture = $view->of($day);
        $clock->sleep(OnlineStageView::TTL_SECONDS + 1); // a MockClock moves on at once
        $voices = $view->of($day);
        $this->cache->at = null;

        self::assertNotNull($picture);
        self::assertSame($picture, $voices);
        self::assertSame(1, $builds);
    }

    /**
     * @return Fiber<void, void, void, void>
     */
    private function requestThatStopsBeforeStoring(string $answer): Fiber
    {
        $stopped = false;
        $fiber = new Fiber(function () use ($answer): void {
            $this->read($answer);
        });
        $key = match ($answer) {
            'lounge', 'lounge at a start' => LoungeVenue::KEY_PREFIX,
            'board' => OnlineBoard::KEY_PREFIX,
            'people' => OnlinePeopleDirectory::KEY_PREFIX,
            'stage' => OnlineStageView::KEY_PREFIX,
            'partners', 'partners, untold', 'partners at a start' => PartnersOfEvent::KEY_PREFIX,
            default => OnlineAccessLight::CACHE_KEY_PREFIX,
        };
        $this->cache->at = static function (string $moment, string $where) use ($key, &$stopped): void {
            if ($moment === 'built' && !$stopped && str_starts_with($where, $key)) {
                $stopped = true;
                Fiber::suspend();
            } elseif ($moment === 'waiting') {
                Fiber::suspend();
            }
        };
        $fiber->start();
        $this->cache->at = null;
        self::assertTrue($fiber->isSuspended(), 'the earlier request built nothing');

        return $fiber;
    }

    private function seed(string $answer): void
    {
        $this->rows($answer);
        self::assertSame('before', $this->read($answer));
        // As if nobody had asked
        $this->cache->clear();
    }

    private function rows(string $answer): void
    {
        if ($answer === 'stage') {
            OnlineStageScene::seed(self::getContainer(), PlayerFixture::PLAYER_ADMIN);

            return;
        }

        if (str_starts_with($answer, 'partners')) {
            $pairs = OnlineVenueScene::addTeamRound($this->connection, self::getContainer()->get(MessageBusInterface::class));
            OnlineVenueScene::enter($this->connection, $pairs, [self::PERSON, OnlineVenueScene::addParticipant($this->connection, 'Somebody')], together: true);

            return;
        }

        $this->connection->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 11:30:00', stopwatch_status = NULL, stopwatch_started_at = NULL, stopwatch_stopped_at = NULL WHERE id = :id",
            ['id' => self::ROUND],
        );

        if ($answer === 'lounge') {
            // Over, so the lounge is open
            $this->connection->executeStatement(
                "UPDATE competition_round SET stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 11:30:00', stopwatch_stopped_at = '2026-10-14 11:40:00' WHERE id = :id",
                ['id' => self::ROUND],
            );
            $this->connection->executeStatement(
                "INSERT INTO online_lounge_camera (id, competition_id, scope, participant_id, custom_participant_id, shown_at, presence_round_id, presence_key)
                 VALUES (gen_uuid_v7(), :competition, :scope, :participant, :identity, '2026-10-14 12:00:00', :round, :device)",
                ['competition' => self::EVENT, 'scope' => $this->day()->scope, 'participant' => self::PERSON, 'identity' => 'p:' . self::PERSON, 'round' => self::ROUND, 'device' => OnlineRoundsFixture::DEVICE_CONNECTED],
            );
            self::getContainer()->get(OnlinePresence::class)->seen(self::EVENT, self::PERSON, OnlineRoundsFixture::DEVICE_CONNECTED, TestClock::milliseconds());
        }
    }

    private function write(string $answer): void
    {
        match ($answer) {
            'lounge' => $this->connection->executeStatement("UPDATE online_lounge_camera SET turned_off_at = '2026-10-14 12:00:00' WHERE participant_id = :id", ['id' => self::PERSON]),
            'lounge at a start', 'board' => $this->connection->executeStatement("UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 12:00:00' WHERE id = :id", ['id' => self::ROUND]),
            'people' => $this->connection->executeStatement("UPDATE competition_participant SET name = 'Somebody else' WHERE id = :id", ['id' => self::PERSON]),
            'partners', 'partners, untold' => $this->connection->executeStatement("UPDATE competition_participant SET name = 'Somebody else' WHERE name = 'Somebody'"),
            'partners at a start' => $this->connection->executeStatement("UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 12:00:00' WHERE id = :id", ['id' => $this->pairRound()]),
            'stage' => $this->connection->executeStatement('UPDATE online_stage SET version = 77 WHERE competition_id = :id', ['id' => self::EVENT]),
            default => $this->connection->executeStatement("UPDATE online_entry SET active_device_id = 'phone-z' WHERE id = :id", ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]),
        };
    }

    private function forget(string $answer): void
    {
        $container = self::getContainer();

        match ($answer) {
            'lounge', 'lounge at a start' => $container->get(LoungeVenue::class)->forget('hall:' . self::EVENT . ':2026-10-14'),
            'board' => $container->get(OnlineBoard::class)->forget(self::ROUND),
            'people', 'partners' => $container->get(OnlinePeopleDirectory::class)->forget(self::EVENT),
            'partners, untold' => $container->get(PartnersOfEvent::class)->forget(self::EVENT),
            'partners at a start' => $container->get(OnlineAccessLight::class)->roundClockChanged($this->pairRound(), self::EVENT),
            'stage' => OnlineStageScene::forget($container),
            'link' => $container->get(OnlineAccessLight::class)->forget(OnlineRoundsFixture::TOKEN_CONNECTED),
            default => $container->get(OnlineAccessLight::class)->roundClockChanged(self::ROUND, self::EVENT),
        };
    }

    private function pairRound(): string
    {
        $id = $this->connection->fetchOne("SELECT id FROM competition_round WHERE competition_id = :id AND category = 'duo'", ['id' => self::EVENT]);
        self::assertIsString($id);

        return $id;
    }

    /**
     * One request: nothing in its entity manager yet
     */
    private function read(string $answer): string
    {
        $container = self::getContainer();
        $container->get(EntityManagerInterface::class)->clear();
        // Every read is a request of its own: what the stage keeps for one request (OnlineStageView::reset(), between
        // requests in a worker) is not the next one's
        $container->get(OnlineStageView::class)->reset();

        $after = match ($answer) {
            'lounge' => $container->get(LoungeVenue::class)->of($this->day())['cameras'] === [],
            'lounge at a start' => $container->get(LoungeVenue::class)->roundFactsOf($this->day())[self::ROUND]['started'],
            'board' => ($container->get(OnlineBoard::class)->of(self::ROUND)['status'] ?? null) === 'running',
            'people' => in_array('Somebody else', array_column($container->get(OnlinePeopleDirectory::class)->of(self::EVENT)['people'], 'name'), true),
            'partners', 'partners, untold' => array_column($container->get(PartnersOfEvent::class)->linesOf(self::EVENT, self::PERSON), 'names') === ['Somebody else'],
            // "In with Somebody" is about a round to come
            'partners at a start' => $container->get(PartnersOfEvent::class)->linesOf(self::EVENT, self::PERSON) === [],
            'stage' => ($container->get(OnlineStageView::class)->of($this->day())['version'] ?? null) === 77,
            default => $container->get(OnlineAccessLight::class)->forToken(OnlineRoundsFixture::TOKEN_CONNECTED)->activeDeviceId === 'phone-z',
        };

        return $after ? 'after' : 'before';
    }

    private function day(): LoungeDay
    {
        $container = self::getContainer();
        $container->get(EntityManagerInterface::class)->clear();
        $round = $container->get(EntityManagerInterface::class)->find(CompetitionRound::class, self::ROUND);
        self::assertNotNull($round);
        $day = $container->get(LoungeDays::class)->ofScope(self::EVENT, LiveVideoScope::hall($round)->value);
        self::assertNotNull($day);

        return $day;
    }
}
