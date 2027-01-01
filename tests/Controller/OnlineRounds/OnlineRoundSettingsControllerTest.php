<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineRounds;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\OfficialResultsSubscription;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundSettingsLiveUpdates;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\OnlineParticipantSettings;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * "Online timing" of a round (online_round_settings, docs/features/online-competitions/, stream C1): who may open it
 * (ONLINE_ROUNDS_MANAGE = COMPETITION_EDIT: the event's organisers, admins), turning it on, the settings
 * form's round trip (redirect / 422), the rounds that cannot use it and the participants not entered in the round. Stream
 * SP: a save tells the open participant pages (Mercure after the commit, a hub that is down never fails it), finish
 * detection is locked from the round's start until a Reset.
 */
final class OnlineRoundSettingsControllerTest extends WebTestCase
{
    use LiveVideoTesting;

    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string SECOND_ROUND = '018d0050-0000-0000-0000-0000000001b1';
    private const string PAIRS_ROUND = '018d0050-0000-0000-0000-0000000001b2';
    private const string ORGANISER = PlayerFixture::PLAYER_WITH_STRIPE;

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();

        parent::tearDown();
    }

    public function testGuestsAreSentToSignIn(): void
    {
        $browser = self::createClient();
        $browser->request('GET', self::url(self::ROUND));

        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $browser->getResponse()->headers->get('Location'));
    }

    public function testAdminsManageOnlineTiming(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', self::url(self::ROUND));

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertStringContainsString('private', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertCount(1, $crawler->filter('[data-online-timing-on]'));
        self::assertSame('off', $crawler->filter('input[name="online_round_settings_form[detectionMode]"][checked]')->attr('value'));
        self::assertSame('left', $crawler->filter('input[name="online_round_settings_form[unfinishedMeasure]"][checked]')->attr('value'));
        self::assertSame('complete_required', $crawler->filter('input[name="online_round_settings_form[missingPieceRule]"][checked]')->attr('value'));
        self::assertStringContainsString('by ', $crawler->filter('[data-online-timing-since]')->text());
        // The project's own wording for durations (event_rounds.minutes), not a hard-coded unit
        self::assertStringContainsString('60 min', $crawler->filter('[data-online-round-settings]')->text());
        // Who gets a link later, and where from
        self::assertStringContainsString('People who join later by themselves get their link at once', $crawler->filter('[data-online-later-links]')->text());

        // Its tools: the personal links and the round's stopwatch
        self::assertSame($this->path('online_links', ['competitionId' => self::COMPETITION]), $crawler->filter('[data-online-tool="links"]')->attr('href'));
        self::assertSame($this->path('manage_round_stopwatch', ['roundId' => self::ROUND]), $crawler->filter('[data-online-tool="stopwatch"]')->attr('href'));
    }

    public function testAnOrganiserManagesItOnlyWithCompetitionEdit(): void
    {
        $browser = self::createClient();
        // The Results Cup's organiser - not (yet) an organiser of the Online Test Cup
        TestingLogin::asPlayer($browser, self::ORGANISER);

        $browser->request('GET', self::url(self::ROUND));
        self::assertResponseStatusCodeSame(403);

        // The same test's transaction: now an organiser of it
        $this->makeOrganiser($browser);
        self::ensureKernelShutdown();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::ORGANISER);

        $browser->request('GET', self::url(self::ROUND));
        self::assertResponseIsSuccessful();
    }

    public function testOtherPlayersAreRefused(): void
    {
        // Olivia's player - a participant, no organiser
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', self::url(self::ROUND));
        self::assertResponseStatusCodeSame(403);

        $browser->request('POST', self::url(self::ROUND), ['enable_online_timing' => '1', '_token' => 'csrf-token']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheSettingsAreSavedAndAnInvalidChoiceIsRefused(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', self::url(self::ROUND));
        $browser->submitForm('Save settings', [
            'online_round_settings_form[detectionMode]' => 'shadow',
            'online_round_settings_form[unfinishedMeasure]' => 'placed',
            'online_round_settings_form[missingPieceRule]' => 'penalty_5s',
        ]);

        self::assertResponseRedirects(self::url(self::ROUND), 303);
        self::assertSame(['shadow', 'placed', 'penalty_5s'], $this->settings(self::ROUND));

        $crawler = $browser->followRedirect();
        self::assertStringContainsString('The online timing settings of Online Round are saved.', $crawler->filter('[data-flash="success"]')->text());
        self::assertSame('shadow', $crawler->filter('input[name="online_round_settings_form[detectionMode]"][checked]')->attr('value'));
        self::assertSame('setting-detection', $crawler->filter('[data-event-manage]')->attr('data-organizer-landing-target-value'), 'lands on what the save changed');

        // A value that is no choice: 422, nothing saved
        $form = $crawler->selectButton('Save settings')->form();
        $form->disableValidation();
        $form['online_round_settings_form[detectionMode]'] = 'always';
        $crawler = $browser->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertGreaterThan(0, $crawler->filter('[data-online-timing-on] .invalid-feedback')->count());
        self::assertSame(['shadow', 'placed', 'penalty_5s'], $this->settings(self::ROUND));
    }

    public function testTurningOnlineTimingOnGivesTheMissingLinks(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $this->addRound($browser, self::SECOND_ROUND, 'Second Round', 'solo');

        $crawler = $browser->request('GET', self::url(self::SECOND_ROUND));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-online-timing-off]'));
        self::assertCount(0, $crawler->filter('form[name="online_round_settings_form"]'));
        self::assertNull($this->settings(self::SECOND_ROUND));

        $browser->submitForm('Use our timer');

        self::assertResponseRedirects(self::url(self::SECOND_ROUND), 303);
        self::assertSame(['off', 'left', 'complete_required'], $this->settings(self::SECOND_ROUND));
        self::assertNotNull($this->token($browser, OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN), 'Nora got her link');

        $crawler = $browser->followRedirect();
        self::assertStringContainsString('Online timing is on for Second Round. 1 participant got a personal link.', $crawler->filter('[data-flash="success"]')->text());
        self::assertCount(1, $crawler->filter('[data-online-timing-on]'));

        // A second click (another tab) turns nothing on twice
        $browser->request('POST', self::url(self::SECOND_ROUND), ['enable_online_timing' => '1', '_token' => 'csrf-token']);
        self::assertResponseRedirects(self::url(self::SECOND_ROUND), 303);
        self::assertSame(1, $this->connection($browser)->fetchOne('SELECT COUNT(*) FROM online_round WHERE round_id = :round', ['round' => self::SECOND_ROUND]));
    }

    public function testTurningItOnNeedsTheFormsToken(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $this->addRound($browser, self::SECOND_ROUND, 'Second Round', 'solo');
        $browser->request('GET', self::url(self::SECOND_ROUND));

        $crawler = $browser->request('POST', self::url(self::SECOND_ROUND), ['enable_online_timing' => '1', '_token' => 'forged']);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('The page was open for too long', $crawler->filter('[data-enable-error]')->text());
        self::assertNull($this->settings(self::SECOND_ROUND));
        self::assertNull($this->token($browser, OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN));
    }

    public function testRoundsThatCannotUseOnlineTimingSayWhy(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);

        // An in-person event
        $crawler = $browser->request('GET', self::url(OfficialResultsFixture::ROUND_GROUP_A));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-online-timing-unavailable="in_person_event"]'));
        self::assertCount(0, $crawler->filter('button[name="enable_online_timing"]'));
        self::assertCount(0, $crawler->filter('[data-online-participants]'));

        // Asked anyway: refused, said, nothing written
        $crawler = $browser->request('POST', self::url(OfficialResultsFixture::ROUND_GROUP_A), ['enable_online_timing' => '1', '_token' => 'csrf-token']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('this event takes place in person', $crawler->filter('[data-online-timing-unavailable]')->text());
        self::assertNull($this->settings(OfficialResultsFixture::ROUND_GROUP_A));

        // A pair round of an online event can use it since join-link.md §3.3 (stream B)
        $this->addRound($browser, self::PAIRS_ROUND, 'Pairs Round', 'duo');
        $crawler = $browser->request('GET', self::url(self::PAIRS_ROUND));
        self::assertCount(0, $crawler->filter('[data-online-timing-unavailable]'));
        self::assertCount(1, $crawler->filter('button[name="enable_online_timing"]'));
    }

    public function testParticipantsNotEnteredInTheRoundAreCountedAndLeadToTheSheet(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', self::url(self::ROUND));

        // Olivia and Arthur are entered, Nora is not
        self::assertSame('Entered in this round: 2 of 3 going to the event.', $crawler->filter('[data-online-entered]')->text());
        self::assertSame('With a personal link: 2 of 3.', $crawler->filter('[data-online-with-link]')->text());
        self::assertSame('1', $crawler->filter('[data-online-not-entered]')->attr('data-online-not-entered'));
        self::assertStringContainsString('1 person going is not entered in this round yet.', $crawler->filter('[data-online-not-entered]')->text());
        // The sheet's People tab, filtered to whoever is not in this round
        self::assertSame(
            $this->path('participants_sheet', ['competitionId' => self::COMPETITION, 'tab' => 'people', 'filter' => 'out:' . self::ROUND]),
            $crawler->filter('[data-enter-participants]')->attr('href'),
        );

        // Everybody entered: nothing to do
        $this->connection($browser)->executeStatement(
            'INSERT INTO competition_participant_round (id, participant_id, round_id, result_did_not_start) VALUES (:id, :participant, :round, false)',
            ['id' => '018d0050-0000-0000-0000-0000000003b1', 'participant' => OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN, 'round' => self::ROUND],
        );
        $crawler = $browser->request('GET', self::url(self::ROUND));
        self::assertCount(0, $crawler->filter('[data-online-not-entered]'));
    }

    /**
     * While the round runs somebody late can still be entered; over, nothing is asked - and joining says when it closed
     */
    public function testARoundThatIsOverAsksForNobody(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $connection = $this->connection($browser);
        $connection->executeStatement("UPDATE competition SET online_join_token = 'JoinTokenOfTheSettingsTest' WHERE id = :id", ['id' => self::COMPETITION]);
        $connection->executeStatement('UPDATE online_round SET join_open = true WHERE round_id = :id', ['id' => self::ROUND]);
        $seen = [];

        foreach (['before' => [null, null, null], 'running' => ['running', '-5 minutes', null], 'ended' => ['stopped', '-90 minutes', '-30 minutes']] as $case => [$status, $startedAt, $stoppedAt]) {
            self::setStopwatch($connection, $status, $startedAt, $stoppedAt);
            $crawler = $browser->request('GET', self::url(self::ROUND));
            $seen[$case] = [
                $crawler->filter('[data-online-not-entered]')->count(),
                $crawler->filter('[data-online-later-links]')->count(),
                trim($crawler->filter('#setting-join-round .mng-setting-value')->text()),
            ];
        }

        self::assertSame([
            'before' => [1, 1, 'Offered until the round starts'],
            'running' => [1, 1, 'Joining closed when the round started'],
            'ended' => [0, 0, 'Joining closed when the round started'],
        ], $seen);

        $connection->executeStatement("UPDATE online_round SET join_closes = 'round_end' WHERE round_id = :id", ['id' => self::ROUND]);
        self::assertSame('Joining closed when the round ended', trim($browser->request('GET', self::url(self::ROUND))->filter('#setting-join-round .mng-setting-value')->text()));
    }

    /**
     * Live video (contract phase-1b.md §2): the two switches are in the form while a media server is configured
     */
    public function testTheLiveVideoSwitchesAreSaved(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', self::url(self::ROUND));
        self::assertCount(1, $crawler->filter('[data-online-video-settings]'));
        self::assertStringContainsString('Live video', $crawler->filter('[data-online-video-settings] legend')->text());
        self::assertCount(1, $crawler->filter('[data-online-video-settings] .form-switch input[name="online_round_settings_form[videoEnabled]"]:not([checked])'));
        self::assertCount(1, $crawler->filter('[data-online-video-settings] .form-switch input[name="online_round_settings_form[participantsSeeEachOther]"]:not([checked])'));

        $browser->submitForm('Save settings', [
            'online_round_settings_form[videoEnabled]' => true,
            'online_round_settings_form[participantsSeeEachOther]' => true,
        ]);
        self::assertResponseRedirects(self::url(self::ROUND), 303);
        self::assertSame([true, true], $this->videoSettings(self::ROUND));

        $crawler = $browser->followRedirect();
        self::assertCount(1, $crawler->filter('input[name="online_round_settings_form[videoEnabled]"][checked]'));

        $browser->submitForm('Save settings', [
            'online_round_settings_form[videoEnabled]' => true,
            'online_round_settings_form[participantsSeeEachOther]' => false,
        ]);
        self::assertSame([true, false], $this->videoSettings(self::ROUND));
    }

    /**
     * Publishing by itself (venue-parts.md §2 "Publishing"): a switch of its own line, off for a round of an event that
     * is not a venue's, saved and shown as the round holds it
     */
    public function testThePublishingSwitchIsSaved(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $publishes = fn (): mixed => self::getContainer()->get(Connection::class)->fetchOne('SELECT publishes_itself FROM online_round WHERE round_id = :round', ['round' => self::ROUND]);

        $crawler = $browser->request('GET', self::url(self::ROUND));
        self::assertCount(1, $crawler->filter('#setting-publishing .form-switch input[name="online_round_settings_form[publishesItself]"]:not([checked])'));
        self::assertStringContainsString('When you publish them', $crawler->filter('#setting-publishing')->text());
        self::assertFalse($publishes());

        $browser->submitForm('Save settings', ['online_round_settings_form[publishesItself]' => true]);
        self::assertResponseRedirects(self::url(self::ROUND), 303);
        self::assertTrue($publishes());

        $crawler = $browser->followRedirect();
        self::assertCount(1, $crawler->filter('input[name="online_round_settings_form[publishesItself]"][checked]'));
        self::assertStringContainsString('By itself at the end', $crawler->filter('#setting-publishing')->text());

        $browser->submitForm('Save settings', ['online_round_settings_form[publishesItself]' => false]);
        self::assertFalse($publishes());
    }

    /**
     * "Late times" (venue-parts.md §5 "As built: late times"): "Allow late times" and its days, stored as
     * `unofficial_days` - No = 0, the days kept hidden for the next Yes
     */
    public function testTheLateTimesSwitchIsSavedAsItsDays(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $days = fn (): mixed => self::getContainer()->get(Connection::class)->fetchOne('SELECT unofficial_days FROM online_round WHERE round_id = :round', ['round' => self::ROUND]);
        self::assertSame(0, $days());

        $crawler = $browser->request('GET', self::url(self::ROUND));
        $row = $crawler->filter('#setting-unofficial-days');
        self::assertStringContainsString('Late times', $row->text());
        self::assertCount(1, $row->filter('.form-switch input[name="online_round_settings_form[allowsLateTimes]"]:not([checked])'));
        self::assertNotNull($row->filter('input[name="online_round_settings_form[unofficialDays]"]')->closest('[hidden]'), 'the days only while Yes');
        self::assertSame('14', $row->filter('input[name="online_round_settings_form[unofficialDays]"]')->attr('value'));

        $browser->submitForm('Save settings', ['online_round_settings_form[allowsLateTimes]' => true, 'online_round_settings_form[unofficialDays]' => '10']);
        self::assertResponseRedirects(self::url(self::ROUND), 303);
        self::assertSame(10, $days());

        $crawler = $browser->followRedirect();
        self::assertSame('setting-unofficial-days', $crawler->filter('[data-event-manage]')->attr('data-organizer-landing-target-value'));
        $row = $crawler->filter('#setting-unofficial-days');
        self::assertStringContainsString('For 10 days after the round', $row->text());
        self::assertNull($row->filter('input[name="online_round_settings_form[unofficialDays]"]')->closest('[hidden]'));

        // No stores 0, whatever the hidden days say
        $browser->submitForm('Save settings', ['online_round_settings_form[allowsLateTimes]' => false]);
        self::assertSame(0, $days());
        self::assertStringContainsString('Off', $browser->followRedirect()->filter('#setting-unofficial-days')->text());

        // Yes with no days to take them: refused, nothing saved
        $form = $browser->getCrawler()->selectButton('Save settings')->form();
        $form->disableValidation();
        $switch = $form['online_round_settings_form[allowsLateTimes]'];
        self::assertInstanceOf(ChoiceFormField::class, $switch);
        $switch->tick();
        $form['online_round_settings_form[unofficialDays]'] = '0';
        $browser->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $days());

        // A page opened before the switch existed sends the days alone (0 = off): its save keeps what it shows
        $values = $browser->request('GET', self::url(self::ROUND))->selectButton('Save settings')->form()->getPhpValues();
        self::assertIsArray($values['online_round_settings_form']);
        $old = $values['online_round_settings_form'];
        unset($old['allowsLateTimes'], $old['lateTimesSwitchShown']);

        foreach (['7' => 7, '0' => 0] as $sent => $stored) {
            $browser->request('POST', self::url(self::ROUND), ['online_round_settings_form' => ['unofficialDays' => (string) $sent] + $old] + $values);
            self::assertResponseRedirects(self::url(self::ROUND), 303);
            self::assertSame($stored, $days());
        }
    }

    /**
     * The "I'm ready" step (ready-step.md): a line of its own, on for every round, turned off and on again
     */
    public function testTheReadyStepSwitchIsSaved(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $asks = fn (): mixed => self::getContainer()->get(Connection::class)->fetchOne('SELECT asks_ready FROM online_round WHERE round_id = :round', ['round' => self::ROUND]);

        $crawler = $browser->request('GET', self::url(self::ROUND));
        self::assertCount(1, $crawler->filter('#setting-ready-step .form-switch input[name="online_round_settings_form[asksReady]"][checked]'));
        self::assertStringContainsString('Puzzlers tap “I\'m ready”', $crawler->filter('#setting-ready-step')->text());
        self::assertTrue($asks());

        $browser->submitForm('Save settings', ['online_round_settings_form[asksReady]' => false]);
        self::assertResponseRedirects(self::url(self::ROUND), 303);
        self::assertFalse($asks());

        $crawler = $browser->followRedirect();
        self::assertCount(1, $crawler->filter('input[name="online_round_settings_form[asksReady]"]:not([checked])'));
        self::assertStringContainsString('Straight to the waiting room', $crawler->filter('#setting-ready-step')->text());

        $browser->submitForm('Save settings', ['online_round_settings_form[asksReady]' => true]);
        self::assertTrue($asks());
    }

    /**
     * Cameras while people puzzle (call-while-puzzling.md): offered only where the installation has it on
     * (ONLINE_CALLS_WHILE_PUZZLING), kept by a save of a page without it; everybody is asked before the start, so once the
     * round has one only what shows no more can be chosen - nobody at any time
     */
    public function testTheCamerasWhilePuzzlingAreOfferedOnlyWhereSwitchedOnAndNeverMoreAfterTheStart(): void
    {
        $field = 'online_round_settings_form[callsWhilePuzzling]';
        $stored = fn (Connection $connection): mixed => $connection->fetchOne('SELECT calls_while_puzzling FROM online_round WHERE round_id = :id', ['id' => self::ROUND]);
        $choices = static fn (Crawler $crawler): array => $crawler->filter('input[name="' . $field . '"]')->extract(['value']);

        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $connection = $this->connection($browser);
        self::turnRoundVideoOn($connection, seeEachOther: true);
        $connection->executeStatement("UPDATE online_round SET calls_while_puzzling = 'second_screen', calls_while_puzzling_since = '2026-10-14 11:00:00' WHERE round_id = :id", ['id' => self::ROUND]);
        self::assertSame([], $choices($browser->request('GET', self::url(self::ROUND))), 'switched off: nowhere to be seen');
        $browser->submitForm('Save settings', ['online_round_settings_form[asksReady]' => false]);
        self::assertResponseRedirects(self::url(self::ROUND), 303);
        self::assertSame('second_screen', $stored($connection), 'kept');

        $before = $_ENV['ONLINE_CALLS_WHILE_PUZZLING'] ?? null;
        $_ENV['ONLINE_CALLS_WHILE_PUZZLING'] = $_SERVER['ONLINE_CALLS_WHILE_PUZZLING'] = '1';

        try {
            self::ensureKernelShutdown();
            $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
            $connection = $this->connection($browser);
            // A round that holds what no page shows yet reads as the second screen, and the next save stores that
            $connection->executeStatement("UPDATE online_round SET calls_while_puzzling = 'everywhere' WHERE round_id = :id", ['id' => self::ROUND]);
            $crawler = $browser->request('GET', self::url(self::ROUND));
            self::assertSame(['nobody', 'second_screen'], $choices($crawler));
            self::assertSame('second_screen', $crawler->filter('input[name="' . $field . '"][checked]')->attr('value'));
            $form = $crawler->selectButton('Save settings')->form();
            $browser->submit($form->disableValidation(), [$field => 'everywhere']);
            self::assertResponseStatusCodeSame(422);
            $browser->request('GET', self::url(self::ROUND));
            $browser->submitForm('Save settings', [$field => 'second_screen']);
            self::assertResponseRedirects(self::url(self::ROUND), 303);
            self::assertSame('second_screen', $stored($connection));

            $browser->request('GET', self::url(self::ROUND));
            $browser->submitForm('Save settings', [$field => 'nobody']);
            self::assertSame('nobody', $stored($connection));

            // A page from before the start asks for more: refused, nothing stored
            $form = $browser->request('GET', self::url(self::ROUND))->selectButton('Save settings')->form();
            self::setStopwatch($connection, 'running', '2026-10-14 11:50:00');
            $form->setValues([$field => 'second_screen']);
            $crawler = $browser->submit($form);
            self::assertResponseStatusCodeSame(422);
            self::assertStringContainsString('the puzzlers were asked before it', $crawler->filter('#setting-video .invalid-feedback')->text());
            self::assertSame('nobody', $stored($connection));
            self::assertSame(['nobody'], $choices($browser->request('GET', self::url(self::ROUND))));

            // ... and less at any time
            $connection->executeStatement("UPDATE online_round SET calls_while_puzzling = 'second_screen', calls_while_puzzling_since = '2026-10-14 11:00:00' WHERE round_id = :id", ['id' => self::ROUND]);
            self::assertSame(['nobody', 'second_screen'], $choices($browser->request('GET', self::url(self::ROUND))));
            $browser->submitForm('Save settings', [$field => 'nobody']);
            self::assertResponseRedirects(self::url(self::ROUND), 303);
            self::assertSame('nobody', $stored($connection));
        } finally {
            if ($before === null) {
                unset($_ENV['ONLINE_CALLS_WHILE_PUZZLING'], $_SERVER['ONLINE_CALLS_WHILE_PUZZLING']);
            } else {
                $_ENV['ONLINE_CALLS_WHILE_PUZZLING'] = $_SERVER['ONLINE_CALLS_WHILE_PUZZLING'] = $before;
            }
        }
    }

    /**
     * Without a media server the switches are not shown - and saving the page keeps what they hold
     */
    public function testWithoutAMediaServerTheVideoSwitchesAreHiddenAndKept(): void
    {
        $this->turnLiveVideoOff();
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        self::turnRoundVideoOn($this->connection($browser), seeEachOther: true);

        $crawler = $browser->request('GET', self::url(self::ROUND));
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-online-video-settings]'));
        self::assertCount(0, $crawler->filter('input[name="online_round_settings_form[videoEnabled]"]'));

        $browser->submitForm('Save settings', [
            'online_round_settings_form[detectionMode]' => 'shadow',
        ]);
        self::assertResponseRedirects(self::url(self::ROUND), 303);
        self::assertSame(['shadow', 'left', 'complete_required'], $this->settings(self::ROUND));
        self::assertSame([true, true], $this->videoSettings(self::ROUND));
    }

    /**
     * Stream SP: a save tells the open participant pages at once - after the commit, on the round's stopwatch topic, the
     * settings hash the phones compare (their next state carries the same one); the page says phones pick it up
     */
    public function testASaveTellsTheOpenPhonesAtOnce(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $browser->disableReboot();
        $hub = self::hubOf($browser);

        $crawler = $browser->request('GET', self::url(self::ROUND));
        self::assertSame('Participants\' phones that are open pick up a change within seconds.', trim($crawler->filter('[data-online-settings-live]')->text()));
        self::assertCount(0, $hub->getPublishedUpdates(), 'opening the page tells nobody');

        $browser->submitForm('Save settings', [
            'online_round_settings_form[detectionMode]' => 'shadow',
            'online_round_settings_form[videoEnabled]' => true,
        ]);
        self::assertResponseRedirects(self::url(self::ROUND), 303);

        $updates = self::hubOf($browser)->getPublishedUpdates();
        self::assertCount(1, $updates);
        self::assertSame([OfficialResultsSubscription::stopwatchTopic(self::ROUND)], $updates[0]->getTopics());
        self::assertFalse($updates[0]->isPrivate(), 'the topic the phones already follow');
        $expected = OnlineParticipantSettings::of($browser->getContainer()->get(OnlineRoundRepository::class)->get(OnlineRoundsFixture::ONLINE_ROUND_SOLO))->hash();
        self::assertSame(
            ['type' => OnlineRoundSettingsLiveUpdates::MESSAGE_TYPE, 'roundId' => self::ROUND, 'settingsHash' => $expected],
            json_decode($updates[0]->getData(), true, flags: JSON_THROW_ON_ERROR),
        );
        self::assertSame(['shadow', 'left', 'complete_required'], $this->settings(self::ROUND));

        // The heartbeat's hashes of the round were forgotten - the next beat reads the new ones
        $peek = $browser->getContainer()->get(CacheInterface::class)->get(OnlineAccessLight::roundHashKey(self::ROUND), static function (ItemInterface $item, bool &$save): string {
            $save = false;

            return 'nothing cached';
        });
        self::assertSame('nothing cached', $peek);
    }

    /**
     * A hub that is down never fails the save - the phones learn it from their next heartbeat
     */
    public function testASaveSucceedsWhenTheHubIsDown(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $browser->disableReboot();
        $browser->request('GET', self::url(self::ROUND));
        $hub = self::hubOf($browser);
        $hub->failWith(new \RuntimeException('The Mercure hub is down'));

        $browser->submitForm('Save settings', ['online_round_settings_form[detectionMode]' => 'on']);

        self::assertResponseRedirects(self::url(self::ROUND), 303);
        self::assertSame(['on', 'left', 'complete_required'], $this->settings(self::ROUND));
        self::assertSame([], $hub->getPublishedUpdates());
        $hub->failWith(null);
        $crawler = $browser->followRedirect();
        self::assertStringContainsString('The online timing settings of Online Round are saved.', $crawler->filter('[data-flash="success"]')->text());
    }

    /**
     * Finish detection is fixed from the round's start - a scheduled start, the countdown, the round running or over -
     * until a Reset: the field is disabled with the reason, the other settings still save, and a page opened before the
     * start that sends another mode is refused (422, said, nothing saved, nobody told)
     */
    public function testFinishDetectionIsLockedFromTheStartUntilAReset(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);

        // Opened while the round waits: the field is free
        $crawler = $browser->request('GET', self::url(self::ROUND));
        self::assertCount(0, $crawler->filter('input[name="online_round_settings_form[detectionMode]"][disabled]'));
        self::assertCount(0, $crawler->filter('[data-detection-locked]'));
        $stale = $crawler->selectButton('Save settings')->form();
        $stale['online_round_settings_form[detectionMode]'] = 'on';
        $stale['online_round_settings_form[unfinishedMeasure]'] = 'placed';

        // ... the organiser starts the round in another tab, then this page is sent
        self::setStopwatch($this->connection($browser), 'running', '-5 minutes');
        $crawler = $browser->submit($stale);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('The round has started (or its start is set), so finish detection can\'t change any more.', $crawler->filter('.mng-notice--error')->text());
        self::assertSame('settings-refused', $crawler->filter('[data-event-manage]')->attr('data-organizer-landing-target-value'));
        self::assertSame(['off', 'left', 'complete_required'], $this->settings(self::ROUND), 'nothing saved - not the other settings either');
        self::assertCount(3, $crawler->filter('input[name="online_round_settings_form[detectionMode]"][disabled]'));

        foreach (['scheduled' => ['scheduled', '+1 hour', null], 'running' => ['running', '-5 minutes', null], 'ended' => ['stopped', '-90 minutes', '-30 minutes']] as $case => [$status, $startedAt, $stoppedAt]) {
            self::setStopwatch($this->connection($browser), $status, $startedAt, $stoppedAt);
            $crawler = $browser->request('GET', self::url(self::ROUND));

            self::assertCount(3, $crawler->filter('input[name="online_round_settings_form[detectionMode]"][disabled]'), $case);
            self::assertSame('off', $crawler->filter('input[name="online_round_settings_form[detectionMode]"][checked]')->attr('value'), $case);
            self::assertStringContainsString('Locked from the round\'s start until a Reset', $crawler->filter('[data-detection-locked]')->text(), $case);
        }

        // The rest of the settings save from a locked page; the detection stays
        $browser->submitForm('Save settings', ['online_round_settings_form[unfinishedMeasure]' => 'placed']);
        self::assertResponseRedirects(self::url(self::ROUND), 303);
        self::assertSame(['off', 'placed', 'complete_required'], $this->settings(self::ROUND));

        // Reset: the round waits again - the detection is free
        self::setStopwatch($this->connection($browser), null, null);
        $crawler = $browser->request('GET', self::url(self::ROUND));
        self::assertCount(0, $crawler->filter('input[name="online_round_settings_form[detectionMode]"][disabled]'));
        self::assertCount(0, $crawler->filter('[data-detection-locked]'));
        $browser->submitForm('Save settings', ['online_round_settings_form[detectionMode]' => 'on']);
        self::assertResponseRedirects(self::url(self::ROUND), 303);
        self::assertSame(['on', 'placed', 'complete_required'], $this->settings(self::ROUND));
    }

    /**
     * "Extra time after the limit" (docs/features/online-competitions/extra-time.md "As built: PR 4"): off by default, on
     * with 1-60 minutes, off again; a page opened before the line existed keeps what is stored
     */
    public function testTheExtraTimeIsSavedAndAnOldPageKeepsIt(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $minutes = fn (): mixed => self::getContainer()->get(Connection::class)->fetchOne('SELECT extra_minutes FROM online_round WHERE round_id = :round', ['round' => self::ROUND]);
        self::assertNull($minutes());

        $crawler = $browser->request('GET', self::url(self::ROUND));
        $row = $crawler->filter('#setting-extra-time');
        self::assertStringContainsString('Extra time after the limit', $row->text());
        self::assertStringContainsString('Off', $row->text());
        self::assertCount(1, $row->filter('.form-switch input[name="online_round_settings_form[givesExtraTime]"]:not([checked])'));
        self::assertNotNull($row->filter('input[name="online_round_settings_form[extraMinutes]"]')->closest('[hidden]'), 'the minutes only while on');
        self::assertSame('10', $row->filter('input[name="online_round_settings_form[extraMinutes]"]')->attr('value'));
        self::assertCount(0, $crawler->filter('[data-extra-time-locked]'));

        $browser->submitForm('Save settings', ['online_round_settings_form[givesExtraTime]' => true, 'online_round_settings_form[extraMinutes]' => '5']);
        self::assertResponseRedirects(self::url(self::ROUND), 303);
        self::assertSame(5, $minutes());
        $crawler = $browser->followRedirect();
        self::assertSame('setting-extra-time', $crawler->filter('[data-event-manage]')->attr('data-organizer-landing-target-value'));
        self::assertStringContainsString('Up to 5 minutes after the limit', $crawler->filter('#setting-extra-time')->text());

        // More than an hour: refused, nothing saved
        $form = $crawler->selectButton('Save settings')->form();
        $form->disableValidation();
        $form['online_round_settings_form[extraMinutes]'] = '61';
        $browser->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(5, $minutes());

        // A page opened before the line existed sends none of its fields: its save keeps the extra time
        $values = $browser->request('GET', self::url(self::ROUND))->selectButton('Save settings')->form()->getPhpValues();
        self::assertIsArray($values['online_round_settings_form']);
        $old = $values['online_round_settings_form'];
        unset($old['givesExtraTime'], $old['extraMinutes'], $old['extraTimeShown']);
        $browser->request('POST', self::url(self::ROUND), ['online_round_settings_form' => $old] + $values);
        self::assertResponseRedirects(self::url(self::ROUND), 303);
        self::assertSame(5, $minutes());

        // Off stores none, whatever the hidden minutes say
        $browser->request('GET', self::url(self::ROUND));
        $browser->submitForm('Save settings', ['online_round_settings_form[givesExtraTime]' => false]);
        self::assertResponseRedirects(self::url(self::ROUND), 303);
        self::assertNull($minutes());
    }

    /**
     * Locked from the round's start until a Reset, as the server holds it: a locked page sends nothing of it and the rest
     * saves; a page opened before the start and sent after it is refused with the reason - nothing saved
     */
    public function testTheExtraTimeIsLockedFromTheStart(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $minutes = fn (): mixed => self::getContainer()->get(Connection::class)->fetchOne('SELECT extra_minutes FROM online_round WHERE round_id = :round', ['round' => self::ROUND]);

        $stale = $browser->request('GET', self::url(self::ROUND))->selectButton('Save settings')->form();
        $switch = $stale['online_round_settings_form[givesExtraTime]'];
        self::assertInstanceOf(ChoiceFormField::class, $switch);
        $switch->tick();
        $stale['online_round_settings_form[extraMinutes]'] = '5';
        $stale['online_round_settings_form[unfinishedMeasure]'] = 'placed';
        self::setStopwatch($this->connection($browser), 'running', '-5 minutes');
        $crawler = $browser->submit($stale);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString("The round has started (or its start is set), so its extra time can't change any more.", $crawler->filter('.mng-notice--error')->text());
        self::assertNull($minutes());
        self::assertSame(['off', 'left', 'complete_required'], $this->settings(self::ROUND), 'nothing saved - not the other settings either');

        $crawler = $browser->request('GET', self::url(self::ROUND));
        self::assertCount(1, $crawler->filter('input[name="online_round_settings_form[givesExtraTime]"][disabled]'));
        self::assertCount(1, $crawler->filter('input[name="online_round_settings_form[extraMinutes]"][disabled]'));
        self::assertStringContainsString("Locked from the round's start until a Reset", $crawler->filter('[data-extra-time-locked]')->text());

        $browser->submitForm('Save settings', ['online_round_settings_form[unfinishedMeasure]' => 'placed']);
        self::assertResponseRedirects(self::url(self::ROUND), 303);
        self::assertSame(['off', 'placed', 'complete_required'], $this->settings(self::ROUND));
        self::assertNull($minutes());
    }

    private static function hubOf(KernelBrowser $browser): NullMercureHub
    {
        $hub = $browser->getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        assert($hub instanceof NullMercureHub);

        return $hub;
    }

    /**
     * The round's stopwatch as stored - `startedAt` / `stoppedAt` relative to now
     */
    private static function setStopwatch(Connection $connection, null|string $status, null|string $startedAt, null|string $stoppedAt = null): void
    {
        $connection->executeStatement(
            'UPDATE competition_round SET stopwatch_status = :status, stopwatch_started_at = :startedAt, stopwatch_stopped_at = :stoppedAt WHERE id = :id',
            [
                'status' => $status,
                'startedAt' => $startedAt === null ? null : TestClock::now()->modify($startedAt)->format('Y-m-d H:i:s'),
                'stoppedAt' => $stoppedAt === null ? null : TestClock::now()->modify($stoppedAt)->format('Y-m-d H:i:s'),
                'id' => self::ROUND,
            ],
        );
    }

    private static function url(string $roundId): string
    {
        return '/en/online-rounds/' . $roundId . '/settings';
    }

    private function signedIn(string $playerId): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $playerId);

        return $browser;
    }

    /**
     * PLAYER_WITH_STRIPE organises the Online Test Cup with PLAYER_ADMIN (a maintainer) - no admin
     */
    private function makeOrganiser(KernelBrowser $browser): void
    {
        $this->connection($browser)->insert('competition_maintainer', ['competition_id' => self::COMPETITION, 'player_id' => self::ORGANISER]);
    }

    private function addRound(KernelBrowser $browser, string $roundId, string $name, string $category): void
    {
        $this->connection($browser)->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, category)
             VALUES (:id, :competition, :name, 45, " . TestClock::SQL_NOW . " + INTERVAL '30 days', :slug, :category)",
            ['id' => $roundId, 'competition' => self::COMPETITION, 'name' => $name, 'slug' => strtolower(str_replace(' ', '-', $name)), 'category' => $category],
        );
    }

    /**
     * @return null|array{string, string, string} detection, unfinished measure, missing-piece rule - null = no online timing
     */
    private function settings(string $roundId): null|array
    {
        $connection = self::getContainer()->get(Connection::class);
        $row = $connection->fetchAssociative(
            'SELECT detection_mode, unfinished_measure, missing_piece_rule FROM online_round WHERE round_id = :round',
            ['round' => $roundId],
        );

        if ($row === false) {
            return null;
        }

        /** @var array{detection_mode: string, unfinished_measure: string, missing_piece_rule: string} $row */
        return [$row['detection_mode'], $row['unfinished_measure'], $row['missing_piece_rule']];
    }

    /**
     * @return array{bool, bool} live video, participants see each other
     */
    private function videoSettings(string $roundId): array
    {
        $row = self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT video_enabled, participants_see_each_other FROM online_round WHERE round_id = :round',
            ['round' => $roundId],
        );
        self::assertIsArray($row);

        return [(bool) $row['video_enabled'], (bool) $row['participants_see_each_other']];
    }

    private function token(KernelBrowser $browser, string $participantId): null|string
    {
        $token = $this->connection($browser)->fetchOne('SELECT online_token FROM competition_participant WHERE id = :id', ['id' => $participantId]);

        return is_string($token) ? $token : null;
    }

    private function connection(KernelBrowser $browser): Connection
    {
        $connection = $browser->getContainer()->get(Connection::class);

        return $connection;
    }

    /**
     * @param array<string, string> $parameters
     */
    private function path(string $route, array $parameters): string
    {
        return self::getContainer()->get(UrlGeneratorInterface::class)->generate($route, $parameters + ['_locale' => 'en']);
    }
}
