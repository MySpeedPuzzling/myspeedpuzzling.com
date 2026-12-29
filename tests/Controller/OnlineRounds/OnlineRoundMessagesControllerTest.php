<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineRounds;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Services\OfficialResultsSubscription;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A round's messages in the control room (docs/features/online-competitions/venue-parts.md §2): only the event's
 * organisers, typed text and names escaped, a host's message to everybody (once per form, both signals), "Handled",
 * and "Use this time" - the review with the claimed moment when the entry has a Finished tap, else the results desk's
 * editor with the time typed in; nothing saved by either.
 */
final class OnlineRoundMessagesControllerTest extends WebTestCase
{
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string CONTROL = '/en/online-rounds/' . self::ROUND . '/control';
    private const string MESSAGES = '/en/online-rounds/' . self::ROUND . '/messages';
    // Admins have every organiser's rights
    private const string ORGANISER = PlayerFixture::PLAYER_ADMIN;

    public function testOnlyTheEventsOrganisersSeeOrAnswerThem(): void
    {
        $browser = self::createClient();
        $id = $this->toHosts($browser, 'problem', null, null);

        $browser->request('GET', self::MESSAGES);
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $browser->getResponse()->headers->get('Location'));

        // Olivia - a participant, no organiser
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', self::MESSAGES);
        self::assertResponseStatusCodeSame(403);

        foreach (['/send', '/' . $id . '/handled', '/' . $id . '/use-time'] as $action) {
            $browser->request('POST', self::MESSAGES . $action, ['_token' => 'csrf-token', 'text' => 'Hi']);
            self::assertResponseStatusCodeSame(403, $action);
        }

