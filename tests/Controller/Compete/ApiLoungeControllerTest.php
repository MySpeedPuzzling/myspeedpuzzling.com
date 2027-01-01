<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Compete;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\OnlineVideoConnection;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mercure\Update;

/**
 * The lounge's chat read (`GET /api/compete/{token}/lounge`, venue-parts.md §4 "Who gets in"): only for whom may be in
 * the lounge now - somebody still solving reads nothing of what the finishers say about the puzzle, nor does anybody
 * once a host closed the lounge.
 */
final class ApiLoungeControllerTest extends WebTestCase
{
    use LiveVideoTesting;

    // Their numbers of the day in the hall's video (venue.md §2.3)
    private const string VIDEO_CONNECTED = 'p:0a1b2c3d4e5f6a7b';
    private const string VIDEO_ANONYMOUS = 'p:7b6a5f4e3d2c1b0a';

    private KernelBrowser $browser;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->connection = self::getContainer()->get(Connection::class);
        // The round began half an hour ago (TestClock 12:00 UTC), its clock not running: the lounge is open
        $this->connection->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 11:30:00', stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 11:30:00', stopwatch_stopped_at = '2026-10-14 11:40:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        // Arthur finished and talks about the puzzle
        $this->connection->executeStatement(
            "INSERT INTO online_message (id, competition_id, round_id, channel, kind, participant_id, text, received_at, scope, scope_seq)
             VALUES (gen_uuid_v7(), :competition, :round, 'lounge', 'text', :participant, 'The sky was the hardest part', " . TestClock::SQL_NOW . ', :scope, 1)',
            ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO, 'participant' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'scope' => LiveVideoScope::hall($round)->value],
        );
        // Both were in the hall's video that day: the server knows their numbers (RealtimeKitKeys::participantKey())
        self::giveVideoNumber($this->connection, $round, OnlineRoundsFixture::PARTICIPANT_CONNECTED, self::VIDEO_CONNECTED);
        self::giveVideoNumber($this->connection, $round, OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, self::VIDEO_ANONYMOUS);
    }

    public function testASolverReadsNothingOfTheLounge(): void
    {
        self::assertStringContainsString('The sky was the hardest part', $this->read()['text'], 'The line is not read while the lounge is open - no test.');

        // Olivia's round runs and she has no finish yet: still solving
        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $read = $this->read();
        self::assertStringNotContainsString('The sky was the hardest part', $read['text']);
        self::assertSame('still_solving', $read['refused']);

        // The clock stops: she reads it
        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'stopped', stopwatch_stopped_at = '2026-10-14 11:55:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::assertStringContainsString('The sky was the hardest part', $this->read()['text']);

        // A host closes the lounge: nobody reads
        $this->connection->executeStatement(
            "INSERT INTO online_lounge (id, competition_id, scope, chat, hands_forced, closed_at, kept_open)
             SELECT gen_uuid_v7(), :competition, scope, 'open', false, " . TestClock::SQL_NOW . ', false FROM online_message WHERE participant_id = :participant',
            ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'participant' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS],
        );
        $read = $this->read();
        self::assertStringNotContainsString('The sky was the hardest part', $read['text']);
        self::assertSame('closed', $read['refused']);
    }

    /**
     * A camera round without Live video: its people only listen to the hosts (OnlineRound::puzzlersOnlyListen()), so the
     * lounge is chat only for them - the venue says so (`me.video: false`) and the server refuses a voice (`not_in_room`),
     * whatever the provider
     */
    public function testWithoutVideoTheLoungeIsChatOnly(): void
    {
        self::assertFalse($this->venueMe()['video'] ?? null, 'the fixture round has no video');
        $answer = $this->voice('open');
        self::assertFalse($answer['done'] ?? null);
        self::assertSame('not_in_room', $answer['refused'] ?? null);
        self::assertSame('not_in_room', $this->voice('hand')['refused'] ?? null, 'no hand either');
        self::assertSame([], $this->connection->fetchFirstColumn('SELECT id FROM live_video_voice'));

        // The round films with video: the same person may speak
        $this->connection->executeStatement(
            "UPDATE online_round SET camera_mode = 'required', video_enabled = true WHERE round_id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::assertTrue($this->venueMe()['video'] ?? null);
        self::assertTrue($this->voice('open')['done'] ?? null);
    }

    /**
     * One rule for the person's own Microphone and a host's Let speak (LiveVideoKeys::hallIdentityOf()): the round of
     * their personal link that day decides - here the 11:30 round (their next), not the later one they are entered in
     * too, whichever of the two films with video
     */
    public function testOwnMicrophoneAndLetSpeakDecideByTheRoundOfTheLink(): void
    {
        $later = '018d0050-0000-0000-0000-0000000009a1';
        $this->connection->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, category) SELECT :id, competition_id, 'Encore', 30, starts_at + INTERVAL '2 hours', 'encore', category FROM competition_round WHERE id = :round",
            ['id' => $later, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $this->connection->executeStatement(
            "INSERT INTO online_round (id, round_id, enabled_at, detection_mode, video_enabled, participants_see_each_other, studio_enabled, recording_enabled, unfinished_measure, missing_piece_rule)
             VALUES (gen_uuid_v7(), :round, " . TestClock::SQL_NOW . ", 'off', true, false, false, false, 'left', 'complete_required')",
            ['round' => $later],
        );
        $this->connection->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id) VALUES (gen_uuid_v7(), :participant, :round)', ['participant' => OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'round' => $later]);
        $host = function (): string {
            $this->browser->request('POST', '/en/online-competitions/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . '/moderation/act', [
                '_token' => 'csrf-token',
                'act' => 'let_speak',
                'day' => $this->scope(),
                'participant_id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED,
            ], server: ['HTTP_ACCEPT' => 'application/json']);
            $answer = json_decode((string) $this->browser->getResponse()->getContent(), true);
            self::assertIsArray($answer);

            return $this->browser->getResponse()->getStatusCode() . ' ' . (is_string($answer['level'] ?? null) ? $answer['level'] : '');
        };
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', '/en/online-competitions/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . '/moderation');
        self::assertResponseIsSuccessful();

        // The link's round (no video) decides, not the later one with video: neither may open a voice
        self::assertFalse($this->venueMe()['video'] ?? null);
        self::assertSame('not_in_room', $this->voice('open')['refused'] ?? null);
        self::assertSame('422 warning', $host());
        self::assertSame([], $this->connection->fetchFirstColumn('SELECT id FROM live_video_voice'));

        // The other way round: video in the link's round only - both may
        $this->connection->executeStatement("UPDATE online_round SET camera_mode = 'required', video_enabled = (round_id = :round)", ['round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        self::assertSame('200 success', $host(), 'a host lets them speak');
        self::assertSame([self::VIDEO_CONNECTED], $this->connection->fetchFirstColumn('SELECT custom_participant_id FROM live_video_voice'));
        self::assertSame(
            [OnlineRoundsFixture::ROUND_ONLINE_SOLO],
            $this->connection->fetchFirstColumn('SELECT presence_round_id FROM live_video_voice'),
            'their heartbeat is the link\'s round',
        );
        $this->connection->executeStatement('DELETE FROM live_video_voice');
        self::assertTrue($this->voice('open')['done'] ?? null, 'and they themselves');
    }

    /**
     * Cameras in the lounge (venue-parts.md §4 "As built: F2"), the voices' rules: without video nobody could see one
     * (`not_in_room`, whatever the provider); somebody still solving never shows one; a host's Stop camera holds until
     * Allow again; the venue lists the camera for the lounge as a typed reference, and `me.camera` says which it is
     */
    public function testACameraIsShownOnlyAsTheServerAllows(): void
    {
        self::assertSame('off', $this->venueMe()['camera'] ?? null);
        self::assertSame('not_in_room', $this->camera('on')['refused'] ?? null, 'a simple-timer round: no camera');
        self::assertSame([], $this->connection->fetchFirstColumn('SELECT id FROM online_lounge_camera'));

        $this->connection->executeStatement(
            "UPDATE online_round SET camera_mode = 'required', video_enabled = true WHERE round_id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::assertTrue($this->camera('on')['done'] ?? null);
        self::assertSame('on', $this->venueMe()['camera'] ?? null);
        $venue = $this->venue();
        self::assertIsArray($venue['lounge'] ?? null);
        self::assertSame(
            [['kind' => 'participant', 'id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO, 'video' => self::VIDEO_CONNECTED, 'connection' => null]],
            $venue['lounge']['cameras'] ?? null,
        );
        self::assertSame(['h:*', self::VIDEO_CONNECTED], $venue['lounge']['seen'] ?? null);
        self::assertTrue($this->camera('off')['done'] ?? null);
        self::assertSame('off', $this->venueMe()['camera'] ?? null);
        self::assertSame([1], $this->connection->fetchFirstColumn('SELECT COUNT(*) FROM online_lounge_camera WHERE turned_off_at IS NOT NULL'), 'her off is kept on the server');

        // Still solving: never
        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::assertSame('still_solving', $this->camera('on')['refused'] ?? null);
        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'stopped', stopwatch_stopped_at = '2026-10-14 11:55:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::assertTrue($this->camera('on')['done'] ?? null);

        // A host stops it: gone from the lounge, refused until allowed again - the moderation page lists it both ways
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', '/en/online-competitions/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . '/moderation');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-moderation-camera="' . OnlineRoundsFixture::PARTICIPANT_CONNECTED . '"]');
        self::assertSame('200 success', $this->act('stop_camera'));
        self::assertSame('stopped', $this->venueMe()['camera'] ?? null);
        self::assertSame('camera_stopped', $this->camera('on')['refused'] ?? null);
        $this->browser->request('GET', '/en/online-competitions/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . '/moderation');
        self::assertSelectorExists('[data-moderation-camera-stopped="' . OnlineRoundsFixture::PARTICIPANT_CONNECTED . '"]');
        self::assertSelectorNotExists('[data-moderation-camera]');
        self::assertSame('200 success', $this->act('allow_camera'));
        self::assertSame('off', $this->venueMe()['camera'] ?? null);
        self::assertTrue($this->camera('on')['done'] ?? null);
        self::assertSame(
            ['stop_camera', 'allow_camera'],
            $this->connection->fetchFirstColumn('SELECT action FROM online_moderation_action ORDER BY happened_at, id'),
        );
    }

    /**
     * Who solved the running round in advance is not solving it: the lounge is open to them - as to anybody of the event who
     * is not in that round. Their link has no entry of it, so there is no video for them either: chat only
     */
    public function testWhoSolvedTheRunningRoundInAdvanceIsInTheLoungeWithoutVideo(): void
    {
        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $this->connection->executeStatement(
            "UPDATE online_round SET camera_mode = 'required', video_enabled = true, advance_ever_allowed = true WHERE round_id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $before = $this->read();
        self::assertSame('still_solving', $before['refused']);

        $this->connection->executeStatement(
            "INSERT INTO online_advance_run (id, online_entry_id, status, code, code_made_at, created_at, started_at_ms, ends_at_ms)
             VALUES (gen_uuid_v7(), :entry, 'accepted', 'ABCD', '2026-10-01 10:00:00', '2026-10-01 10:00:00', 1790848800000, 1790852400000)",
            ['entry' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED],
        );
        self::getContainer()->get(OnlinePeopleDirectory::class)->forget(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
        $read = $this->read();
        self::assertNull($read['refused']);
        self::assertStringContainsString('The sky was the hardest part', $read['text']);
        $me = $this->venueMe();
        self::assertSame([null, false, true, 'off', false], [$me['refused'] ?? null, $me['video'] ?? null, $me['roundVideo'] ?? null, $me['camera'] ?? null, $me['cameraAsItWas'] ?? null]);
        self::assertSame('Online Round', $me['cameraStaysOff'] ?? null, 'the round, told to them alone');
        self::assertSame('solved_ahead', $this->camera('on')['refused'] ?? null);
        self::assertSame('not_in_room', $this->voice('open')['refused'] ?? null);
    }

    /**
     * The Puzzle wall = the round's own strip: the link's round only, while it runs, with video and "Participants see
     * each other" - the others still solving, never oneself
     */
    public function testThePuzzleWallFollowsTheStripsRule(): void
    {
        $this->connection->executeStatement(
            "UPDATE online_round SET camera_mode = 'required', video_enabled = true, participants_see_each_other = false WHERE round_id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::assertSame([], $this->wall(), 'participants do not see each other in this round');

        $this->connection->executeStatement('UPDATE online_round SET participants_see_each_other = true WHERE round_id = :id', ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        self::assertSame([['kind' => 'participant', 'id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]], $this->wall());

        // Without the box picture: the tables would show it, so there is no wall - and nobody shows a camera meanwhile
        $unboxed = fn (string $value) => $this->connection->executeStatement("UPDATE competition_round SET unboxed = {$value} WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $unboxed('true');
        self::assertSame([], $this->wall());
        $me = $this->venue()['me'] ?? null;
        self::assertIsArray($me);
        self::assertTrue($me['cameraWaits'] ?? null);
        self::assertFalse($me['cameraAsItWas']);
        $unboxed('false');
        $me = $this->venue()['me'] ?? null;
        self::assertIsArray($me);
        self::assertArrayNotHasKey('cameraWaits', $me);

        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'stopped', stopwatch_stopped_at = '2026-10-14 11:55:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::assertSame([], $this->wall(), 'the round is over: nobody solves');
    }

    /**
     * `people` names whoever shows a camera in the lounge, with the video id a tile needs - only for somebody who may be
     * in the lounge: a solver's page meets nobody new by it (their strip would show them)
     */
    public function testPeopleNameALoungeCameraOnlyForWhomMayBeInTheLounge(): void
    {
        $this->connection->executeStatement(
            "UPDATE online_round SET camera_mode = 'required', video_enabled = true, participants_see_each_other = false WHERE round_id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::assertNull($this->videoOf(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS), 'not met before - no test');
        $this->connection->executeStatement(
            "INSERT INTO online_lounge_camera (id, competition_id, scope, participant_id, custom_participant_id, shown_at)
             VALUES (gen_uuid_v7(), :competition, :scope, :participant, :identity, " . TestClock::SQL_NOW . ')',
            ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'scope' => $this->scope(), 'participant' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'identity' => self::VIDEO_ANONYMOUS],
        );
        self::assertSame(self::VIDEO_ANONYMOUS, $this->videoOf(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS));
        // Met in the lounge only: never on the compete page's strip of "other participants" (it asks no lounge answer -
        // a solver of another round met here would be on it)
        self::assertArrayNotHasKey('strip', $this->personOf(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS));
        $this->connection->executeStatement('UPDATE online_round SET participants_see_each_other = true WHERE round_id = :id', ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        self::assertTrue($this->personOf(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS)['strip'] ?? null, 'the same round, "Participants see each other": the strip');
        $this->connection->executeStatement('UPDATE online_round SET participants_see_each_other = false WHERE round_id = :id', ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);

        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::assertNull($this->videoOf(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS), 'still solving: not met by the lounge');
    }

    /**
     * The people at the viewer's lounge table (F3) are met: the table's room plays them by their video id - without it the
     * page knows nobody there and hears nobody (walks of 2026-12-20: 0 bytes at a table of two). Only while both sit there.
     */
    public function testPeopleNameTheOthersAtTheViewersTable(): void
    {
        $this->connection->executeStatement(
            "UPDATE online_round SET camera_mode = 'required', video_enabled = true, participants_see_each_other = false WHERE round_id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        // No other round of the cup calls the tables back today
        $this->connection->executeStatement("UPDATE competition_round SET starts_at = '2026-10-01 10:00:00' WHERE competition_id = :competition AND id <> :id", ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        self::assertNull($this->videoOf(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS), 'not met before - no test');
        $bus = self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class);
        $tableId = \Ramsey\Uuid\Uuid::uuid7()->toString();
        $bus->dispatch(new \SpeedPuzzling\Web\Message\OpenOnlineTable($tableId, OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope(), OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'Two of us', false));
        self::assertNull($this->videoOf(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS), 'a table the viewer does not sit at meets nobody');

        $bus->dispatch(new \SpeedPuzzling\Web\Message\JoinOnlineTable(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope(), OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_CONNECTED, $tableId));
        self::assertSame(self::VIDEO_ANONYMOUS, $this->videoOf(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS), 'at the same table: met');
        self::assertArrayNotHasKey('strip', $this->personOf(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS), 'a table is no reason for the strip of the round');

        $bus->dispatch(new \SpeedPuzzling\Web\Message\LeaveOnlineTable(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope(), OnlineRoundsFixture::PARTICIPANT_ANONYMOUS));
        self::assertNull($this->videoOf(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS), 'left the table: not met any more');

        // Their round runs: the viewer solved it in advance (in the lounge), the table mate solves it now - not met by the
        // table; once they too solved it in advance, met again - kept playable, their camera off (AdvanceCamera); whether they
        // get into the table's room at all is the key's rule (ApiTableVideoTokenControllerTest: never more than the hall)
        $bus->dispatch(new \SpeedPuzzling\Web\Message\JoinOnlineTable(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope(), OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, $tableId));
        self::assertSame(self::VIDEO_ANONYMOUS, $this->videoOf(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS), 'back at the table: met');
        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $this->connection->executeStatement('UPDATE online_round SET advance_ever_allowed = true WHERE round_id = :id', ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $this->connection->executeStatement(
            "INSERT INTO online_entry (id, entry_id, first_seen_at, review_status) SELECT gen_uuid_v7(), id, " . TestClock::SQL_NOW . ", 'pending' FROM competition_participant_round WHERE participant_id = :participant AND round_id = :round ON CONFLICT (entry_id) DO NOTHING",
            ['participant' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $advance = "INSERT INTO online_advance_run (id, online_entry_id, status, code, code_made_at, created_at, started_at_ms, ends_at_ms)
             SELECT gen_uuid_v7(), online_entry.id, 'accepted', 'ABCD', '2026-10-01 10:00:00', '2026-10-01 10:00:00', 1790848800000, 1790852400000
             FROM online_entry JOIN competition_participant_round row ON row.id = online_entry.entry_id WHERE row.participant_id = :participant AND row.round_id = :round";
        $this->connection->executeStatement($advance, ['participant' => OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        self::assertNull($this->videoOf(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS), 'the table mate solves now: their seat does not count, not met');

        $this->connection->executeStatement($advance, ['participant' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $mate = $this->personOf(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS);
        self::assertSame(self::VIDEO_ANONYMOUS, $mate['video'] ?? null, 'solved in advance too: met at the table, kept playable');
        self::assertArrayHasKey('cameraConnection', $mate, 'their camera stays off until the round ends');
        self::assertNull($mate['cameraConnection']);
    }

    /**
     * A table's chat shows a newcomer only what was written since they sat down - like walking up to a table in a room
     * (Jan's decision): not the lines before, not those of somebody who left before; after leaving and sitting down again,
     * from then on. Their own lines and what comes after are theirs.
     */
    public function testANewcomerAtATableReadsOnlyWhatWasWrittenSinceTheySatDown(): void
    {
        $this->connection->executeStatement("UPDATE competition_round SET starts_at = '2026-10-01 10:00:00' WHERE competition_id = :competition AND id <> :id", ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $bus = self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class);
        $clock = $this->clock();
        self::assertInstanceOf(\Symfony\Component\Clock\MockClock::class, $clock);
        $scope = $this->scope();
        $say = static function (string $participantId, string $text, string $tableId) use ($bus, $scope): void {
            $bus->dispatch(new \SpeedPuzzling\Web\Message\SendLoungeMessage(\Ramsey\Uuid\Uuid::uuid7()->toString(), OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $scope, OnlineRoundsFixture::ROUND_ONLINE_SOLO, $participantId, null, $text, $tableId));
        };
        $read = function (string $tableId): array {
            self::getContainer()->get(OnlineAccessLight::class)->forget(OnlineRoundsFixture::TOKEN_CONNECTED);
            self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
            $this->browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/lounge?table=' . $tableId);
            self::assertResponseIsSuccessful();
            /** @var array{messages: list<array{text: string}>} $answer */
            $answer = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

            return array_column($answer['messages'], 'text');
        };
        $tableId = \Ramsey\Uuid\Uuid::uuid7()->toString();
        $bus->dispatch(new \SpeedPuzzling\Web\Message\OpenOnlineTable($tableId, OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope(), OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'Tea', false));
        $say(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'Before you came', $tableId);
        $clock->modify('+5 seconds');

        $bus->dispatch(new \SpeedPuzzling\Web\Message\JoinOnlineTable(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope(), OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_CONNECTED, $tableId));
        self::assertSame([], $read($tableId), 'a newcomer reads what was said before they sat down');
        $say(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'Welcome', $tableId);
        $say(OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'Hello', $tableId);
        self::assertSame(['Welcome', 'Hello'], $read($tableId));

        // Away and back: from the new seat on
        $bus->dispatch(new \SpeedPuzzling\Web\Message\LeaveOnlineTable(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope(), OnlineRoundsFixture::PARTICIPANT_CONNECTED));
        $clock->modify('+5 seconds');
        $say(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'While you were away', $tableId);
        $clock->modify('+5 seconds');
        $bus->dispatch(new \SpeedPuzzling\Web\Message\JoinOnlineTable(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope(), OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_CONNECTED, $tableId));
        $say(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'Back again', $tableId);
        self::assertSame(['Back again'], $read($tableId));
    }

    /**
     * Which connection is somebody's lounge camera is told only to whom the lounge shows it - the lounge's answer and
     * `people` (the strip) alike: nowhere in the answers of a viewer who blocked them, whom they blocked, or who is solving
     */
    public function testTheConnectionOfALoungeCameraIsOnlyInTheAnswersOfWhomSeesIt(): void
    {
        $this->connection->executeStatement(
            "UPDATE online_round SET camera_mode = 'required', video_enabled = true, participants_see_each_other = true WHERE round_id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $this->connection->executeStatement(
            "INSERT INTO online_lounge_camera (id, competition_id, scope, participant_id, custom_participant_id, shown_at, presence_key)
             VALUES (gen_uuid_v7(), :competition, :scope, :participant, :identity, " . TestClock::SQL_NOW . ", 'phone-a')",
            ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'scope' => $this->scope(), 'participant' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'identity' => self::VIDEO_ANONYMOUS],
        );
        self::getContainer()->get(OnlinePresence::class)->seen(
            OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP,
            OnlineRoundsFixture::PARTICIPANT_ANONYMOUS,
            'phone-a',
            RoundClock::milliseconds(TestClock::now()),
            OnlineVideoConnection::read(['id' => 'hall-of-arthur', 'sinceMs' => 1]),
        );
        $answers = function (): array {
            $person = $this->personOf(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS);
            $people = (string) $this->browser->getResponse()->getContent();
            $this->venue();

            return [$person, $people, (string) $this->browser->getResponse()->getContent()];
        };

        [$person, $people, $venue] = $answers();
        self::assertTrue($person['strip'] ?? null, 'on the strip too');
        self::assertSame('hall-of-arthur', $person['cameraConnection'] ?? null);
        self::assertSame(1, substr_count($people, 'cameraConnection'), 'nobody else has a lounge camera');
        self::assertStringContainsString('"connection":"hall-of-arthur"', $venue);

        // Solving: the strip keeps them, the lounge shows its viewer nobody
        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        [$person, $people, $venue] = $answers();
        self::assertTrue($person['strip'] ?? null, 'the same round');
        self::assertStringNotContainsString('hall-of-arthur', $people . $venue);
        self::assertStringNotContainsString('cameraConnection', $people);
        $this->connection->executeStatement("UPDATE competition_round SET stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 10:00:00', stopwatch_stopped_at = '2026-10-14 11:00:00' WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        self::assertStringContainsString('hall-of-arthur', implode('', array_slice($answers(), 1)), 'no test otherwise');

        // The viewer taken out of the venue, the camera still on for everybody else
        $this->connection->executeStatement(
            'INSERT INTO live_video_ban (id, competition_id, participant_id, banned_at) VALUES (gen_uuid_v7(), :competition, :participant, ' . TestClock::SQL_NOW . ')',
            ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'participant' => OnlineRoundsFixture::PARTICIPANT_CONNECTED],
        );
        [, $people, $venue] = $answers();
        self::assertStringContainsString('"refused":"taken_out"', $venue, 'no test otherwise');
        self::assertStringNotContainsString('hall-of-arthur', $people);
        self::assertStringNotContainsString('hall-of-arthur', $venue);
        $this->connection->executeStatement('DELETE FROM live_video_ban');

        // A block, either way
        $this->connection->executeStatement('UPDATE competition_participant SET player_id = :player WHERE id = :id', ['player' => PlayerFixture::PLAYER_WITH_FAVORITES, 'id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]);

        foreach ([[PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_FAVORITES], [PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_REGULAR]] as [$blocker, $blocked]) {
            $this->connection->executeStatement('DELETE FROM user_block');
            self::assertStringContainsString('hall-of-arthur', implode('', array_slice($answers(), 1)), 'no test otherwise');
            $this->connection->executeStatement(
                "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (gen_uuid_v7(), :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
                ['blocker' => $blocker, 'blocked' => $blocked],
            );
            self::assertStringNotContainsString('hall-of-arthur', implode('', array_slice($answers(), 1)));
        }
    }

    private function videoOf(string $participantId): mixed
    {
        return $this->personOf($participantId)['video'] ?? null;
    }

    /**
     * @return array<mixed>
     */
    private function personOf(string $participantId): array
    {
        self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory::class)->forget(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
        self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeVenue::class)->forget($this->scope());
        self::getContainer()->get(OnlineAccessLight::class)->forget(OnlineRoundsFixture::TOKEN_CONNECTED);
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        $this->browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/people');
        self::assertResponseIsSuccessful();
        $json = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($json);
        self::assertIsArray($json['people'] ?? null);

        foreach ($json['people'] as $row) {
            if (is_array($row) && ($row['id'] ?? null) === $participantId) {
                return $row;
            }
        }

        return [];
    }

    /**
     * A camera turned on while its person still waited for their round (the walk of #1053: "Camera as it was" fired on
     * the waiting phones) leaves the lounge the moment that round's clock runs - a rule of reading, not of writing: no
     * viewer's answer lists it, its owner reads `off` (their page stops publishing it), and the clock's start itself
     * refreshes the lounge's cached answer (RoundStopwatchLiveUpdates → LoungeSignal::venueChanged()). After their Done
     * it is back. "Camera as it was" may ask by itself only after their round ran (`me.cameraAsItWas`).
     */
    public function testACameraTurnedOnWhileWaitingLeavesTheLoungeWhenTheRoundStarts(): void
    {
        $olivia = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
        $this->connection->executeStatement(
            "UPDATE online_round SET camera_mode = 'required', video_enabled = true WHERE round_id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $this->waitingAfterAWarmUp();
        // Arthur already has his result: in the lounge once the round runs
        $this->connection->executeStatement('UPDATE competition_participant_round SET result_seconds = 1900 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_ANONYMOUS]);
        // A board another test of the class left in the cache (the cache outlives the database's rollback)
        $this->forgetBoard();

        // Waiting for the round: the server takes her camera (nobody solves yet), but never asks for it by itself
        $me = $this->venueMe();
        self::assertArrayHasKey('refused', $me);
        self::assertNull($me['refused'], 'waiting: may be in the lounge - no test otherwise');
        self::assertFalse($me['cameraAsItWas'] ?? null, '"Camera as it was" before her round ran');
        self::assertTrue($this->camera('on')['done'] ?? null);
        self::assertSame('on', $this->venueMe()['camera'] ?? null);
        self::assertStringContainsString($olivia, $this->camerasSeenBy(OnlineRoundsFixture::TOKEN_ANONYMOUS), 'Arthur sees it while she waits - no test otherwise');

        // GO - through the stopwatch's own path, no cache forgotten by the test
        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:55:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::getContainer()->get(\SpeedPuzzling\Web\Services\RoundStopwatchLiveUpdates::class)->stopwatchChanged(OnlineRoundsFixture::ROUND_ONLINE_SOLO);

        $me = $this->venueMe();
        self::assertSame('still_solving', $me['refused'] ?? null);
        self::assertSame('off', $me['camera'] ?? null, 'her page must stop publishing it to the lounge');
        // The round's time running out is the next change by the clock alone (LoungeAccess::nextChangeAt())
        $limit = $this->connection->fetchOne('SELECT minutes_limit FROM competition_round WHERE id = :id', ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        self::assertIsNumeric($limit);
        $lounge = $this->venue()['lounge'] ?? null;
        self::assertIsArray($lounge);
        self::assertSame((new \DateTimeImmutable('2026-10-14 11:55:00 UTC'))->getTimestamp() * 1000 + (int) $limit * 60_000, $lounge['changesAtMs'] ?? null);
        self::assertFalse($me['cameraAsItWas'] ?? null);
        self::assertStringNotContainsString($olivia, $this->camerasSeenBy(OnlineRoundsFixture::TOKEN_ANONYMOUS), 'a solver\'s live camera reaches a lounge viewer');
        $day = self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeDays::class)->ofScope(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope());
        self::assertNotNull($day);
        self::assertSame([], self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeVenue::class)->of($day)['cameras'], 'the shared answer lists a solver\'s camera');

        // Her Done: back in the lounge, her camera as it was - "Camera as it was" has nothing to ask for
        $this->connection->executeStatement('UPDATE competition_participant_round SET result_seconds = 1800 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        $this->forgetBoard();
        $me = $this->venueMe();
        self::assertArrayHasKey('refused', $me);
        self::assertNull($me['refused']);
        self::assertSame('on', $me['camera'] ?? null);
        self::assertFalse($me['cameraAsItWas'] ?? null);
        self::assertStringContainsString($olivia, $this->camerasSeenBy(OnlineRoundsFixture::TOKEN_ANONYMOUS));
    }

    /**
     * Two devices of one entry (the walk of #1053): only the camera device (OnlineEntry::$activeDeviceId) turns the lounge's
     * camera on or off - the clock device's tap is refused; the person's "off" is kept on the server, so "Camera as it was"
     * of any of their devices never turns it back on; their own "on" does
     */
    public function testOnlyTheCameraDeviceTurnsTheLoungeCameraAndItsOffIsKept(): void
    {
        $this->connection->executeStatement(
            "UPDATE online_round SET camera_mode = 'required', video_enabled = true WHERE round_id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        // Her Done stands: in the lounge, "Camera as it was" may ask
        $this->connection->executeStatement('UPDATE competition_participant_round SET result_seconds = 1800 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:30:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $this->forgetBoard();
        self::assertTrue($this->venueMe()['cameraAsItWas'] ?? null, 'no test otherwise');

        self::assertSame(['done' => false, 'refused' => 'not_camera_device'], self::refusalOf($this->camera('on', 'the-clock-phone')));
        self::assertSame(['done' => false, 'refused' => 'not_camera_device'], self::refusalOf($this->camera('on', null)));
        self::assertSame('off', $this->venueMe()['camera'] ?? null);
        self::assertTrue($this->camera('on')['done'] ?? null, 'the camera device');
        self::assertSame(['done' => false, 'refused' => 'not_camera_device'], self::refusalOf($this->camera('off', 'the-clock-phone')));
        self::assertSame('on', $this->venueMe()['camera'] ?? null);

        // Her "off": kept - no device's "Camera as it was" asks again
        self::assertTrue($this->camera('off')['done'] ?? null);
        $me = $this->venueMe();
        self::assertSame('off', $me['camera'] ?? null);
        self::assertFalse($me['cameraAsItWas'] ?? null, 'her own off undone by "Camera as it was"');

        // Her own "on": shown again, and the choice is "on" again
        self::assertTrue($this->camera('on')['done'] ?? null);
        $me = $this->venueMe();
        self::assertSame('on', $me['camera'] ?? null);
        self::assertSame(OnlineRoundsFixture::DEVICE_CONNECTED, $me['cameraDevice'] ?? null, 'another device of hers must not take it for its own');

        // That device was gone for a minute: the camera is off, and stays off until she taps - never "as it was" by itself
        $beats = self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence::class);
        $this->connection->executeStatement("UPDATE online_lounge_camera SET shown_at = '2026-10-14 11:58:00'");
        $beats->seen(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, OnlineRoundsFixture::PARTICIPANT_CONNECTED, OnlineRoundsFixture::DEVICE_CONNECTED, RoundClock::milliseconds(TestClock::now()));
        self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeVenue::class)->forget($this->scope());
        $me = $this->venueMe();
        self::assertSame('off', $me['camera'] ?? null);
        self::assertFalse($me['cameraAsItWas'] ?? null);
        // Nobody wrote anything: the read that found it gone tells every page - once
        self::assertSame(1, $this->venueSignals());
        self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeVenue::class)->forget($this->scope());
        self::assertSame('off', $this->venueMe()['camera'] ?? null);
        self::assertSame(0, $this->venueSignals());
        self::assertTrue($this->camera('on')['done'] ?? null);
        self::assertSame('on', $this->venueMe()['camera'] ?? null);
        self::assertSame(0, $this->venueSignals(), 'a camera that is there is no news');
    }

    /**
     * The answer is the same for everybody for a second: it says how old it is, and never gets older than that - the cache
     * alone would keep it for up to two
     */
    public function testTheAnswerSaysHowOldItIsAndIsNeverOlderThanASecond(): void
    {
        $this->connection->executeStatement(
            "UPDATE online_round SET camera_mode = 'required', video_enabled = true WHERE round_id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $day = self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeDays::class)->ofScope(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope());
        self::assertNotNull($day);
        self::assertTrue($this->camera('on')['done'] ?? null);

        foreach ([900 => 900, 1500 => 0] as $laterMs => $ageMs) {
            $venue = self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeVenue::class);
            $clock = $this->clock();
            self::assertInstanceOf(\Symfony\Component\Clock\MockClock::class, $clock);
            $read = [];

            // Three tries: the cache itself lives a second of real time, which a busy computer may take
            for ($attempt = 0; $attempt < 3 && ($read['ageMs'] ?? null) !== $ageMs; $attempt++) {
                $venue->forget($this->scope());
                $now = $clock->now();
                $clock->modify('-' . $laterMs . ' milliseconds');
                $venue->of($day);
                $clock->modify($now->format('Y-m-d H:i:s.u'));
                $read = $this->venue();
            }

            self::assertSame($ageMs, $read['ageMs'] ?? null);
            self::assertIsArray($read['lounge'] ?? null);
            self::assertArrayNotHasKey('builtAtMs', $read['lounge']);
        }
    }

    /**
     * Their laptop takes the entry over while the phone shows their camera to the lounge: both are in the room under one
     * video id, so the phone's camera goes off with it - else the lounge would see the laptop's puzzle camera for as long as
     * the phone's page stays open
     */
    public function testAnotherDeviceTakingOverTheEntryTurnsTheLoungeCameraOff(): void
    {
        $this->connection->executeStatement(
            "UPDATE online_round SET camera_mode = 'required', video_enabled = true WHERE round_id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::assertTrue($this->camera('on')['done'] ?? null);
        self::assertSame('on', $this->venueMe()['camera'] ?? null);

        $this->deviceReady(OnlineRoundsFixture::DEVICE_CONNECTED);
        self::assertSame(0, $this->venueSignals());
        self::assertSame('on', $this->venueMe()['camera'] ?? null, 'ready again on the same device: stays');

        $this->deviceReady('the-laptop');
        self::assertSame(1, $this->venueSignals(), 'the pages hear of it');
        $venue = $this->venue();
        self::assertIsArray($venue['lounge'] ?? null);
        self::assertSame([[], ['h:*']], [$venue['lounge']['cameras'] ?? null, $venue['lounge']['seen'] ?? null]);
        self::assertFalse($this->venueMe()['cameraAsItWas'] ?? null, 'nothing of the laptop goes out by itself');
        self::assertTrue($this->camera('on', 'the-laptop')['done'] ?? null, 'her own tap there');
        self::assertSame('on', $this->venueMe()['camera'] ?? null);
    }

    private function clock(): \Psr\Clock\ClockInterface
    {
        return self::getContainer()->get(\Psr\Clock\ClockInterface::class);
    }

    private function deviceReady(string $deviceId): void
    {
        $this->browser->request('POST', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/events', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: json_encode([
            'deviceId' => $deviceId,
            'events' => [['id' => Uuid::uuid7()->toString(), 'type' => 'device.ready', 'clientMs' => RoundClock::milliseconds(TestClock::now()), 'roundId' => OnlineRoundsFixture::ROUND_ONLINE_SOLO, 'data' => (object) []]],
        ], JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"refused":[]', (string) $this->browser->getResponse()->getContent());
    }

    /**
     * How often the last request told the lounge's pages to read again
     */
    private function venueSignals(): int
    {
        $hub = $this->browser->getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(NullMercureHub::class, $hub);

        return count(array_filter($hub->getPublishedUpdates(), static fn (Update $update): bool => str_contains($update->getData(), '"online.venue"')));
    }

    /**
     * The planned start is no start (hosts begin late): the lounge waits for the clock, and nobody is told to read at the
     * planned moment. A countdown names its GO (`changesAtMs`, the walk of #1053: it opened late on the pages), and the page
     * reads then (lounge_panel.js changeReadDelayMs()) - nothing else signals that opening
     */
    public function testALoungeNotOpenYetSaysWhenItOpens(): void
    {
        $this->connection->executeStatement(
            'UPDATE competition_round SET stopwatch_status = NULL, stopwatch_started_at = NULL, stopwatch_stopped_at = NULL WHERE id = :id',
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $this->forgetBoard();
        $answer = $this->venue();
        $lounge = $answer['lounge'] ?? null;
        self::assertIsArray($lounge);
        self::assertFalse($lounge['open'] ?? null, 'planned for 11:30, it is 12:00 and nobody started it');
        self::assertSame('closed', $this->venueMe()['refused'] ?? null);

        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'scheduled', stopwatch_started_at = '2026-10-14 12:00:30' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::getContainer()->get(\SpeedPuzzling\Web\Services\RoundStopwatchLiveUpdates::class)->stopwatchChanged(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        $lounge = $this->venue()['lounge'] ?? null;
        self::assertIsArray($lounge);
        self::assertFalse($lounge['open'] ?? null, 'the countdown');
        self::assertSame((new \DateTimeImmutable('2026-10-14 12:00:30 UTC'))->getTimestamp() * 1000, $lounge['changesAtMs'] ?? null);
    }

    /**
     * A round earlier that day has run, the class's own round has not started: the lounge is open while its people wait
     */
    private function waitingAfterAWarmUp(): void
    {
        $warmUp = '018d0050-0000-0000-0000-0000000009c1';
        $this->connection->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, category, stopwatch_status, stopwatch_started_at) SELECT :id, competition_id, 'Warm-up', 20, '2026-10-14 11:00:00', 'warm-up', category, 'running', '2026-10-14 11:00:00' FROM competition_round WHERE id = :round",
            ['id' => $warmUp, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $this->connection->executeStatement(
            "INSERT INTO online_round (id, round_id, enabled_at, detection_mode, video_enabled, participants_see_each_other, studio_enabled, recording_enabled, unfinished_measure, missing_piece_rule)
             VALUES (gen_uuid_v7(), :round, '2026-10-14 10:00:00', 'off', true, false, false, false, 'left', 'complete_required')",
            ['round' => $warmUp],
        );
        $this->connection->executeStatement(
            'UPDATE competition_round SET stopwatch_status = NULL, stopwatch_started_at = NULL, stopwatch_stopped_at = NULL WHERE id = :id',
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
    }

    /**
     * "Start in 10 s" is a scheduled start - the cameras of the round's entrants leave the lounge at the click, before GO
     * (their puzzle is on them at GO); a start at a moment far ahead takes them out SOLVING_BEFORE_START_MS before it,
     * and the answer says when (`changesAtMs`) - nothing else would make a page read then
     */
    public function testAScheduledStartTakesTheEntrantsCamerasOutBeforeGo(): void
    {
        $olivia = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
        $this->connection->executeStatement(
            "UPDATE online_round SET camera_mode = 'required', video_enabled = true WHERE round_id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $this->connection->executeStatement('UPDATE competition_participant_round SET result_seconds = 1900 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_ANONYMOUS]);
        // A round earlier that day keeps the lounge open while this one waits for its start (the day's first start opens it)
        $this->waitingAfterAWarmUp();
        $this->forgetBoard();
        self::assertTrue($this->camera('on')['done'] ?? null);
        self::assertStringContainsString($olivia, $this->camerasSeenBy(OnlineRoundsFixture::TOKEN_ANONYMOUS), 'shown while she waits - no test otherwise');

        // A start at 12:10 (TestClock 12:00): still shown, and the answer names 12:09 - a minute before it, when the
        // entrants' cameras go
        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'scheduled', stopwatch_started_at = '2026-10-14 12:10:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::getContainer()->get(\SpeedPuzzling\Web\Services\RoundStopwatchLiveUpdates::class)->stopwatchChanged(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::assertStringContainsString($olivia, $this->camerasSeenBy(OnlineRoundsFixture::TOKEN_ANONYMOUS), 'a start ten minutes ahead hides nothing yet');
        $lounge = $this->venue()['lounge'] ?? null;
        self::assertIsArray($lounge);
        self::assertSame((new \DateTimeImmutable('2026-10-14 12:09:00 UTC'))->getTimestamp() * 1000, $lounge['changesAtMs'] ?? null);
        $day = self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeDays::class)->ofScope(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope());
        self::assertNotNull($day);
        $access = self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeAccess::class);
        self::assertSame([], $access->solvingRoundsOf($day), 'ten minutes ahead: nobody solves yet');

        // "Start in 10 s": out at the click, through the stopwatch's own path - GO itself writes and signals nothing
        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'scheduled', stopwatch_started_at = '2026-10-14 12:00:10' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::getContainer()->get(\SpeedPuzzling\Web\Services\RoundStopwatchLiveUpdates::class)->stopwatchChanged(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        $lounge = $this->venue()['lounge'] ?? null;
        self::assertIsArray($lounge);
        self::assertTrue($lounge['open'] ?? null, 'the lounge stays open - no test otherwise');
        self::assertStringNotContainsString($olivia, $this->camerasSeenBy(OnlineRoundsFixture::TOKEN_ANONYMOUS), 'the countdown runs - her puzzle will be on it at GO');
        self::assertSame('still_solving', $this->camera('on')['refused'] ?? null, 'turned on again in the countdown: refused, never a "done" nobody sees');
        $day = self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeDays::class)->ofScope(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope());
        self::assertNotNull($day);
        self::assertSame([OnlineRoundsFixture::ROUND_ONLINE_SOLO], $access->solvingRoundsOf($day));
    }

    /**
     * Done in one round, entered in another that starts within a minute: ShowLoungeCamera refuses their camera, so "camera
     * as it was" must not ask for it - its one ask would be used up
     */
    public function testCameraAsItWasDoesNotAskWhileAnotherRoundOfTheirsIsAboutToStart(): void
    {
        $this->connection->executeStatement("UPDATE online_round SET camera_mode = 'required', video_enabled = true WHERE round_id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $this->connection->executeStatement('UPDATE competition_participant_round SET result_seconds = 900 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        $this->connection->executeStatement("UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:30:00' WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $next = '018d0050-0000-0000-0000-0000000009c2';
        $this->connection->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, category) SELECT :id, competition_id, 'Next', 20, '2026-10-14 12:10:00', 'next', category FROM competition_round WHERE id = :round",
            ['id' => $next, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $this->connection->executeStatement(
            "INSERT INTO online_round (id, round_id, enabled_at, detection_mode, video_enabled, participants_see_each_other, studio_enabled, recording_enabled, unfinished_measure, missing_piece_rule)
             VALUES (gen_uuid_v7(), :round, '2026-10-14 10:00:00', 'off', true, false, false, false, 'left', 'complete_required')",
            ['round' => $next],
        );
        $this->connection->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id) VALUES (gen_uuid_v7(), :participant, :round)', ['participant' => OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'round' => $next]);
        $this->forgetBoard();
        self::assertTrue($this->venueMe()['cameraAsItWas'] ?? null, 'her round ran, the next is not near - no test otherwise');

        $this->connection->executeStatement("UPDATE competition_round SET stopwatch_status = 'scheduled', stopwatch_started_at = '2026-10-14 12:00:30' WHERE id = :id", ['id' => $next]);
        self::getContainer()->get(\SpeedPuzzling\Web\Services\RoundStopwatchLiveUpdates::class)->stopwatchChanged($next);
        $this->forgetBoard();
        $me = $this->venueMe();
        self::assertNull($me['refused'] ?? null, 'still in the lounge (done in the running round) - no test otherwise');
        self::assertFalse($me['cameraAsItWas'] ?? null);
        self::assertSame('still_solving', $this->camera('on')['refused'] ?? null, 'what the ask would have got');
    }

    /**
     * The participant ids of the cameras a link's venue answer lists, and the video ids its session may report
     */
    private function camerasSeenBy(string $token): string
    {
        self::getContainer()->get(OnlineAccessLight::class)->forget($token);
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        $this->browser->request('GET', '/api/compete/' . $token . '/venue');
        self::assertResponseIsSuccessful();
        $json = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($json);
        self::assertIsArray($json['lounge'] ?? null);

        return json_encode([$json['lounge']['cameras'] ?? null, $json['lounge']['seen'] ?? null], JSON_THROW_ON_ERROR);
    }

    private function forgetBoard(): void
    {
        self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard::class)->forget(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory::class)->forget(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
        self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeVenue::class)->forget($this->scope());
    }

    private function act(string $act): string
    {
        $this->browser->request('POST', '/en/online-competitions/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . '/moderation/act', [
            '_token' => 'csrf-token',
            'act' => $act,
            'day' => $this->scope(),
            'participant_id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED,
        ], server: ['HTTP_ACCEPT' => 'application/json']);
        $answer = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($answer);

        return $this->browser->getResponse()->getStatusCode() . ' ' . (is_string($answer['level'] ?? null) ? $answer['level'] : '');
    }

    private function wall(): mixed
    {
        return $this->venue()['wall'] ?? null;
    }

    /**
     * @return array<mixed>
     */
    private function venue(): array
    {
        self::getContainer()->get(OnlineAccessLight::class)->forget(OnlineRoundsFixture::TOKEN_CONNECTED);
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        $this->browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/venue');
        self::assertResponseIsSuccessful();
        $json = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($json);

        return $json;
    }

    /**
     * @return array<mixed>
     */
    private function camera(string $action, null|string $deviceId = OnlineRoundsFixture::DEVICE_CONNECTED): array
    {
        self::getContainer()->get(OnlineAccessLight::class)->forget(OnlineRoundsFixture::TOKEN_CONNECTED);
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        $this->browser->request('POST', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/lounge/camera', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: json_encode(['action' => $action, 'deviceId' => $deviceId], JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        $json = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($json);

        return $json;
    }

    /**
     * @param array<mixed> $answer
     * @return array<mixed>
     */
    private static function refusalOf(array $answer): array
    {
        return array_intersect_key($answer, ['done' => true, 'refused' => true]);
    }

    private function scope(): string
    {
        return LiveVideoScope::hall(self::getContainer()->get(CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO))->value;
    }

    /**
     * @return array<mixed>
     */
    private function venueMe(): array
    {
        self::getContainer()->get(OnlineAccessLight::class)->forget(OnlineRoundsFixture::TOKEN_CONNECTED);
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        $this->browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/venue');
        self::assertResponseIsSuccessful();
        $json = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($json);
        self::assertIsArray($json['me'] ?? null);

        return $json['me'];
    }

    /**
     * @return array<mixed>
     */
    private function voice(string $action): array
    {
        self::getContainer()->get(OnlineAccessLight::class)->forget(OnlineRoundsFixture::TOKEN_CONNECTED);
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        $this->browser->request('POST', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/lounge/voice', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: json_encode(['action' => $action], JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        $json = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($json);

        return $json;
    }

    /**
     * @return array{text: string, refused: mixed}
     */
    private function read(): array
    {
        self::getContainer()->get(OnlineAccessLight::class)->forget(OnlineRoundsFixture::TOKEN_CONNECTED);
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        $this->browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/lounge');
        self::assertResponseIsSuccessful();
        $text = (string) $this->browser->getResponse()->getContent();
        $json = json_decode($text, true);
        self::assertIsArray($json);

        return ['text' => $text, 'refused' => $json['refused'] ?? null];
    }
}
