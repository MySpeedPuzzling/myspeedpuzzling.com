<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineCompetitions\PairsAndTeams;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\OnlineProfileResult;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Message\AddOnlineResultToProfile;
use SpeedPuzzling\Web\Message\AutoConfirmOnlineFinish;
use SpeedPuzzling\Web\Message\AutoConfirmOnlineRound;
use SpeedPuzzling\Web\Message\ClaimOnlineTeamCaptain;
use SpeedPuzzling\Web\Message\ConfirmOnlineResult;
use SpeedPuzzling\Web\Message\RecordRoundResults;
use SpeedPuzzling\Web\Query\GetOnlineRoundsWaiting;
use SpeedPuzzling\Web\Query\GetRoundResultEntries;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\ConfirmedOnlineResult;
use SpeedPuzzling\Web\Results\OnlineReviewEntry;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePersonalLinks;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineReview;
use SpeedPuzzling\Web\Tests\Controller\Compete\CompeteApiRequests;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\OnlineAutoConfirmTiming;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\OnlineConfirmedSource;
use SpeedPuzzling\Web\Value\OnlineProfileResultStatus;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\RoundResultChange;
use SpeedPuzzling\Web\Value\RoundResultChangeStatus;
use SpeedPuzzling\Web\Value\RoundResultField;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Pairs and teams online (docs/features/online-competitions/join-link.md §3.3, stream B) - teams the organiser created:
 * every member has a personal link, every link opens the team's ONE online entry (on its captain's member row, the
 * first member whose phone made contact), one device at a time; the review confirms the TEAM's result; the organiser's
 * pages list one row per team; a teammate's linked profile never shows on the participant's page.
 */
final class OnlinePairsAndTeamsTest extends WebTestCase
{
    use CompeteApiRequests;
    use OnlineTeamSeeding;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    public function testAPairCompetesOnOneEntryWhicheverMembersLinkThePhoneOpened(): void
    {
        $pair = $this->seedTeam(RoundCategory::Duo, ['Alice Aster', 'Bob Birch']);
        [$alice, $bob] = $pair['members'];
        $this->forgetLinks($pair);

        // Before any contact: both pages show the pair, its display name the members' names, nothing recorded yet
        $state = $this->state($bob['token']);
        self::assertSame(['id' => $pair['teamId'], 'name' => 'Alice Aster, Bob Birch', 'members' => [['name' => 'Alice Aster'], ['name' => 'Bob Birch']], 'everyoneHasLink' => true], $state['team']);
        self::assertIsArray($state['entry']);
        self::assertSame('pending', $state['entry']['review']);

        // Alice's heartbeat before anybody is ready: nobody holds the entry
        self::postJson($this->browser, self::api($alice['token'], 'heartbeat'), self::beat('phone-a', $pair['roundId']));
        self::assertNull(self::json($this->browser)['takenOverBy']);

        // Alice's phone makes the first contact - she becomes the captain, the pair's entry hangs on her row
        $this->ready($alice['token'], 'phone-a', $pair['roundId']);
        self::assertSame($alice['rowId'], $this->database()->fetchOne('SELECT online_captain_round_id FROM competition_team WHERE id = :id', ['id' => $pair['teamId']]));
        self::assertSame([$alice['rowId']], $this->onlineEntryRows($pair));

        // Bob's phone takes over: still one entry, now held by his device - Alice's phone hears it on its next beat
        $this->ready($bob['token'], 'phone-b', $pair['roundId']);
        self::assertSame([$alice['rowId']], $this->onlineEntryRows($pair), 'one entry per pair, never one per member');
        self::assertSame('phone-b', $this->database()->fetchOne('SELECT active_device_id FROM online_entry WHERE entry_id = :row', ['row' => $alice['rowId']]));
        self::assertSame(2, $this->database()->fetchOne(
            'SELECT COUNT(*) FROM online_entry_event e INNER JOIN online_entry oe ON oe.id = e.online_entry_id WHERE oe.entry_id = :row',
            ['row' => $alice['rowId']],
        ));

        self::postJson($this->browser, self::api($alice['token'], 'heartbeat'), self::beat('phone-a', $pair['roundId']));
        self::assertSame('phone-b', self::json($this->browser)['takenOverBy'], 'the teammate\'s takeover clears Alice\'s cached lookup too');
        self::postJson($this->browser, self::api($bob['token'], 'heartbeat'), self::beat('phone-b', $pair['roundId']));
        self::assertNull(self::json($this->browser)['takenOverBy']);

        // Both links read the same entry
        self::assertSame($this->state($alice['token'])['entry'], $this->state($bob['token'])['entry']);
    }

    /**
     * One phone runs the pair's timing, the other one's page hears of its Finished, its undo and the pieces at time-up at once:
     * the pair's own signal - also for a page opened before anybody was ready, when the pair had no captain yet. Nobody
     * else's page is told
     */
    public function testThePhoneOfAPartnerHearsOfThePairsFinish(): void
    {
        $pair = $this->seedTeam(RoundCategory::Duo, ['Alice Aster', 'Bob Birch']);
        [$alice, $bob] = $pair['members'];
        $this->forgetLinks($pair);
        $topicsOf = function (string $token): array {
            $topics = ((array) $this->state($token)['mercure'])['topics'] ?? null;
            self::assertIsArray($topics);

            return array_values(array_filter($topics, static fn (mixed $topic): bool => is_string($topic) && str_starts_with($topic, '/online-entry/')));
        };
        $before = $topicsOf($alice['token']);
        self::assertCount(1, $before, 'no captain yet');

        $this->ready($bob['token'], 'phone-b', $pair['roundId']);
        $startMs = $this->startRound($pair['roundId']);
        self::assertSame($before, $topicsOf($alice['token']), 'the same with a captain');
        self::assertSame($before, $topicsOf($bob['token']));

        $signalled = function (array $event) use ($bob): array {
            $this->events($bob['token'], 'phone-b', [$event]);
            $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
            assert($hub instanceof NullMercureHub);

            return array_values(array_filter(
                array_merge(...array_map(static fn (Update $update): array => $update->getTopics(), $hub->getPublishedUpdates())),
                static fn (mixed $topic): bool => is_string($topic) && str_starts_with($topic, '/online-entry/'),
            ));
        };
        $tap = self::phoneEvent('finish.button', $startMs + 60_000, $pair['roundId']);
        self::assertSame($before, $signalled($tap));
        self::assertSame($before, $signalled(self::phoneEvent('finish.button.undone', $startMs + 62_000, $pair['roundId'], ['eventId' => $tap['id']])));
        self::assertSame($before, $signalled(self::phoneEvent('timeup.pieces', $startMs + 70_000, $pair['roundId'], ['measure' => 'left', 'pieces' => 3])));
        self::assertSame([], $signalled(self::phoneEvent('page.hidden', $startMs + 80_000, $pair['roundId'])));
    }

