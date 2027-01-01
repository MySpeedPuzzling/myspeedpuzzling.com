<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineRounds;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\MockClock;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\UpdateOnlineRoundSettings;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\StudioInvite;
use SpeedPuzzling\Web\Message\AllowPrivateProfileViewer;
use SpeedPuzzling\Web\Message\BlockUser;
use SpeedPuzzling\Web\Message\EditPlayerVisibility;
use SpeedPuzzling\Web\Message\InviteToStudio;
use SpeedPuzzling\Web\Message\RecordLiveVideoHost;
use SpeedPuzzling\Web\Message\RemoveFromLiveVideo;
use SpeedPuzzling\Web\Message\UnblockUser;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Results\LiveVideoRemoval;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoKeys;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeople;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Services\RoundStopwatchLiveUpdates;
use SpeedPuzzling\Web\Tests\Controller\Compete\CompeteApiRequests;
use SpeedPuzzling\Web\Tests\MessageHandler\ParticipantsSheet\SheetChangeSets;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Who is who in an online event (docs/features/online-competitions/venue-parts.md §0, §1; OnlinePeople): the holder of a
 * personal link, the hosts and the public watch page each get their own answer to the same question. Olivia holds the
 * link and is PLAYER_REGULAR, Arthur is linked to PLAYER_WITH_STRIPE here, Nora is a guest - all three entered in the round.
 */
final class OnlinePeopleTest extends WebTestCase
{
    use CompeteApiRequests;
    use SheetChangeSets;
    use LiveVideoTesting;

    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string EVENT = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    private const string ARTHUR = OnlineRoundsFixture::PARTICIPANT_ANONYMOUS;
    private const string NORA = OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN;
    private const string ARTHURS_PLAYER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string AVATAR = 'avatars/' . self::ARTHURS_PLAYER . '-1.jpg';

    private KernelBrowser $browser;

    private Connection $database;

    protected function setUp(): void
    {
        self::resetLiveVideoDoubles();
        $this->restart();
    }

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();

