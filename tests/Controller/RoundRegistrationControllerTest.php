<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Message\ChooseRegistrationRounds;
use SpeedPuzzling\Web\Message\DeleteCompetitionRound;
use SpeedPuzzling\Web\Message\ManageRoundRegistration;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\EventsPageFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\RoundChoiceSettings;
use SpeedPuzzling\Web\Value\RoundPlaces;
use SpeedPuzzling\Web\Value\RoundRegistrationAction;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * People choose their rounds through the pages (docs/features/competitions-management/registration.md "Per round") - the
 * rules themselves are RoundRegistrationTest's. WJPC 2024: two rounds ahead, some people listed; Nationals: one round.
 */
final class RoundRegistrationControllerTest extends WebTestCase
{
    private const string NATIONALS = CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024;
    private const string ROUND = CompetitionRoundFixture::ROUND_CZECH_FINAL;
    private const string CHOOSE = '/en/choose-rounds/' . self::NATIONALS;

    public function testAPlayerChoosesARoundSeesItOnTheEventAndGivesItBack(): void
    {
        $browser = self::createClient();
        $this->byRound(capacityOfRound: 5);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/events/czech-nationals-2024');
        self::assertSelectorTextContains('#registration', '1 round to choose from');
        self::assertSelectorTextSame('[data-registration-action].btn-primary', 'Choose your rounds');

        // The whole event is full: every choice is a waitlist, so the card says so and the button is white
        $event = self::getContainer()->get(Connection::class);
        $event->executeStatement('UPDATE competition SET capacity = 0 WHERE id = ?', [self::NATIONALS]);
        $browser->request('GET', '/en/events/czech-nationals-2024');
        self::assertSelectorTextContains('[data-registration-full]', 'on the waitlist of every round you choose');
        self::assertSelectorTextSame('[data-registration-action].btn-outline-secondary', 'Choose your rounds');
        $event->executeStatement('UPDATE competition SET capacity = NULL WHERE id = ?', [self::NATIONALS]);

        $browser->request('GET', '/en/join-event/' . self::NATIONALS);
        self::assertResponseRedirects(self::CHOOSE);

        $event->executeStatement('UPDATE competition SET registration_closes_at = :closes WHERE id = :id', ['closes' => TestClock::now()->modify('+1 day')->format('Y-m-d H:i:s'), 'id' => self::NATIONALS]);
        $crawler = $browser->request('GET', self::CHOOSE);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-registration-closes]', 'Registration closes');
        self::assertSelectorTextNotContains('.rr-bar', 'Registration closes');
        self::assertSelectorTextContains('[data-round-row="' . self::ROUND . '"]', '5 spots left');
        self::assertSame(0, $this->people(), 'Opening the page registers nobody');
        self::assertCount(1, $crawler->filter('.rr-tick[checked]'), 'The only round there is comes ticked');
        self::assertSelectorNotExists('[data-controller~="leave-question"]', 'A first choice asks nothing on the way out');