    /**
     * A host's result for a pair that solves, and taken back: said to every member's page - the board's one row carries both
     * ids, each member's state the decision
     */
    public function testAResultEnteredAtTheDeskAndTakenBackIsSaidToEveryMember(): void
    {
        $pair = $this->seedTeam(RoundCategory::Duo, ['Alice Aspen', 'Bob Birch']);
        $this->forgetLinks($pair);
        self::getContainer()->get(OnlineRoundRepository::class)->ofRound($pair['roundId'])?->changeTimingMode(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $this->em()->flush();
        $startMs = $this->startRound($pair['roundId']);
        $said = function () use ($pair): array {
            $this->em()->clear();

            return array_map(fn (array $member): mixed => ((array) $this->state($member['token'])['entry'])['decidedByPerson'] ?? null, $pair['members']);
        };
        $type = fn (RoundEntryResult $from, RoundEntryResult $to): mixed => self::getContainer()->get(MessageBusInterface::class)->dispatch(new RecordRoundResults(
            competitionId: $pair['competitionId'],
            roundId: $pair['roundId'],
            actingPlayerId: PlayerFixture::PLAYER_ADMIN,
            changes: [RoundResultChange::forEntry(
                clientChangeId: Uuid::uuid7()->toString(),
                entry: RoundEntryRef::team($pair['teamId']),
                field: RoundResultField::Result,
                from: $from,
                to: $to,
            )],
        ));

        $type(RoundEntryResult::none(), RoundEntryResult::finished(160));
        self::assertSame([['seconds' => 160], ['seconds' => 160]], $said());

        $type(RoundEntryResult::finished(160), RoundEntryResult::didNotStart());
        self::assertSame([['didNotStart' => true], ['didNotStart' => true]], $said());
        $board = self::getContainer()->get(OnlineBoard::class)->fresh($pair['roundId']);
        self::assertNotNull($board);
        self::assertEqualsCanonicalizing(array_column($pair['members'], 'participantId'), $board['didNotStart']);

        // Bob's Done meanwhile: their own time is asked for again once the host took theirs back - once, for the pair
        [, $bob] = $pair['members'];
        $this->ready($bob['token'], 'phone-b', $pair['roundId']);
        $this->events($bob['token'], 'phone-b', [self::phoneEvent('finish.button', $startMs + 1_234_567, $pair['roundId'])]);
        $this->arrivedAtOnce();
        $this->em()->clear();
        $transport = $this->asyncTransport();
        $transport->reset();
        $type(RoundEntryResult::didNotStart(), RoundEntryResult::none());
        $asked = array_values(array_filter(
            array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $transport->getSent()),
            static fn (object $message): bool => $message instanceof AutoConfirmOnlineFinish,
        ));
        self::assertCount(1, $asked);
        self::assertSame([null, null], $said());
        self::getContainer()->get(MessageBusInterface::class)->dispatch($asked[0], [new ReceivedStamp('async')]);
        $board = self::getContainer()->get(OnlineBoard::class)->fresh($pair['roundId']);
        self::assertSame([['official', 1234]], array_map(static fn (array $row): array => [$row['state'], $row['seconds']], $board['rows'] ?? []));
    }

    /**
     * A host removed the pair's recorded time - the result, the Done and the captain's online entry are three rows of two
     * people: both pages say that there is none, also published, and neither person is on the board or still solving
     */
    #[DataProvider('providePublished')]
    public function testARemovedResultOfAPairIsSaidToEveryMember(bool $published): void
    {
        $pair = $this->seedTeam(RoundCategory::Duo, ['Alice Aspen', 'Bob Birch']);
        $this->forgetLinks($pair);
        self::getContainer()->get(OnlineRoundRepository::class)->ofRound($pair['roundId'])?->changeTimingMode(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $this->em()->flush();
        $startMs = $this->startRound($pair['roundId']);
        [, $bob] = $pair['members'];
        $this->ready($bob['token'], 'phone-b', $pair['roundId']);
        $this->events($bob['token'], 'phone-b', [self::phoneEvent('finish.button', $startMs + 1_234_567, $pair['roundId'])]);
        $this->arrivedAtOnce();
        $this->em()->clear();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(
            new AutoConfirmOnlineFinish($pair['competitionId'], $pair['roundId'], $bob['participantId']),
            [new ReceivedStamp('async')],
        );
        $said = function () use ($pair): array {
            $this->em()->clear();

            return array_map(fn (array $member): mixed => ((array) $this->state($member['token'])['entry'])['noResult'] ?? null, $pair['members']);
        };
        self::assertSame([null, null], $said());
        $this->resultOnAProfile($pair);
        $this->asyncTransport()->reset();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RecordRoundResults(
            competitionId: $pair['competitionId'],
            roundId: $pair['roundId'],
            actingPlayerId: PlayerFixture::PLAYER_ADMIN,
            changes: [RoundResultChange::forEntry(
                clientChangeId: Uuid::uuid7()->toString(),
                entry: RoundEntryRef::team($pair['teamId']),
                field: RoundResultField::Result,
                from: RoundEntryResult::finished(1234),
                to: RoundEntryResult::none(),
            )],
        ));
        // The profile follows - asked for once for the pair
        self::assertCount(1, array_filter(
            $this->asyncTransport()->getSent(),
            static fn (Envelope $envelope): bool => $envelope->getMessage() instanceof AddOnlineResultToProfile,
        ));

        if ($published) {
            $this->em()->clear();
            $this->em()->find(CompetitionRound::class, $pair['roundId'])?->publishResults(TestClock::now());
            $this->em()->flush();
        }

        self::assertSame([true, true], $said());
        $board = self::getContainer()->get(OnlineBoard::class)->fresh($pair['roundId']);
        self::assertSame(['no_result'], array_column($board['rows'] ?? [], 'state'));
        self::assertEqualsCanonicalizing(array_column($pair['members'], 'participantId'), $board['rows'][0]['ids'] ?? []);
        self::assertSame(0, $board['counts']['finished'] ?? null);

        // What a page reads: no row of theirs, and nobody else learns whose result was removed
        self::getContainer()->get(OnlineBoard::class)->forget($pair['roundId']);
        $this->browser->request('GET', self::api($bob['token'], 'board'));
        self::assertSame([], self::json($this->browser)['rows']);
    }

