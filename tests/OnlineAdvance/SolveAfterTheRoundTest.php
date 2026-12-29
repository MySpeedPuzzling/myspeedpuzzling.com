<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineAdvance;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Exceptions\OnlineJoinRefused;
use SpeedPuzzling\Web\Message\DropAdvanceRun;
use SpeedPuzzling\Web\Message\EnableOnlineJoin;
use SpeedPuzzling\Web\Message\JoinOnlineRound;
use SpeedPuzzling\Web\Message\PruneOnlineMedia;
use SpeedPuzzling\Web\Message\ReleaseAdvanceRuns;
use SpeedPuzzling\Web\MessageHandler\PruneOnlineMediaHandler;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceCards;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceSolving;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineTimelapse\OnlineTimelapseScene;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\OnlineAdvanceAccess;
use SpeedPuzzling\Web\Value\OnlineJoinRefusal;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * "Also after the round, for so many days" (venue-parts.md §7 "After the round"): the same way as before it, open again once
 * the round is over for everybody - and only to whoever was not in it.
 */
final class SolveAfterTheRoundTest extends WebTestCase
{
    use BuildsAdvanceRunScene;
    use OverridesFeatureFlagEnv;

    private const int DAY = 24 * 60;

    private KernelBrowser $browser;
    private AdvanceRunScene $scene;
    private Connection $database;

    protected function setUp(): void
    {
        foreach (OnlineTimelapseScene::env() as $name => $value) {
            $this->overrideFeatureFlagEnvValue($name, $value);
        }

        $this->browser = self::createClient();
        // The clock the scene moves is the kernel's
        $this->browser->disableReboot();
        $this->scene = $this->scene();
        $this->database = self::getContainer()->get(Connection::class);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreFeatureFlagEnv();
    }

    public function testItIsOpenBeforeTheRoundAndAgainAfterItForTheDaysGiven(): void
    {
        $this->scene->allow(afterDays: 7);
        self::assertNull($this->problem(), 'the round waits');
        self::assertFalse($this->card()['after'] ?? null);

        // It runs, and its extra time is still the round
        $this->scene->roundRan(30);
        self::assertSame(OnlineAdvanceRefused::ROUND_STARTED, $this->problem());
        self::assertNull($this->card());
        $this->database->executeStatement('UPDATE online_round SET extra_minutes = 30 WHERE round_id = :id', ['id' => AdvanceRunScene::ROUND]);
        $this->scene->roundRan(75);
        self::assertSame(OnlineAdvanceRefused::ROUND_STARTED, $this->problem());

        $this->scene->roundRan(91);
        self::assertNull($this->problem());
        self::assertSame(['open', true], [$this->card()['status'] ?? null, $this->card()['after'] ?? null]);

        // To the end of the last day, not to the minute; then it shuts by itself
        $this->scene->roundRan(7 * self::DAY);
        self::assertNull($this->problem());
        $this->scene->roundRan(9 * self::DAY);
        self::assertSame(OnlineAdvanceRefused::WINDOW_OVER, $this->problem());
        self::assertSame('over', $this->card()['status'] ?? null, 'their page says that the round is over');
    }

    public function testWithoutTheDaysNothingOpensAfterTheRound(): void
    {
        $this->scene->allow();
        $this->scene->roundRan(61);

        self::assertSame(OnlineAdvanceRefused::ROUND_STARTED, $this->problem());
        self::assertNull($this->card());
    }

