<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineRounds;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\WithdrawOnlineMediaConsent;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeWall;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Tests\Controller\Compete\CompeteApiRequests;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Who is seen while they puzzle (docs/features/online-competitions/call-while-puzzling.md "Who is shown"): in a round with
 * the setting only who said yes, as the server decides it - Olivia holds the link, Arthur is asked, Nora never answers.
 * In doubt nobody is shown. A round without the setting answers as ever (OnlinePeopleTest).
 */
final class CallsWhilePuzzlingTest extends WebTestCase
{
    use CompeteApiRequests;
    use LiveVideoTesting;

    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string EVENT = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    private const string ARTHUR = OnlineRoundsFixture::PARTICIPANT_ANONYMOUS;
    private const string NORA = OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN;
    private const string SINCE = '2026-10-14 11:00:00';

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        self::resetLiveVideoDoubles();
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->database = self::getContainer()->get(Connection::class);
        self::turnRoundVideoOn($this->database, seeEachOther: true);
        $this->database->executeStatement('DELETE FROM user_block');
        $this->database->executeStatement('UPDATE competition_participant SET player_id = :player WHERE id = :id', ['player' => PlayerFixture::PLAYER_WITH_STRIPE, 'id' => self::ARTHUR]);
        $this->database->executeStatement(
            'INSERT INTO competition_participant_round (id, participant_id, round_id) VALUES (gen_uuid_v7(), :nora, :round) ON CONFLICT DO NOTHING',
            ['nora' => self::NORA, 'round' => self::ROUND],
        );
        // Signals reach the rounds around now
        $this->database->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 11:50:00' WHERE id = :id", ['id' => self::ROUND]);
        $this->setting('second_screen', self::SINCE);
        $this->clock('running', '2026-10-14 11:50:00');
        self::forgetCachedAccess($this->browser);
    }

    public function testOnlyWhoSaidYesIsSeenWhilePuzzling(): void
    {
        // Before the start as ever: both are on the strip, nobody is marked
        $this->clock(null, null);
        self::assertSame([self::ARTHUR => 'strip', self::NORA => 'strip'], $this->seenByOlivia());

        // ... while they puzzle nobody who was not asked or did not answer
        $this->clock('running', '2026-10-14 11:50:00');
        self::assertSame([], $this->seenByOlivia());
        self::assertSame([], $this->wall());

        $this->answer(self::ARTHUR, true, '11:40:00');
        self::assertSame([self::ARTHUR => 'while puzzling'], $this->seenByOlivia());
        self::assertSame([self::ARTHUR], $this->wall());

        // Done: on the strip without a yes too, as in every round
        $this->database->executeStatement('UPDATE competition_participant_round SET result_seconds = 500 WHERE participant_id = :id AND round_id = :round', ['id' => self::NORA, 'round' => self::ROUND]);
        self::assertSame([self::ARTHUR => 'while puzzling', self::NORA => 'strip'], $this->seenByOlivia());

        // The setting off: the strip of before, and no word of it
        $this->setting('nobody', null);
        self::assertSame([self::ARTHUR => 'strip', self::NORA => 'strip'], $this->seenByOlivia());
        self::assertArrayNotHasKey('callsAnswered', $this->people());
    }

    public function testTheLastWordCountsAndInDoubtItIsANo(): void
    {
        $this->answer(self::ARTHUR, true, '11:40:00');
        self::assertCount(1, $this->seenByOlivia(), 'no test otherwise');

        $this->answer(self::ARTHUR, false, '11:45:00');
        self::assertSame([], $this->seenByOlivia(), 'taken back');

        // A yes from before it, sent late by a phone that was offline
        $this->answer(self::ARTHUR, true, '11:44:00', received: '11:46:00');
        self::assertSame([], $this->seenByOlivia());
        // ... and one of a phone whose clock runs ahead, which the server had before the no
        $this->answer(self::ARTHUR, true, '11:59:00', received: '11:42:00');
        $this->answer(self::ARTHUR, false, '11:45:00', received: '11:47:00');
        self::assertSame([], $this->seenByOlivia());

        $this->answer(self::ARTHUR, true, '11:59:30', received: '11:48:00');
        self::assertCount(1, $this->seenByOlivia(), 'their own newer yes');

        // Off and on again: everybody is asked anew. A Reset of the clock asks nobody
        $this->setting('second_screen', '2026-10-14 11:49:00');
        self::assertSame([], $this->seenByOlivia());
        $this->answer(self::ARTHUR, true, '11:49:30', since: '2026-10-14 11:49:00');
        $this->clock(null, null);
        $this->clock('running', '2026-10-14 11:55:00');
        self::assertCount(1, $this->seenByOlivia());
    }

    public function testAnAnswerOfAnotherRoundOrWithoutTheQuestionIsNone(): void
    {
        $this->consent(self::ARTHUR, '{"broadcast": true}', '11:40:00', '11:40:00');
        $this->consent(self::ARTHUR, '{}', '11:41:00', '11:41:00');
        $this->consent(self::ARTHUR, '{"puzzlers": true}', '11:42:00', '11:42:00');
        self::assertSame([], $this->seenByOlivia());

        $other = Uuid::uuid7()->toString();
        $this->database->executeStatement("INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, category) SELECT :id, competition_id, 'Second', 60, starts_at, 'second-round', category FROM competition_round WHERE id = :round", ['id' => $other, 'round' => self::ROUND]);
        $this->answer(self::ARTHUR, true, '11:40:00');
        self::assertCount(1, $this->seenByOlivia(), 'no test otherwise');
        $this->database->executeStatement('UPDATE competition_participant_round SET round_id = :other WHERE participant_id = :id AND round_id = :round', ['other' => $other, 'id' => self::ARTHUR, 'round' => self::ROUND]);
        self::assertSame([], $this->seenByOlivia());
    }

    public function testABlockEitherWayWins(): void
    {
        $this->answer(self::ARTHUR, true, '11:40:00');

        foreach ([[PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE], [PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_REGULAR]] as [$blocker, $blocked]) {
            self::assertCount(1, $this->seenByOlivia(), 'no test otherwise');
            $this->database->executeStatement("INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (gen_uuid_v7(), :blocker, :blocked, '2026-01-01', 'admin')", ['blocker' => $blocker, 'blocked' => $blocked]);
            self::assertSame([], $this->seenByOlivia());
            self::assertSame([], $this->wall());
            $this->database->executeStatement('DELETE FROM user_block');
        }
    }

    public function testNobodyIsSeenOfARoundWithoutTheBoxPicture(): void
    {
        $this->answer(self::ARTHUR, true, '11:40:00');
        $this->database->executeStatement('UPDATE competition_round SET unboxed = true WHERE id = :id', ['id' => self::ROUND]);

        self::assertNotContains('while puzzling', $this->seenByOlivia());
        self::assertSame([], $this->wall());
    }

    /**
     * One phone films the table of a pair: one answer for both, whoever gave it - and a partner who withdraws takes the
     * camera off without anybody being told who it was
     */
    public function testAPairHasOneAnswerAndNobodyIsToldWhoWithdrew(): void
    {
        $this->pair([self::ARTHUR, self::NORA]);
        $this->answer(self::ARTHUR, true, '11:40:00');
        self::assertSame([self::ARTHUR => 'while puzzling', self::NORA => 'while puzzling'], $this->seenByOlivia());
        $own = $this->people(OnlineRoundsFixture::TOKEN_ANONYMOUS);
        self::assertSame([true, true], [$own['callsAnswered'] ?? null, $own['callsShown'] ?? null]);

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new WithdrawOnlineMediaConsent(self::EVENT, self::NORA));
        self::assertSame([], $this->seenByOlivia(forget: false), 'the signal forgets the shared answer');
        $own = $this->people(OnlineRoundsFixture::TOKEN_ANONYMOUS);
        self::assertSame([true, false], [$own['callsAnswered'] ?? null, $own['callsShown'] ?? null]);
        self::assertStringNotContainsString('kept_back', (string) $this->browser->getResponse()->getContent());

        // Her own pair Olivia sees whatever they answered
        $this->pair([self::OLIVIA, self::ARTHUR]);
        self::assertSame([self::ARTHUR => 'while puzzling'], $this->seenByOlivia());
    }

    /**
     * Who comes to a pair after it said yes is filmed by the same phone and was never asked: their page is told that others see
     * them, so it shows them that line and the button that takes it back - and theirs counts for the pair
     */
    public function testWhoJoinsThePairAfterItsYesIsToldAndCanTakeItBack(): void
    {
        $this->pair([self::NORA]);
        $this->answer(self::NORA, true, '11:40:00');
        $own = $this->people(OnlineRoundsFixture::TOKEN_ANONYMOUS);
        self::assertSame([false, false], [$own['callsAnswered'] ?? null, $own['callsShown'] ?? null], 'still alone');

        $team = $this->database->fetchOne('SELECT team_id FROM competition_participant_round WHERE participant_id = :id AND round_id = :round', ['id' => self::NORA, 'round' => self::ROUND]);
        $this->database->executeStatement('UPDATE competition_participant_round SET team_id = :team WHERE participant_id = :id AND round_id = :round', ['team' => $team, 'id' => self::ARTHUR, 'round' => self::ROUND]);
        $own = $this->people(OnlineRoundsFixture::TOKEN_ANONYMOUS);
        self::assertSame([true, true], [$own['callsAnswered'] ?? null, $own['callsShown'] ?? null]);

        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_ANONYMOUS, 'events'), ['deviceId' => 'arthurs-phone', 'events' => [[
            'id' => Uuid::uuid7()->toString(),
            'type' => 'consent.given',
            'clientMs' => self::ms('2026-10-14 11:59:00'),
            'data' => ['puzzlers' => false, 'since' => self::ms(self::SINCE)],
        ]]]);
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->seenByOlivia());
    }

    /**
     * A no takes the camera off every page at once; a yes and a no nobody notices wait for the pages' own next read -
     * 150 answers before the start would make 150 pages read 150 times
     */
    public function testOnlyTakingItBackIsSignalled(): void
    {
        $signals = function (): int {
            $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
            self::assertInstanceOf(NullMercureHub::class, $hub);

            return count(array_filter($hub->getPublishedUpdates(), static fn ($update): bool => str_contains($update->getData(), '"online.people"')));
        };
        $say = function (bool $yes, string $at): void {
            self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_ANONYMOUS, 'events'), ['deviceId' => 'arthurs-phone', 'events' => [[
                'id' => Uuid::uuid7()->toString(),
                'type' => 'consent.given',
                'clientMs' => self::ms('2026-10-14 ' . $at),
                'data' => ['puzzlers' => $yes, 'since' => self::ms(self::SINCE)],
            ]]]);
            self::assertResponseIsSuccessful();
            self::assertCount(1, (array) (self::json($this->browser)['acks'] ?? []));
        };
        $before = $signals();

        $say(false, '11:58:00');
        $say(true, '11:58:30');
        self::assertSame($before, $signals());
        self::assertCount(1, $this->seenByOlivia());

        $say(false, '11:59:00');
        self::assertGreaterThan($before, $signals());
        self::assertSame([], $this->seenByOlivia(forget: false), 'at once');
    }

    public function testAnAnswerNamesSinceWhenTheRoundAsks(): void
    {
        foreach ([['puzzlers' => true], ['puzzlers' => 'yes', 'since' => 1], ['puzzlers' => true, 'since' => 'x']] as $data) {
            self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_ANONYMOUS, 'events'), ['deviceId' => 'arthurs-phone', 'events' => [[
                'id' => Uuid::uuid7()->toString(), 'type' => 'consent.given', 'clientMs' => self::ms(self::SINCE), 'data' => $data,
            ]]]);
            self::assertSame(['invalid_fields'], array_column((array) (self::json($this->browser)['refused'] ?? []), 'reason'));
        }
    }

    /**
     * Whom the page may show to Olivia: on the strip, and who of them also while she puzzles
     *
     * @return array<string, string>
     */
    private function seenByOlivia(bool $forget = true): array
    {
        $seen = [];

        foreach ((array) $this->people(forget: $forget)['people'] as $person) {
            self::assertIsArray($person);
            self::assertIsString($person['id']);

            if (isset($person['whilePuzzling'])) {
                self::assertTrue($person['strip'] ?? null);
                $seen[$person['id']] = 'while puzzling';
            } elseif (isset($person['strip'])) {
                $seen[$person['id']] = 'strip';
            }
        }

        ksort($seen);

        return $seen;
    }

    /**
     * @return array<string, mixed>
     */
    private function people(string $token = OnlineRoundsFixture::TOKEN_CONNECTED, bool $forget = true): array
    {
        if ($forget) {
            self::getContainer()->get(OnlinePeopleDirectory::class)->forget(self::EVENT);
            self::getContainer()->get(OnlineBoard::class)->forget(self::ROUND);
        }

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->browser->request('GET', self::api($token, 'people'));
        self::assertResponseIsSuccessful();

        return self::json($this->browser);
    }

    /**
     * The Lounge's wall for Olivia, who has finished
     *
     * @return list<string>
     */
    private function wall(): array
    {
        $this->people();
        $this->browser->request('GET', self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'venue'));
        self::assertResponseIsSuccessful();
        $ids = array_values(array_filter(array_column((array) (self::json($this->browser)['wall'] ?? []), 'id'), is_string(...)));
        // The hosts' preview and the Broadcast's wall have no viewer: the same people and Olivia herself, never more
        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(self::ROUND);
        $settings = self::getContainer()->get(OnlineRoundRepository::class)->ofRound(self::ROUND);
        $mayBeBroadcast = [self::OLIVIA => true, self::ARTHUR => true, self::NORA => true];
        $program = self::getContainer()->get(LoungeWall::class)->forProgram($round, $settings, $mayBeBroadcast);
        self::assertSame([], array_diff($ids, array_column($program, 'id')));
        self::assertNotContains(self::NORA, array_column($program, 'id'));
        // ... and the director's "cameras: 1 of 3" counts nobody whom the program would not show
        self::assertArrayNotHasKey(self::NORA, self::getContainer()->get(LoungeWall::class)->withoutThoseForTheHostsOnly($mayBeBroadcast, $round, $settings));

        return $ids;
    }

    private function setting(string $calls, null|string $since): void
    {
        $this->database->executeStatement('UPDATE online_round SET calls_while_puzzling = :calls, calls_while_puzzling_since = :since WHERE round_id = :round', ['calls' => $calls, 'since' => $since, 'round' => self::ROUND]);
    }

    private function clock(null|string $status, null|string $startedAt): void
    {
        $this->database->executeStatement('UPDATE competition_round SET stopwatch_status = :status, stopwatch_started_at = :started WHERE id = :id', ['status' => $status, 'started' => $startedAt, 'id' => self::ROUND]);
    }

    private function answer(string $participantId, bool $yes, string $at, null|string $received = null, string $since = self::SINCE): void
    {
        $this->consent($participantId, json_encode(['puzzlers' => $yes, 'since' => self::ms($since)], JSON_THROW_ON_ERROR), $at, $received ?? $at);
    }

    private function consent(string $participantId, string $payload, string $at, string $received): void
    {
        $this->database->executeStatement(
            'INSERT INTO online_entry (id, entry_id, first_seen_at, review_status)
             SELECT gen_uuid_v7(), id, ' . TestClock::SQL_NOW . ", 'pending' FROM competition_participant_round WHERE participant_id = :id AND round_id = :round ON CONFLICT DO NOTHING",
            ['id' => $participantId, 'round' => self::ROUND],
        );
        $this->database->executeStatement(
            "INSERT INTO online_entry_event (id, online_entry_id, device_id, type, client_ms, received_at_ms, payload)
             SELECT gen_uuid_v7(), entry.id, 'a-phone', 'consent.given', :client, :received, :payload
             FROM online_entry entry JOIN competition_participant_round cpr ON cpr.id = entry.entry_id WHERE cpr.participant_id = :id AND cpr.round_id = :round",
            ['client' => self::ms('2026-10-14 ' . $at), 'received' => self::ms('2026-10-14 ' . $received), 'payload' => $payload, 'id' => $participantId, 'round' => self::ROUND],
        );
    }

    /**
     * @param list<string> $participantIds
     */
    private function pair(array $participantIds): void
    {
        $team = Uuid::uuid7()->toString();
        $this->database->executeStatement("INSERT INTO competition_team (id, round_id, name) VALUES (:id, :round, 'Pair')", ['id' => $team, 'round' => self::ROUND]);
        $this->database->executeStatement('UPDATE competition_participant_round SET team_id = NULL WHERE round_id = :round', ['round' => self::ROUND]);
        $this->database->executeStatement('UPDATE competition_participant_round SET team_id = :team WHERE round_id = :round AND participant_id IN (:ids)', ['team' => $team, 'round' => self::ROUND, 'ids' => $participantIds], ['ids' => ArrayParameterType::STRING]);
    }

    private static function ms(string $utc): int
    {
        return RoundClock::milliseconds(new DateTimeImmutable($utc . ' UTC'));
    }
}
