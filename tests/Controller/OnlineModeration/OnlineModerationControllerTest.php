<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineModeration;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Services\Stage\StageSignal;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mercure\Update;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The lounge's moderation page (online_moderation, its list part and its actions - venue-parts.md §4 "Moderation"):
 * only the event's organisers (COMPETITION_EDIT + ONLINE_ROUNDS_MANAGE) open it or act on it - an organiser of another
 * event is refused -, and an action goes through its message and lands in the log.
 */
final class OnlineModerationControllerTest extends WebTestCase
{
    use LiveVideoTesting;

    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string PAGE = '/en/online-competitions/' . self::COMPETITION . '/moderation';
    // The Results Cup's organiser - not an organiser of the Online Test Cup
    private const string OTHER_ORGANISER = PlayerFixture::PLAYER_WITH_STRIPE;

    public function testGuestsAreSentToSignIn(): void
    {
        $browser = self::createClient();

        $browser->request('GET', self::PAGE);
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $browser->getResponse()->headers->get('Location'));
    }

    public function testAnOrganiserOfAnotherEventAndAParticipantAreRefused(): void
    {
        $browser = self::createClient();
        $scope = $this->scope();

        foreach ([self::OTHER_ORGANISER, PlayerFixture::PLAYER_REGULAR] as $player) {
            TestingLogin::asPlayer($browser, $player);

            $browser->request('GET', self::PAGE);
            self::assertResponseStatusCodeSame(403, 'page');
            $browser->request('GET', self::PAGE . '/list');
            self::assertResponseStatusCodeSame(403, 'list');
            $browser->request('POST', self::PAGE . '/act', ['_token' => 'csrf-token', 'act' => 'mute_everyone', 'day' => $scope]);
            self::assertResponseStatusCodeSame(403, 'act');
        }

        self::assertEquals(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM online_moderation_action'), 'nothing was done');

        // Made an organiser of this event, the same player opens it
        $this->connection()->insert('competition_maintainer', ['competition_id' => self::COMPETITION, 'player_id' => self::OTHER_ORGANISER]);
        self::ensureKernelShutdown();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OTHER_ORGANISER);
        $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
    }

    public function testAHostSlowsTheChatAndItIsLogged(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $scope = $this->scope();

        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('form[action$="/moderation/act"] input[name="day"][value="' . $scope . '"]')->count(), 'the page acts on the day it shows');

        $browser->request('POST', self::PAGE . '/act', ['_token' => 'csrf-token', 'act' => 'chat_slow', 'day' => $scope]);
        self::assertResponseRedirects();

        self::assertSame('slow', $this->connection()->fetchOne('SELECT chat FROM online_lounge WHERE scope = :scope', ['scope' => $scope]));
        self::assertSame(['chat_slow'], $this->connection()->fetchFirstColumn('SELECT action FROM online_moderation_action'));

        // A day of another event is not this page's
        $browser->request('POST', self::PAGE . '/act', ['_token' => 'csrf-token', 'act' => 'chat_closed', 'day' => 'hall:018d0000-0000-0000-0000-000000000999:2026-10-14']);
        self::assertResponseRedirects();
        self::assertSame('slow', $this->connection()->fetchOne('SELECT chat FROM online_lounge WHERE scope = :scope', ['scope' => $scope]));
    }

    /**
     * Beside the button that closes the lounge stands why nobody is in it yet: no round has started, or the event has none
     * (venue-parts.md §4 "As built: when it opens"). Nothing opens it by hand before the
     * start: a host can keep it closed for the day, and take that back.
     */
    public function testThePageSaysWhenTheLoungeOpens(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $round = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
        $this->connection()->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 11:30:00', stopwatch_status = NULL, stopwatch_started_at = NULL WHERE id = :id", ['id' => $round]);
        $this->connection()->executeStatement("UPDATE competition_round SET starts_at = '2026-10-01 10:00:00' WHERE competition_id = :competition AND id <> :id", ['competition' => self::COMPETITION, 'id' => $round]);
        $notStarted = 'The lounge opens when the first round of the day starts, not at the planned time.';

        $cases = [
            'planned half an hour ago, not started' => [null, null, false, $notStarted . ' Change when it opens', ['close_lounge', 'Keep the lounge closed']],
            'for whoever has finished' => ['finished', null, false, $notStarted . ' Then it lets in whoever has finished. Change when it opens', ['close_lounge', 'Keep the lounge closed']],
            'closed ahead by a host' => ['finished', null, true, 'The lounge stays closed today.', ['reopen_lounge', 'Let it open']],
            'closed ahead, started since' => ['finished', '11:58', true, 'The lounge stays closed today.', ['reopen_lounge', 'Let it open']],
            'started' => ['finished', '11:50', false, null, ['close_lounge', 'Close the lounge']],
            'closed by a host while it was open' => ['finished', '11:50', true, null, ['reopen_lounge', 'Reopen the lounge']],
            'no lounge' => ['nobody', '11:50', false, 'This event has no lounge. Change when it opens', null],
        ];

        foreach ($cases as $case => [$opens, $startedAt, $closed, $words, $button]) {
            $connection = $this->connection();
            $connection->executeStatement('UPDATE competition SET online_lounge_opens = :opens WHERE id = :id', ['opens' => $opens, 'id' => self::COMPETITION]);
            $connection->executeStatement('UPDATE competition_round SET stopwatch_status = :clock, stopwatch_started_at = :at, stopwatch_first_started_at = :at WHERE id = :id', ['clock' => $startedAt === null ? null : 'running', 'at' => $startedAt === null ? null : '2026-10-14 ' . $startedAt . ':00', 'id' => $round]);
            $connection->executeStatement('DELETE FROM online_lounge WHERE competition_id = :id', ['id' => self::COMPETITION]);

            if ($closed) {
                $connection->executeStatement("INSERT INTO online_lounge (id, competition_id, scope, chat, hands_forced, closed_at) VALUES (gen_uuid_v7(), :id, :scope, 'open', false, '2026-10-14 11:55:00')", ['id' => self::COMPETITION, 'scope' => $this->scope()]);
            }

            $switches = $browser->request('GET', self::PAGE . '/list')->filter('[data-moderation-switches]');
            self::assertResponseIsSuccessful();
            $line = $switches->filter('[data-moderation-lounge-closed]');
            self::assertSame($words, $line->count() === 0 ? null : $line->text(), $case);
            $buttons = [];

            foreach (['close_lounge', 'reopen_lounge'] as $act) {
                $input = $switches->filter('input[name="act"][value="' . $act . '"]');

                if ($input->count() === 1) {
                    $buttons[] = [$act, $input->closest('form')?->filter('button')->text()];
                }
            }

            self::assertSame($button === null ? [] : [$button], $buttons, $case);
        }
    }

    /**
     * "Listen to the lounge" (venue-parts.md §4 "Hosts hear the lounge"): off at the load, only where the hall has video
     */
    public function testListeningToTheLoungeIsOfferedWhereTheDayHasLiveVideo(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-online-lounge-sound]', 'a simple timer: nobody can speak');

        self::turnRoundVideoOn($this->connection());
        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        $this->connection()->insert('live_video_voice', [
            'id' => Uuid::uuid7()->toString(),
            'competition_id' => self::COMPETITION,
            'scope' => LiveVideoScope::hall($round)->value,
            'custom_participant_id' => 'p:a1',
            'allowed_at' => TestClock::now()->format('Y-m-d H:i:s'),
            'participant_id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED,
        ]);
        $crawler = $browser->request('GET', self::PAGE);
        $switch = $crawler->filter('[data-controller="online-lounge-sound"] input[type="checkbox"][role="switch"]');
        self::assertCount(1, $switch);
        self::assertNull($switch->attr('checked'));
        self::assertSame('Listen to the lounge', trim($crawler->filter('label[for="' . $switch->attr('id') . '"]')->text()));
        // The mark "Speaking" has its place beside the name all the time
        self::assertSelectorExists('[data-moderation-voice="' . OnlineRoundsFixture::PARTICIPANT_CONNECTED . '"] [data-moderation-speaking]');
    }

    public function testABanTellsTheStageAtOnce(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();

        $browser->request('POST', self::PAGE . '/act', ['_token' => 'csrf-token', 'act' => 'ban', 'day' => $this->scope(), 'participant_id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        self::assertResponseRedirects();
        self::assertSame(1, $this->connection()->fetchOne('SELECT COUNT(*) FROM live_video_ban WHERE participant_id = :p', ['p' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]));

        // The stage's pages read again now (StageAccess refuses the banned link), not at their next poll
        $hub = $browser->getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(NullMercureHub::class, $hub);
        self::assertNotSame([], array_filter($hub->getPublishedUpdates(), static fn (Update $update): bool => str_contains($update->getData(), '"' . StageSignal::TYPE . '"')));
    }

    /**
     * Taken out for now: nothing but the host tries again (a ban is tried again from the queue), so the host is told
     */
    public function testAHostIsToldWhenTheVideoServerDidNotTakeSomebodyOut(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        self::resetLiveVideoDoubles();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', self::PAGE);
        $participantId = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::giveVideoNumber($this->connection(), $round, $participantId, 'p:a1');
        $act = function (string $act) use ($browser, $participantId): array {
            $browser->request('POST', self::PAGE . '/act', ['_token' => 'csrf-token', 'act' => $act, 'day' => $this->scope(), 'participant_id' => $participantId], server: ['HTTP_ACCEPT' => 'application/json']);
            $said = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($said);

            return [$browser->getResponse()->getStatusCode(), $said['level'] ?? null, $said['message'] ?? null];
        };

        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::answer([], 500));
        self::assertSame([422, 'warning', 'Out of the lounge, but the video server did not answer and they may still be connected. Press the button again.'], $act('take_out'));
        self::assertSame(['take_out'], $this->connection()->fetchFirstColumn('SELECT action FROM online_moderation_action'), 'out of the lounge all the same');

        // The queue tries a ban again
        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::answer([], 500));
        self::assertSame([200, 'success', 'Done.'], $act('ban'));

        self::assertSame([200, 'success', 'Done.'], $act('take_out'));
        self::assertSame(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM live_video_member'));
        self::assertSame([200, 'success', 'Done.'], $act('take_out'), 'nobody there any more');
    }

    /**
     * Every form the page's script sends (data-online-messages-answer / -send) posts its own fields to its own address
     * and is answered as JSON: a field named like a property of the form (`action`, `method`…) would stand in for that
     * property in the browser, and the script would post to "[object HTMLInputElement]" - every button a 404.
     */
    public function testEveryFormOfThePagePostsToItsAddress(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        $forms = $crawler->filter('form[data-online-messages-answer], form[data-online-messages-send]');
        self::assertGreaterThan(5, $forms->count(), 'The page has no forms for its script - no test.');
        $sent = [];

        foreach ($forms as $form) {
            self::assertInstanceOf(\DOMElement::class, $form);
            $fields = [];

            foreach ($form->getElementsByTagName('input') as $input) {
                $fields[$input->getAttribute('name')] = $input->getAttribute('value');
            }

            foreach ($form->getElementsByTagName('textarea') as $textarea) {
                $fields[$textarea->getAttribute('name')] = 'Hello';
            }

            foreach (array_keys($fields) as $name) {
                self::assertNotContains($name, ['action', 'method', 'target', 'enctype', 'elements', 'submit', 'reset', 'id', 'name', 'length'], 'a field hides the form\'s own property from the script');
            }

            $address = $form->getAttribute('action');
            // The moderation's own forms and the round's messages box (its "send to everybody")
            self::assertMatchesRegularExpression('~^/en/online-(competitions/[^/]+/moderation/act|rounds/[^/]+/messages/send)$~', $address);
            $browser->request('POST', $address, $fields, server: ['HTTP_ACCEPT' => 'application/json']);
            self::assertContains($browser->getResponse()->getStatusCode(), [200, 422], 'form ' . ($fields['act'] ?? $address));
            $answer = json_decode((string) $browser->getResponse()->getContent(), true);
            self::assertIsArray($answer);
            self::assertContains($answer['level'] ?? null, ['success', 'warning', 'danger']);
            $sent[$fields['act'] ?? $address] = $answer['level'];
        }

        self::assertSame('success', $sent['chat_slow'] ?? null, 'the switch is understood by the server');
    }

    /**
     * A simple-timer round has no video: nobody could hear a voice opened there - the host's "Let speak" is refused like
     * the person's own Microphone (venue-parts.md §4 "Chat only"), and takes no place among the twelve
     */
    public function testAHostCannotLetSomebodySpeakWhoseRoundHasNoVideo(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $database = $this->connection();
        $database->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 11:30:00', stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 11:30:00', stopwatch_stopped_at = '2026-10-14 11:40:00' WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        // The page first, as the host's script posts from it (its stateless CSRF)
        $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        $notInRoom = self::getContainer()->get(TranslatorInterface::class)->trans('online_moderation.flash.not_in_room');
        $letSpeak = function () use ($browser): array {
            $browser->request('POST', self::PAGE . '/act', ['_token' => 'csrf-token', 'act' => 'let_speak', 'day' => $this->scope(), 'participant_id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED], server: ['HTTP_ACCEPT' => 'application/json']);
            $answer = json_decode((string) $browser->getResponse()->getContent(), true);
            self::assertIsArray($answer);

            return [$browser->getResponse()->getStatusCode(), $answer['level'] ?? null, $answer['message'] ?? null];
        };

        self::assertSame([422, 'warning', $notInRoom], $letSpeak(), 'no video in the round');
        self::assertSame([], $database->fetchFirstColumn('SELECT id FROM live_video_voice'));

        $database->executeStatement("UPDATE online_round SET camera_mode = 'required', video_enabled = true WHERE round_id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        self::assertSame([422, 'warning', $notInRoom], $letSpeak(), 'never in the hall that day: nobody could hear them');
        self::giveVideoNumber($database, self::getContainer()->get(CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO), OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'p:0a1b2c3d4e5f6a7b');
        self::assertSame([200, 'success'], array_slice($letSpeak(), 0, 2), 'the round films with video');
        self::assertCount(1, $database->fetchFirstColumn('SELECT id FROM live_video_voice'));

        // Whoever still solves: the host hears why nothing happened (their microphone would open by itself at their Done)
        $database->executeStatement("UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00' WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        self::assertSame([422, 'warning', 'They are still solving. Let them speak after their Done.'], $letSpeak());
    }

    /**
     * A day without video (simple timer): nobody's camera can be in the lounge - no Cameras section on the page
     */
    public function testTheCamerasSectionOnlyOnADayWithVideo(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('form[action$="/moderation/act"]')->count(), 'the lists are on the page - no test otherwise');
        self::assertCount(0, $crawler->filter('[data-moderation-cameras]'), 'a simple-timer day');

        $this->connection()->executeStatement("UPDATE online_round SET camera_mode = 'required', video_enabled = true WHERE round_id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        $crawler = $browser->request('GET', self::PAGE);
        self::assertCount(1, $crawler->filter('[data-moderation-cameras]'), 'with video');
    }

    /**
     * A simple-timer day (venue-parts.md §3 "As built: A4"): its people may turn on a talking camera in the lounge and be
     * brought to the stage - the hosts get the Cameras section and the microphones' controls as on a camera day
     */
    public function testASimpleTimerDayHasTheHallsControls(): void
    {
        $browser = self::createClient();
        $this->connection()->executeStatement("UPDATE online_round SET camera_mode = 'none', video_enabled = false WHERE round_id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-moderation-cameras]'));
    }

    /**
     * A table's row says "closing" only while its 30 s countdown stands (Call tables back), never for the close time every
     * table has anyway (the lounge's end) - walk of 2026-12-20
     */
    public function testATableIsClosingOnlyOnceItsCountdownStands(): void
    {
        $browser = self::createClient();
        $connection = $this->connection();
        $connection->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 11:30:00', stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 11:30:00', stopwatch_stopped_at = '2026-10-14 11:40:00' WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $connection->executeStatement("UPDATE competition_round SET starts_at = '2026-10-01 10:00:00' WHERE competition_id = :competition AND id <> :id", ['competition' => self::COMPETITION, 'id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $scope = $this->scope();
        $bus = self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class);
        $tableId = Uuid::uuid7()->toString();
        $bus->dispatch(new \SpeedPuzzling\Web\Message\OpenOnlineTable($tableId, self::COMPETITION, $scope, OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'Corner', false));
        $venue = self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeVenue::class);
        $venue->forget($scope);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $closing = self::getContainer()->get(TranslatorInterface::class)->trans('online_moderation.tables.closing', [], null, 'en');

        $crawler = $browser->request('GET', self::PAGE . '/list');
        self::assertResponseIsSuccessful();
        $row = $crawler->filter('[data-moderation-table="' . $tableId . '"]');
        self::assertCount(1, $row, 'the table is listed - no test otherwise');
        self::assertStringNotContainsString($closing, $row->text(), 'nobody called the tables back');

        $bus->dispatch(new \SpeedPuzzling\Web\Message\CallTablesBack(self::COMPETITION, $scope, PlayerFixture::PLAYER_ADMIN));
        $venue->forget($scope);
        $crawler = $browser->request('GET', self::PAGE . '/list');
        self::assertStringContainsString($closing, $crawler->filter('[data-moderation-table="' . $tableId . '"]')->text());
    }

    private function scope(): string
    {
        return LiveVideoScope::hall(self::getContainer()->get(CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO))->value;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