    public function testWhoeverWasInTheRoundStaysOut(): void
    {
        $this->scene->allow(afterDays: 7);
        $onlineEntry = '018d0050-0000-7000-8000-000000000915';
        $this->database->executeStatement(
            "INSERT INTO online_entry (id, entry_id, first_seen_at, review_status) VALUES (:id, :entry, " . TestClock::SQL_NOW . ", 'pending')",
            ['id' => $onlineEntry, 'entry' => OnlineRoundsFixture::ENTRY_ANONYMOUS],
        );
        $this->scene->roundRan(61);
        // Their link opened, and not there: that is no taking part
        $this->liveEvent($onlineEntry, 'consent.given', 90);
        self::assertNull($this->problem());

        $this->liveEvent($onlineEntry, 'start.seen', 60);
        self::assertSame(OnlineAdvanceRefused::TOOK_PART, $this->problem());
        self::assertNull($this->card());

        // Typed in by a host: a result is there, however it came
        $this->database->executeStatement('DELETE FROM online_entry_event WHERE online_entry_id = :id', ['id' => $onlineEntry]);
        $this->database->executeStatement('UPDATE competition_participant_round SET result_seconds = 3000 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_ANONYMOUS]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertSame(OnlineAdvanceRefused::HAS_RESULT, $this->problem());
        self::assertNull($this->card());
        $this->scene->roundRan(9 * self::DAY);
        self::assertNull($this->card(), 'they missed nothing: their page thanks them as ever');
    }

    /**
     * Accepted, it is official at once - marked, also when the host corrected it
     */
    public function testAnAcceptedSolveGoesToTheResultsWithItsMark(): void
    {
        $this->scene->allow(afterDays: 7);
        $this->scene->roundRan(2 * self::DAY);
        $run = $this->scene->sent();
        self::assertSame(['sent', true], [$this->card()['status'] ?? null, $this->card()['after'] ?? null]);

        // "Let them solve it live": there is no live round any more
        self::assertSame(OnlineAdvanceRefused::NOT_ALLOWED, $this->refusalOfDropping($run));

        $this->scene->accept($run, seconds: 1900);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ReleaseAdvanceRuns(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND), [new ReceivedStamp('async')]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $entry = self::getContainer()->get(EntityManagerInterface::class)->find(CompetitionParticipantRound::class, OnlineRoundsFixture::ENTRY_ANONYMOUS);
        self::assertNotNull($entry);
        self::assertSame(1900, $entry->resultSeconds);
        self::assertNotNull($entry->resultSolvedOfflineAt);
        self::assertSame($run->startedAt()?->getTimestamp(), $entry->resultSolvedOfflineAt->getTimestamp());
        self::assertSame('official', $this->card()['status'] ?? null);

        // A host corrects the time: it is still one solved offline
        $solvedAt = $entry->resultSolvedOfflineAt;
        $entry->recordResult(RoundEntryResult::finished(1950), null, TestClock::now());
        self::assertSame($solvedAt, $entry->resultSolvedOfflineAt);
    }

    /**
     * Its days count from its own end: one of the last day would lose its pictures before a host has looked
     */
    public function testThePicturesStayDaysAfterTheSolveNotAfterTheRound(): void
    {
        $this->scene->allow(afterDays: 7);
        $this->scene->roundRan(6 * self::DAY);
        $run = $this->scene->sent();
        $count = fn (): mixed => $this->database->fetchOne("SELECT COUNT(*) FROM online_entry_media WHERE advance_run_id = :run AND kind = 'timelapse_chunk'", ['run' => $run->id->toString()]);

        $this->scene->pass(6 * 24 * 3600);
        $this->prune();
        self::assertSame(1, $count(), 'twelve days after the round');
        $this->scene->pass(2 * 24 * 3600);
        $this->prune();
        self::assertSame(0, $count());
    }

    /**
     * Nothing is secret any more, and the consent says from when the days count
     */
    public function testThePageAndTheHostsSayAfterTheRound(): void
    {
        $this->scene->allow(afterDays: 7);
        $page = '/en/compete/' . AdvanceRunScene::TOKEN . '/advance/' . AdvanceRunScene::ROUND;
        $before = $this->browser->request('GET', $page)->filter('[data-advance-step="prepare"]')->text();
        self::assertStringContainsString('before the event', $before);
        self::assertStringContainsString('keep the puzzle secret', $before);

        $this->scene->roundRan(61);
        $after = $this->browser->request('GET', $page)->filter('[data-advance-step="prepare"]')->text();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('now, after the event', $after);
        self::assertStringNotContainsString('secret', $after);
        self::assertStringContainsString('days after you send them', $after);

        $run = $this->scene->sent();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $list = $this->browser->request('GET', '/en/online-rounds/' . AdvanceRunScene::ROUND . '/advance');
        self::assertCount(1, $list->filter('#advance-run-' . $run->id->toString() . ' [data-advance-after]'));
        self::assertStringContainsString('A result becomes official when you accept it.', $list->filter('[data-advance-hosts]')->text());
        $check = $this->browser->request('GET', '/en/online-rounds/' . AdvanceRunScene::ROUND . '/advance/' . $run->id->toString());
        self::assertResponseIsSuccessful();
        self::assertCount(0, $check->filter('[data-advance-refuse-warning]'));
        self::assertStringNotContainsString('Let them solve it live', $check->text());
    }

    /**
     * The join link: a quiet line before the round, the only thing after it - and only where everybody may
     */
    public function testTheJoinLinkLeadsToItBeforeAndAfterTheRound(): void
    {
        $this->scene->allow(afterDays: 7);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EnableOnlineJoin(AdvanceRunScene::COMPETITION));
        $token = $this->database->fetchOne('SELECT online_join_token FROM competition WHERE id = :id', ['id' => AdvanceRunScene::COMPETITION]);
        self::assertIsString($token);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $page = $this->browser->request('GET', '/en/join/' . $token);
        self::assertCount(1, $page->filter('[data-join-offline="before"]'));

        $this->scene->allow(OnlineAdvanceAccess::Chosen, afterDays: 7);
        $page = $this->browser->request('GET', '/en/join/' . $token);
        self::assertCount(0, $page->filter('[data-join-offline]'), 'whom the hosts choose is nobody else\'s matter');
        $this->scene->roundRan(5);
        self::assertStringContainsString('The round has started', $this->browser->request('GET', '/en/join/' . $token)->filter('[data-online-join-state="joining_closed"]')->text());
        $this->scene->roundRan(61);
        self::assertCount(1, $this->browser->request('GET', '/en/join/' . $token)->filter('[data-online-join-state="round_over"]'));

        $this->scene->allow(afterDays: 7);
        $this->scene->roundRan(9 * self::DAY);
        $page = $this->browser->request('GET', '/en/join/' . $token)->filter('[data-online-join-state="round_over"]');
        self::assertStringContainsString('This round is over', $page->text(), 'the days have passed');
        self::assertStringNotContainsString('has started', $page->text());

        $this->scene->roundRan(61);
        $page = $this->browser->request('GET', '/en/join/' . $token);
        self::assertCount(1, $page->filter('[data-join-offline="after"]'));
        self::assertCount(1, $page->filter('.online-join-submit'));

        $this->browser->request('POST', '/en/join/' . $token, ['_token' => 'csrf-token', 'action' => 'join', 'round' => AdvanceRunScene::ROUND, 'country' => 'cz', 'email' => '']);
        self::assertResponseStatusCodeSame(303);
        $joined = $this->database->fetchOne("SELECT id FROM competition_participant WHERE competition_id = :id AND player_id = :player", ['id' => AdvanceRunScene::COMPETITION, 'player' => PlayerFixture::PLAYER_WITH_FAVORITES]);
        self::assertIsString($joined);
        $card = $this->card($joined);
        self::assertSame(['open', true], [$card['status'] ?? null, $card['after'] ?? null]);
        $until = $card['until'] ?? '';
        self::assertNotSame('', $until);

        // "You're in!" names the last day beside the round's own past one; the day after it only says that the round is over
        $page = $this->browser->request('GET', '/en/join/' . $token);
        self::assertSame('Solve it offline until ' . $until . '. You have one try.', trim($page->filter('[data-joined-offline]')->text()));
        self::assertCount(1, $page->filter('.online-join-qr'));
        $this->scene->roundRan(9 * self::DAY);
        self::assertSame(['over', null], [$this->card($joined)['status'] ?? null, $this->card($joined)['until'] ?? null]);
        $page = $this->browser->request('GET', '/en/join/' . $token);
        self::assertSame('This round is over', trim($page->filter('[data-joined-offline]')->text()));
        self::assertCount(1, $page->filter('[data-joined-open]'), 'their page stays a tap away');
        self::assertCount(0, $page->filter('.online-join-qr'), 'nothing to puzzle: no phone to scan it with');
        self::assertStringNotContainsString("you'll puzzle with", $page->filter('[data-online-joined]')->text());
    }