        // Nothing ticked: refused, told why
        $this->send($browser, $crawler, []);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-round-refusal]', 'at least one round');

        $this->send($browser, $crawler, ['rounds' => [self::ROUND]]);
        self::assertResponseRedirects('/en/events/czech-nationals-2024#registration', 303);
        $browser->followRedirect();
        self::assertSelectorTextContains('body', 'Saved. You have a spot in 1 round.');
        self::assertSelectorExists('#registration [data-my-round="reserved"]');

        $crawler = $browser->request('GET', self::CHOOSE);
        self::assertSelectorExists('[data-round-row="' . self::ROUND . '"] input[type="checkbox"][checked]');
        self::assertSelectorNotExists('[name="release_paid"]');
        self::assertStringContainsString('"adds":"Not saved yet: %rounds%"', (string) $crawler->filter('[data-controller="leave-question"]:not([data-leave-question-refused-value]) form')->attr('data-round-choice-texts-value'));

        // Paid after the page was opened: asked about, whatever the old page says yes to
        $database = self::getContainer()->get(Connection::class);
        $participantId = $database->fetchOne('SELECT id FROM competition_participant WHERE competition_id = ? AND player_id = ?', [self::NATIONALS, PlayerFixture::PLAYER_ADMIN]);
        self::assertIsString($participantId);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ManageRoundRegistration(self::NATIONALS, $participantId, RoundRegistrationAction::MarkPaid, self::ROUND));
        $crawler = $this->send($browser, $crawler, ['had' => [self::ROUND], 'release_paid' => '1']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[name="release_paid"]');
        self::assertSelectorExists('[data-leave-question-refused-value="true"] form [name="rounds[]"]', 'Not saved: leaving asks');

        // The card names it too, whatever else of theirs is still to be paid
        $database->executeStatement("INSERT INTO competition_round (id, competition_id, name, category, starts_at, minutes_limit) SELECT gen_uuid_v7(), competition_id, 'Second', category, starts_at, minutes_limit FROM competition_round WHERE id = ?", [self::ROUND]);
        $database->executeStatement("INSERT INTO competition_participant_round (id, participant_id, round_id) SELECT gen_uuid_v7(), ?, id FROM competition_round WHERE competition_id = ? AND name = 'Second'", [$participantId, self::NATIONALS]);
        $browser->request('GET', '/en/events/czech-nationals-2024');
        self::assertSelectorTextContains('#registration [data-my-round="reserved"]', 'Second');
        self::assertSelectorTextContains('#registration [data-registration-leave="paid"]', 'also what you paid for');
        self::assertSelectorCount(1, '#registration [data-registration-leave] input[name="paid[]"]');
        $database->executeStatement("DELETE FROM competition_participant_round WHERE participant_id = ? AND round_id <> ?", [$participantId, self::ROUND]);
        $database->executeStatement("DELETE FROM competition_round WHERE competition_id = ? AND name = 'Second'", [self::NATIONALS]);

        $this->send($browser, $crawler, ['had' => [self::ROUND], 'release_paid' => '1', 'paid' => [$crawler->filter('input[name="paid[]"]')->attr('value') ?? '']]);
        self::assertResponseRedirects();
        $browser->followRedirect();
        self::assertSelectorNotExists('#registration [data-my-round]');
    }

    public function testAForgedTokenAndAnEventWithoutTheChoiceChangeNothing(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', self::CHOOSE);
        self::assertResponseRedirects();
        $browser->request('GET', '/en/registrations-by-round/' . self::NATIONALS);
        self::assertResponseStatusCodeSame(404);

        $this->byRound();
        $browser->request('POST', self::CHOOSE, ['_token' => 'forged', 'rounds' => [self::ROUND]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->people());
    }

    public function testTheOrganiserSetsTheRoundsAndRunsThem(): void
    {
        $browser = self::createClient();
        $this->byRound(on: false);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $settings = '/en/manage-event-registration/' . self::NATIONALS;

        $crawler = $browser->request('GET', $settings);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href*="registrations-by-round"]');
        self::assertSelectorNotExists('[data-without-round]');
        $form = $crawler->filter('form.mng-switched')->form();
        $values = $form->getPhpValues();
        self::assertIsArray($values['competition_registration_form']);
        $values['competition_registration_form']['registrationByRound'] = '1';
        $values['round_places'] = [self::ROUND => '0'];
        $values['round_offered'] = [self::ROUND];
        $browser->request('POST', $settings, $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[name="round_places[' . self::ROUND . ']"].is-invalid');
        // Said once, at the round: the switch above is not what is wrong
        self::assertSelectorNotExists('[name="competition_registration_form[registrationByRound]"].is-invalid');
        self::assertSelectorTextContains('#round-places-error', 'Enter a number from 1 to');
        self::assertStringNotContainsString('The places of a round are a whole number', (string) $browser->getResponse()->getContent());

        $values['round_places'] = [self::ROUND => '1'];
        $browser->request('POST', $settings, $values);
        self::assertResponseRedirects();
        $browser->followRedirect();
        self::assertInputValueSame('round_places[' . self::ROUND . ']', '1');
        self::assertSelectorNotExists('[data-round-waits]');

        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new ChooseRegistrationRounds(self::NATIONALS, PlayerFixture::PLAYER_REGULAR, [self::ROUND]));
        $bus->dispatch(new ChooseRegistrationRounds(self::NATIONALS, PlayerFixture::PLAYER_WITH_FAVORITES, [self::ROUND]));

        $browser->request('GET', '/en/registrations-by-round/' . self::NATIONALS);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-registration-round="' . self::ROUND . '"]', '1 of 1 spots taken');
        // The bar has no colour for it, so it is a word
        self::assertSelectorTextSame('[data-registration-round="' . self::ROUND . '"] [data-round-full]', 'Full');
        self::assertSelectorTextContains('[data-registration-round="' . self::ROUND . '"]', 'One person waiting');

        $page = '/en/registrations-by-round/' . self::NATIONALS . '/' . self::ROUND;
        $crawler = $browser->request('GET', $page);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-round-waitlist] [data-round-person]'));
        // Full: a place over the limit is asked about first
        self::assertStringStartsWith('The round is full (1 of 1).', $crawler->filter('[data-round-waitlist] form')->attr('data-mng-confirm-text') ?? '');
        $browser->request('GET', $settings);
        self::assertSelectorTextContains('.rr-choice-off [data-round-waits="1"]', '1 wait for a round will end');
        self::assertSelectorTextContains('.mng-switched-off[data-registration-round-waits="1"]', '1 wait for a round will end');
        $browser->submit($crawler->filter('[data-round-placed] form')->form());
        self::assertResponseRedirects($page, 303);
        $crawler = $browser->followRedirect();
        self::assertSelectorTextContains('[data-round-placed]', 'Paid');
        $browser->submit($crawler->filter('[data-round-waitlist] form')->form());
        $crawler = $browser->followRedirect();
        self::assertCount(2, $crawler->filter('[data-round-placed] [data-round-person]'));

        // Here for the round, of the round's people
        $browser->request('GET', '/en/event-check-in/' . self::NATIONALS);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-check-in-round="' . self::ROUND . '"]');
        self::assertSelectorTextContains('[data-check-in-progress]', '0 of 2');

        // Somebody else's event stays closed
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $browser->request('GET', $page);
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * In, but in no round yet: a tick at the top would say they are done. The event's page and the series' next date have the
     * same button (event_parts/_registration_button.html.twig).
     */
    public function testNoTickBeforeTheFirstRound(): void
    {
        $browser = self::createClient();
        $edition = EventsPageFixture::EDITION_HARBOR_1;
        $participant = '018d0005-0000-0000-0000-0000000000e1';
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE competition SET registration_managed = true, registration_by_round = true WHERE id = ?', [$edition]);
        $database->insert('competition_participant', ['id' => $participant, 'name' => 'Example Puzzler', 'source' => 'imported', 'player_id' => PlayerFixture::PLAYER_REGULAR, 'competition_id' => $edition, 'registration_status' => 'reserved']);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $event = '/en/series/harbor-jigsaw-nights/session-1';

        $browser->request('GET', $event);
        self::assertSelectorTextSame('.ev-detail-actions .btn-primary[href="#registration"]', 'Registration');
        self::assertSelectorTextSame('#registration .btn-primary', 'Choose your rounds');
        $browser->request('GET', '/en/series/harbor-jigsaw-nights');
        self::assertSelectorTextSame('.ev-next-actions .btn-primary', 'Registration');

        // Closed: still no round, still no tick
        $database->executeStatement('UPDATE competition SET registration_closes_at = :closed WHERE id = :id', ['closed' => TestClock::now()->modify('-1 day')->format('Y-m-d H:i:s'), 'id' => $edition]);
        $browser->request('GET', $event);
        self::assertSelectorTextSame('.ev-detail-actions .btn-outline-secondary[href="#registration"]', 'Registration');

        $database->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id) VALUES (?, ?, ?)', ['018d0005-0000-0000-0000-0000000000e2', $participant, EventsPageFixture::ROUND_HARBOR_1]);
        $browser->request('GET', $event);
        self::assertSelectorTextSame('.ev-detail-actions .btn-outline-secondary[href="#registration"]', 'Registered');
        $browser->request('GET', '/en/series/harbor-jigsaw-nights');
        self::assertSelectorTextSame('.ev-next-actions .btn-outline-secondary', 'Registered');
        self::assertSelectorNotExists('.ev-next-actions .btn-primary');
    }

    /**
     * Coral means you can do it now: "Registration" waits in white before it opens and after it closed, at the top of the
     * event's page and on the series' next date
     */
    public function testRegistrationIsWhiteWhileNobodyCanRegister(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $edition = EventsPageFixture::EDITION_HARBOR_1;
        $database->executeStatement('UPDATE competition SET registration_managed = true WHERE id = ?', [$edition]);

        $yesterday = TestClock::now()->modify('-1 day')->format('Y-m-d H:i:s');
        $tomorrow = TestClock::now()->modify('+1 day')->format('Y-m-d H:i:s');

        $assertLook = static function (string $look, string $when, null|string $opens, null|string $closes) use ($browser, $database, $edition): void {
            $database->executeStatement('UPDATE competition SET registration_opens_at = ?, registration_closes_at = ? WHERE id = ?', [$opens, $closes, $edition]);

            foreach (['/en/series/harbor-jigsaw-nights/session-1' => '.ev-detail-actions', '/en/series/harbor-jigsaw-nights' => '.ev-next-actions'] as $page => $place) {
                $button = $browser->request('GET', $page)->filter($place . ' a[href$="#registration"]');
                self::assertSame(['btn ' . $look, 'Registration'], [$button->attr('class'), trim($button->text())], $when . ' - ' . $page);
            }
        };

        $assertLook('btn-outline-secondary', 'Not open yet', $tomorrow, null);
        $assertLook('btn-primary', 'Open', $yesterday, $tomorrow);
        $assertLook('btn-outline-secondary', 'Closed', null, $yesterday);

        // Open, but people choose their rounds and none is on offer: the event's page knows
        $database->executeStatement('UPDATE competition SET registration_by_round = true, registration_closes_at = NULL WHERE id = ?', [$edition]);
        $database->executeStatement('UPDATE competition_round SET registration_left_out = true WHERE competition_id = ?', [$edition]);
        $browser->request('GET', '/en/series/harbor-jigsaw-nights/session-1');
        self::assertSelectorExists('.ev-detail-actions .btn-outline-secondary[href="#registration"]');
    }

    /**
     * A long season shows its next two months: a wrong number in a later one opens it, what was typed elsewhere stays.
     */
    public function testARefusedNumberOfPlacesOpensItsMonth(): void
    {
        $browser = self::createClient();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $competition = $entityManager->find(Competition::class, self::NATIONALS);
        self::assertNotNull($competition);
        $rounds = [];
        for ($month = 3; $month <= 7; $month++) {
            $round = new CompetitionRound(Uuid::uuid7(), $competition, 'Example round ' . $month, 60, TestClock::now()->modify('first day of +' . $month . ' months'));
            $entityManager->persist($round);
            $rounds[] = $round->id->toString();
        }
        $entityManager->flush();
        $this->byRound(on: false);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $settings = '/en/manage-event-registration/' . self::NATIONALS;
        $last = $rounds[4];

        $crawler = $browser->request('GET', $settings);
        self::assertCount(1, $crawler->filter('details.fold:not([open]) [name="round_places[' . $last . ']"]'));
        $values = $crawler->filter('form.mng-switched')->form()->getPhpValues();
        self::assertIsArray($values['competition_registration_form']);
        $values['competition_registration_form']['registrationByRound'] = '1';
        $values['round_places'] = [$rounds[3] => '12', $last => '0'];
        $values['round_offered'] = $rounds;
        $crawler = $browser->request('POST', $settings, $values);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('0', $crawler->filter('details.fold[open] [name="round_places[' . $last . ']"].is-invalid')->attr('value'));
        self::assertSame('12', $crawler->filter('details.fold:not([open]) [name="round_places[' . $rounds[3] . ']"]')->attr('value'));
    }

    /**
     * The settings and the check-in of an event with divisions whose rounds do not exist yet
     */
    public function testAnEventWithDivisionsButNoRoundsKeepsWorking(): void
    {
        $browser = self::createClient();
        $this->byRound(on: true);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new DeleteCompetitionRound(self::ROUND, self::NATIONALS));
        self::getContainer()->get(Connection::class)->insert('competition_division', ['id' => '018d0005-0000-0000-0000-0000000000d1', 'competition_id' => self::NATIONALS, 'name' => 'Juniors', 'position' => 1, 'created_at' => '2026-01-01 10:00:00']);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $settings = '/en/manage-event-registration/' . self::NATIONALS;

        $browser->submit($browser->request('GET', $settings)->filter('form.mng-switched')->form());
        self::assertResponseRedirects();

        // It is on, so it can be switched off
        $crawler = $browser->request('GET', $settings);
        self::assertSelectorExists('#registration-rounds .rr-choice-input[checked]');
        $form = $crawler->filter('form.mng-switched')->form();
        $switch = $form->get('competition_registration_form[registrationByRound]');
        self::assertInstanceOf(ChoiceFormField::class, $switch);
        $switch->untick();
        $browser->submit($form);
        self::assertResponseRedirects();
        self::assertFalse(self::getContainer()->get(Connection::class)->fetchOne('SELECT registration_by_round FROM competition WHERE id = ?', [self::NATIONALS]));
        $browser->request('GET', $settings);
        self::assertSelectorNotExists('#registration-rounds');
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition SET registration_by_round = true WHERE id = ?', [self::NATIONALS]);

        // People are checked in by round: nobody to tap who would only be refused
        $browser->request('GET', '/en/event-check-in/' . self::NATIONALS);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.mng-empty', 'No rounds yet');
        self::assertSelectorNotExists('[data-check-in-progress]');
    }

    public function testAPageOpenedBeforeTheFirstDivisionIsStillSaved(): void
    {
        $browser = self::createClient();
        $this->byRound();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $settings = '/en/manage-event-registration/' . self::NATIONALS;
        $form = $browser->request('GET', $settings)->filter('form.mng-switched')->form();
        self::getContainer()->get(Connection::class)->insert('competition_division', ['id' => '018d0005-0000-0000-0000-0000000000d1', 'competition_id' => self::NATIONALS, 'name' => 'Juniors', 'position' => 1, 'created_at' => '2026-01-01 10:00:00']);

        $browser->submit($form);
        self::assertResponseRedirects();
    }

    public function testDeletingARoundPeopleChoseSaysWhoPaidAndAsksFirst(): void
    {
        $browser = self::createClient();
        $this->byRound(capacityOfRound: 1);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new ChooseRegistrationRounds(self::NATIONALS, PlayerFixture::PLAYER_REGULAR, [self::ROUND]));
        $bus->dispatch(new ChooseRegistrationRounds(self::NATIONALS, PlayerFixture::PLAYER_WITH_FAVORITES, [self::ROUND]));
        $participantId = self::getContainer()->get(Connection::class)->fetchOne('SELECT id FROM competition_participant WHERE competition_id = ? AND player_id = ?', [self::NATIONALS, PlayerFixture::PLAYER_REGULAR]);
        self::assertIsString($participantId);
        $bus->dispatch(new ManageRoundRegistration(self::NATIONALS, $participantId, RoundRegistrationAction::MarkPaid, self::ROUND));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('POST', '/en/delete-event-round/' . self::ROUND);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-confirm-registrations]', 'One person has a spot in this round.');
        self::assertSelectorTextContains('[data-confirm-registrations]', 'One of them has no other round');
        self::assertSelectorTextContains('[data-paid="1"]', 'One of them paid. The payment stays with them');

        // The yes is for the payments shown - one noted meanwhile asks again
        $browser->request('POST', '/en/delete-event-round/' . self::ROUND, ['confirm_registrations' => 'stale']);
        self::assertResponseStatusCodeSame(422);

        $form = $crawler->filter('form.mng-card--ask')->form();
        $form['confirm_registrations'] = $crawler->filter('input[name="confirm_registrations"]')->attr('value') ?? '';
        $browser->submit($form);
        self::assertResponseRedirects('/en/manage-event-rounds/' . self::NATIONALS);
        $database = self::getContainer()->get(Connection::class);
        self::assertSame(0, $database->fetchOne('SELECT COUNT(*) FROM competition_round WHERE id = ?', [self::ROUND]));
        self::assertSame(1, $database->fetchOne('SELECT COUNT(*) FROM competition_round_registration WHERE participant_id = ? AND round_id IS NULL AND paid_at IS NOT NULL', [$participantId]));
        self::assertSame(1, $this->people(), 'Whoever waited only for this round is off the event');
    }

    public function testTheSettingsSayWhoseRoundPaymentsTheEventCannotShow(): void
    {
        $browser = self::createClient();
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new ChangeCompetitionRegistrationSettings(CompetitionFixture::COMPETITION_WJPC_2024, true, null, null, null, 'Europe/Prague', null, null, new RoundChoiceSettings(true)));
        $rounds = [CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, CompetitionRoundFixture::ROUND_WJPC_FINAL];
        $bus->dispatch(new ChooseRegistrationRounds(CompetitionFixture::COMPETITION_WJPC_2024, PlayerFixture::PLAYER_WITH_FAVORITES, $rounds));
        $participantId = self::getContainer()->get(Connection::class)->fetchOne('SELECT id FROM competition_participant WHERE competition_id = ? AND player_id = ?', [CompetitionFixture::COMPETITION_WJPC_2024, PlayerFixture::PLAYER_WITH_FAVORITES]);
        self::assertIsString($participantId);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $settings = '/en/manage-event-registration/' . CompetitionFixture::COMPETITION_WJPC_2024;

        $browser->request('GET', $settings);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-partly-paid]');
        // Beside "Registration closes": who has a season would close it by mistake
        self::assertSelectorTextContains('[data-closes-later-rounds]', 'later rounds');

        $bus->dispatch(new ManageRoundRegistration(CompetitionFixture::COMPETITION_WJPC_2024, $participantId, RoundRegistrationAction::MarkPaid, $rounds[0]));
        $browser->request('GET', $settings);
        self::assertSelectorTextContains('[data-partly-paid="1"]', 'One person paid for only some of their rounds.');
    }

    public function testNotOnTheListLeadsToARegistrationOfTheirOwn(): void
    {
        $browser = self::createClient();
        $this->byRound();
        $database = self::getContainer()->get(Connection::class);

        foreach (['b1' => PlayerFixture::PLAYER_ADMIN, 'b2' => null] as $end => $playerId) {
            $database->insert('competition_participant', ['id' => '018d0005-0000-0000-0000-0000000000' . $end, 'competition_id' => self::NATIONALS, 'name' => 'Robin ' . $end, 'source' => 'imported', 'player_id' => $playerId, 'connected_at' => $playerId !== null ? '2026-01-01 10:00:00' : null]);
        }

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', '/en/join-event/' . self::NATIONALS);
        self::assertResponseIsSuccessful();
        $crawler = $browser->click($crawler->filter('[data-choose-rounds]')->link());
        self::assertSelectorExists('[data-not-on-list]');
        self::assertSame(2, $this->people(), 'Opening the page changes nothing');

        $browser->submit($crawler->filter('.rr-page form')->form(['rounds[0]' => self::ROUND]));
        self::assertResponseRedirects();
        self::assertSame(3, $this->people());
        self::assertNull($database->fetchOne("SELECT player_id FROM competition_participant WHERE id = '018d0005-0000-0000-0000-0000000000b1'"));
    }

    /**
     * "Change name" where a round of theirs is paid: the page asks for the yes the claim needs - on a name of the organiser's
     * list too, and after the choice was switched off
     */
    public function testChangingTheNameAsksAboutAPaidRoundWhoseverTheRowIs(): void
    {
        $browser = self::createClient();
        $this->byRound();
        $database = self::getContainer()->get(Connection::class);
        $bus = self::getContainer()->get(MessageBusInterface::class);

        foreach (['b1' => PlayerFixture::PLAYER_ADMIN, 'b2' => null, 'b3' => null] as $end => $playerId) {
            $database->insert('competition_participant', ['id' => '018d0005-0000-0000-0000-0000000000' . $end, 'competition_id' => self::NATIONALS, 'name' => 'Robin ' . $end, 'source' => 'imported', 'player_id' => $playerId, 'connected_at' => $playerId !== null ? '2026-01-01 10:00:00' : null]);
        }

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $join = '/en/join-event/' . self::NATIONALS;
        $browser->request('GET', $join);
        self::assertSelectorNotExists('[name="release_paid"]');

        $bus->dispatch(new ChooseRegistrationRounds(self::NATIONALS, PlayerFixture::PLAYER_ADMIN, [self::ROUND]));
        $bus->dispatch(new ManageRoundRegistration(self::NATIONALS, '018d0005-0000-0000-0000-0000000000b1', RoundRegistrationAction::MarkPaid, self::ROUND));
        $crawler = $browser->request('GET', $join);
        self::assertSelectorTextContains('[data-registration-release="paid"]', 'You paid for a round you chose yourself');
        $form = $crawler->filter('select[name="participant_id"]')->closest('form')?->form() ?? self::fail('No form');
        $form['participant_id'] = '018d0005-0000-0000-0000-0000000000b2';
        $browser->submit($form);
        // The page again with the name they picked: it says what taking over this one means
        self::assertResponseRedirects($join . '?participant=018d0005-0000-0000-0000-0000000000b2', 303);
        $form['release_paid'] = '1';
        $browser->submit($form);
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $database->fetchOne("SELECT player_id FROM competition_participant WHERE id = '018d0005-0000-0000-0000-0000000000b2'"));
        self::assertSame(0, $database->fetchOne("SELECT COUNT(*) FROM competition_participant_round WHERE participant_id = '018d0005-0000-0000-0000-0000000000b1'"));

        // Their own registration, one round paid and one not, and the choice switched off: the event calls it reserved
        $own = '018d0005-0000-0000-0000-0000000000b4';
        $database->executeStatement("UPDATE competition_participant SET player_id = NULL, connected_at = NULL WHERE id = '018d0005-0000-0000-0000-0000000000b2'");
        $database->insert('competition_participant', ['id' => $own, 'competition_id' => self::NATIONALS, 'name' => 'Admin', 'source' => 'self_joined', 'player_id' => PlayerFixture::PLAYER_ADMIN, 'connected_at' => '2026-01-01 10:00:00', 'registration_status' => 'reserved', 'registered_at' => '2026-01-01 10:00:00']);
        $database->insert('competition_round_registration', ['id' => '018d0005-0000-0000-0000-0000000000f1', 'participant_id' => $own, 'round_id' => self::ROUND, 'registered_at' => '2026-01-01 10:00:00', 'paid_at' => '2026-01-02 10:00:00']);
        $this->byRound(on: false);
        $database->update('competition_participant', ['registration_status' => 'reserved', 'paid_at' => null], ['id' => $own]);
        $crawler = $browser->request('GET', $join);
        self::assertSelectorTextContains('[data-registration-release="paid"]', 'You paid for your own registration');
        $form = $crawler->filter('select[name="participant_id"]')->closest('form')?->form() ?? self::fail('No form');
        $form['participant_id'] = '018d0005-0000-0000-0000-0000000000b3';
        $form['release_paid'] = '1';
        $browser->submit($form);
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $database->fetchOne("SELECT player_id FROM competition_participant WHERE id = '018d0005-0000-0000-0000-0000000000b3'"));
    }

    private function byRound(null|int $capacityOfRound = null, bool $on = true): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ChangeCompetitionRegistrationSettings(
            competitionId: self::NATIONALS,
            registrationManaged: true,
            capacity: null,
            registrationOpensAt: null,
            registrationClosesAt: null,
            timezone: 'Europe/Prague',
            entryFeeText: null,
            paymentInstructions: null,
            roundChoice: new RoundChoiceSettings($on, places: [new RoundPlaces(self::ROUND, $capacityOfRound, false)]),
        ));
    }

    /**
     * @param array<string, string|list<string>> $values
     */
    private function send(KernelBrowser $browser, Crawler $page, array $values): Crawler
    {
        return $browser->request('POST', self::CHOOSE, ['_token' => (string) $page->filter('.rr-page input[name="_token"]')->attr('value')] + $values);
    }

    private function people(): mixed
    {
        return self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM competition_participant WHERE competition_id = ? AND deleted_at IS NULL', [self::NATIONALS]);
    }
}