        parent::tearDown();
    }

    public function testEverybodyTheViewerMayMeet(): void
    {
        $this->start();

        $answer = $this->asOlivia();

        self::assertSame(['serverNowMs', 'people', 'hosts', 'self', 'cameraHostsOnly', 'stripChangesAtMs', 'ageMs'], array_keys($answer));
        self::assertSame(self::OLIVIA, $answer['self'], 'her other device is not one of the others');
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSame([], $answer['hosts'], 'no host asked for a key yet');
        $people = self::people($answer);
        self::assertSame([self::OLIVIA, self::ARTHUR, self::NORA], array_keys($people));
        self::assertSame([
            'id' => self::ARTHUR,
            'name' => 'Arthur Anonymous',
            'country' => 'gb',
            'avatar' => self::string($people[self::ARTHUR]['avatar']),
            // Not before his first key
            'video' => null,
            // Part B (venue-parts.md §1): his card opens, Olivia does not follow him
            'following' => false,
            'card' => true,
            // On the compete page's strip: they see each other in the link's round (OnlinePeople::stripPeopleOf())
            'strip' => true,
        ], $people[self::ARTHUR]);
        self::assertStringEndsWith('/preset:puzzle_small/plain/' . self::AVATAR, self::string($people[self::ARTHUR]['avatar']));
        self::assertNull($people[self::NORA]['avatar']);

        $this->browser->request('GET', self::api('NobodysLinkAtAll2345xx', 'people'));
        self::assertResponseStatusCodeSame(404);
    }

    public function testANumberIsAPersonOnceTheyHaveAKey(): void
    {
        $this->start();
        self::assertNull(self::people($this->asOlivia())[self::ARTHUR]['video']);

        $this->ask(OnlineRoundsFixture::TOKEN_ANONYMOUS);
        $number = self::string(self::json($this->browser)['identity']);

        // At once, though the answer before was cached - an unknown camera must get its name with the next read
        $people = self::people($this->asOlivia());
        self::assertSame($number, $people[self::ARTHUR]['video']);
        self::assertNull($people[self::NORA]['video']);
    }

    /**
     * The number somebody only listens with (a round without Live video) is told to nobody: nothing can come from it, and
     * the number of their camera must not be taken for it, whichever was made first
     */
    public function testTheNumberSomebodyListensWithIsNobodys(): void
    {
        $this->start();
        $liveVideo = fn (bool $on) => $this->database->executeStatement('UPDATE online_round SET video_enabled = :on WHERE round_id = :round', ['on' => $on ? 'true' : 'false', 'round' => self::ROUND]);
        $liveVideo(false);
        $this->ask(OnlineRoundsFixture::TOKEN_ANONYMOUS);
        self::assertStringStartsWith('l:', self::string(self::json($this->browser)['identity']));
        self::getContainer()->get(OnlinePeopleDirectory::class)->forget(self::EVENT);
        self::assertNull(self::people($this->asOlivia())[self::ARTHUR]['video']);

        $liveVideo(true);
        $this->ask(OnlineRoundsFixture::TOKEN_ANONYMOUS);
        $number = self::string(self::json($this->browser)['identity']);
        self::assertStringStartsWith('p:', $number);
        self::assertSame($number, self::people($this->asOlivia())[self::ARTHUR]['video']);
    }

    public function testAPrivateProfileIsTheOrganisersNameAndNothingElseForWhoMayNotSeeIt(): void
    {
        $this->start();
        $this->edit(new EditPlayerVisibility(self::ARTHURS_PLAYER, true));

        $masked = $this->asOlivia();
        self::assertSame(['id' => self::ARTHUR, 'name' => 'Arthur Anonymous', 'country' => 'gb', 'avatar' => null, 'video' => null, 'following' => false, 'card' => false, 'strip' => true], self::people($masked)[self::ARTHUR]);
        self::assertStringNotContainsStringIgnoringCase(self::ARTHURS_PLAYER, (string) json_encode($masked));

        // The flag of the profile is the profile's too
        $this->database->executeStatement('UPDATE competition_participant SET country = NULL WHERE id = :id', ['id' => self::ARTHUR]);
        $this->database->executeStatement("UPDATE player SET country = 'fr' WHERE id = :id", ['id' => self::ARTHURS_PLAYER]);
        $this->forget();
        self::assertNull(self::people($this->asOlivia())[self::ARTHUR]['country']);

        // Arthur lets her
        $this->edit(new AllowPrivateProfileViewer(self::ARTHURS_PLAYER, PlayerFixture::PLAYER_REGULAR));
        $shown = self::people($this->asOlivia())[self::ARTHUR];
        self::assertSame('fr', $shown['country']);
        self::assertNotNull($shown['avatar']);

        // She is nobody special on his link, and on his own link he sees himself
        $this->database->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        $this->forget();
        $his = self::people($this->askWho(OnlineRoundsFixture::TOKEN_ANONYMOUS));
        self::assertNull($his[self::OLIVIA]['avatar']);
        self::assertNotNull($his[self::ARTHUR]['avatar']);
    }

    /**
     * A waitlisted person has no spot and no personal link: their name and picture are nobody's to see
     */
    public function testNobodyOfTheWaitlistIsInAnyAnswer(): void
    {
        $this->start();
        $this->database->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => self::EVENT]);
        self::bus()->dispatch(new InviteToStudio(self::EVENT, self::ROUND, self::ARTHUR, PlayerFixture::PLAYER_ADMIN));
        $this->database->executeStatement("UPDATE competition_participant SET registration_status = 'waitlisted' WHERE id = :id", ['id' => self::ARTHUR]);
        $this->forget();

        self::assertSame([self::OLIVIA, self::NORA], array_keys(self::people($this->asOlivia())));
        self::assertSame([], $this->asSpectator()['people']);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', '/en/online-rounds/' . self::ROUND . '/people.json', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame([self::OLIVIA, self::NORA], array_keys(self::people(self::answer($this->browser))));

        $this->edit(new EditPlayerVisibility(self::ARTHURS_PLAYER, true));
        self::assertSame([], $this->signals(), 'nobody shows them, so nobody has to read again');

        // Promoted: there with the next read
        $this->database->executeStatement("UPDATE competition_participant SET registration_status = 'reserved' WHERE id = :id", ['id' => self::ARTHUR]);
        $this->forget();
        self::assertArrayHasKey(self::ARTHUR, self::people($this->asOlivia()));
    }

    /**
     * A round moves to another event and brings its studio along (MoveRoundToCompetitionHandler): whose room it once was
     * says nothing about a participant, who belongs to one event
     */
    public function testANumberCountsWhicheverEventTheRoomCameFrom(): void
    {
        $this->start();
        $this->ask(OnlineRoundsFixture::TOKEN_ANONYMOUS);
        $number = self::string(self::json($this->browser)['identity']);
        $this->database->executeStatement('UPDATE live_video_room SET competition_id = :other', ['other' => CompetitionFixture::COMPETITION_WJPC_2024]);
        $this->forget();

        self::assertSame($number, self::people($this->asOlivia())[self::ARTHUR]['video']);
        $this->ask(OnlineRoundsFixture::TOKEN_ANONYMOUS);
        self::assertSame($number, self::json($this->browser)['identity']);
        self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM live_video_member'));

        $removal = self::bus()->dispatch(new RemoveFromLiveVideo(self::EVENT, [self::ARTHUR]))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(LiveVideoRemoval::class, $removal);
        self::assertSame(1, $removal->removed, 'a ban finds them');

        // "Only take out" stores no ban: their page asks again at once (RoomLink rejoinAfterRemoval) and gets a key of a
        // new RealtimeKit participant - the deleted one's tokens are revoked, never refreshed
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM live_video_member'));
        $this->ask(OnlineRoundsFixture::TOKEN_ANONYMOUS);
        self::assertIsString(self::json($this->browser)['token'] ?? null, 'joined again');
        self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM live_video_member'));
    }

    public function testManyViewersBehindOneAddressCountApartFromTheKeys(): void
    {
        $this->start();
        $this->database->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => self::EVENT]);
        $ip = '198.51.100.' . random_int(1, 254);
        $read = function () use ($ip): int {
            $this->browser->request('GET', '/en/online-rounds/' . self::ROUND . '/watch/people', server: ['REMOTE_ADDR' => $ip]);

            return $this->browser->getResponse()->getStatusCode();
        };
        $limiters = [];

        try {
            foreach (['online_watch_ip' => 200, 'online_watch_people_ip' => 429] as $name => $expected) {
                $factory = $this->browser->getContainer()->get('online_rate_limiter.' . $name);
                self::assertInstanceOf(RateLimiterFactoryInterface::class, $factory);
                $limiter = $factory->create($ip);
                $limiters[] = $limiter;
                $limiter->consume($limiter->consume(0)->getRemainingTokens());
                self::assertSame($expected, $read(), $name);
            }

            self::assertGreaterThanOrEqual(1, (int) $this->browser->getResponse()->headers->get('Retry-After'));
        } finally {
            foreach ($limiters as $limiter) {
                $limiter->reset();
            }
        }
    }

    /**
     * A participant's page learns only of whom it may meet (venue.md §2.7): the people of their rounds while the round's
     * "Participants see each other" is on; with it off themselves, their own pair or team and the studio's guests on air.
     * The hosts see everybody.
     */
    public function testAParticipantLearnsOnlyOfWhomTheyMayMeet(): void
    {
        $this->start();
        $hosts = function (): array {
            TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
            $this->browser->request('GET', '/en/online-rounds/' . self::ROUND . '/people.json', server: ['HTTP_ACCEPT' => 'application/json']);
            $answer = array_keys(self::people(self::answer($this->browser)));
            $this->browser->getCookieJar()->clear();

            return $answer;
        };

        // Nora races in another round of the event
        $other = Uuid::uuid7()->toString();
        $this->database->executeStatement('CREATE TEMP TABLE copied_round AS SELECT * FROM competition_round WHERE id = :id', ['id' => self::ROUND]);
        $this->database->executeStatement("UPDATE copied_round SET id = :other, slug = 'another-round'", ['other' => $other]);
        $this->database->executeStatement('INSERT INTO competition_round SELECT * FROM copied_round');
        $this->database->executeStatement('DROP TABLE copied_round');
        $this->database->executeStatement('UPDATE competition_participant_round SET round_id = :other WHERE participant_id = :nora', ['other' => $other, 'nora' => self::NORA]);
        $this->forget();
        self::assertSame([self::OLIVIA, self::ARTHUR], array_keys(self::people($this->asOlivia())));
        self::assertSame([self::OLIVIA, self::ARTHUR, self::NORA], $hosts());

        // The round's switch off: only herself
        self::turnRoundVideoOn($this->database, seeEachOther: false);
        self::assertSame([self::OLIVIA], array_keys(self::people($this->asOlivia())));
        self::assertSame([self::OLIVIA, self::ARTHUR, self::NORA], $hosts());

        // ... and Arthur once he went on air in the studio, not before
        $this->database->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => self::EVENT]);
        self::bus()->dispatch(new InviteToStudio(self::EVENT, self::ROUND, self::ARTHUR, PlayerFixture::PLAYER_ADMIN));
        self::assertSame([self::OLIVIA], array_keys(self::people($this->asOlivia())));
        $this->database->executeStatement("UPDATE studio_invite SET status = 'joined' WHERE participant_id = :arthur", ['arthur' => self::ARTHUR]);
        self::assertSame([self::OLIVIA, self::ARTHUR], array_keys(self::people($this->asOlivia())));

        // ... and Nora in a pair with her
        $pair = Uuid::uuid7()->toString();
        $this->database->insert('competition_team', ['id' => $pair, 'round_id' => self::ROUND]);
        $this->database->executeStatement('UPDATE competition_participant_round SET round_id = :round WHERE participant_id = :nora', ['round' => self::ROUND, 'nora' => self::NORA]);
        $this->database->executeStatement('UPDATE competition_participant_round SET team_id = :pair WHERE participant_id IN (:olivia, :nora) AND round_id = :round', ['pair' => $pair, 'olivia' => self::OLIVIA, 'nora' => self::NORA, 'round' => self::ROUND]);
        $this->forget();
        self::assertSame([self::OLIVIA, self::ARTHUR, self::NORA], array_keys(self::people($this->asOlivia())));
    }

    /**
     * Somebody asked to the stage (venue-parts.md §3 "As built: E2") is never met through the studio's guests on air: the
     * stage invitation is no studio invitation, so a person still solving the round never learns of them - joined, or
     * ended long ago. A finished viewer meets them by the stage's own rules (their voice, their lounge camera).
     */
    public function testAStageGuestIsNeverMetAsAStudioGuest(): void
    {
        $this->start();
        self::turnRoundVideoOn($this->database, seeEachOther: false);
        $this->database->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => self::EVENT]);
        $insert = fn (string $place, string $status) => $this->database->insert('studio_invite', [
            'id' => Uuid::uuid7()->toString(),
            'round_id' => self::ROUND,
            'participant_id' => self::ARTHUR,
            'invited_by_id' => PlayerFixture::PLAYER_ADMIN,
            'invited_at' => '2026-10-14 12:00:00',
            'status' => $status,
            'place' => $place,
        ]);

        foreach (['joined', 'ended'] as $status) {
            $this->database->executeStatement('DELETE FROM studio_invite');
            $insert('stage', $status);
            $this->forget();
            self::assertSame([self::OLIVIA], array_keys(self::people($this->asOlivia())), "a stage guest ({$status}) reached the round's people");
        }

        // ... the studio's guest on air is met, as ever (the control: the same row in the studio)
        $this->database->executeStatement('DELETE FROM studio_invite');
        $insert('studio', 'ended');
        $this->forget();
        self::assertSame([self::OLIVIA, self::ARTHUR], array_keys(self::people($this->asOlivia())));
    }

    /**
     * With the switch off, a participant a host lets speak in the hall is heard by everybody - so they are known to
     * everybody. The voice is kept by their number of the day.
     */
    public function testWhoMaySpeakInTheHallIsKnownToEverybody(): void
    {
        $this->start();
        self::turnRoundVideoOn($this->database, seeEachOther: false);
        $this->ask(OnlineRoundsFixture::TOKEN_ANONYMOUS);
        $number = self::string(self::json($this->browser)['identity']);
        $this->forget();
        self::assertSame([self::OLIVIA], array_keys(self::people($this->asOlivia())));

        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(self::ROUND);
        self::assertSame($number, self::getContainer()->get(LiveVideoKeys::class)->identityOf($round, self::ARTHUR), 'the voice is kept as the host page sends it');
        $this->database->insert('live_video_voice', [
            'id' => Uuid::uuid7()->toString(),
            'competition_id' => self::EVENT,
            'scope' => LiveVideoScope::hall($round)->value,
            'custom_participant_id' => $number,
            'allowed_at' => '2026-12-18 10:00:00',
        ]);
        self::assertSame([self::OLIVIA, self::ARTHUR], array_keys(self::people($this->asOlivia())));
    }

    /**
     * The live board (venue-parts.md §2) names everybody entered in the link's round, decided for this viewer like every
     * other name: marked `boardOnly`, without a video id (no page shows or plays them by it), whoever the viewer blocked
     * missing, a private player masked
     */
    public function testTheRoundsOthersAreNamedForTheLiveBoardOnlyAndBlocksCount(): void
    {
        $this->start();
        self::turnRoundVideoOn($this->database, seeEachOther: false);
        $this->forget();

        $everybody = self::everybody($this->asOlivia());
        self::assertSame([self::OLIVIA], array_keys(self::people($this->asOlivia())), 'whom she may meet is unchanged');
        self::assertArrayHasKey(self::ARTHUR, $everybody);
        self::assertNull($everybody[self::ARTHUR]['video']);
        self::assertTrue($everybody[self::ARTHUR]['boardOnly']);
        self::assertArrayNotHasKey('boardOnly', $everybody[self::OLIVIA]);

        // A private Arthur: masked as everywhere on these pages
        $this->edit(new EditPlayerVisibility(self::ARTHURS_PLAYER, true));
        $masked = self::everybody($this->asOlivia())[self::ARTHUR] ?? null;
        self::assertIsArray($masked);
        self::assertNull($masked['avatar']);

        // Blocked: missing - the page draws no row for him
        $this->edit(new BlockUser(blockerId: PlayerFixture::PLAYER_REGULAR, blockedId: self::ARTHURS_PLAYER));
        self::assertArrayNotHasKey(self::ARTHUR, self::everybody($this->asOlivia()));
    }

    /**
     * The rows behind the answer are kept for a moment: it says how old the oldest of them is, and they are never older than
     * the directory promises - the cache alone would keep them longer
     */
    public function testTheAnswerSaysHowOldItsRowsAre(): void
    {
        $clock = $this->frozenClock();
        self::assertInstanceOf(MockClock::class, $clock);
        $directory = self::getContainer()->get(OnlinePeopleDirectory::class);
        $board = self::getContainer()->get(OnlineBoard::class);
        $this->database->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:55:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        // Somebody is on the strip, so who is done matters: the board counts
        $this->database->executeStatement('UPDATE online_round SET participants_see_each_other = true WHERE round_id = :id', ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $now = $clock->now();

        // [the directory's age, the board's age, what the answer says]
        foreach ([[2900, 0, 2900], [0, 1700, 1700], [3500, 0, 0]] as [$directoryAge, $boardAge, $expected]) {
            $said = null;

            // Three tries: the cache counts real seconds, which a busy computer may take
            for ($try = 0; $try < 3 && $said !== $expected; $try++) {
                $directory->forget(self::EVENT);
                $board->forget(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
                $clock->modify('-' . $directoryAge . ' milliseconds');
                $directory->of(self::EVENT);
                $clock->modify($now->format('Y-m-d H:i:s.u'));
                $clock->modify('-' . $boardAge . ' milliseconds');
                $board->of(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
                $clock->modify($now->format('Y-m-d H:i:s.u'));
                $said = $this->asOlivia()['ageMs'] ?? null;
            }

            self::assertSame($expected, $said);
        }
    }

    public function testSomebodySolvingAnotherRoundIsNotOnTheStripOfThisOne(): void
    {
        $this->start();
        $other = $this->anotherRound([self::ARTHUR]);
        $onStrip = fn (): bool => $this->isOnOliviasStrip(self::ARTHUR);
        self::assertTrue($onStrip(), 'both wait - no test otherwise');

        $this->clock($other, 'scheduled', '2026-10-14 12:10:00');
        self::assertTrue($onStrip(), 'a start ten minutes ahead');
        self::assertFalse($this->staysOnOliviasStrip(self::ARTHUR), 'he may start there any moment: off the strip when no newer answer comes');
        self::assertSame(new \DateTimeImmutable('2026-10-14 12:09:00 UTC')->getTimestamp() * 1000, $this->asOlivia()['stripChangesAtMs'], 'the page reads again a minute before it');
        $this->clock($other, 'scheduled', '2026-10-14 12:00:10');
        self::assertFalse($onStrip(), '"Start in 10 s": his puzzle is on his camera at GO');
        $this->clock($other, 'running', '2026-10-14 11:50:00');
        self::assertFalse($onStrip(), 'he solves the other round');
        self::assertTrue($this->isOnOliviasStrip(self::NORA), 'who is only in this round stays');

        // Done there: back
        $this->database->executeStatement('UPDATE competition_participant_round SET result_seconds = 600 WHERE participant_id = :id AND round_id = :round', ['id' => self::ARTHUR, 'round' => $other]);
        self::getContainer()->get(OnlineBoard::class)->forget($other);
        self::assertTrue($onStrip());

        // Solving the very round she is in is what the strip is for
        $this->clock($other, null, null);
        $this->clock(self::ROUND, 'running', '2026-10-14 11:50:00');
        self::assertTrue($onStrip());
        self::assertTrue($this->staysOnOliviasStrip(self::ARTHUR), 'also on an old answer');
    }

    public function testTheOwnPairStaysOnTheStripWhileSolvingAnotherRound(): void
    {
        $this->start();
        $team = Uuid::uuid7()->toString();
        $this->database->executeStatement("INSERT INTO competition_team (id, round_id, name) VALUES (:id, :round, 'Pair')", ['id' => $team, 'round' => self::ROUND]);
        $this->database->executeStatement('UPDATE competition_participant_round SET team_id = :team WHERE round_id = :round AND participant_id IN (:ids)', ['team' => $team, 'round' => self::ROUND, 'ids' => [self::OLIVIA, self::ARTHUR]], ['ids' => ArrayParameterType::STRING]);
        $this->clock($this->anotherRound([self::ARTHUR, self::NORA]), 'running', '2026-10-14 11:50:00');

        self::assertFalse($this->isOnOliviasStrip(self::NORA), 'solving another round - no test otherwise');
        self::assertTrue($this->isOnOliviasStrip(self::ARTHUR));
        self::assertTrue($this->staysOnOliviasStrip(self::ARTHUR), 'also on an old answer');
    }

    /**
     * A round without the box picture (Unboxed): the others' tables would show it - and who has finished may still take the
     * Done back and puzzle on. Until the round is over for everybody the page gets nobody's camera but the hosts'
     */
    public function testARoundWithoutTheBoxPictureShowsNobodysCameraUntilItIsOver(): void
    {
        $this->start();
        $this->ask(OnlineRoundsFixture::TOKEN_ANONYMOUS);
        $number = self::string(self::json($this->browser)['identity']);
        $camera = function (): mixed {
            $this->forget();
            self::getContainer()->get(EntityManagerInterface::class)->clear();

            return self::people($this->asOlivia())[self::ARTHUR]['video'];
        };
        $this->clock(self::ROUND, 'running', '2026-10-14 11:50:00');
        $this->database->executeStatement('UPDATE competition_participant_round SET result_seconds = 600 WHERE participant_id = :id AND round_id = :round', ['id' => self::OLIVIA, 'round' => self::ROUND]);
        self::getContainer()->get(OnlineBoard::class)->forget(self::ROUND);
        self::assertSame($number, $camera(), 'Olivia has finished, Arthur puzzles: in any other round she sees him - no test otherwise');

        $this->database->executeStatement('UPDATE competition_round SET unboxed = true WHERE id = :id', ['id' => self::ROUND]);
        self::assertNull($camera(), 'his table shows the picture nobody has');
        self::assertTrue($this->asOlivia()['camerasAfterRound'] ?? null, 'the page says why nobody is there');
        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(self::ROUND);
        $people = self::getContainer()->get(OnlinePeople::class);
        self::assertSame($number, array_column($people->forOrganiser($round)['people'], 'video', 'id')[self::ARTHUR], 'the hosts see everybody');

        // One unboxed puzzle of the round is enough
        $this->database->executeStatement('UPDATE competition_round SET unboxed = false WHERE id = :id', ['id' => self::ROUND]);
        self::assertSame($number, $camera());
        self::assertSame(1, $this->database->executeStatement('UPDATE competition_round_puzzle SET unboxed = true WHERE id = (SELECT id FROM competition_round_puzzle WHERE round_id = :id LIMIT 1)', ['id' => self::ROUND]));
        self::assertNull($camera());

        // A voice stays: heard, without a picture
        $this->database->insert('live_video_voice', [
            'id' => Uuid::uuid7()->toString(),
            'competition_id' => self::EVENT,
            'scope' => LiveVideoScope::hall($round)->value,
            'custom_participant_id' => $number,
            'allowed_at' => '2026-10-14 11:55:00',
        ]);
        self::assertSame($number, $camera());
        $arthur = self::people($this->asOlivia())[self::ARTHUR];
        self::assertArrayHasKey('cameraConnection', $arthur);
        self::assertNull($arthur['cameraConnection'], 'none of his connections is a camera');
        $this->database->executeStatement('DELETE FROM live_video_voice');

        // Her own pair's table is hers
        $team = Uuid::uuid7()->toString();
        $this->database->executeStatement("INSERT INTO competition_team (id, round_id, name) VALUES (:id, :round, 'Pair')", ['id' => $team, 'round' => self::ROUND]);
        $pair = fn (null|string $of) => $this->database->executeStatement('UPDATE competition_participant_round SET team_id = :team WHERE round_id = :round AND participant_id IN (:ids)', ['team' => $of, 'round' => self::ROUND, 'ids' => [self::OLIVIA, self::ARTHUR]], ['ids' => ArrayParameterType::STRING]);
        $pair($team);
        self::assertSame($number, $camera());
        $pair(null);
        self::assertNull($camera(), 'nobody of hers any more');

        // Over for everybody: seen again, nothing to explain. And before it: a start within a minute counts as running
        $this->database->executeStatement("UPDATE competition_round SET stopwatch_status = 'stopped', stopwatch_stopped_at = '2026-10-14 11:59:00' WHERE id = :id", ['id' => self::ROUND]);
        self::assertSame($number, $camera());
        self::assertArrayNotHasKey('camerasAfterRound', $this->asOlivia());
        $this->database->executeStatement('UPDATE competition_round SET stopwatch_stopped_at = NULL WHERE id = :id', ['id' => self::ROUND]);
        $this->clock(self::ROUND, 'scheduled', '2026-10-14 12:10:00');
        self::assertSame($number, $camera(), 'nothing on the tables yet');
        $this->clock(self::ROUND, 'scheduled', '2026-10-14 12:00:10');
        self::assertNull($camera());
    }

    private function staysOnOliviasStrip(string $participantId): bool
    {
        return isset(self::people($this->asOlivia())[$participantId]['stripStays']);
    }

    private function isOnOliviasStrip(string $participantId): bool
    {
        $this->forget();
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return isset(self::people($this->asOlivia())[$participantId]['strip']);
    }

    private function clock(string $roundId, null|string $status, null|string $startedAt): void
    {
        $this->database->executeStatement('UPDATE competition_round SET stopwatch_status = :status, stopwatch_started_at = :started WHERE id = :id', ['status' => $status, 'started' => $startedAt, 'id' => $roundId]);
        self::getContainer()->get(RoundStopwatchLiveUpdates::class)->stopwatchChanged($roundId);
        self::getContainer()->get(OnlineBoard::class)->forget($roundId);
    }

    /**
     * @param list<string> $participantIds
     */
    private function anotherRound(array $participantIds): string
    {
        $round = Uuid::uuid7()->toString();
        $this->database->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, category) SELECT :id, competition_id, 'Second', 60, starts_at + INTERVAL '1 minute', 'second-round', category FROM competition_round WHERE id = :round",
            ['id' => $round, 'round' => self::ROUND],
        );
        $this->database->executeStatement(
            "INSERT INTO online_round (id, round_id, enabled_at, detection_mode, video_enabled, participants_see_each_other, studio_enabled, recording_enabled, unfinished_measure, missing_piece_rule)
             VALUES (gen_uuid_v7(), :round, '2026-10-14 10:00:00', 'off', true, true, false, false, 'left', 'complete_required')",
            ['round' => $round],
        );

        foreach ($participantIds as $participantId) {
            $this->database->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id) VALUES (gen_uuid_v7(), :participant, :round)', ['participant' => $participantId, 'round' => $round]);
        }

        return $round;
    }

    public function testTheViewerIsTheLinksPlayerNeverTheSessions(): void
    {
        $this->start();
        $this->block(PlayerFixture::PLAYER_ADMIN, self::ARTHURS_PLAYER);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        self::assertArrayHasKey(self::ARTHUR, self::people($this->asOlivia()), 'the one signed in on this device is not the one the link belongs to');
    }

    public function testABlockAndAPrivateProfileCountWithoutANewKey(): void
    {
        $this->start();
        $this->ask(OnlineRoundsFixture::TOKEN_CONNECTED);
        $this->ask(OnlineRoundsFixture::TOKEN_ANONYMOUS);
        $asked = count(RealtimeKitHttpMock::requests());
        self::assertArrayHasKey(self::ARTHUR, self::people($this->asOlivia()));

        $this->edit(new BlockUser(blockerId: PlayerFixture::PLAYER_REGULAR, blockedId: self::ARTHURS_PLAYER));
        self::assertArrayNotHasKey(self::ARTHUR, self::people($this->asOlivia()));

        $blockId = $this->database->fetchOne('SELECT id FROM user_block WHERE blocker_id = ? AND blocked_id = ?', [PlayerFixture::PLAYER_REGULAR, self::ARTHURS_PLAYER]);
        self::assertIsString($blockId);
        $this->edit(new UnblockUser(blockId: $blockId, blockerId: PlayerFixture::PLAYER_REGULAR));
        self::assertNotNull(self::people($this->asOlivia())[self::ARTHUR]['avatar']);

        $this->edit(new EditPlayerVisibility(self::ARTHURS_PLAYER, true));
        self::assertNull(self::people($this->asOlivia())[self::ARTHUR]['avatar']);

        self::assertCount($asked, RealtimeKitHttpMock::requests(), 'nothing of it is the video provider\'s business');
    }

    /**
     * A block or an unblock changes the lounge's answer for the blocked one too (the blocker's camera left out): its
     * pages read the venue at once (`online.venue`, the cached answer forgotten) - a name change does not
     */
    public function testABlockAndAnUnblockTellTheLoungeToo(): void
    {
        $this->start();
        $venueSignals = function (): array {
            $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
            self::assertInstanceOf(NullMercureHub::class, $hub);

            return array_values(array_filter(
                array_map(static fn (\Symfony\Component\Mercure\Update $update): mixed => json_decode($update->getData(), true), $hub->getPublishedUpdates()),
                static fn (mixed $data): bool => is_array($data) && ($data['type'] ?? null) === 'online.venue',
            ));
        };

        $this->edit(new EditPlayerVisibility(self::ARTHURS_PLAYER, true));
        self::assertSame([], $venueSignals(), 'a name or a profile: the people only');

        $this->edit(new BlockUser(blockerId: PlayerFixture::PLAYER_REGULAR, blockedId: self::ARTHURS_PLAYER));
        self::assertSame([['type' => 'online.venue', 'roundId' => self::ROUND]], $venueSignals());

        $blockId = $this->database->fetchOne('SELECT id FROM user_block WHERE blocker_id = ? AND blocked_id = ?', [PlayerFixture::PLAYER_REGULAR, self::ARTHURS_PLAYER]);
        self::assertIsString($blockId);
        $this->edit(new UnblockUser(blockId: $blockId, blockerId: PlayerFixture::PLAYER_REGULAR));
        self::assertCount(2, $venueSignals());
    }

    public function testTheBlockedOnesPairGoesTooButNeverTheViewersOwn(): void
    {
        $this->start();
        $this->block(PlayerFixture::PLAYER_REGULAR, self::ARTHURS_PLAYER);
        $pair = Uuid::uuid7()->toString();
        $this->database->insert('competition_team', ['id' => $pair, 'round_id' => self::ROUND]);
        $inThePair = function (string ...$participants) use ($pair): void {
            $this->database->executeStatement(
                'UPDATE competition_participant_round SET team_id = CASE WHEN participant_id IN (:people) THEN CAST(:pair AS uuid) END WHERE round_id = :round',
                ['people' => $participants, 'pair' => $pair, 'round' => self::ROUND],
                ['people' => ArrayParameterType::STRING],
            );
            $this->forget();
        };

        // One camera shows both
        $inThePair(self::ARTHUR, self::NORA);
        self::assertSame([self::OLIVIA], array_keys(self::people($this->asOlivia())));

        $inThePair(self::ARTHUR, self::OLIVIA);
        self::assertSame([self::OLIVIA, self::ARTHUR, self::NORA], array_keys(self::people($this->asOlivia())));
    }

    public function testTheHostsAreKnownByTheirRandomId(): void
    {
        $this->start();
        $host = self::bus()->dispatch(new RecordLiveVideoHost(Uuid::uuid7()->toString(), self::EVENT, PlayerFixture::PLAYER_ADMIN, 'abcdef0123456789'))->last(HandledStamp::class)?->getResult();
        self::assertSame('abcdef0123456789', $host);
        $name = $this->database->fetchOne('SELECT name FROM player WHERE id = ?', [PlayerFixture::PLAYER_ADMIN]);
        $this->forget();

        self::assertSame([['video' => 'h:abcdef0123456789', 'name' => $name]], $this->asOlivia()['hosts']);

        $this->edit(new EditPlayerVisibility(PlayerFixture::PLAYER_ADMIN, true));
        self::assertSame([['video' => 'h:abcdef0123456789', 'name' => null]], $this->asOlivia()['hosts']);

        // Blocked: the page keeps the voice of a host it does not know, without a name or a camera
        $this->block(PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN);
        self::assertSame([], $this->asOlivia()['hosts']);
    }

    /** hidden-names.md: the round's others and the watch page read no name, the hosts go on reading it */
    public function testANameTheOrganisersHidIsReadByTheHostsOnly(): void
    {
        $this->start();
        $this->database->executeStatement('UPDATE competition_participant SET name_hidden_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => self::ARTHUR]);
        $this->forget();

        $answer = $this->asOlivia();
        self::assertStringNotContainsString('Arthur', json_encode($answer, JSON_THROW_ON_ERROR));
        $arthur = self::people($answer)[self::ARTHUR];
        self::assertSame(['Hidden Puzzler', null, null, false], [$arthur['name'], $arthur['country'], $arthur['avatar'], $arthur['card']]);

        $this->database->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => self::EVENT]);
        self::assertStringNotContainsString('Arthur', json_encode($this->asSpectator(), JSON_THROW_ON_ERROR));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', '/en/online-rounds/' . self::ROUND . '/people.json', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame('Arthur Anonymous', self::people(self::answer($this->browser))[self::ARTHUR]['name']);
    }

    public function testTheHostsSeeEverybodyByTheOrganisersNames(): void
    {
        $this->start();
        $this->database->executeStatement("UPDATE competition SET participant_names = 'always' WHERE id = :id", ['id' => self::EVENT]);
        $this->edit(new EditPlayerVisibility(self::ARTHURS_PLAYER, true));
        $this->block(PlayerFixture::PLAYER_ADMIN, self::ARTHURS_PLAYER);
        self::assertSame('Arthur A.', self::people($this->asOlivia())[self::ARTHUR]['name']);

        $this->browser->request('GET', '/en/online-rounds/' . self::ROUND . '/people.json');
        self::assertGreaterThanOrEqual(400, $this->browser->getResponse()->getStatusCode());

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', '/en/online-rounds/' . self::ROUND . '/people.json', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $arthur = self::people(self::answer($this->browser))[self::ARTHUR];
        self::assertSame(['Arthur Anonymous', null], [$arthur['name'], $arthur['avatar']]);
    }

    public function testTheWatchPageLearnsOfTheStudiosGuestsOnlyWhatASignedOutVisitorMaySee(): void
    {
        $this->start();
        $this->database->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => self::EVENT]);
        self::assertSame([], $this->asSpectator()['people']);

        $invite = self::bus()->dispatch(new InviteToStudio(self::EVENT, self::ROUND, self::ARTHUR, PlayerFixture::PLAYER_ADMIN))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(StudioInvite::class, $invite);
        self::assertSame([self::ARTHUR], array_keys(self::people($this->asSpectator())));

        $this->edit(new EditPlayerVisibility(self::ARTHURS_PLAYER, true));
        $this->edit(new AllowPrivateProfileViewer(self::ARTHURS_PLAYER, PlayerFixture::PLAYER_REGULAR));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $answer = $this->asSpectator();
        self::assertNull(self::people($answer)[self::ARTHUR]['avatar'], 'whoever asks: the public answer reveals nobody');
        self::assertStringNotContainsStringIgnoringCase(self::ARTHURS_PLAYER, (string) json_encode($answer));
    }

    public function testTheSignalReachesOnlyARoundAroundNowAndNamesNobody(): void
    {
        $this->start(around: false);
        $this->edit(new EditPlayerVisibility(self::ARTHURS_PLAYER, true));
        self::assertSame([], $this->signals(), 'the round is in three weeks');

        $this->roundStartsNow();
        $this->edit(new EditPlayerVisibility(PlayerFixture::PLAYER_PRIVATE, true));
        self::assertSame([], $this->signals(), 'not in this event');

        self::bus()->dispatch(new RecordLiveVideoHost(Uuid::uuid7()->toString(), self::EVENT, PlayerFixture::PLAYER_ADMIN, 'abcdef0123456789'));

        foreach ([self::ARTHURS_PLAYER, PlayerFixture::PLAYER_ADMIN] as $i => $who) {
            $this->edit(new EditPlayerVisibility($who, false));
            self::assertCount($i + 1, $this->signals(), 'a participant and a host');
        }

        self::assertSame([['/round-stopwatch/' . self::ROUND], ['type' => 'online.people', 'roundId' => self::ROUND]], $this->signals()[0]);
    }

    /**
     * The organiser renames somebody in the participants sheet: the pages are told, as for a player's own change
     */
    public function testAChangeInTheParticipantsSheetIsSignalledToo(): void
    {
        $this->start();
        self::assertSame('Nora Notoken', self::people($this->asOlivia())[self::NORA]['name']);

        $this->applySheetChanges([self::sheetGroup(self::fieldChange(self::NORA, 'name', 'Nora Notoken', 'Nora Renamed'))], competitionId: self::EVENT);

        self::assertSame([[['/round-stopwatch/' . self::ROUND], ['type' => 'online.people', 'roundId' => self::ROUND]]], $this->signals());
        self::assertSame('Nora Renamed', self::people($this->asOlivia())[self::NORA]['name'], 'at once, though the directory was cached');
    }

    /**
     * The organiser turns "Participants see each other" on: the open pages are told at once (the re-walk saw them
     * waiting 35-50 s for the minute's read); a save that changes nobody's view tells nobody
     */
    public function testTurningSeeEachOtherOnIsSignalled(): void
    {
        $this->start();
        self::turnRoundVideoOn($this->database, seeEachOther: false);
        $this->forget();
        self::assertSame([self::OLIVIA], array_keys(self::people($this->asOlivia())));
        $settings = function (bool $seeEachOther): void {
            $onlineRound = self::getContainer()->get(OnlineRoundRepository::class)->ofRound(self::ROUND);
            self::assertNotNull($onlineRound);
            self::bus()->dispatch(new UpdateOnlineRoundSettings(
                roundId: self::ROUND,
                detectionMode: $onlineRound->detectionMode,
                videoEnabled: true,
                participantsSeeEachOther: $seeEachOther,
                studioEnabled: $onlineRound->studioEnabled,
                recordingEnabled: $onlineRound->recordingEnabled,
                unfinishedMeasure: $onlineRound->unfinishedMeasure,
                missingPieceRule: $onlineRound->missingPieceRule,
            ));
            self::getContainer()->get(EntityManagerInterface::class)->clear();
        };

        $settings(false);
        self::assertSame([], $this->signals(), 'nothing changed');

        $settings(true);
        self::assertSame([[['/round-stopwatch/' . self::ROUND], ['type' => 'online.people', 'roundId' => self::ROUND]]], $this->signals());
        self::assertSame([self::OLIVIA, self::ARTHUR, self::NORA], array_keys(self::people($this->asOlivia())));
    }

    /**
     * @return list<array{array<mixed>, mixed}>
     */
    private function signals(): array
    {
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(NullMercureHub::class, $hub);
        $signals = [];

        foreach ($hub->getPublishedUpdates() as $update) {
            if (str_contains($update->getData(), 'online.people')) {
                $signals[] = [$update->getTopics(), json_decode($update->getData(), true)];
            }
        }

        return $signals;
    }

    private function restart(): void
    {
        self::ensureKernelShutdown();
        $this->browser = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
    }

    private function start(bool $around = true): void
    {
        $this->restart();
        self::turnRoundVideoOn($this->database, seeEachOther: true);
        $this->database->executeStatement('DELETE FROM user_block');
        $this->database->executeStatement('DELETE FROM private_profile_viewer');
        $this->database->executeStatement('UPDATE player SET is_private = false, avatar = NULL WHERE id IN (:ids)', ['ids' => [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN, self::ARTHURS_PLAYER]], ['ids' => ArrayParameterType::STRING]);
        $this->database->executeStatement('UPDATE player SET avatar = :avatar WHERE id = :id', ['avatar' => self::AVATAR, 'id' => self::ARTHURS_PLAYER]);
        $this->database->executeStatement("UPDATE player SET avatar = 'avatars/olivia.jpg' WHERE id = :id", ['id' => PlayerFixture::PLAYER_REGULAR]);
        $this->database->executeStatement('UPDATE competition_participant SET player_id = :player WHERE id = :id', ['player' => self::ARTHURS_PLAYER, 'id' => self::ARTHUR]);

        // Nora is entered without a link of her own
        $this->database->executeStatement(
            'INSERT INTO competition_participant_round (id, participant_id, round_id) VALUES (:id, :nora, :round) ON CONFLICT DO NOTHING',
            ['id' => Uuid::uuid7()->toString(), 'nora' => self::NORA, 'round' => self::ROUND],
        );

        if ($around) {
            $this->roundStartsNow();
        }

        $this->forget();
    }

    /**
     * The signal reaches the rounds around now - the fixture's is in three weeks
     */
    private function roundStartsNow(): void
    {
        $this->database->executeStatement('UPDATE competition_round SET starts_at = ' . TestClock::SQL_NOW . " + INTERVAL '1 hour' WHERE id = :id", ['id' => self::ROUND]);
    }

    private function forget(): void
    {
        self::getContainer()->get(OnlinePeopleDirectory::class)->forget(self::EVENT);
    }

    /**
     * A change as the site makes it - the signal it sends forgets the cached directory
     */
    private function edit(object $message): void
    {
        self::bus()->dispatch($message);
    }

    private function block(string $blocker, string $blocked): void
    {
        $this->database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, '2026-01-01', 'admin')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => $blocker, 'blocked' => $blocked],
        );
    }

    private function ask(string $token): void
    {
        self::postJson($this->browser, self::api($token, 'video-token'), ['deviceId' => 'a-second-screen', 'room' => 'hall', 'role' => 'screen']);
        self::assertResponseIsSuccessful();
    }

    /**
     * @return array<string, mixed>
     */
    private function asOlivia(): array
    {
        return $this->askWho(OnlineRoundsFixture::TOKEN_CONNECTED);
    }

    /**
     * @return array<string, mixed>
     */
    private function askWho(string $token): array
    {
        $this->browser->request('GET', self::api($token, 'people'));
        self::assertResponseIsSuccessful();

        return self::answer($this->browser);
    }

    /**
     * @return array<string, mixed>
     */
    private function asSpectator(): array
    {
        $this->browser->request('GET', '/en/online-rounds/' . self::ROUND . '/watch/people');
        self::assertResponseIsSuccessful();

        return self::answer($this->browser);
    }

    /**
     * @return array<string, mixed>
     */
    private static function answer(KernelBrowser $browser): array
    {
        $answer = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);

        /** @var array<string, mixed> $answer */
        return $answer;
    }

    /**
     * @param array<string, mixed> $answer
     * @return array<string, array<string, mixed>> by participant id
     */
    private static function people(array $answer): array
    {
        self::assertIsArray($answer['people']);

        // Whom the page may meet - the round's others named for the live board only are looked at in their own test
        $met = array_filter($answer['people'], static fn (mixed $person): bool => is_array($person) && !isset($person['boardOnly']));

        /** @var array<string, array<string, mixed>> $people */
        $people = array_column($met, null, 'id');

        return $people;
    }

    /**
     * Everybody of the answer, board-only names included
     *
     * @param array<string, mixed> $answer
     * @return array<string, array<string, mixed>>
     */
    private static function everybody(array $answer): array
    {
        self::assertIsArray($answer['people']);

        /** @var array<string, array<string, mixed>> $people */
        $people = array_column($answer['people'], null, 'id');

        return $people;
    }

    private static function string(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    private static function bus(): MessageBusInterface
    {
        return self::getContainer()->get(MessageBusInterface::class);
    }

    private function frozenClock(): ClockInterface
    {
        return self::getContainer()->get(ClockInterface::class);
    }
}
