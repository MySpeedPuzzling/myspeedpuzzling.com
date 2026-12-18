<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Compete;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Messages over the participant API (docs/features/online-competitions/venue-parts.md §2): `POST
 * /api/compete/{token}/messages` sends one to the hosts (from any device of the link, a refusal answered 200 so the
 * page keeps no connection trouble, the hosts' list signalled), `GET …/messages?after=` reads the hosts' messages and
 * the link's own - personal, never cached, no cookie.
 */
final class ApiMessagesControllerTest extends WebTestCase
{
    use CompeteApiRequests;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        self::forgetCachedAccess($this->browser);
    }

    public function testAPuzzlerWritesToTheHostsAndReadsTheirAnswer(): void
    {
        $hub = $this->browser->getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(NullMercureHub::class, $hub);
        $hub->reset();
        $id = Uuid::uuid7()->toString();
        $claimedMs = RoundClock::milliseconds(TestClock::now()) - 2_000;
        $body = ['id' => $id, 'roundId' => OnlineRoundsFixture::ROUND_ONLINE_SOLO, 'kind' => 'done', 'text' => null, 'claimedMs' => $claimedMs];

        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'messages'), $body);
        self::assertResponseIsSuccessful();
        self::assertSame(['id' => $id, 'sent' => true], array_intersect_key(self::json($this->browser), ['id' => 1, 'sent' => 1]));
        self::assertPrivateNoStore($this->browser);
        self::assertNoCookie($this->browser);
        self::assertSame([['/online-round/messages/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO]], array_map(static fn ($update): array => $update->getTopics(), $hub->getPublishedUpdates()), 'the hosts\' list only - no phone reads again');

        // The same message again (a lost answer): sent, one row, no second signal
        $hub->reset();
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'messages'), $body);
        self::assertTrue(self::json($this->browser)['sent'] ?? null);
        self::assertSame([], $hub->getPublishedUpdates());
        self::assertEquals(1, $this->connection()->fetchOne('SELECT COUNT(*) FROM online_message'));

        // A refusal is an answer, not a failure: 200 with its reason
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'messages'), ['id' => Uuid::uuid7()->toString(), 'kind' => 'text', 'text' => str_repeat('x', 301), 'claimedMs' => null]);
        self::assertResponseIsSuccessful();
        self::assertSame('too_long', self::json($this->browser)['refused'] ?? null);
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'messages'), ['id' => 5, 'kind' => 'done']);
        self::assertRefused($this->browser, 422, 'invalid_fields');

        // A host answers everybody; Olivia reads it and her own message - Arthur reads the host's message, not hers
        $this->connection()->executeStatement(
            "INSERT INTO online_message (id, competition_id, round_id, channel, kind, author_id, text, received_at, seq)
             VALUES (:id, :competition, :round, 'to_all', 'text', :author, 'Restart in 2 minutes', " . TestClock::SQL_NOW . ', 1)',
            ['id' => $hostMessage = Uuid::uuid7()->toString(), 'competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO, 'author' => PlayerFixture::PLAYER_ADMIN],
        );

        $this->browser->request('GET', self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'messages'));
        self::assertResponseIsSuccessful();
        self::assertPrivateNoStore($this->browser);
        self::assertNoCookie($this->browser);
        $read = self::json($this->browser);
        self::assertSame(OnlineRoundsFixture::ROUND_ONLINE_SOLO, $read['roundId']);
        self::assertSame([['id' => $hostMessage, 'text' => 'Restart in 2 minutes', 'atMs' => RoundClock::milliseconds(TestClock::now()), 'reply' => false]], $read['messages']);
        self::assertIsArray($read['mine']);
        self::assertSame([$id], array_column($read['mine'], 'id'));
        self::assertIsInt($read['serverNowMs'] ?? null);

        $this->browser->request('GET', self::api(OnlineRoundsFixture::TOKEN_ANONYMOUS, 'messages') . '?after=' . $hostMessage);
        $other = self::json($this->browser);
        self::assertSame([], $other['messages'], 'nothing after the last one');
        self::assertSame([], $other['mine']);
        self::assertStringNotContainsString($id, (string) $this->browser->getResponse()->getContent());
    }

    private function connection(): Connection
    {
        return $this->browser->getContainer()->get(Connection::class);
    }
}