        $connection = $this->connection($browser);
        self::assertEquals(1, $connection->fetchOne('SELECT COUNT(*) FROM online_message'));
        self::assertNull($connection->fetchOne('SELECT handled_at FROM online_message'));
    }

    /**
     * An organiser of another event - no admin - is refused on every host page of the messages; made an organiser of
     * this event, the same player gets them all
     */
    public function testAnOrganiserOfAnotherEventIsRefusedAndOfThisOneLetIn(): void
    {
        $browser = self::createClient();
        // The Results Cup's organiser - not an organiser of the Online Test Cup
        $organiser = PlayerFixture::PLAYER_WITH_STRIPE;
        $id = $this->toHosts($browser, 'done', null, RoundClock::milliseconds(TestClock::now()));
        TestingLogin::asPlayer($browser, $organiser);

        $browser->request('GET', self::CONTROL);
        self::assertResponseStatusCodeSame(403, 'control room');
        $browser->request('GET', self::MESSAGES);
        self::assertResponseStatusCodeSame(403, 'messages list');

        foreach (['/send', '/' . $id . '/handled', '/' . $id . '/use-time'] as $action) {
            $browser->request('POST', self::MESSAGES . $action, ['_token' => 'csrf-token', 'text' => 'Hi'], server: ['HTTP_ACCEPT' => 'application/json']);
            self::assertResponseStatusCodeSame(403, $action);
        }

        $connection = $this->connection($browser);
        self::assertEquals(1, $connection->fetchOne('SELECT COUNT(*) FROM online_message'), 'nothing sent');
        self::assertNull($connection->fetchOne('SELECT read_at FROM online_message'));

        $connection->insert('competition_maintainer', ['competition_id' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'player_id' => $organiser]);
        self::ensureKernelShutdown();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $organiser);

        $crawler = $browser->request('GET', self::CONTROL);
        self::assertResponseIsSuccessful('control room');
        $token = (string) $crawler->filter('#online-messages input[name="_token"]')->attr('value');
        $browser->request('GET', self::MESSAGES);
        self::assertResponseIsSuccessful('messages list');
        $browser->request('POST', self::MESSAGES . '/send', ['_token' => $token, 'text' => 'Hi'], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful('send');
        $browser->request('POST', self::MESSAGES . '/' . $id . '/handled', ['_token' => $token], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful('handled');
        $browser->request('POST', self::MESSAGES . '/' . $id . '/use-time', ['_token' => $token]);
        self::assertResponseRedirects(null, 303, 'use-time leads to the desk');
    }

    /**
     * Typed text and names reach the page as text (HtmlEscapingCanaryTest has the same case among the canaries)
     */
    public function testTheControlRoomListsThemNewestFirstWithEveryTextEscaped(): void
    {
        $browser = self::createClient();
        $this->connection($browser)->executeStatement(
            'UPDATE competition_participant SET name = :name WHERE id = :id',
            ['name' => '<script>alert(1)</script> Arthur', 'id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS],
        );
        $this->toHosts($browser, 'text', '<img src=x onerror=alert(2)>', null, OnlineRoundsFixture::PARTICIPANT_ANONYMOUS);
        TestingLogin::asPlayer($browser, self::ORGANISER);

        $crawler = $browser->request('GET', self::CONTROL);
        self::assertResponseIsSuccessful();
        $html = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringNotContainsString('<img src=x onerror=alert(2)>', $html);
        $box = $crawler->filter('#online-messages');
        self::assertCount(1, $box);
        self::assertSame('/online-round/messages/' . self::ROUND, $box->attr('data-online-messages-host-topic-value'));
        self::assertStringContainsString('<script>alert(1)</script> Arthur', $box->filter('.online-messages-name')->text());
        self::assertSame('<img src=x onerror=alert(2)>', $box->filter('.online-messages-text')->text());
        self::assertStringContainsString('1 open', $box->text());

        // The list alone - what the box's script fetches
        $browser->request('GET', self::MESSAGES);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertStringContainsString('&lt;img src=x onerror=alert(2)&gt;', (string) $browser->getResponse()->getContent());
    }

    public function testTheHelpNamesNoNumberWhileNobodyHasEntered(): void
    {
        $browser = self::createClient();
        // The board's answer is shared and outlives the test's rolled back rows: nobody else may find this one
        $board = self::getContainer()->get(OnlineBoard::class);
        $this->connection($browser)->delete('competition_participant_round', ['round_id' => self::ROUND]);
        $board->forget(self::ROUND);
        TestingLogin::asPlayer($browser, self::ORGANISER);

        try {
            self::assertStringStartsWith('Pops up on every phone', $browser->request('GET', self::CONTROL)->filter('#online-messages-help')->text());
        } finally {
            self::getContainer()->get(OnlineBoard::class)->forget(self::ROUND);
        }
    }

    public function testAHostSendsAMessageToEverybodyOnce(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::ORGANISER);
        $hub = $browser->getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(NullMercureHub::class, $hub);

        $crawler = $browser->request('GET', self::CONTROL);
        self::assertStringStartsWith('Goes to all 2, with a sound.', $crawler->filter('#online-messages-help')->text());
        $form = $crawler->filter('form[data-online-messages-send]')->form();
        $form['text'] = 'Restart in 2 minutes';
        $form['message_id'] = $messageId = Uuid::uuid7()->toString();
        $hub->reset();

        // As the box's script sends it
        $browser->request('POST', $form->getUri(), $form->getValues(), server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        self::assertSame(['level' => 'success', 'message' => 'Sent to everybody in the round.'], json_decode((string) $browser->getResponse()->getContent(), true));
        $topics = array_map(static fn ($update): array => $update->getTopics(), $hub->getPublishedUpdates());
        self::assertContains([OfficialResultsSubscription::stopwatchTopic(self::ROUND)], $topics);
        self::assertContains(['/online-round/messages/' . self::ROUND], $topics);

        // A double submit (a plain form now): one message, back to the control room
        $browser->request('POST', $form->getUri(), $form->getValues());
        self::assertResponseRedirects(self::CONTROL . '#online-messages', 303);
        self::assertSame(
            [['id' => $messageId, 'text' => 'Restart in 2 minutes', 'author_id' => self::ORGANISER, 'participant_id' => null]],
            $this->connection($browser)->fetchAllAssociative("SELECT id, text, author_id, participant_id FROM online_message WHERE channel = 'to_all'"),
        );

        // Too long: refused, nothing sent
        $values = $form->getValues();
        $values['text'] = str_repeat('a', 301);
        $values['message_id'] = Uuid::uuid7()->toString();
        $browser->request('POST', $form->getUri(), $values, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(422);
        self::assertEquals(1, $this->connection($browser)->fetchOne("SELECT COUNT(*) FROM online_message WHERE channel = 'to_all'"));
    }

    /**
     * "Use this time": the message is read, the host goes where the time is saved with it filled in - nothing is saved.
     * "Handled" marks it done for every host.
     */
    public function testUseThisTimeLeadsToTheReviewOrTheDeskAndSavesNothing(): void
    {
        $browser = self::createClient();
        $startedAtMs = $this->startRound($browser);
        $claimedMs = $startedAtMs + 512_400;
        $id = $this->toHosts($browser, 'done', null, $claimedMs);
        TestingLogin::asPlayer($browser, self::ORGANISER);
        $connection = $this->connection($browser);
        $entryBefore = $connection->fetchAllAssociative('SELECT * FROM competition_participant_round WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);

        $crawler = $browser->request('GET', self::CONTROL);
        $use = $crawler->filter('form[action$="/' . $id . '/use-time"]');
        self::assertSame('_blank', $use->attr('target'), 'a tab of its own - the control room and its video stay');

        // No Finished tap: the results desk with the entry's editor and the time typed in
        $browser->submit($use->form());
        self::assertResponseRedirects('/en/manage-round-results/' . self::ROUND . '?entry=participant_round:' . OnlineRoundsFixture::ENTRY_CONNECTED . '&time=0:08:32', 303);
        self::assertNotNull($connection->fetchOne('SELECT read_at FROM online_message WHERE id = :id', ['id' => $id]));

        // A Finished tap: the review of the participant with the claimed moment on it
        $connection->executeStatement(
            "INSERT INTO online_entry_event (id, online_entry_id, device_id, type, client_ms, perf_ms, offset_ms, rtt_ms, payload, received_at_ms)
             VALUES (:id, :entry, 'fixture', 'finish.button', :ms, 1, 0, 1, '{}', :ms)",
            ['id' => Uuid::uuid7()->toString(), 'entry' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED, 'ms' => $claimedMs + 3_000],
        );
        $browser->submit($use->form());
        self::assertResponseRedirects('/en/online-rounds/' . self::ROUND . '/review?participant=' . OnlineRoundsFixture::PARTICIPANT_CONNECTED . '&moment=' . $claimedMs, 303);

        self::assertSame($entryBefore, $connection->fetchAllAssociative('SELECT * FROM competition_participant_round WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]), 'nothing saved');

        $token = (string) $crawler->filter('#online-messages input[name="_token"]')->attr('value');
        $browser->request('POST', self::MESSAGES . '/' . $id . '/handled', ['_token' => $token], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        self::assertNotNull($connection->fetchOne('SELECT handled_at FROM online_message WHERE id = :id', ['id' => $id]));

        // A message of another round's id: 404
        $browser->request('POST', self::MESSAGES . '/' . Uuid::uuid7()->toString() . '/handled', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);
    }

    private function toHosts(KernelBrowser $browser, string $kind, null|string $text, null|int $claimedMs, string $participant = OnlineRoundsFixture::PARTICIPANT_CONNECTED): string
    {
        $id = Uuid::uuid7()->toString();
        $this->connection($browser)->executeStatement(
            'INSERT INTO online_message (id, competition_id, round_id, channel, kind, participant_id, entry_id, text, claimed_ms, received_at)
             VALUES (:id, :competition, :round, \'to_hosts\', :kind, :participant, (SELECT id FROM competition_participant_round WHERE participant_id = :participant AND round_id = :round LIMIT 1), :text, :claimed, ' . TestClock::SQL_NOW . ')',
            ['id' => $id, 'competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'round' => self::ROUND, 'kind' => $kind, 'participant' => $participant, 'text' => $text, 'claimed' => $claimedMs],
        );

        return $id;
    }

    private function startRound(KernelBrowser $browser): int
    {
        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $round = $entityManager->find(CompetitionRound::class, self::ROUND);
        self::assertNotNull($round);
        $round->resetStopwatch();
        $round->startStopwatch(TestClock::now()->modify('-10 minutes'), onlineTiming: true);
        $entityManager->flush();
        self::assertNotNull($round->stopwatchStartedAt);

        return RoundClock::milliseconds($round->stopwatchStartedAt);
    }

    private function connection(KernelBrowser $browser): Connection
    {
        return $browser->getContainer()->get(Connection::class);
    }
}