    /**
     * The pair keeps puzzling after a host removed their result and Alice taps Done again: the finish waits for a host on
     * both pages, the board, in the review and among the rounds' waiting results
     */
    public function testAnotherFinishOfAPairAfterTheRemovalWaitsForAHost(): void
    {
        $pair = $this->seedTeam(RoundCategory::Duo, ['Alice Aspen', 'Bob Birch']);
        $this->forgetLinks($pair);
        self::getContainer()->get(OnlineRoundRepository::class)->ofRound($pair['roundId'])?->changeTimingMode(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $this->em()->flush();
        $startMs = $this->startRound($pair['roundId']);
        [$alice, $bob] = $pair['members'];
        $this->ready($bob['token'], 'phone-b', $pair['roundId']);
        $done = self::phoneEvent('finish.button', $startMs + 100_000, $pair['roundId']);
        $this->events($bob['token'], 'phone-b', [$done]);
        $this->arrivedAtOnce();
        $this->em()->clear();
        $confirm = new AutoConfirmOnlineFinish($pair['competitionId'], $pair['roundId'], $bob['participantId']);
        self::getContainer()->get(MessageBusInterface::class)->dispatch($confirm, [new ReceivedStamp('async')]);
        $this->database()->executeStatement(
            'UPDATE competition_team SET result_seconds = NULL, result_entered_by_id = :host, result_entered_at = to_timestamp(:at) AT TIME ZONE \'UTC\' WHERE id = :id',
            ['host' => PlayerFixture::PLAYER_ADMIN, 'at' => intdiv($startMs, 1000) + 150, 'id' => $pair['teamId']],
        );
        $toConfirm = static fn (): int => self::getContainer()->get(GetOnlineRoundsWaiting::class)->ofCompetition($pair['competitionId'])[strtolower($pair['roundId'])]['toConfirm'] ?? 0;
        self::assertSame(0, $toConfirm());

        $this->events($bob['token'], 'phone-b', [self::phoneEvent('finish.button.continued', $startMs + 160_000, $pair['roundId'], ['eventId' => $done['id']])]);
        $this->ready($alice['token'], 'phone-a', $pair['roundId']);
        $this->events($alice['token'], 'phone-a', [self::phoneEvent('finish.button', $startMs + 200_000, $pair['roundId'])]);
        $this->arrivedAtOnce();
        $this->em()->clear();
        self::getContainer()->get(MessageBusInterface::class)->dispatch($confirm, [new ReceivedStamp('async')]);
        $this->em()->clear();

        foreach ($pair['members'] as $member) {
            $entry = (array) $this->state($member['token'])['entry'];
            self::assertSame(['pending', true, true, null], [$entry['review'], $entry['waitsForHost'] ?? null, $entry['waitsAfterRemoval'] ?? null, $entry['noResult'] ?? null]);
        }

        self::assertSame(['waiting'], array_column(self::getContainer()->get(OnlineBoard::class)->fresh($pair['roundId'])['rows'] ?? [], 'state'));
        self::assertSame(['needs_look'], array_map(static fn (OnlineReviewEntry $entry): string => $entry->status, $this->review($pair['roundId'])));
        self::assertSame(1, $toConfirm());
        self::assertNull($this->database()->fetchOne('SELECT result_seconds FROM competition_team WHERE id = :id', ['id' => $pair['teamId']]));
    }

    /**
     * @param array{roundId: string, teamId: string, ...} $team
     */
    private function resultOnAProfile(array $team): void
    {
        $round = $this->em()->find(CompetitionRound::class, $team['roundId']);
        $player = $this->em()->find(Player::class, PlayerFixture::PLAYER_REGULAR);
        assert($round !== null && $player !== null);
        $this->em()->persist(new OnlineProfileResult(
            id: Uuid::uuid7(),
            round: $round,
            entryRef: RoundEntryRef::team($team['teamId'])->toString(),
            player: $player,
            timeId: Uuid::uuid7(),
            status: OnlineProfileResultStatus::Added,
            updatedAt: TestClock::now(),
            seconds: 1234,
        ));
        $this->em()->flush();
        $this->em()->clear();
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function providePublished(): iterable
    {
        yield 'not published' => [false];
        yield 'published' => [true];
    }

    /**
     * Published results are final for a pair too - the official result a host took back is the team's, not a member's: their
     * own Done, waiting for its confirmation, is not recorded any more. A pair nobody typed anything for still is.
     */
    #[DataProvider('provideTakenBackAtTheDesk')]
    public function testAPairsDoneIsNotRecordedOverAResultTakenBackFromPublishedResults(bool $takenBack): void
    {
        $pair = $this->seedTeam(RoundCategory::Duo, ['Alice Aspen', 'Bob Birch']);
        $this->forgetLinks($pair);
        self::getContainer()->get(OnlineRoundRepository::class)->ofRound($pair['roundId'])?->changeTimingMode(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $this->em()->flush();
        $startMs = $this->startRound($pair['roundId']);
        [, $bob] = $pair['members'];
        $this->ready($bob['token'], 'phone-b', $pair['roundId']);
        $this->events($bob['token'], 'phone-b', [self::phoneEvent('finish.button', $startMs + 1_234_567, $pair['roundId'])]);
        $this->arrivedAtOnce();

        foreach ($takenBack ? [[RoundEntryResult::none(), RoundEntryResult::finished(160)], [RoundEntryResult::finished(160), RoundEntryResult::none()]] : [] as [$from, $to]) {
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new RecordRoundResults(
                competitionId: $pair['competitionId'],
                roundId: $pair['roundId'],
                actingPlayerId: PlayerFixture::PLAYER_ADMIN,
                changes: [RoundResultChange::forEntry(
                    clientChangeId: Uuid::uuid7()->toString(),
                    entry: RoundEntryRef::team($pair['teamId']),
                    field: RoundResultField::Result,
                    from: $from,
                    to: $to,
                )],
            ));
        }

        $this->em()->clear();
        $this->em()->find(CompetitionRound::class, $pair['roundId'])?->publishResults(TestClock::now());
        $this->em()->flush();
        $this->em()->clear();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(
            new AutoConfirmOnlineFinish($pair['competitionId'], $pair['roundId'], $bob['participantId']),
            [new ReceivedStamp('async')],
        );

        self::assertSame($takenBack ? null : 1234, $this->em()->getConnection()->fetchOne('SELECT result_seconds FROM competition_team WHERE id = :id', ['id' => $pair['teamId']]));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideTakenBackAtTheDesk(): iterable
    {
        yield 'typed and taken back' => [true];
        yield 'never touched by a host' => [false];
    }

    public function testATeamOfFourTapsOnAnyPhoneAndTheReviewConfirmsTheTeamsResult(): void
    {
        $team = $this->seedTeam(RoundCategory::Team, ['Dana Dune', 'Cyril Cove', 'Ema Elm', 'Filip Fern'], 'The Four Corners');
        [$dana, $cyril, $ema, $filip] = $team['members'];
        $this->forgetLinks($team);
        $startMs = $this->startRound($team['roundId']);

        // Ema's phone first, then Filip's - who taps Finished
        $this->ready($ema['token'], 'phone-e', $team['roundId']);
        $this->ready($filip['token'], 'phone-f', $team['roundId']);
        $tapMs = $startMs + 1_234_567;
        $this->events($filip['token'], 'phone-f', [self::phoneEvent('finish.button', $tapMs, $team['roundId'])]);

        self::assertSame([$ema['rowId']], $this->onlineEntryRows($team));

        // Dana never opened her link - her page shows the team's tap all the same
        $state = $this->state($dana['token']);
        self::assertIsArray($state['team']);
        self::assertSame('The Four Corners', $state['team']['name']);
        self::assertIsArray($state['team']['members']);
        self::assertCount(4, $state['team']['members']);
        self::assertIsArray($state['entry']);
        self::assertSame(1, $state['entry']['taps']);

        // The live board (venue-parts.md §2): one row for the team, all four members' ids, through any member's link
        $memberIds = array_map(static fn (array $member): string => $member['participantId'], $team['members']);
        $this->browser->request('GET', self::api($dana['token'], 'board'));
        self::assertResponseIsSuccessful();
        $board = self::json($this->browser);
        self::assertIsArray($board['rows']);
        self::assertCount(1, $board['rows']);
        self::assertIsArray($board['rows'][0]);
        self::assertEqualsCanonicalizing($memberIds, $board['rows'][0]['ids']);
        self::assertSame(1234, $board['rows'][0]['seconds']);
        self::assertIsArray($board['counts']);
        self::assertSame(1, $board['counts']['total']);
        self::assertSame(1, $board['counts']['finished']);

        // The review: one row per team, labelled by the team
        $review = $this->review($team['roundId']);
        self::assertCount(1, $review);
        self::assertSame('The Four Corners', $review[0]->name);

        // Confirmed through Cyril's id (any member names the team): the TEAM's official result
        $confirmed = $this->confirm($team, $cyril['participantId'], $tapMs);
        self::assertSame(RoundResultChangeStatus::Applied, $confirmed->status);
        self::assertSame('team:' . $team['teamId'], $confirmed->entryRef);
        self::assertSame(['team:' . $team['teamId']], $confirmed->changedEntryRefs);
        self::assertSame(1234, $this->database()->fetchOne('SELECT result_seconds FROM competition_team WHERE id = :id', ['id' => $team['teamId']]));
        self::assertSame(0, $this->database()->fetchOne(
            'SELECT COUNT(*) FROM competition_participant_round WHERE team_id = :team AND result_seconds IS NOT NULL',
            ['team' => $team['teamId']],
        ), 'the members\' own rows carry no result in a team round');
        self::assertSame('confirmed', $this->database()->fetchOne('SELECT review_status FROM online_entry WHERE entry_id = :row', ['row' => $ema['rowId']]));

        // The official results (standings, the round page, the export) read the team's entry
        $entries = self::getContainer()->get(GetRoundResultEntries::class)->forRound($team['roundId']);
        self::assertCount(1, $entries);
        self::assertSame(RoundEntryRef::team($team['teamId'])->toString(), $entries[0]->ref->toString());
        self::assertSame(1234, $entries[0]->result->seconds);
        self::assertSame('The Four Corners', $entries[0]->displayName());

        $official = self::getContainer()->get(OnlineBoard::class)->fresh($team['roundId']);
        self::assertIsArray($official);
        self::assertCount(1, $official['rows']);
        self::assertEqualsCanonicalizing($memberIds, $official['rows'][0]['ids']);
        self::assertSame(['state' => 'official', 'place' => 1, 'seconds' => 1234], array_intersect_key($official['rows'][0], ['state' => 0, 'place' => 0, 'seconds' => 0]));
    }

    /**
     * A round that records results automatically (join-link.md §3.2) with a pair: the second member's phone taps
     * Finished - one confirmation is queued for the pair's entry (keyed by its captain), and once its delay is over the
     * PAIR's result is written, once, whatever else is delivered (a second delivery, the round's safety net)
     */
    public function testAnAutomaticRoundWritesThePairsResultOnceWhicheverPhoneTapped(): void
    {
        $pair = $this->seedTeam(RoundCategory::Duo, ['Sara Sage', 'Tomas Thorn']);
        [$sara, $tomas] = $pair['members'];
        $this->forgetLinks($pair);

        $onlineRound = self::getContainer()->get(OnlineRoundRepository::class)->ofRound($pair['roundId']);
        self::assertInstanceOf(OnlineRound::class, $onlineRound);
        $onlineRound->changeTimingMode(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $this->em()->flush();
        $startMs = $this->startRound($pair['roundId']);

        // Sara's phone first (captain), then Tomas's takes over and taps
        $this->ready($sara['token'], 'phone-s', $pair['roundId']);
        $this->ready($tomas['token'], 'phone-t', $pair['roundId']);
        $this->asyncTransport()->reset();
        $tapMs = $startMs + 1_234_567;
        $this->events($tomas['token'], 'phone-t', [self::phoneEvent('finish.button', $tapMs, $pair['roundId'])]);

        $queued = array_values(array_filter(
            $this->asyncTransport()->getSent(),
            static fn (Envelope $envelope): bool => $envelope->getMessage() instanceof AutoConfirmOnlineFinish,
        ));
        self::assertCount(1, $queued);
        $message = $queued[0]->getMessage();
        self::assertInstanceOf(AutoConfirmOnlineFinish::class, $message);
        self::assertSame($sara['participantId'], $message->participantId, 'keyed by the pair\'s entry (its captain), not the phone that tapped');
        self::assertSame(OnlineAutoConfirmTiming::DELAY_MS, $queued[0]->last(DelayStamp::class)?->getDelay());

        $this->arrivedAtOnce();
        // The delay is over: the worker handles it - and a second delivery, a tap queued for Tomas, the safety net
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch($message, [new ReceivedStamp('async')]);
        $bus->dispatch($message, [new ReceivedStamp('async')]);
        $bus->dispatch(new AutoConfirmOnlineFinish($pair['competitionId'], $pair['roundId'], $tomas['participantId']), [new ReceivedStamp('async')]);
        $bus->dispatch(new AutoConfirmOnlineRound($pair['competitionId'], $pair['roundId']), [new ReceivedStamp('async')]);

        self::assertSame(1234, $this->database()->fetchOne('SELECT result_seconds FROM competition_team WHERE id = :id', ['id' => $pair['teamId']]));
        self::assertSame(0, $this->database()->fetchOne(
            'SELECT COUNT(*) FROM competition_participant_round WHERE team_id = :team AND result_seconds IS NOT NULL',
            ['team' => $pair['teamId']],
        ));
        self::assertSame(1, $this->database()->fetchOne('SELECT COUNT(*) FROM round_result_change_receipt WHERE round_id = :round', ['round' => $pair['roundId']]), 'written once');
        self::assertSame(1, $this->database()->fetchOne('SELECT COUNT(*) FROM online_entry WHERE entry_id IN (:a, :b) AND auto_confirmed_at IS NOT NULL', ['a' => $sara['rowId'], 'b' => $tomas['rowId']]));
    }

    public function testTheFirstClaimWinsAndACaptainWhoLeftWithNothingRecordedIsReplaced(): void
    {
        $pair = $this->seedTeam(RoundCategory::Duo, ['Gina Gale', 'Hugo Hill']);
        [$gina, $hugo] = $pair['members'];
        $this->forgetLinks($pair);

        // Two first contacts: the first claim makes the captain, the second changes nothing
        self::assertTrue($this->claim($pair, $gina['participantId']));
        self::assertFalse($this->claim($pair, $hugo['participantId']));
        self::assertFalse($this->claim($pair, $gina['participantId']), 'claiming again is no change');
        self::assertSame($gina['rowId'], $this->captainRow($pair));

        // The organiser takes Gina out of the pair before her phone recorded anything: Hugo's phone makes him captain
        $this->takeOutOfTheTeam($gina['rowId']);
        $this->forgetLinks($pair);

        $this->ready($hugo['token'], 'phone-h', $pair['roundId']);
        self::assertSame($hugo['rowId'], $this->captainRow($pair));
        self::assertSame([$hugo['rowId']], $this->onlineEntryRows($pair));

        // Gina, out of the pair, is not entered in the round any more
        $state = $this->state($gina['token']);
        self::assertNull($state['entry']);
        self::assertNull($state['team']);
        $this->events($gina['token'], 'phone-g', [self::phoneEvent('camera.lost', TestClock::milliseconds(), $pair['roundId'])], expectRefused: 'not_entered');
    }

    /**
     * The evidence is never stranded: the pair's captain finished, then the organiser took her out of the pair - her row
     * still anchors the pair's entry: the review shows the tap, the teammate's page too, the automatic confirmation
     * writes the pair's result
     */
    public function testACaptainTakenOutAfterFinishingStillAnchorsThePairsEvidence(): void
    {
        $pair = $this->seedTeam(RoundCategory::Duo, ['Gina Gale', 'Hugo Hill']);
        [$gina, $hugo] = $pair['members'];
        $this->forgetLinks($pair);
        $onlineRound = self::getContainer()->get(OnlineRoundRepository::class)->ofRound($pair['roundId']);
        self::assertInstanceOf(OnlineRound::class, $onlineRound);
        $onlineRound->changeTimingMode(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $this->em()->flush();
        $startMs = $this->startRound($pair['roundId']);

        $this->ready($gina['token'], 'phone-g', $pair['roundId']);
        $tapMs = $startMs + 1_234_567;
        $this->events($gina['token'], 'phone-g', [self::phoneEvent('finish.button', $tapMs, $pair['roundId'])]);

        $this->takeOutOfTheTeam($gina['rowId']);
        $this->forgetLinks($pair);

        // Still the pair's entry, on Gina's row - nobody else claims the captaincy
        $this->ready($hugo['token'], 'phone-h', $pair['roundId']);
        self::assertSame($gina['rowId'], $this->captainRow($pair));
        self::assertSame([$gina['rowId']], $this->onlineEntryRows($pair));
        $state = $this->state($hugo['token']);
        self::assertIsArray($state['entry']);
        self::assertSame(1, $state['entry']['taps'], 'Hugo sees the tap - no second Finished');

        $review = $this->review($pair['roundId']);
        self::assertCount(1, $review);
        self::assertNotNull($review[0]->onlineEntryId);
        self::assertSame(1, $review[0]->taps);
        self::assertSame($tapMs, $review[0]->suggestion->momentMs);
        self::assertSame($hugo['participantId'], $review[0]->participantId, 'a current member stands for the pair');

        $this->arrivedAtOnce();
        // The round's safety net confirms the pair's result
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AutoConfirmOnlineRound($pair['competitionId'], $pair['roundId']), [new ReceivedStamp('async')]);
        self::assertSame(1234, $this->database()->fetchOne('SELECT result_seconds FROM competition_team WHERE id = :id', ['id' => $pair['teamId']]));

        // Gina's own link opens nothing of the pair's
        self::assertNull($this->state($gina['token'])['entry']);
    }

    /**
     * A row holds one online entry: a captain moved over to another pair keeps anchoring his first pair's evidence, so
     * the new pair's captain is its next member - nothing is stranded either way
     */
    public function testAMemberWhoseRowHoldsAnotherPairsEntryNeverBecomesCaptain(): void
    {
        $first = $this->seedTeam(RoundCategory::Duo, ['Ivo Ivy', 'Jana Juno']);
        [$ivo, $jana] = $first['members'];
        $second = $this->seedAnotherTeam($first['roundId'], ['Karel Kale']);
        [$karel] = $second['members'];
        $this->forgetLinks($first);

        $this->ready($ivo['token'], 'phone-i', $first['roundId']);
        self::assertSame($ivo['rowId'], $this->captainRow($first));

        // The organiser moves Ivo to Karel's pair
        $ivosRow = $this->em()->find(CompetitionParticipantRound::class, $ivo['rowId']);
        assert($ivosRow instanceof CompetitionParticipantRound);
        $secondTeam = $this->em()->find(CompetitionTeam::class, $second['teamId']);
        assert($secondTeam instanceof CompetitionTeam);
        $ivosRow->assignToTeam($secondTeam);
        $this->em()->flush();
        $this->forgetLinks($first);

        // Ivo's phone writes for his new pair: his row holds the first pair's entry, so Karel becomes the captain
        $this->ready($ivo['token'], 'phone-i', $first['roundId']);
        self::assertSame($karel['rowId'], $this->database()->fetchOne('SELECT online_captain_round_id FROM competition_team WHERE id = :id', ['id' => $second['teamId']]));
        self::assertSame($ivo['rowId'], $this->captainRow($first), 'the first pair\'s evidence stays where it is');
        self::assertSame(1, $this->database()->fetchOne(
            'SELECT COUNT(*) FROM online_entry_event e INNER JOIN online_entry oe ON oe.id = e.online_entry_id WHERE oe.entry_id = :row',
            ['row' => $ivo['rowId']],
        ));
        self::assertSame(1, $this->database()->fetchOne(
            'SELECT COUNT(*) FROM online_entry_event e INNER JOIN online_entry oe ON oe.id = e.online_entry_id WHERE oe.entry_id = :row',
            ['row' => $karel['rowId']],
        ));

        // Jana still reads her pair's entry; the review lists both pairs
        $state = $this->state($jana['token']);
        self::assertIsArray($state['entry']);
        self::assertCount(2, $this->review($first['roundId']));
    }

    /**
     * A phone that was offline flushes the events of a round after the next round became the current one: the pair
     * gets its captain in the round the events name, and nothing is refused
     */
    public function testAnOfflinePhoneFlushesAnEarlierRoundsEventsAfterTheNextBecameCurrent(): void
    {
        $pair = $this->seedTeam(RoundCategory::Duo, ['Lea Lime', 'Max Myrtle']);
        [, $max] = $pair['members'];
        $startMs = $this->startRound($pair['roundId']);
        $round = $this->em()->find(CompetitionRound::class, $pair['roundId']);
        assert($round instanceof CompetitionRound);
        $round->stopStopwatch(TestClock::now()->modify('-60 seconds'));
        $this->em()->flush();
        $later = $this->seedLaterOnlineRound($pair['roundId']);
        $this->database()->insert('competition_participant_round', ['id' => Uuid::uuid7()->toString(), 'participant_id' => $max['participantId'], 'round_id' => $later, 'result_did_not_start' => 'false']);
        $this->forgetLinks($pair);

        $access = self::getContainer()->get(OnlineAccess::class)->forToken($max['token']);
        self::assertSame($later, $access->round?->id->toString(), 'the later round is the current one');

        $this->events($max['token'], 'phone-m', [
            self::phoneEvent('device.ready', $startMs + 1_000, $pair['roundId'], ['browser' => 'test']),
            self::phoneEvent('finish.button', $startMs + 1_200_000, $pair['roundId']),
        ]);
        self::assertSame($max['rowId'], $this->captainRow($pair));
        self::assertSame([$max['rowId']], $this->onlineEntryRows($pair));
    }

    /**
     * The taps as if they had reached the server right after their moments - a late one waits for a host (venue.md §4)
     */
    private function arrivedAtOnce(): void
    {
        $this->database()->executeStatement('UPDATE online_entry_event SET received_at_ms = client_ms + 300 WHERE type = :tap', ['tap' => 'finish.button']);
    }

    /**
     * @param array{competitionId: string, roundId: string, teamId: string, members: list<array{participantId: string, rowId: string, token: string, name: string}>} $team
     */
    private function captainRow(array $team): mixed
    {
        return $this->database()->fetchOne('SELECT online_captain_round_id FROM competition_team WHERE id = :id', ['id' => $team['teamId']]);
    }

    private function takeOutOfTheTeam(string $rowId): void
    {
        $row = $this->em()->find(CompetitionParticipantRound::class, $rowId);
        assert($row instanceof CompetitionParticipantRound);
        $row->removeFromTeam();
        $this->em()->flush();
    }

    /**
     * The real race: the second member's request read the team before the first one's claim committed (OnlineAccess,
     * no captain yet) - its claim must read the committed captain under the lock, not the team it already holds
     */
    public function testAClaimReadsTheCaptainAnotherRequestCommittedMeanwhile(): void
    {
        $pair = $this->seedTeam(RoundCategory::Duo, ['Nora Nook', 'Otto Oak']);
        [$nora, $otto] = $pair['members'];
        $this->forgetLinks($pair);

        // Otto's request has the pair in hand, captain-less
        $access = self::getContainer()->get(OnlineAccess::class)->forToken($otto['token']);
        self::assertTrue($access->awaitsCaptain);
        self::assertNotNull($access->team);

        // Meanwhile Nora's claim committed
        $this->database()->executeStatement(
            'UPDATE competition_team SET online_captain_round_id = :row WHERE id = :id',
            ['row' => $nora['rowId'], 'id' => $pair['teamId']],
        );

        self::assertFalse($this->claim($pair, $otto['participantId']));
        self::assertSame($nora['rowId'], $this->database()->fetchOne('SELECT online_captain_round_id FROM competition_team WHERE id = :id', ['id' => $pair['teamId']]));

        // Otto's phone then lands on Nora's row - the pair's one entry
        $this->forgetLinks($pair);
        $this->ready($otto['token'], 'phone-o', $pair['roundId']);
        self::assertSame([$nora['rowId']], $this->onlineEntryRows($pair));
    }

    /**
     * The organiser dissolves the pair (every member out of it, the team deleted): nobody is entered in the round any
     * more - no link opens what the pair recorded
     */
    public function testADissolvedPairLeavesItsMembersNotEntered(): void
    {
        $pair = $this->seedTeam(RoundCategory::Duo, ['Petra Pine', 'Radek Reed']);
        [$petra, $radek] = $pair['members'];
        $this->forgetLinks($pair);
        $this->ready($petra['token'], 'phone-p', $pair['roundId']);

        $em = $this->em();
        $team = $em->find(CompetitionTeam::class, $pair['teamId']);
        assert($team instanceof CompetitionTeam);

        foreach ($pair['members'] as $member) {
            $row = $em->find(CompetitionParticipantRound::class, $member['rowId']);
            assert($row instanceof CompetitionParticipantRound);
            $row->removeFromTeam();
        }

        $em->remove($team);
        $em->flush();
        $this->forgetLinks($pair);

        foreach ([$petra, $radek] as $member) {
            $state = $this->state($member['token']);
            self::assertNull($state['entry']);
            self::assertNull($state['team']);
            $this->events($member['token'], 'phone-x', [self::phoneEvent('camera.lost', TestClock::milliseconds(), $pair['roundId'])], expectRefused: 'not_entered');
        }
    }

    public function testATeammatesLinkedProfileNeverShowsOnTheParticipantsPageNorInTheControlRoom(): void
    {
        $pair = $this->seedTeam(RoundCategory::Duo, ['Ivana Iris', 'Jan Juniper']);
        [$ivana, $jan] = $pair['members'];
        $this->forgetLinks($pair);

        // Ivana's row is linked to the private fixture player
        $private = $this->em()->find(Player::class, PlayerFixture::PLAYER_PRIVATE);
        assert($private instanceof Player);
        $participant = $this->em()->find(CompetitionParticipant::class, $ivana['participantId']);
        assert($participant instanceof CompetitionParticipant);
        $participant->connect($private, TestClock::now());
        $this->em()->flush();

        $privateCode = $this->database()->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_PRIVATE]);
        $privateName = $this->database()->fetchOne('SELECT name FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_PRIVATE]);
        self::assertIsString($privateCode);
        self::assertIsString($privateName);

        $this->browser->request('GET', self::api($jan['token'], 'state'));
        self::assertResponseIsSuccessful();
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('Ivana Iris', $content, 'the organiser\'s name for the teammate - no canary otherwise');
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $content);
        self::assertStringNotContainsString('"' . $privateCode . '"', $content);
        self::assertStringNotContainsString($privateName, $content);

        // The control room: one row for the pair, the organiser's names, nothing of the private profile
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', '/en/online-rounds/' . $pair['roundId'] . '/live.json', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $content = (string) $this->browser->getResponse()->getContent();
        $live = self::json($this->browser);
        self::assertIsArray($live['participants']);
        self::assertSame(['Ivana Iris, Jan Juniper'], array_column($live['participants'], 'name'));
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $content);
        self::assertStringNotContainsString($privateName, $content);
    }

    public function testTheLinksStayPerPersonLabelledByTheirTeam(): void
    {
        $team = $this->seedTeam(RoundCategory::Team, ['Karel Kite', 'Lucie Lark', 'Marek Moss'], 'Kite Runners', withTokens: false);

        // Every member gets a link of their own
        $given = self::getContainer()->get(OnlinePersonalLinks::class)->giveMissing($team['competitionId'], TestClock::now());
        $this->em()->flush();
        self::assertSame(3, $given);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', '/en/online-competitions/' . $team['competitionId'] . '/links');
        self::assertResponseIsSuccessful();
        self::assertCount(3, $crawler->filter('[data-online-link]'));
        self::assertSame(['Kite Runners', 'Kite Runners', 'Kite Runners'], $crawler->filter('[data-online-link-team]')->each(
            static fn ($node): string => trim(str_replace('Team:', '', $node->text())),
        ));

        $this->browser->request('GET', '/en/online-competitions/' . $team['competitionId'] . '/links.csv');
        self::assertResponseIsSuccessful();
        $csv = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('Name,"Personal link",Team', str_replace("\u{FEFF}", '', $csv));
        self::assertSame(3, substr_count($csv, 'Kite Runners'));
    }

    /**
     * @param array{competitionId: string, roundId: string, teamId: string, members: list<array{participantId: string, rowId: string, token: string, name: string}>} $team
     */
    private function forgetLinks(array $team): void
    {
        $cache = self::getContainer()->get(CacheInterface::class);

        foreach ($team['members'] as $member) {
            self::getContainer()->get(OnlineAccessLight::class)->forget($member['token']);
            $cache->delete(OnlineAccessLight::unknownKey($member['token']));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function state(string $token): array
    {
        $this->browser->request('GET', self::api($token, 'state'));
        self::assertResponseIsSuccessful();

        return self::json($this->browser);
    }

    private function ready(string $token, string $deviceId, string $roundId): void
    {
        $this->events($token, $deviceId, [self::phoneEvent('device.ready', TestClock::milliseconds() - 1_000, $roundId, ['browser' => 'test'])]);
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    private function events(string $token, string $deviceId, array $events, null|string $expectRefused = null): void
    {
        self::postJson($this->browser, self::api($token, 'events'), ['deviceId' => $deviceId, 'events' => $events]);
        self::assertResponseIsSuccessful();
        $answer = self::json($this->browser);

        if ($expectRefused === null) {
            self::assertSame(array_column($events, 'id'), $answer['acks']);
            self::assertSame([], $answer['refused']);
        } else {
            self::assertIsArray($answer['refused']);
            self::assertSame([$expectRefused], array_column($answer['refused'], 'reason'));
        }
    }

    /**
     * @param array{competitionId: string, roundId: string, teamId: string, members: list<array{participantId: string, rowId: string, token: string, name: string}>} $team
     * @return list<string> the member rows of the team holding an online entry
     */
    private function onlineEntryRows(array $team): array
    {
        /** @var list<string> $rows */
        $rows = $this->database()->fetchFirstColumn(
            'SELECT oe.entry_id FROM online_entry oe WHERE oe.entry_id IN (:rows) ORDER BY oe.entry_id',
            ['rows' => array_column($team['members'], 'rowId')],
            ['rows' => \Doctrine\DBAL\ArrayParameterType::STRING],
        );

        return $rows;
    }

    /**
     * @param array{competitionId: string, roundId: string, teamId: string, members: list<array{participantId: string, rowId: string, token: string, name: string}>} $team
     */
    private function claim(array $team, string $participantId): bool
    {
        $claimed = self::getContainer()->get(MessageBusInterface::class)->dispatch(new ClaimOnlineTeamCaptain(
            competitionId: $team['competitionId'],
            roundId: $team['roundId'],
            participantId: $participantId,
        ))->last(HandledStamp::class)?->getResult();
        self::assertIsBool($claimed);

        return $claimed;
    }

    /**
     * @param array{competitionId: string, roundId: string, teamId: string, members: list<array{participantId: string, rowId: string, token: string, name: string}>} $team
     */
    private function confirm(array $team, string $participantId, int $momentMs): ConfirmedOnlineResult
    {
        $confirmed = self::getContainer()->get(MessageBusInterface::class)->dispatch(new ConfirmOnlineResult(
            competitionId: $team['competitionId'],
            roundId: $team['roundId'],
            participantId: $participantId,
            momentMs: $momentMs,
            source: OnlineConfirmedSource::Button,
            pieces: null,
            actingPlayerId: PlayerFixture::PLAYER_ADMIN,
            seenResult: RoundEntryResult::none(),
        ))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(ConfirmedOnlineResult::class, $confirmed);

        return $confirmed;
    }

    /**
     * @return list<OnlineReviewEntry>
     */
    private function review(string $roundId): array
    {
        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get($roundId);
        $onlineRound = self::getContainer()->get(OnlineRoundRepository::class)->ofRound($roundId);
        self::assertInstanceOf(OnlineRound::class, $onlineRound);

        $list = self::getContainer()->get(OnlineReview::class)->list($round, $onlineRound);
        /** @var list<OnlineReviewEntry> $entries */
        $entries = $list['entries'];

        return $entries;
    }

    /**
     * @return array<string, mixed>
     */
    private static function beat(string $deviceId, string $roundId): array
    {
        return [
            'deviceId' => $deviceId,
            'roundId' => $roundId,
            'visible' => true,
            'clock' => ['offsetMs' => -12.5, 'rttMs' => 38],
            'outbox' => ['events' => 0, 'media' => 0],
        ];
    }

    private function asyncTransport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
