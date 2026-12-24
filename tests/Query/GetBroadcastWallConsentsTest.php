<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetBroadcastWallConsents;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The program's Live wall (venue-parts.md §3 "As built: B"): one phone films the whole table of a pair/team round, so a
 * teammate's withdrawn media consent or ban takes that camera off the program as well - never only the holder's own.
 */
final class GetBroadcastWallConsentsTest extends KernelTestCase
{
    private Connection $database;

    private DateTimeImmutable $switchedOn;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
        $this->switchedOn = TestClock::now()->modify('-2 minutes');
        // The connected participant agreed on a card with the broadcast line, after the switch
        $atMs = RoundClock::milliseconds(TestClock::now()) - 60_000;
        $this->database->insert('online_entry_event', [
            'id' => Uuid::uuid7()->toString(),
            'online_entry_id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED,
            'device_id' => 'device-wall',
            'type' => 'consent.given',
            'client_ms' => $atMs,
            'received_at_ms' => $atMs,
            'payload' => '{"broadcast": true}',
        ]);
    }

    public function testAPairsCameraLeavesTheProgramWhenThePartnerWithdrawsOrIsBanned(): void
    {
        self::assertSame([OnlineRoundsFixture::PARTICIPANT_CONNECTED => true], $this->wall(), 'no canary: the holder is on the wall');

        $this->team([OnlineRoundsFixture::ENTRY_CONNECTED, OnlineRoundsFixture::ENTRY_ANONYMOUS]);
        self::assertSame([OnlineRoundsFixture::PARTICIPANT_CONNECTED => true], $this->wall(), 'a pair nobody of which withdrew');

        $this->withdraw(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, true);
        self::assertSame([], $this->wall(), 'the partner withdrew');
        $this->withdraw(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, false);

        $ban = $this->ban(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS);
        self::assertSame([], $this->wall(), 'the partner is banned');
        $this->database->delete('live_video_ban', ['id' => $ban]);
        self::assertSame([OnlineRoundsFixture::PARTICIPANT_CONNECTED => true], $this->wall());
    }

    public function testATeamsCameraLeavesTheProgramWhenAnyMemberWithdrawsButNotForAnotherTeam(): void
    {
        $third = Uuid::uuid7()->toString();
        $this->database->executeStatement(
            'INSERT INTO competition_participant_round (id, participant_id, round_id) VALUES (:id, :participant, :round)',
            ['id' => $third, 'participant' => OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );

        // The withdrawn one at another table: this team's camera stays
        $this->team([OnlineRoundsFixture::ENTRY_CONNECTED, OnlineRoundsFixture::ENTRY_ANONYMOUS]);
        $this->team([$third]);
        $this->withdraw(OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN, true);
        self::assertSame([OnlineRoundsFixture::PARTICIPANT_CONNECTED => true], $this->wall(), 'another team\'s withdrawal');

        // At this table: off the program
        $this->team([OnlineRoundsFixture::ENTRY_CONNECTED, OnlineRoundsFixture::ENTRY_ANONYMOUS, $third]);
        self::assertSame([], $this->wall(), 'a member of three withdrew');
    }

    /**
     * @return array<string, true>
     */
    private function wall(): array
    {
        return self::getContainer()->get(GetBroadcastWallConsents::class)->ofRound(OnlineRoundsFixture::ROUND_ONLINE_SOLO, $this->switchedOn, TestClock::now());
    }

    /**
     * @param list<string> $entries competition_participant_round ids put at one new table of the round
     */
    private function team(array $entries): void
    {
        $team = Uuid::uuid7()->toString();
        $this->database->executeStatement('INSERT INTO competition_team (id, round_id) VALUES (:id, :round)', ['id' => $team, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);

        foreach ($entries as $entry) {
            $this->database->executeStatement('UPDATE competition_participant_round SET team_id = :team WHERE id = :id', ['team' => $team, 'id' => $entry]);
        }
    }

    private function withdraw(string $participantId, bool $withdrawn): void
    {
        $this->database->executeStatement(
            'UPDATE competition_participant SET online_media_consent_withdrawn_at = ' . ($withdrawn ? TestClock::SQL_NOW : 'NULL') . ' WHERE id = :id',
            ['id' => $participantId],
        );
    }

    private function ban(string $participantId): string
    {
        $id = Uuid::uuid7()->toString();
        $this->database->insert('live_video_ban', [
            'id' => $id,
            'banned_at' => TestClock::now()->format('Y-m-d H:i:s'),
            'competition_id' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP,
            'participant_id' => $participantId,
        ]);

        return $id;
    }
}
