<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use WeakMap;
use Symfony\Component\Messenger\MessageBusInterface;
use Doctrine\DBAL\Connection;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Events\NotificationCreated;
use SpeedPuzzling\Web\Message\DeliverPush;
use SpeedPuzzling\Web\Message\DeliverRoundCards;
use SpeedPuzzling\Web\Message\EditLockScreenSettings;
use SpeedPuzzling\Web\Message\LookAtRoundCard;
use SpeedPuzzling\Web\Message\RegisterLiveCardToken;
use SpeedPuzzling\Web\Message\RegisterPushDevice;
use SpeedPuzzling\Web\Message\RemindOfRoundWithoutCard;
use SpeedPuzzling\Web\Message\SendEventReminders;
use SpeedPuzzling\Web\Query\GetRoundCard;
use SpeedPuzzling\Web\Services\LiveCard\RoundCards;
use SpeedPuzzling\Web\Services\Push\PushComposer;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\PushHttpMock;
use SpeedPuzzling\Web\Value\PushEnvironment;
use SpeedPuzzling\Web\Value\PushPlatform;
use SpeedPuzzling\Web\Value\RoundCardId;
use SpeedPuzzling\Web\Value\RoundCardNews;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The card of a competition round on the lock screen, from the reminder to the result (docs/features/mobile-apps/lock-screen.md
 * "A round"): what each phone gets and when, through the real queue and with the requests as they leave for Apple and Google.
 */
final class RoundCardsTest extends RoundRegistrationTestCase
{
    use OverridesFeatureFlagEnv;

    private const string EVENT_NAME = 'Czech National Championship 2024';
    // The first round, in UTC; 10:00 where the event is
    private const string START = '2026-10-15 08:00:00';

