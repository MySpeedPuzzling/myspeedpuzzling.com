<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Compete;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * The lounge's chat read (`GET /api/compete/{token}/lounge`, venue-parts.md §4 "Who gets in"): only for whom may be in
 * the lounge now - somebody still solving reads nothing of what the finishers say about the puzzle, nor does anybody
 * once a host closed the lounge.
 */
final class ApiLoungeControllerTest extends WebTestCase
{
    private KernelBrowser $browser;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->connection = self::getContainer()->get(Connection::class);
        // The round began half an hour ago (TestClock 12:00 UTC), its clock not running: the lounge is open
        $this->connection->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 11:30:00', stopwatch_status = NULL, stopwatch_started_at = NULL, stopwatch_stopped_at = NULL WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        // Arthur finished and talks about the puzzle
        $this->connection->executeStatement(
            "INSERT INTO online_message (id, competition_id, round_id, channel, kind, participant_id, text, received_at, scope, scope_seq)
             VALUES (gen_uuid_v7(), :competition, :round, 'lounge', 'text', :participant, 'The sky was the hardest part', " . TestClock::SQL_NOW . ', :scope, 1)',
            ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO, 'participant' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'scope' => LiveVideoScope::hall($round)->value],
        );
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
     * A simple-timer round has no video: nobody could hear a microphone, so the lounge is chat only for its people - the
     * venue says so (`me.video: false`) and the server refuses a voice (`not_in_room`), whatever the provider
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
        self::assertSame(['p:' . OnlineRoundsFixture::PARTICIPANT_CONNECTED], $this->connection->fetchFirstColumn('SELECT custom_participant_id FROM live_video_voice'));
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
            [['kind' => 'participant', 'id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]],
            $venue['lounge']['cameras'] ?? null,
        );
        self::assertSame(['h:*', 'p:' . OnlineRoundsFixture::PARTICIPANT_CONNECTED], $venue['lounge']['seen'] ?? null);
        self::assertTrue($this->camera('off')['done'] ?? null);
        self::assertSame('off', $this->venueMe()['camera'] ?? null);
        self::assertSame([], $this->connection->fetchFirstColumn('SELECT id FROM online_lounge_camera'));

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
            ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'scope' => $this->scope(), 'participant' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'identity' => 'p:' . OnlineRoundsFixture::PARTICIPANT_ANONYMOUS],
        );
        self::assertSame('p:' . OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, $this->videoOf(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS));

        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::assertNull($this->videoOf(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS), 'still solving: not met by the lounge');
    }

    private function videoOf(string $participantId): mixed
    {
        self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory::class)->forget(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
        self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeVenue::class)->forget($this->scope());
        self::getContainer()->get(CacheInterface::class)->delete(OnlineAccessLight::cacheKey(OnlineRoundsFixture::TOKEN_CONNECTED));
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        $this->browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/people');
        self::assertResponseIsSuccessful();
        $json = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($json);
        self::assertIsArray($json['people'] ?? null);

        foreach ($json['people'] as $row) {
            if (is_array($row) && ($row['id'] ?? null) === $participantId) {
                return $row['video'] ?? null;
            }
        }

        return null;
    }

    /**
     * LiveKit: a lounge camera goes to exactly the people the server lists in `me.cameraViewers` (the page sets the track
     * permission to them besides the round's own rule) - never to somebody still solving, nor across a block either way
     */
    public function testOnLiveKitTheServerListsWhoMayReceiveALoungeCamera(): void
    {
        $arthur = ['p:' . OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'p:' . OnlineRoundsFixture::PARTICIPANT_ANONYMOUS . ':screen'];
        $this->connection->executeStatement(
            "UPDATE online_round SET camera_mode = 'required', video_enabled = true WHERE round_id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::assertNull($this->venueMe()['cameraViewers'], 'no camera: no list');
        self::assertTrue($this->camera('on')['done'] ?? null);
        // Arthur is in her round; Nora is not entered there (another LiveKit room); never herself
        self::assertSame($arthur, $this->venueMe()['cameraViewers']);

        // The round runs: she is done (her result), Arthur still solves - he may not receive it
        $this->connection->executeStatement('UPDATE competition_participant_round SET result_seconds = 1800 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $this->forgetBoard();
        self::assertSame('on', $this->venueMe()['camera'] ?? null, 'her camera stays shown');
        self::assertSame([], $this->venueMe()['cameraViewers'], 'still solving: not on the list');

        // He is done too: on the list again
        $this->connection->executeStatement('UPDATE competition_participant_round SET result_seconds = 1900 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_ANONYMOUS]);
        $this->forgetBoard();
        self::assertSame($arthur, $this->venueMe()['cameraViewers']);

        // He blocked her: never on her list
        $this->connection->executeStatement('UPDATE competition_participant SET player_id = :player WHERE id = :id', ['player' => PlayerFixture::PLAYER_WITH_STRIPE, 'id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]);
        $this->connection->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (gen_uuid_v7(), :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['blocker' => PlayerFixture::PLAYER_WITH_STRIPE, 'blocked' => PlayerFixture::PLAYER_REGULAR],
        );
        $this->forgetBoard();
        self::assertSame([], $this->venueMe()['cameraViewers'], 'who blocked her');

        // She blocked him: neither
        $this->connection->executeStatement('DELETE FROM user_block WHERE blocker_id = :blocker', ['blocker' => PlayerFixture::PLAYER_WITH_STRIPE]);
        $this->forgetBoard();
        self::assertSame($arthur, $this->venueMe()['cameraViewers'], 'the block lifted');
        $this->connection->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (gen_uuid_v7(), :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['blocker' => PlayerFixture::PLAYER_REGULAR, 'blocked' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
        self::assertSame([], $this->venueMe()['cameraViewers'], 'whom she blocked');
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
        self::assertFalse($me['cameraAsItWas'] ?? null);
        self::assertStringNotContainsString($olivia, $this->camerasSeenBy(OnlineRoundsFixture::TOKEN_ANONYMOUS), 'a solver\'s live camera reaches a lounge viewer');
        $day = self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeDays::class)->ofScope(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope());
        self::assertNotNull($day);
        self::assertSame([], self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeVenue::class)->of($day)['cameras'], 'the shared answer lists a solver\'s camera');

        // Her Done: back in the lounge, her camera as it was - and now "Camera as it was" may ask by itself
        $this->connection->executeStatement('UPDATE competition_participant_round SET result_seconds = 1800 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        $this->forgetBoard();
        $me = $this->venueMe();
        self::assertArrayHasKey('refused', $me);
        self::assertNull($me['refused']);
        self::assertSame('on', $me['camera'] ?? null);
        self::assertTrue($me['cameraAsItWas'] ?? null);
        self::assertStringContainsString($olivia, $this->camerasSeenBy(OnlineRoundsFixture::TOKEN_ANONYMOUS));
    }

    /**
     * The participant ids of the cameras a link's venue answer lists, and the video ids its session may report
     */
    private function camerasSeenBy(string $token): string
    {
        self::getContainer()->get(CacheInterface::class)->delete(OnlineAccessLight::cacheKey($token));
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
        self::getContainer()->get(CacheInterface::class)->delete(OnlineAccessLight::cacheKey(OnlineRoundsFixture::TOKEN_CONNECTED));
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
    private function camera(string $action): array
    {
        self::getContainer()->get(CacheInterface::class)->delete(OnlineAccessLight::cacheKey(OnlineRoundsFixture::TOKEN_CONNECTED));
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        $this->browser->request('POST', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/lounge/camera', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: json_encode(['action' => $action], JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        $json = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($json);

        return $json;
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
        self::getContainer()->get(CacheInterface::class)->delete(OnlineAccessLight::cacheKey(OnlineRoundsFixture::TOKEN_CONNECTED));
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
        self::getContainer()->get(CacheInterface::class)->delete(OnlineAccessLight::cacheKey(OnlineRoundsFixture::TOKEN_CONNECTED));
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
        self::getContainer()->get(CacheInterface::class)->delete(OnlineAccessLight::cacheKey(OnlineRoundsFixture::TOKEN_CONNECTED));
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        $this->browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/lounge');
        self::assertResponseIsSuccessful();
        $text = (string) $this->browser->getResponse()->getContent();
        $json = json_decode($text, true);
        self::assertIsArray($json);

        return ['text' => $text, 'refused' => $json['refused'] ?? null];
    }
}