    /**
     * Registration closed the evening before, the link opened after the round: the page offers nothing, and an old open page
     * that still sends its form is refused - by the page, and by the handler on its own
     */
    public function testAClosedRegistrationStaysClosedAfterTheRound(): void
    {
        $this->scene->allow(afterDays: 7);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new EnableOnlineJoin(AdvanceRunScene::COMPETITION));
        $this->scene->roundRan(61);
        $closes = function (\DateTimeImmutable $at): void {
            $this->database->executeStatement(
                'UPDATE competition SET registration_managed = true, registration_opens_at = NULL, registration_closes_at = :at WHERE id = :id',
                ['at' => $at->format('Y-m-d H:i:s'), 'id' => AdvanceRunScene::COMPETITION],
            );
            self::getContainer()->get(EntityManagerInterface::class)->clear();
        };
        $token = $this->database->fetchOne('SELECT online_join_token FROM competition WHERE id = :id', ['id' => AdvanceRunScene::COMPETITION]);
        self::assertIsString($token);
        $people = fn (): mixed => $this->database->fetchOne('SELECT COUNT(*) FROM competition_participant WHERE competition_id = :id', ['id' => AdvanceRunScene::COMPETITION]);
        $before = $people();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $closes(TestClock::now()->modify('+1 hour'));
        self::assertCount(1, $this->browser->request('GET', '/en/join/' . $token)->filter('[data-join-offline="after"]'), 'still open: the offer stands');