    protected function setUp(): void
    {
        $this->overrideFeatureFlagEnv('LIVE_CARD_PUSHES', true);
        $this->sentAt = new WeakMap();
        parent::setUp();

        $this->byRound([]);
        $this->choose(self::REGULAR, [self::FIRST]);
        $this->choose(self::ADMIN, [self::FIRST]);
        $this->event("date_from = '2026-10-15', date_to = '2026-10-15', competitor_pages = true, competitor_pages_live_results = true");
        $this->round("timezone = 'Europe/Prague', starts_at = '" . self::START . "', day_known = true, start_time_known = true, minutes_limit = 90, category = 'solo', table_numbers_off = false");
        $this->table(self::REGULAR, 14);
        $this->queue()->reset();
        PushHttpMock::reset();
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    // --- With the reminder ---

    public function testTheReminderAndTheCardAreOneAlertOnAnIPhoneAndTwoThingsOnAndroid(): void
    {
        $this->iPhone(self::REGULAR, 'iphone-0001');
        $this->android(self::REGULAR, 'android-0001');
        $this->android(self::REGULAR, 'android-old1', '1.5.0');

        $this->remindAndWork();

        $said = $this->requests();
        self::assertSame(['android-0001 push', 'android-0001 start', 'android-old1 push', 'iphone-0001 start'], array_keys($said));

        $aps = $said['iphone-0001 start'];
        self::assertSame('LiveCardAttributes', $aps['attributes-type']);
        self::assertSame(['id' => 'round-' . self::FIRST, 'kind' => 'round'], $aps['attributes']);
        self::assertSame(['title' => 'Your round starts soon', 'body' => self::EVENT_NAME . ': Final Round starts at 10:00. Your table: 14', 'sound' => 'default'], $aps['alert']);
        $starts = self::ms(self::START);
        $card = [
            'v' => 1,
            'id' => 'round-' . self::FIRST,
            'kind' => 'round',
            'rev' => 1,
            'title' => self::EVENT_NAME,
            'left' => ['label' => 'Your table', 'text' => '14'],
            'right' => ['label' => 'Final Round starts in', 'clock' => ['mode' => 'down', 'atMs' => $starts]],
            'progress' => null,
            'note' => 'Solo, 90 minutes',
            'button' => 'Find my table',
            'action' => 'open',
            'path' => '/en/competitor/' . self::EVENT . '/participant/' . $this->rowOf(self::REGULAR),
            'line' => ['title' => 'Final Round: table 14', 'text' => 'Solo, 90 minutes'],
            'goneAtMs' => $starts + 30 * 60_000,
        ];
        self::assertSame(array_diff_key($card, ['path' => 1]), array_diff_key((array) $aps['content-state'], ['path' => 1]));
        self::assertStringContainsString($this->rowOf(self::REGULAR), self::text(((array) $aps['content-state'])['path']));
        self::assertSame((array) $aps['content-state'], (array) $said['android-0001 start']['card'], 'one card for both platforms');
    }

    public function testWithoutTheReminderSwitchTheCardComesWithoutASound(): void
    {
        $this->iPhone(self::REGULAR, 'iphone-0001');
        $this->database->executeStatement("INSERT INTO push_settings (player_id, categories) VALUES (?, '{\"round_soon\": false}')", [self::REGULAR]);

        $this->remindAndWork();

        self::assertArrayNotHasKey('sound', (array) $this->requests()['iphone-0001 start']['alert']);
        self::assertCount(1, $this->requests());
    }

    public function testACardAppleDoesNotTakeFallsBackToTheOrdinaryPush(): void
    {
        $this->iPhone(self::REGULAR, 'iphone-0001');
        PushHttpMock::queue(410, '{"reason":"Unregistered"}');

        $this->remindAndWork();

        self::assertSame(['iphone-0001 push', 'iphone-0001 start'], array_keys($this->requests()));
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM live_card_token"));
    }

    public function testABusyProviderIsAskedAgainOnlyForThePhoneThatFailed(): void
    {
        $this->iPhone(self::REGULAR, 'iphone-0001');
        $this->iPhone(self::ADMIN, 'iphone-0002');
        PushHttpMock::queue(503, '{"reason":"ServiceUnavailable"}');

        $this->remindAndWork();
        $asked = array_column(PushHttpMock::requests(), 'url');
        self::assertCount(2, $asked);

        PushHttpMock::reset();
        $this->clockAt('2026-10-15 07:45:31');
        $this->work();
        self::assertSame([$asked[0]], array_column(PushHttpMock::requests(), 'url'));
    }

    public function testOnlyWhoWantsTheCardGetsIt(): void
    {
        $this->iPhone(self::REGULAR, 'iphone-0001');
        $this->android(self::REGULAR, 'android-0001');
        $this->messageBus->dispatch(new EditLockScreenSettings(self::REGULAR, ['competitions' => false]));

        $this->remindAndWork();

        self::assertSame(['android-0001 push', 'iphone-0001 push'], array_keys($this->requests()), 'the reminder as ever, no card');
    }

    public function testSwitchedOffByTheOperatorsEverythingIsAsItWas(): void
    {
        // Before the round is made: a new kernel has new services
        $this->restoreFeatureFlagEnv();
        $this->overrideFeatureFlagEnv('LIVE_CARD_PUSHES', false);
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->iPhone(self::REGULAR, 'iphone-0001');

        $this->remindAndWork();
        self::assertSame(['iphone-0001 push'], array_keys($this->requests()));

        $this->clockAt(self::START);
        $this->press(fn (CompetitionRound $round) => $round->startStopwatch($this->now()));
        self::assertSame([], $this->queued(LookAtRoundCard::class));
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM round_card'));
    }

    // --- The round itself ---

    public function testAtTheStartEveryPhoneGetsTheCardAlsoOneThatMissedTheFirst(): void
    {
        $this->iPhone(self::REGULAR, 'iphone-0001');
        $this->android(self::REGULAR, 'android-0001');
        $this->iPhone(self::ADMIN, 'iphone-0002');
        $this->remindAndWork();
        // Its card told us its token, the other one's never came
        $this->iPhoneCard(self::REGULAR, 'iphone-0001');
        PushHttpMock::reset();

        $this->clockAt(self::START);
        $this->press(fn (CompetitionRound $round) => $round->startStopwatch($this->now()));
        $this->work();

        $said = $this->requests();
        self::assertSame(['android-0001 start', 'iphone-0001 update', 'iphone-0002 start'], array_keys($said));
        self::assertSame(['title' => 'Final Round', 'body' => 'Final Round is running'], $said['iphone-0002 start']['alert'], 'no sound: they heard of it already');
        self::assertArrayNotHasKey('alert', $said['iphone-0001 update']);

        $starts = self::ms(self::START);
        $card = (array) $said['iphone-0001 update']['content-state'];
        self::assertSame('Final Round, table 14', $card['title']);
        self::assertSame(['label' => 'Time left', 'clock' => ['mode' => 'down', 'atMs' => $starts + 90 * 60_000]], $card['left']);
        self::assertNull($card['right'], 'nobody has finished yet');
        self::assertSame(['fromMs' => $starts, 'toMs' => $starts + 90 * 60_000], $card['progress']);
        self::assertSame(2, $card['rev']);
        self::assertSame($starts + (90 + 120) * 60_000, $card['goneAtMs']);
    }

    public function testAScheduledStartNeedsNobodyToPressAnything(): void
    {
        $this->iPhone(self::REGULAR, 'iphone-0001');
        $this->clockAt('2026-10-15 07:58:00');
        $this->press(fn (CompetitionRound $round) => $round->scheduleStopwatchStart(new DateTimeImmutable('2026-10-15 07:59:10 UTC'), $this->now()));
        $this->work();
        self::assertSame([], $this->requests(), 'no reminder went out for it, so no card yet');

        $this->clockAt('2026-10-15 07:59:10');
        $this->work();
        self::assertSame(['iphone-0001 start'], array_keys($this->requests()));
    }

    public function testCountsAreToldOnceAMinuteAndOnlyWhenTheyChanged(): void
    {
        $this->startedWithCard();

        $this->clockAt('2026-10-15 08:01:00');
        $this->work();
        self::assertSame([], $this->requests(), 'nothing changed');

        $this->finished(self::ADMIN, 1000);
        $this->clockAt('2026-10-15 08:01:30');
        $this->work();
        self::assertSame([], $this->requests(), 'not before the minute is over');

        $this->clockAt('2026-10-15 08:02:00');
        $this->work();
        $said = $this->requests();
        self::assertSame(['iphone-0001 update'], array_keys($said));
        self::assertSame(['label' => 'Finished', 'text' => '1 of 2'], ((array) $said['iphone-0001 update']['content-state'])['right']);
        self::assertSame(['title' => 'Final Round, table 14', 'text' => '1 of 2 puzzlers have finished'], ((array) $said['iphone-0001 update']['content-state'])['line']);
        self::assertStringContainsString('apns-priority: 5', strtolower(implode("\n", PushHttpMock::requests()[0]['headers'])));

        PushHttpMock::reset();
        $this->clockAt('2026-10-15 08:03:00');
        $this->work();
        self::assertSame([], $this->requests());
    }

    /**
     * Canary: before the results are published nobody learns from a lock screen what the site keeps back. The site's own rule,
     * LiveResultsBeforePublishing
     */
    public function testWithoutLiveResultsOnTheSiteTheCardHasNoCount(): void
    {
        $this->event('competitor_pages_live_results = false');
        $this->startedWithCard();
        $this->finished(self::ADMIN, 1000);
        $this->clockAt('2026-10-15 08:01:00');
        $this->work();
        self::assertSame([], $this->requests(), 'not even that something changed');

        // The organiser lets everybody see them: with the next look
        $this->event('competitor_pages_live_results = true');
        $this->clockAt('2026-10-15 08:02:00');
        $this->work();
        self::assertSame(['label' => 'Finished', 'text' => '1 of 2'], $this->cardOf('iphone-0001 update')['right']);

        // Nothing without the competitor pages, whatever the setting under them says
        $this->event('competitor_pages = false');
        PushHttpMock::reset();
        $this->clockAt('2026-10-15 08:03:00');
        $this->work();
        self::assertNull($this->cardOf('iphone-0001 update')['right']);
    }

    /**
     * One card of the kind: the phones put a started card in the place of the one before (contract "The card")
     */
    public function testTheNextRoundStartsItsOwnCard(): void
    {
        $this->startedWithCard();
        $this->choose(self::REGULAR, [self::SECOND]);
        $this->change("UPDATE competition_round SET name = 'Finale', timezone = 'Europe/Prague', starts_at = '2026-10-15 09:00:00', day_known = true, start_time_known = true WHERE id = ?", self::SECOND);
        $this->remindAndWork('2026-10-15 08:45:00');

        self::assertSame('round-' . self::SECOND, ((array) $this->requests()['iphone-0001 start']['attributes'])['id']);
        // An open page shows the later one too, never the first in its place
        self::assertSame('round-' . self::SECOND, self::getContainer()->get(RoundCards::class)->ofPlayer(self::REGULAR)?->id);
    }

    public function testAnotherTableAndANewNameAreFoundWithoutAnybodyTelling(): void
    {
        $this->iPhone(self::REGULAR, 'iphone-0001');
        $this->remindAndWork();
        $this->iPhoneCard(self::REGULAR, 'iphone-0001');
        PushHttpMock::reset();

        $this->table(self::REGULAR, 15);
        $this->round("name = 'Grand Final'");
        $this->clockAt('2026-10-15 07:46:00');
        $this->work();

        $card = (array) $this->requests()['iphone-0001 update']['content-state'];
        self::assertSame(['label' => 'Your table', 'text' => '15'], $card['left']);
        self::assertSame('Grand Final starts in', ((array) $card['right'])['label']);
    }

    public function testThePlayersOwnPlanOfTheOrganiserIsNoTable(): void
    {
        $this->iPhone(self::REGULAR, 'iphone-0001');
        $this->event('competitor_pages = false');
        $this->remindAndWork();

        $card = (array) $this->requests()['iphone-0001 start']['content-state'];
        self::assertSame('Final Round starts in', ((array) $card['left'])['label']);
        self::assertNull($card['right']);
        self::assertStringNotContainsString('14', self::text(((array) $card['line'])['title']));
        self::assertStringEndsWith('#round-' . self::FIRST, self::text($card['path']));
    }

    public function testAStoppedMovedOrSetBackClockIsFollowedAtOnce(): void
    {
        $this->startedWithCard();

        // In a hall a Stop is a pause
        $this->clockAt('2026-10-15 08:20:00');
        $this->press(fn (CompetitionRound $round) => $round->stopStopwatch($this->now()));
        $this->work();
        self::assertSame(['label' => 'Paused', 'text' => '1:10:00 left'], $this->cardOf('iphone-0001 update')['left']);
        self::assertSame(['title' => 'Final Round, table 14', 'text' => 'Paused, 1:10:00 left'], $this->cardOf('iphone-0001 update')['line']);
        self::assertStringContainsString('apns-priority: 10', strtolower(implode("\n", PushHttpMock::requests()[0]['headers'])));

        PushHttpMock::reset();
        $this->clockAt('2026-10-15 08:25:00');
        $this->press(fn (CompetitionRound $round) => $round->startStopwatch($this->now()));
        $this->work();
        self::assertSame(['mode' => 'down', 'atMs' => self::ms('2026-10-15 09:35:00')], ((array) $this->cardOf('iphone-0001 update')['left'])['clock']);
        self::assertSame(3, $this->cardOf('iphone-0001 update')['rev']);

        // Set back: it was a mistake, and the planned start is half an hour ago
        PushHttpMock::reset();
        $this->clockAt('2026-10-15 08:31:00');
        $this->press(fn (CompetitionRound $round) => $round->resetStopwatch());
        $this->work();
        self::assertSame(['iphone-0001 end'], array_keys($this->requests()));
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM live_card_token WHERE card_id <> 'start'"));

        // Started again: the card is back
        PushHttpMock::reset();
        $this->clockAt('2026-10-15 08:40:00');
        $this->press(fn (CompetitionRound $round) => $round->startStopwatch($this->now()));
        $this->work();
        self::assertSame(5, $this->cardOf('iphone-0001 start')['rev'], 'never back, whatever the clock does');
    }

    // --- The end ---

    public function testTheOwnTimeComesWhereTheySeeItAndThePlaceOnceTheResultsAreOut(): void
    {
        $this->startedWithCard();
        $this->finished(self::ADMIN, 3000);
        $this->finished(self::REGULAR, 3492);
        $this->clockAt('2026-10-15 08:59:00');
        $this->work();
        self::assertSame('Final Round, table 14', $this->cardOf('iphone-0001 update')['title'], 'not while the round runs');

        PushHttpMock::reset();
        $this->clockAt('2026-10-15 09:30:00');
        $this->work();
        $card = $this->cardOf('iphone-0001 update');
        self::assertSame(['label' => 'Your time', 'text' => '58:12'], $card['left']);
        self::assertNull($card['right'], 'no place before it is official');

        PushHttpMock::reset();
        $this->clockAt('2026-10-15 09:40:00');
        $this->round("results_published_at = '2026-10-15 09:39:30'");
        $this->work();
        $card = $this->cardOf('iphone-0001 update');
        self::assertSame(self::EVENT_NAME, $card['title']);
        self::assertSame(['label' => 'Place', 'text' => '2nd of 2'], $card['right']);
        self::assertSame('Open results', $card['button']);
        self::assertSame('58:12, 2nd of 2', ((array) $card['line'])['title']);
        self::assertSame(self::ms('2026-10-15 11:39:30'), $card['goneAtMs']);

        // The result for a while, then away - and nobody looks at the round any more
        PushHttpMock::reset();
        $this->clockAt('2026-10-15 11:39:30');
        $this->work();
        self::assertSame(['iphone-0001 end'], array_keys($this->requests()));
        self::assertNull($this->database->fetchOne('SELECT next_look_at FROM round_card'));
        self::assertSame([], $this->queued(LookAtRoundCard::class));
    }

    public function testAResultWithoutATimeIsNotSaidOnALockScreen(): void
    {
        $this->startedWithCard();
        $this->android(self::REGULAR, 'android-0001');
        $this->database->executeStatement('UPDATE competition_participant_round SET result_pieces_placed = 480 WHERE round_id = ? AND participant_id = ?', [self::FIRST, $this->rowOf(self::REGULAR)]);
        $this->finished(self::ADMIN, 3000);
        $this->round("results_published_at = '2026-10-15 09:39:30'");
        $this->clockAt('2026-10-15 09:40:00');
        $this->work();

        $said = $this->requests();
        self::assertSame(['android-0001 update', 'iphone-0001 end'], array_keys($said));
        // Android takes a card away whose time is over; an end would keep the next one of this round from coming
        self::assertSame(self::ms('2026-10-15 09:40:00'), ((array) $said['android-0001 update']['card'])['goneAtMs']);
        self::assertStringNotContainsString('480', PushHttpMock::requests()[0]['body'] . PushHttpMock::requests()[1]['body']);
    }

    // --- Who may have it: asked again whenever it is sent ---

    #[DataProvider('provideWhyTheCardGoes')]
    public function testTheCardGoesFromWhoeverMayNotHaveItAnyMore(string $why): void
    {
        $this->startedWithCard();

        match ($why) {
            'left the event' => $this->change('UPDATE competition_participant SET deleted_at = ' . TestClock::SQL_NOW . ' WHERE id = ?', $this->rowOf(self::REGULAR)),
            'a draft again' => $this->event('is_draft = true'),
            default => $this->messageBus->dispatch(new EditLockScreenSettings(self::REGULAR, ['competitions' => false])),
        };

        $this->clockAt('2026-10-15 08:01:00');
        $this->work();
        self::assertSame(['iphone-0001 end'], array_keys($this->requests()));

        // And no other card is taken for them
        $this->iPhoneCard(self::REGULAR, 'iphone-0001');
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM live_card_token WHERE card_id <> 'start'"));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideWhyTheCardGoes(): iterable
    {
        yield 'left the event' => ['left the event'];
        yield 'a draft again' => ['a draft again'];
        yield 'switched off' => ['switched off'];
    }

    public function testADeletedRoundTakesItsCardsAlong(): void
    {
        $this->startedWithCard();
        $this->database->executeStatement('DELETE FROM competition_participant_round WHERE round_id = ?', [self::FIRST]);
        $this->database->executeStatement('DELETE FROM notification WHERE target_competition_round_id = ?', [self::FIRST]);
        $this->database->executeStatement('DELETE FROM competition_round_puzzle WHERE round_id = ?', [self::FIRST]);
        $this->change('DELETE FROM competition_round WHERE id = ?', self::FIRST);

        $this->clockAt('2026-10-15 08:01:00');
        $this->work();
        self::assertSame(['iphone-0001 end'], array_keys($this->requests()));
    }

    /**
     * Their phone is their camera at the events of January and February 2027
     */
    public function testAnOnlineRoundHasNoCardBeforeMarch(): void
    {
        $this->event('is_online = true');
        $this->iPhone(self::REGULAR, 'iphone-0001');
        $this->android(self::REGULAR, 'android-0001');
        $this->remindAndWork();
        $this->clockAt(self::START);
        $this->press(fn (CompetitionRound $round) => $round->startStopwatch($this->now()));
        $this->work();
        self::assertSame([], PushHttpMock::requests());
        self::assertFalse(self::getContainer()->get(RoundCards::class)->mayHave(self::FIRST, self::REGULAR));
    }

    public function testAnOnlineRoundCountsUpAndNeverCarriesThePersonalLink(): void
    {
        $this->event("is_online = true, date_from = '2027-03-10', date_to = '2027-03-10'");
        $this->round("starts_at = '2027-03-10 09:00:00'");
        $this->table(self::REGULAR, null);
        $this->database->executeStatement("UPDATE competition_participant SET online_token = 'personal-secret-link' WHERE id = ?", [$this->rowOf(self::REGULAR)]);
        $this->iPhone(self::REGULAR, 'iphone-0001');
        $this->clockAt('2027-03-10 08:45:00');
        $this->remindAndWork(null);

        $said = $this->requests()['iphone-0001 start'];
        self::assertSame(self::EVENT_NAME . ': Final Round starts soon', ((array) $said['alert'])['body'], 'no clock: they sit in many time zones');
        $card = (array) $said['content-state'];
        self::assertSame('Final Round starts in', ((array) $card['left'])['label']);
        self::assertSame('Get ready', $card['button']);
        self::assertSame('/en/my-round/' . self::FIRST, $card['path']);

        PushHttpMock::reset();
        $this->clockAt('2027-03-10 09:00:00');
        $this->press(fn (CompetitionRound $round) => $round->startStopwatch($this->now(), true));
        $this->work();
        $card = $this->cardOf('iphone-0001 start');
        self::assertSame(self::EVENT_NAME . ', Final Round', $card['title']);
        self::assertSame(['label' => 'Running', 'clock' => ['mode' => 'up', 'atMs' => self::ms('2027-03-10 09:00:00')]], $card['left']);
        self::assertSame(['label' => 'Limit', 'text' => '1:30:00'], $card['right']);

        // Their time is on no lock screen before it is official
        $this->iPhoneCard(self::REGULAR, 'iphone-0001');
        $this->finished(self::REGULAR, 3492);
        PushHttpMock::reset();
        $this->clockAt('2027-03-10 10:31:00');
        $this->work();

        self::assertSame(['title' => 'Final Round', 'text' => 'Limit 1:30:00'], $this->cardOf('iphone-0001 update')['line'], 'it does not run any more');

        foreach (PushHttpMock::requests() as $request) {
            self::assertStringNotContainsString('58:12', $request['body']);
            self::assertStringNotContainsString('personal-secret-link', $request['body']);
        }
    }

    /**
     * Whoever holds the phone reads it: a pair's card says nothing of the partner, whoever that is to them, and nothing of the
     * player's own times on the site
     */
    public function testACardNamesNobodyAndNoPuzzle(): void
    {
        $this->startedWithCard();
        $teamId = Uuid::uuid7()->toString();
        $this->round("category = 'duo'");
        $this->database->insert('competition_team', ['id' => $teamId, 'round_id' => self::FIRST, 'name' => 'Canary Team', 'result_seconds' => 3492]);
        $this->database->executeStatement('UPDATE competition_participant_round SET team_id = ? WHERE round_id = ?', [$teamId, self::FIRST]);
        $this->change("UPDATE competition_participant SET name = 'Canary Partner' WHERE id = ?", $this->rowOf(self::ADMIN));
        $this->change("UPDATE player SET name = 'Canary Partner', is_private = true WHERE id = ?", self::ADMIN);
        $this->database->insert('user_block', ['id' => Uuid::uuid7()->toString(), 'blocker_id' => self::REGULAR, 'blocked_id' => self::ADMIN, 'blocked_at' => $this->now()->format('Y-m-d H:i:s')]);
        $puzzles = $this->database->fetchFirstColumn('SELECT puzzle.name FROM competition_round_puzzle INNER JOIN puzzle ON puzzle.id = competition_round_puzzle.puzzle_id WHERE round_id = ?', [self::FIRST]);
        self::assertNotSame([], $puzzles);

        foreach (['2026-10-15 08:01:00' => null, '2026-10-15 09:31:00' => null, '2026-10-15 09:40:00' => "results_published_at = '2026-10-15 09:39:30'"] as $at => $change) {
            if ($change !== null) {
                $this->round($change);
            }

            PushHttpMock::reset();
            $this->clockAt($at);
            $this->work();
            self::assertSame(['iphone-0001 update'], array_keys($this->requests()), $at);

            foreach (['Canary', ...$puzzles] as $word) {
                self::assertStringNotContainsString(self::text($word), PushHttpMock::requests()[0]['body'], $at);
            }
        }

        self::assertSame('58:12', ((array) $this->cardOf('iphone-0001 update')['left'])['text']);
    }

    // --- A full hall ---

    public function testTheOrganisersRequestQueuesOneMessageWhateverTheHall(): void
    {
        $this->android(self::REGULAR, 'android-0001');
        $this->database->executeStatement(<<<'SQL'
INSERT INTO push_device (id, player_id, installation_id, platform, token, environment, app_version, created_at, last_seen_at)
SELECT gen_uuid_v7(), player_id, 'phone-' || number, platform, token || number, environment, app_version, created_at, last_seen_at
FROM push_device CROSS JOIN generate_series(2, 130) AS number
WHERE installation_id = 'android-0001'
SQL);
        $this->queue()->reset();
        $this->clockAt(self::START);
        $this->press(fn (CompetitionRound $round) => $round->startStopwatch($this->now()));
        self::assertCount(1, $this->queue()->getSent());
        self::assertSame([], PushHttpMock::requests());

        $look = $this->queued(LookAtRoundCard::class)[0];
        $this->queue()->reset();
        $this->messageBus->dispatch($look, [new ReceivedStamp('async')]);
        self::assertSame([100, 30], array_map(static fn (DeliverRoundCards $message): int => count($message->deviceIds), $this->queued(DeliverRoundCards::class)));
    }

    public function testALookThatWasLostIsTakenUpAgain(): void
    {
        $this->startedWithCard();
        $this->queue()->reset();
        $this->finished(self::ADMIN, 1000);

        $this->clockAt('2026-10-15 08:05:00');
        $this->remind();
        $this->work();
        self::assertSame(['iphone-0001 update'], array_keys($this->requests()));
        self::assertCount(1, $this->queued(LookAtRoundCard::class), 'and there is one chain again, not two');
    }

    public function testEveryCardSpeaksThePlayersLanguage(): void
    {
        $this->iPhone(self::REGULAR, 'iphone-0001');
        $this->change("UPDATE player SET locale = 'de' WHERE id = ?", self::REGULAR);
        $this->remindAndWork();

        $said = $this->requests()['iphone-0001 start'];
        self::assertSame('Deine Runde beginnt bald', ((array) $said['alert'])['title']);
        $card = (array) $said['content-state'];
        self::assertSame(['label' => 'Dein Tisch', 'text' => '14'], $card['left']);
        self::assertSame('Meinen Tisch finden', $card['button']);
        self::assertStringStartsWith('/de/', self::text($card['path']));
    }

    public function testEveryWordOfTheCardIsThereInEveryLanguage(): void
    {
        $this->iPhone(self::REGULAR, 'iphone-0001');
        $facts = self::getContainer()->get(GetRoundCard::class);
        $cards = self::getContainer()->get(RoundCards::class);
        $states = [
            ['2026-10-15 07:50:00', "stopwatch_status = NULL"],
            ['2026-10-15 08:10:00', "stopwatch_status = 'running', stopwatch_started_at = '2026-10-15 08:00:00'"],
            ['2026-10-15 09:40:00', "results_published_at = '2026-10-15 09:39:00'"],
        ];
        $this->finished(self::ADMIN, 3000);
        $this->finished(self::REGULAR, 3492);
        $seen = [];

        foreach ($states as [$at, $change]) {
            $this->clockAt($at);
            $this->round($change);

            foreach (PushComposer::LOCALES as $locale) {
                $this->change("UPDATE player SET locale = '{$locale}' WHERE id = ?", self::REGULAR);
                $round = $facts->facts(self::FIRST);
                $person = $facts->people(self::FIRST, [self::REGULAR])[self::REGULAR] ?? null;
                self::assertNotNull($round);
                self::assertNotNull($person);
                $card = $cards->compose($round, $person, $cards->official($round), 1);
                self::assertNotNull($card);
                $said = (string) json_encode([$card, $cards->push($card, $round, $person, RoundCardNews::Reminder, true)->alertBody], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                self::assertStringNotContainsString('round_card.', $said);
                self::assertDoesNotMatchRegularExpression('/%(round|table|done|total|count|place|category|time|event)%/', $said);
                $seen[] = $card->button . $card->lineTitle . $card->lineText;
            }
        }

        self::assertCount(count($states) * count(PushComposer::LOCALES), array_unique($seen));
    }

    // --- Helpers ---

    /**
     * An iPhone with the card of the running round, and nothing sent yet
     */
    private function startedWithCard(): void
    {
        $this->iPhone(self::REGULAR, 'iphone-0001');
        $this->clockAt(self::START);
        $this->press(fn (CompetitionRound $round) => $round->resetStopwatch());
        $this->press(fn (CompetitionRound $round) => $round->startStopwatch($this->now()));
        $this->work();
        $this->iPhoneCard(self::REGULAR, 'iphone-0001');
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM live_card_token WHERE card_id <> 'start'"));
        PushHttpMock::reset();
    }

    private function remindAndWork(null|string $at = '2026-10-15 07:45:00'): void
    {
        if ($at !== null) {
            $this->clockAt($at);
        }

        $this->remind();
        $this->work();
    }

    private function remind(): void
    {
        $this->entityManager()->clear();
        $this->messageBus->dispatch(new SendEventReminders());
    }

    /**
     * What the workers do until nothing is due any more
     */
    private function work(): void
    {
        for ($pass = 0; $pass < 10; $pass++) {
            $due = $later = [];

            foreach ($this->queue()->getSent() as $envelope) {
                $sentAt = $this->sentAt[$envelope->getMessage()] ??= $this->now()->getTimestamp();
                $delay = intdiv($envelope->last(DelayStamp::class)?->getDelay() ?? 0, 1000);
                $sentAt + $delay <= $this->now()->getTimestamp() ? $due[] = $envelope : $later[] = $envelope;
            }

            $this->queue()->reset();

            foreach ($later as $envelope) {
                $this->queue()->send($envelope);
            }

            if ($due === []) {
                return;
            }

            foreach ($due as $envelope) {
                $message = $envelope->getMessage();

                foreach ([LookAtRoundCard::class, DeliverRoundCards::class, RemindOfRoundWithoutCard::class, DeliverPush::class, NotificationCreated::class] as $class) {
                    if ($message instanceof $class) {
                        $this->entityManager()->clear();
                        $this->messageBus->dispatch($message, [new ReceivedStamp('async')]);
                    }
                }
            }
        }

        self::fail('The queue never gets empty');
    }

    /** @var WeakMap<object, int> when a message was put in the queue */
    private WeakMap $sentAt;

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return list<T>
     */
    private function queued(string $class): array
    {
        return array_values(array_filter(
            array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $this->queue()->getSent()),
            static fn (object $message): bool => $message instanceof $class,
        ));
    }

    private function queue(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    /**
     * The organiser's button
     */
    private function press(callable $button): void
    {
        $this->entityManager()->clear();
        $round = $this->entityManager()->find(CompetitionRound::class, self::FIRST);
        self::assertNotNull($round);
        $button($round);
        $this->entityManager()->flush();
    }

    /**
     * What left for the phones, in the order of phone and event ("push" = an ordinary one): `aps` of an iPhone, the data of Android
     *
     * @return array<string, array<string, mixed>>
     */
    private function requests(): array
    {
        $said = [];

        foreach (PushHttpMock::requests() as $request) {
            /** @var array{aps?: array<string, mixed>, message?: array{token: string, data: array{live_card?: string}}} $body */
            $body = json_decode($request['body'], true, flags: JSON_THROW_ON_ERROR);
            $token = $body['message']['token'] ?? basename($request['url']);
            /** @var array<string, mixed> $what */
            $what = isset($body['message']) ? json_decode($body['message']['data']['live_card'] ?? '{}', true, flags: JSON_THROW_ON_ERROR) : $body['aps'] ?? [];
            $said[$this->phones[$token] . ' ' . self::text($what['event'] ?? 'push')] = $what;
        }

        ksort($said);

        return $said;
    }

    /**
     * @return array<string, mixed>
     */
    private function cardOf(string $phoneAndEvent): array
    {
        $said = $this->requests();
        self::assertArrayHasKey($phoneAndEvent, $said, implode(', ', array_keys($said)));
        /** @var array<string, mixed> $card */
        $card = $said[$phoneAndEvent]['content-state'] ?? $said[$phoneAndEvent]['card'];

        return $card;
    }

    /** @var array<string, string> token => installation */
    private array $phones = [];

    private function token(string $installation, string $kind): string
    {
        $token = hash('sha256', $installation . $kind);
        $this->phones[$token] = $installation;

        return $token;
    }

    /**
     * An iPhone that takes pushes and lets our server start cards
     */
    private function iPhone(string $playerId, string $installation): void
    {
        $this->messageBus->dispatch(new RegisterPushDevice($playerId, $installation, PushPlatform::Ios, $this->token($installation, 'push'), PushEnvironment::Sandbox, '1.6.0'));
        $this->messageBus->dispatch(new RegisterLiveCardToken($playerId, $installation, PushEnvironment::Sandbox, null, $this->token($installation, 'start')));
    }

    /**
     * The card there told us its own token
     */
    private function iPhoneCard(string $playerId, string $installation): void
    {
        $this->messageBus->dispatch(new RegisterLiveCardToken($playerId, $installation, PushEnvironment::Sandbox, RoundCardId::of(self::FIRST), $this->token($installation, 'card')));
    }

    private function android(string $playerId, string $installation, string $version = '1.6.0'): void
    {
        $this->messageBus->dispatch(new RegisterPushDevice($playerId, $installation, PushPlatform::Android, $this->token($installation, 'push'), PushEnvironment::Production, $version));
    }

    private function finished(string $playerId, int $seconds): void
    {
        $this->database->executeStatement('UPDATE competition_participant_round SET result_seconds = ? WHERE round_id = ? AND participant_id = ?', [$seconds, self::FIRST, $this->rowOf($playerId)]);
    }

    private function table(string $playerId, null|int $number): void
    {
        $this->database->executeStatement('UPDATE competition_participant_round SET table_number = ? WHERE round_id = ? AND participant_id = ?', [$number, self::FIRST, $this->rowOf($playerId)]);
    }

    private function event(string $set): void
    {
        $this->change("UPDATE competition SET {$set} WHERE id = ?", self::EVENT);
    }

    private function round(string $set): void
    {
        $this->change("UPDATE competition_round SET {$set} WHERE id = ?", self::FIRST);
    }

    private function change(string $sql, string $id): void
    {
        self::assertGreaterThan(0, $this->database->executeStatement($sql, [$id]), $sql);
    }

    private function rowCount(string $sql): int
    {
        $count = $this->database->fetchOne($sql);
        self::assertIsInt($count);

        return $count;
    }

    private function clockAt(string $utc): void
    {
        $clock = self::getContainer()->get(ClockInterface::class);
        $clock->sleep((new DateTimeImmutable($utc . ' UTC'))->getTimestamp() - $clock->now()->getTimestamp());
    }


    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private static function ms(string $utc): int
    {
        return (new DateTimeImmutable($utc . ' UTC'))->getTimestamp() * 1000;
    }

    private static function text(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }
}
