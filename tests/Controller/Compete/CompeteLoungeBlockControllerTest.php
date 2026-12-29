<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Compete;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "Block" on a line of the lounge's chat (`POST /{_locale}/compete/{token}/lounge-block`, venue-parts.md §4 "Chat"):
 * the signed-in player of the link blocks the writer through the site's blocklist (BlockUser) and the writer's lines
 * are gone from their chat; a guest writer has no account to block, nobody else may block through the link, and the
 * page offers it only to the link's own player.
 */
final class CompeteLoungeBlockControllerTest extends WebTestCase
{
    use CompeteApiRequests;

    private const string ARTHUR_LINE = '018d0050-0000-0000-0000-00000000f001';
    private const string OLIVIA_LINE = '018d0050-0000-0000-0000-00000000f002';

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
        $scope = LiveVideoScope::hall(self::getContainer()->get(CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO))->value;

        foreach ([[self::ARTHUR_LINE, OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'The sky was the hardest part', 1], [self::OLIVIA_LINE, OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'Mine was the border', 2]] as [$id, $participant, $text, $seq]) {
            $this->connection->executeStatement(
                "INSERT INTO online_message (id, competition_id, round_id, channel, kind, participant_id, text, received_at, scope, scope_seq)
                 VALUES (:id, :competition, :round, 'lounge', 'text', :participant, :text, " . TestClock::SQL_NOW . ', :scope, :seq)',
                ['id' => $id, 'competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO, 'participant' => $participant, 'text' => $text, 'scope' => $scope, 'seq' => $seq],
            );
        }

        self::forgetCachedAccess($this->browser);
    }

    public function testTheLinksPlayerBlocksAWriterWithAnAccountAndTheirLinesAreGone(): void
    {
        // Arthur has an account (another player's): Olivia may block him
        $this->connection->executeStatement(
            'UPDATE competition_participant SET player_id = :player WHERE id = :id',
            ['player' => PlayerFixture::PLAYER_WITH_FAVORITES, 'id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS],
        );
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $chat = $this->chat();
        self::assertContains(['id' => self::ARTHUR_LINE, 'account' => true], $chat, 'Arthur\'s line is not offered for Block - no test.');
        self::assertContains(['id' => self::OLIVIA_LINE, 'account' => true], $chat);

        // Her own line is not blocked
        $this->block(self::OLIVIA_LINE);
        self::assertSame(['done' => false, 'refused' => 'own'], $this->answer());

        $this->block(self::ARTHUR_LINE);
        self::assertResponseIsSuccessful();
        self::assertSame(['done' => true], $this->answer());
        self::assertSame([PlayerFixture::PLAYER_WITH_FAVORITES], $this->connection->fetchFirstColumn(
            'SELECT blocked_id FROM user_block WHERE blocker_id = :blocker AND blocked_id = :blocked',
            ['blocker' => PlayerFixture::PLAYER_REGULAR, 'blocked' => PlayerFixture::PLAYER_WITH_FAVORITES],
        ));
        self::assertNotContains(self::ARTHUR_LINE, array_column($this->chat(), 'id'), 'The blocked writer\'s line is still read.');
    }

    public function testAGuestWriterIsNotBlockedAndNobodyButTheLinksPlayerBlocks(): void
    {
        // Not signed in: no account to put on a blocklist
        $this->block(self::ARTHUR_LINE);
        self::assertResponseStatusCodeSame(401);

        // Somebody else signed in on Olivia's link
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->block(self::ARTHUR_LINE);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('not_yours', $this->answer()['error'] ?? null);

        // Olivia herself: Arthur is a guest - "Hide this person" is his
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        self::assertContains(['id' => self::ARTHUR_LINE, 'account' => false], $this->chat());
        $this->block(self::ARTHUR_LINE);
        self::assertSame(['done' => false, 'refused' => 'guest'], $this->answer());

        // Still solving: no lounge, nothing blocked from it
        $this->connection->executeStatement(
            'UPDATE competition_participant SET player_id = :player WHERE id = :id',
            ['player' => PlayerFixture::PLAYER_WITH_FAVORITES, 'id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS],
        );
        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $this->block(self::ARTHUR_LINE);
        self::assertSame(['done' => false, 'refused' => 'still_solving'], $this->answer());
        self::assertSame([], $this->connection->fetchFirstColumn(
            'SELECT blocked_id FROM user_block WHERE blocker_id = :blocker AND blocked_id = :blocked',
            ['blocker' => PlayerFixture::PLAYER_REGULAR, 'blocked' => PlayerFixture::PLAYER_WITH_FAVORITES],
        ));
    }

    public function testThePageOffersBlockOnlyToTheLinksPlayer(): void
    {
        $this->browser->request('GET', '/en/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('data-compete-lounge-block-token', (string) $this->browser->getResponse()->getContent());
        self::assertStringNotContainsString('lounge-block', (string) $this->browser->getResponse()->getContent());

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', '/en/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED);
        self::assertResponseIsSuccessful();
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('data-compete-lounge-block-token', $content);
        self::assertStringContainsString('lounge-block', $content);

        // Signed in, on a link that is not theirs
        $this->browser->request('GET', '/en/compete/' . OnlineRoundsFixture::TOKEN_ANONYMOUS);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('data-compete-lounge-block-token', (string) $this->browser->getResponse()->getContent());
    }

    /**
     * A block on a line at a table (F3: there it counts both ways) tells the table's pages and the venue at once, so the
     * writer's page takes back what it shows of the blocker (the table chat's `deleted`) and drops their seat - a block
     * on a hall line tells no table
     */
    public function testABlockAtATableTellsTheTableAndTheVenue(): void
    {
        $this->connection->executeStatement(
            'UPDATE competition_participant SET player_id = :player WHERE id = :id',
            ['player' => PlayerFixture::PLAYER_WITH_FAVORITES, 'id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS],
        );
        $scope = LiveVideoScope::hall(self::getContainer()->get(CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO))->value;
        $tableId = \Ramsey\Uuid\Uuid::uuid7()->toString();
        $bus = self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class);
        $bus->dispatch(new \SpeedPuzzling\Web\Message\OpenOnlineTable($tableId, OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $scope, OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'Tea', false));
        $tableLine = \Ramsey\Uuid\Uuid::uuid7()->toString();
        $bus->dispatch(new \SpeedPuzzling\Web\Message\SendLoungeMessage($tableLine, OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $scope, OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, null, 'At the table', $tableId));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $signals = function (): array {
            $hub = $this->browser->getContainer()->get(\SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
            self::assertInstanceOf(\SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub::class, $hub);

            return array_map(static fn (\Symfony\Component\Mercure\Update $update): string => $update->getData(), $hub->getPublishedUpdates());
        };

        $this->block(self::ARTHUR_LINE);
        self::assertSame(['done' => true], $this->answer());
        self::assertSame([], array_values(array_filter($signals(), static fn (string $data): bool => str_contains($data, '"online.table"'))), 'a hall line tells a table');

        $this->connection->executeStatement('DELETE FROM user_block WHERE blocker_id = :blocker', ['blocker' => PlayerFixture::PLAYER_REGULAR]);
        $this->block($tableLine);
        self::assertSame(['done' => true], $this->answer());
        $sent = implode("\n", $signals());
        self::assertStringContainsString('"online.table"', $sent, 'the table\'s pages are not told');
        self::assertStringContainsString(strtolower($tableId), $sent);
        self::assertStringContainsString('"online.venue"', $sent, 'the venue is not told');

        // A hall line while both sit at one table (the Block the page offers): the blocker's own table is told
        $this->connection->executeStatement('DELETE FROM user_block WHERE blocker_id = :blocker', ['blocker' => PlayerFixture::PLAYER_REGULAR]);
        $bus->dispatch(new \SpeedPuzzling\Web\Message\JoinOnlineTable(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $scope, OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_CONNECTED, $tableId));
        $this->block(self::ARTHUR_LINE);
        self::assertSame(['done' => true], $this->answer());
        $sent = implode("\n", $signals());
        self::assertStringContainsString('"online.table"', $sent, 'the table both sit at is not told of a block on a hall line');
        self::assertStringContainsString(strtolower($tableId), $sent);
    }

    private function block(string $lineId): void
    {
        self::forgetCachedAccess($this->browser);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->browser->request('POST', '/en/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/lounge-block', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost',
            'HTTP_REFERER' => 'http://localhost/page',
            'HTTP_X_CSRF_TOKEN' => 'csrf-token',
        ], content: json_encode(['id' => $lineId], JSON_THROW_ON_ERROR));
    }

    /**
     * @return list<array{id: mixed, account: mixed}>
     */
    private function chat(): array
    {
        self::forgetCachedAccess($this->browser);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->browser->request('GET', self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'lounge'));
        self::assertResponseIsSuccessful();
        $messages = self::json($this->browser)['messages'] ?? null;
        self::assertIsArray($messages);

        $lines = [];

        foreach ($messages as $message) {
            self::assertIsArray($message);
            $lines[] = ['id' => $message['id'] ?? null, 'account' => $message['account'] ?? null];
        }

        return $lines;
    }

    /**
     * @return array<string, mixed>
     */
    private function answer(): array
    {
        $decoded = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($decoded);

        // The clock sample every answer of the participant API carries
        unset($decoded['serverNowMs']);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