        $closes(TestClock::now()->modify('-1 day'));
        self::assertCount(1, $this->browser->request('GET', '/en/join/' . $token)->filter('[data-online-join-state="round_over"]'));
        $this->browser->request('POST', '/en/join/' . $token, ['_token' => 'csrf-token', 'action' => 'join', 'round' => AdvanceRunScene::ROUND, 'country' => 'cz', 'email' => '']);
        self::assertResponseStatusCodeSame(422);

        try {
            $bus->dispatch(new JoinOnlineRound(
                competitionId: AdvanceRunScene::COMPETITION,
                roundId: AdvanceRunScene::ROUND,
                joinToken: $token,
                playerId: PlayerFixture::PLAYER_WITH_FAVORITES,
                joinerName: null,
                country: 'cz',
                members: [],
                teamName: null,
                email: null,
                knownParticipantToken: null,
                locale: 'en',
            ));
            self::fail('The handler let somebody in after the registration had closed');
        } catch (HandlerFailedException $failed) {
            $refused = $failed->getPrevious();
        } catch (OnlineJoinRefused $refused) {
        }

        self::assertInstanceOf(OnlineJoinRefused::class, $refused);
        self::assertSame(OnlineJoinRefusal::RegistrationClosed, $refused->refusal);
        self::assertSame($before, $people());
    }

    public function testTheHostsSetTheDays(): void
    {
        $this->scene->allow();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $save = function (string $after): void {
            $page = $this->browser->request('GET', '/en/online-rounds/' . AdvanceRunScene::ROUND . '/settings');
            $this->browser->submit($page->filter('#online-advance form')->form(), ['access' => 'everybody', 'from' => '', 'limit' => '', 'after' => $after]);
        };
        $days = fn (): mixed => $this->database->fetchOne('SELECT advance_after_days FROM online_round WHERE round_id = :id', ['id' => AdvanceRunScene::ROUND]);

        $save('7');
        self::assertSame(7, $days());
        $settings = $this->browser->request('GET', '/en/online-rounds/' . AdvanceRunScene::ROUND . '/settings');
        self::assertSame('7', $settings->filter('#advance-after')->attr('value'));
        self::assertMatchesRegularExpression('/Also 7 days after the round, until \d{1,2} \w+ \d{4}/', $settings->filter('#setting-advance')->text());

        foreach (['-1', '61', 'x'] as $wrong) {
            $save($wrong);
            self::assertSame(7, $days(), $wrong);
        }

        // The round's row of the join link: closed for the round, open to whoever solves it offline
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EnableOnlineJoin(AdvanceRunScene::COMPETITION));
        $this->scene->roundRan(61);
        $row = fn (): string => $this->browser->request('GET', '/en/online-rounds/' . AdvanceRunScene::ROUND . '/settings')->filter('#setting-join-round .mng-setting-value')->text();
        self::assertStringContainsString('Whoever wants to solve it offline can still join until', $row());

        $save('');
        self::assertSame(0, $days());
        self::assertStringNotContainsString('offline', $row());
    }

    private function problem(): null|string
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $onlineRound = self::getContainer()->get(OnlineRoundRepository::class)->ofRound(AdvanceRunScene::ROUND);
        self::assertNotNull($onlineRound);

        return self::getContainer()->get(AdvanceSolving::class)->problem($onlineRound, self::getContainer()->get(CompetitionParticipantRepository::class)->get(AdvanceRunScene::PERSON));
    }

    /**
     * @return null|array{round: string, name: string, status: string, url: string, after: bool, until: null|string}
     */
    private function card(string $participantId = AdvanceRunScene::PERSON): null|array
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return self::getContainer()->get(AdvanceCards::class)->of(self::getContainer()->get(CompetitionParticipantRepository::class)->get($participantId), 'token')[0] ?? null;
    }

    private function liveEvent(string $onlineEntryId, string $type, int $minutesAgo): void
    {
        $this->database->executeStatement(
            'INSERT INTO online_entry_event (id, device_id, type, client_ms, received_at_ms, online_entry_id) VALUES (:id, :device, :type, :ms, :ms, :entry)',
            ['id' => Uuid::uuid7()->toString(), 'device' => 'd', 'type' => $type, 'ms' => $this->scene->nowMs() - $minutesAgo * 60_000, 'entry' => $onlineEntryId],
        );
    }

    private function refusalOfDropping(OnlineAdvanceRun $run): null|string
    {
        try {
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new DropAdvanceRun(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $run->id->toString(), AdvanceRunScene::HOST, $run->status));
        } catch (OnlineAdvanceRefused $refused) {
            return $refused->reason;
        }

        return null;
    }

    private function prune(): void
    {
        self::getContainer()->get(PruneOnlineMediaHandler::class)(new PruneOnlineMedia(olderThanDays: 30));
    }
}
