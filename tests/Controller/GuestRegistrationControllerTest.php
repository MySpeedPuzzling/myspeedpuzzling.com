<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\NewsletterSubscribeController;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OneThingPageAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\TurnstileHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\RegistrationDivisionQuestion;
use SpeedPuzzling\Web\Value\RoundChoiceSettings;
use SpeedPuzzling\Web\Value\RoundPlaces;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Registering without an account through the pages (docs/features/competitions-management/registration.md "Without an
 * account") - the rules themselves are GuestRegistrationTest's.
 */
final class GuestRegistrationControllerTest extends WebTestCase
{
    use OneThingPageAssertions;

    private const string EVENT = CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024;
    private const string ROUND = CompetitionRoundFixture::ROUND_CZECH_FINAL;
    private const string EVENT_PAGE = '/en/events/czech-nationals-2024';
    private const string FORM = '/en/register-without-account/' . self::EVENT;

    private int $mailsAsked = 0;

    public function testAVisitorRegistersConfirmsChangesAndCancels(): void
    {
        $browser = self::createClient();
        $this->settings(byRound: true);
        $this->forgetMailsTo('first@example.com');

        $crawler = $browser->request('GET', self::EVENT_PAGE);
        $crawler = $browser->click($crawler->filter('[data-guest-registration]')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.gr-next', '24 hours');

        // Everything to correct at once, each with a link to its field; what was typed stays
        $crawler = $this->send($browser, $crawler, ['name' => 'www.example.com', 'email' => 'robin <b>']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[data-registration-mistakes="3"][autofocus]');
        $fields = $crawler->filter('[data-registration-mistakes] a')->each(static fn (Crawler $link): string => (string) $link->attr('href'));
        self::assertSame(['#guest-name', '#guest-email', '#guest-rounds'], $fields);
        // Turbo would load the page anew for a link within it, and what was typed would be gone
        self::assertCount(3, $crawler->filter('[data-registration-mistakes] a[data-turbo="false"]'));
        self::assertCount(0, $crawler->filter('.gr-page a[href^="#"]:not([data-turbo="false"])'));
        self::assertCount(3, $crawler->filter(implode(', ', $fields)));
        self::assertCount(2, $crawler->filter('#guest-name[aria-invalid="true"], #guest-email[aria-invalid="true"]'));
        self::assertSelectorExists('[data-guest-error="rounds"]');
        self::assertInputValueSame('name', 'www.example.com');
        self::assertInputValueSame('email', 'robin <b>');
        $this->assertMailsSince(0);

        $this->send($browser, $crawler, ['name' => 'Robin Reed', 'email' => 'first@example.com', 'rounds' => [self::ROUND]]);
        self::assertResponseRedirects(self::FORM, 303);
        $this->assertMailsSince(1);
        $browser->followRedirect();
        self::assertSelectorTextContains('[data-guest-registration-sent]', 'first@example.com');
        // A phone loads the tab again after the visit to the mail app
        $browser->request('GET', self::FORM);
        self::assertSelectorTextContains('[data-guest-registration-sent]', 'first@example.com');
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));

        // Opening the link - a mail scanner does it too - changes nothing, and nothing keeps or indexes the page
        $link = '/en/registration/' . $this->token('first@example.com');
        $crawler = $browser->request('GET', $link);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-guest-registration-state="pending"] [data-guest-not-yet]');
        self::assertSame(0, $this->people());
        self::assertResponseHeaderSame('Referrer-Policy', 'same-origin');
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex, nofollow');
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));

        $browser->submit($crawler->filter('[data-guest-confirm]')->form());
        self::assertResponseRedirects($link, 303);
        $crawler = $browser->followRedirect();
        self::assertSelectorExists('[data-guest-registration-state="registered"] [data-my-round="reserved"]');
        self::assertSelectorExists('[data-guest-status="registered"]');
        self::assertSelectorExists('[data-guest-connect]');
        self::assertSame(1, $this->people());

        // Nobody waits for an e-mail in this browser any more: the next one at it finds an empty form
        $browser->request('GET', self::FORM);
        self::assertInputValueSame('email', '');
        self::assertInputValueSame('name', '');

        // A name that is none stays in its field, with why beside it
        $person = $crawler->filter('[data-testid="guest-change-person"] form');
        $browser->submit($person->form(['name' => 'robin@example.com']));
        self::assertResponseStatusCodeSame(422);
        self::assertInputValueSame('name', 'robin@example.com');
        self::assertSelectorExists('[data-testid="guest-change-person"][open] #guest-name-error');

        // Corrected by the organiser while the page is open: a new country does not bring the old name back
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE competition_participant SET name = 'Robin R. Reed' WHERE name = 'Robin Reed' AND competition_id = ?", [self::EVENT]);
        $browser->submit($person->form(['country' => 'us']));
        self::assertResponseRedirects($link, 303);
        $crawler = $browser->followRedirect();
        self::assertSelectorTextContains('[data-guest-name]', 'Robin R. Reed');
        self::assertSelectorExists('[data-guest-name] .fi-us');

        $browser->submit($crawler->filter('[data-testid="guest-change-person"] form')->form(['name' => 'Robin Reedman', 'country' => 'ca']));
        self::assertResponseRedirects($link, 303);
        $crawler = $browser->followRedirect();
        self::assertSelectorTextContains('[data-guest-name]', 'Robin Reedman');

        // ... and "Send it again" of the tab still open leads there too, instead of to mistakes in a form nobody filled in
        foreach (['again', 'other'] as $action) {
            $browser->request('POST', self::FORM, ['action' => $action, '_token' => $crawler->filter('input[name="_token"]')->attr('value')]);
            self::assertResponseRedirects(self::FORM, 303);
        }

        // Never the address in public
        self::assertStringNotContainsString('first@example.com', (string) $browser->request('GET', self::EVENT_PAGE)->html());

        // A name the organiser wrote stands in the way of no round
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE competition_participant SET name = 'Robin @ Club' WHERE competition_id = ? AND deleted_at IS NULL", [self::EVENT]);
        $rounds = ['_token' => $crawler->filter('[data-testid="guest-change-rounds"] input[name="_token"]')->attr('value'), 'action' => 'rounds', 'had' => [self::ROUND]];
        $browser->request('POST', $link, [...$rounds, 'rounds' => [self::ROUND]]);
        self::assertResponseRedirects($link, 303);
        self::assertSame('Robin @ Club', self::getContainer()->get(Connection::class)->fetchOne('SELECT name FROM competition_participant WHERE competition_id = ? AND deleted_at IS NULL', [self::EVENT]));

        // The last round given back ends the registration: only with a yes to that, also without JavaScript
        $browser->request('POST', $link, $rounds);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[data-guest-refusal]');
        self::assertSelectorExists('[data-testid="guest-change-rounds"][open] [name="ends"]');
        self::assertSelectorNotExists('[data-testid="guest-change-rounds"] [name="rounds[]"][checked]');
        self::assertSame(1, $this->people());
        $browser->request('POST', $link, [...$rounds, 'ends' => '1']);
        self::assertResponseRedirects(self::EVENT_PAGE, 303);
        self::assertSame(0, $this->people());
        $browser->request('GET', $link);
        self::assertResponseStatusCodeSame(404);
        self::assertSelectorExists('[data-guest-registration-state="not_valid"] a[href="/en/events"]');
    }

    /**
     * The button of the e-mail to somebody who registered again for one more round
     */
    public function testTheLinkOfTheEmailOpensTheRoundsWithTheNewOneTickedAndOnlySavingAddsIt(): void
    {
        $browser = self::createClient();
        $this->settings(byRound: true);
        $this->forgetMailsTo('more@example.com');
        $database = self::getContainer()->get(Connection::class);
        $second = Uuid::uuid7()->toString();
        $database->executeStatement("INSERT INTO competition_round (id, competition_id, name, category, starts_at, minutes_limit) SELECT ?, competition_id, 'Second', category, starts_at, minutes_limit FROM competition_round WHERE id = ?", [$second, self::ROUND]);

        $form = $this->form($browser);
        self::assertSelectorTextContains('[data-guest-been-here]', 'Registered here before?');
        $this->send($browser, $form, ['name' => 'Robin Reed', 'email' => 'more@example.com', 'rounds' => [self::ROUND]]);
        $link = '/en/registration/' . $this->token('more@example.com');

        // Not confirmed yet: there is nothing to tick
        $crawler = $browser->request('GET', $link . '?ticked=' . $second);
        self::assertResponseIsSuccessful();
        $browser->submit($crawler->filter('[data-guest-confirm]')->form());

        $browser->request('GET', $link);
        self::assertSelectorTextContains('#change-rounds:not([open]) summary', 'Add or change rounds');

        $crawler = $browser->request('GET', $link . '?ticked=' . $second . '.' . Uuid::uuid7()->toString());
        self::assertSelectorExists('#change-rounds[open]');
        $rounds = $crawler->filter('#change-rounds form');
        self::assertEqualsCanonicalizing([self::ROUND, $second], $rounds->filter('.rr-tick[checked]')->extract(['value']));
        self::assertSame([self::ROUND], $rounds->filter('[name="had[]"]')->extract(['value']));
        self::assertStringContainsString('"adds":"Not saved yet: %rounds%"', (string) $rounds->filter('form')->attr('data-round-choice-texts-value'), 'The bar says that the tick is not enough');
        self::assertCount(1, $crawler->filter('[data-controller="leave-question"]:not([data-leave-question-refused-value]) form [name="rounds[]"][value="' . $second . '"]'), 'Leaving asks only about a tick of their own');
        $roundsOfThem = static fn (): array => $database->fetchFirstColumn('SELECT r.round_id FROM competition_participant_round r JOIN guest_registration g ON g.participant_id = r.participant_id WHERE g.email = ?', ['more@example.com']);
        self::assertSame([self::ROUND], $roundsOfThem(), 'Opening it adds nothing');

        $browser->submit($rounds->form());
        self::assertResponseRedirects($link, 303);
        self::assertEqualsCanonicalizing([self::ROUND, $second], $roundsOfThem());

        // Theirs now, and there is no other one: nothing to open, nothing to add
        $browser->request('GET', $link . '?ticked=' . $second);
        self::assertSelectorTextSame('#change-rounds:not([open]) .fold-title', 'Change rounds');

        // Closed: a round that cannot be added is not ticked
        $database->executeStatement('DELETE FROM competition_participant_round WHERE round_id = ?', [$second]);
        $database->executeStatement('UPDATE competition SET registration_closes_at = ? WHERE id = ?', [TestClock::now()->modify('-1 day')->format('Y-m-d H:i:s'), self::EVENT]);
        $crawler = $browser->request('GET', $link . '?ticked=' . $second);
        self::assertSelectorExists('#change-rounds:not([open])');
        self::assertSame([self::ROUND], $crawler->filter('#change-rounds .rr-tick[checked]')->extract(['value']));
    }

    /**
     * What they asked for is not offered any more, or not enough: the form again, beginning with what they gave
     */
    public function testWhatCanNoLongerBeConfirmedIsChosenAgain(): void
    {
        $browser = self::createClient();
        $this->settings(byRound: true);
        $this->forgetMailsTo('again@example.com');
        $this->send($browser, $this->form($browser), ['name' => 'Robin Reed', 'email' => 'again@example.com', 'country' => 'ca', 'rounds' => [self::ROUND]]);
        $link = '/en/registration/' . $this->token('again@example.com');

        // A question asked only since then: the page cannot ask it, the form does
        $this->settings(byRound: true, divisionQuestion: RegistrationDivisionQuestion::Required);
        $database = self::getContainer()->get(Connection::class);
        $division = Uuid::uuid7()->toString();
        $database->insert('competition_division', ['id' => $division, 'competition_id' => self::EVENT, 'name' => 'Juniors', 'position' => 1, 'created_at' => '2024-01-01 00:00:00']);
        $database->insert('competition_round_division', ['id' => Uuid::uuid7()->toString(), 'round_id' => self::ROUND, 'division_id' => $division]);
        $browser->submit($browser->request('GET', $link)->filter('[data-guest-confirm]')->form());
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[data-guest-again]');

        $this->settings(byRound: true, leftOut: true);
        $crawler = $browser->request('GET', $link);
        self::assertSelectorExists('[data-guest-nothing-left]');
        self::assertSelectorNotExists('[data-guest-confirm]');
        $this->settings(byRound: true);
        $browser->submit($crawler->filter('[data-guest-again]')->form());
        self::assertResponseRedirects(self::FORM, 303);
        $browser->followRedirect();
        self::assertInputValueSame('name', 'Robin Reed');
        self::assertInputValueSame('email', '');
        self::assertSelectorExists('#guest-country option[value="ca"][selected]');
        self::assertSelectorExists('[name="rounds[]"][value="' . self::ROUND . '"][checked]');

        // Without the division: said beside its field, like every other mistake
        $this->send($browser, $browser->getCrawler(), ['name' => 'Robin Reed', 'email' => 'again@example.com', 'rounds' => [self::ROUND]]);
        self::assertResponseRedirects(self::FORM, 303);
        $this->settings(byRound: true, divisionQuestion: RegistrationDivisionQuestion::Required);
        $this->send($browser, $this->form($browser), ['name' => 'Robin Reed', 'email' => 'again@example.com', 'rounds' => [self::ROUND]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[data-registration-mistakes="1"] a[href="#round-division"]');
        self::assertSelectorExists('#round-division[aria-invalid="true"] ~ #round-division-error');

        // Once - the next one at a shared computer begins with an empty form
        $browser->request('GET', self::FORM);
        self::assertInputValueSame('name', '');
        self::assertSame(0, $this->people());
    }

    /**
     * New, asked for already, registered already, one of too many: the same answer to whoever asks
     */
    public function testTheAnswerNeverSaysWhetherTheAddressIsRegistered(): void
    {
        $browser = self::createClient();
        $this->settings();
        $this->forgetMailsTo('same@example.com');
        $answers = [];

        foreach (['new', 'asked', 'registered'] as $state) {
            $this->send($browser, $this->form($browser), ['name' => 'Robin Reed', 'email' => 'same@example.com']);
            self::assertResponseRedirects(self::FORM, 303);
            $this->assertMailsSince(1);
            $answers[$state] = preg_replace('/name="_token" value="[^"]*"/', '', $browser->followRedirect()->filter('[data-guest-registration-sent]')->html());

            if ($state === 'asked') {
                $crawler = $browser->request('GET', '/en/registration/' . $this->token('same@example.com'));
                $browser->submit($crawler->filter('[data-guest-confirm]')->form());
                self::assertResponseRedirects();
                $this->assertMailsSince(1);
            }
        }

        self::assertCount(1, array_unique($answers));
        self::assertSame(1, $this->people());
    }

    public function testARobotAForgedFormAndAFloodSendNothing(): void
    {
        $browser = self::createClient();
        $this->settings();
        $this->forgetMailsTo('flood@example.com');
        $person = ['name' => 'Robin Reed', 'email' => 'flood@example.com'];

        // The robot is answered like everybody else, also when it asks once more
        $this->send($browser, $this->form($browser), [...$person, NewsletterSubscribeController::HONEYPOT_FIELD => 'https://example.com']);
        self::assertResponseRedirects(self::FORM, 303);
        $browser->submit($browser->followRedirect()->filter('[data-guest-registration-sent] button[value="again"]')->form());
        self::assertResponseRedirects(self::FORM, 303);
        $this->assertMailsSince(0);

        // "Use another address" begins with everything but the address
        $crawler = $this->form($browser);
        self::assertInputValueSame('name', 'Robin Reed');
        self::assertInputValueSame('email', '');

        $browser->request('POST', self::FORM, [...$person, '_token' => 'forged']);
        self::assertResponseStatusCodeSame(422);
        $this->assertMailsSince(0);

        // The check of another form does not count here
        $this->send($browser, $crawler, [...$person, 'cf-turnstile-response' => TurnstileHttpMock::PASSING_JOIN_TOKEN]);
        self::assertResponseStatusCodeSame(422);
        $this->assertMailsSince(0);

        $this->send($browser, $crawler, $person);
        $this->assertMailsSince(1);
        $crawler = $browser->followRedirect();

        // "Send it again" and "Use another address" by a forged form: neither sends nor forgets
        foreach (['again', 'other'] as $action) {
            $browser->request('POST', self::FORM, ['action' => $action, '_token' => 'forged']);
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorTextContains('[data-guest-registration-sent]', 'flood@example.com');
            self::assertSelectorExists('[data-guest-refusal]');
        }

        $this->assertMailsSince(0);
        $again = $crawler->filter('[data-guest-registration-sent] button[value="again"]')->form();

        // One tap each - and the sixth of the day is not said: it would tell that somebody asked for the address before
        for ($mail = 2; $mail <= 6; $mail++) {
            $browser->submit($again);
            self::assertResponseRedirects(self::FORM, 303);
            $this->assertMailsSince($mail <= 5 ? 1 : 0);
            $browser->followRedirect();
            self::assertSelectorTextContains('[data-guest-registration-sent]', 'flood@example.com');
        }
    }

    /**
     * From one connection and at one event only so much in ten minutes - whatever the addresses are
     */
    public function testOneConnectionAndOneEventAskOnlySoOften(): void
    {
        $browser = self::createClient(server: ['REMOTE_ADDR' => '198.51.100.77']);
        $this->settings();
        $this->forgetMailsTo('limit@example.com');
        $person = ['name' => 'Robin Reed', 'email' => 'limit@example.com'];
        $connection = self::getContainer()->get('limiter.guest_registration_ip')->create('198.51.100.77');
        $event = self::getContainer()->get('limiter.guest_registration_event')->create(self::EVENT);
        $crawler = $this->form($browser);

        try {
            foreach ([$connection, $event] as $limiter) {
                $connection->reset();
                $event->reset();
                $limiter->consume($limiter->consume(0)->getRemainingTokens());

                $this->send($browser, $crawler, $person);
                self::assertResponseStatusCodeSame(422);
                self::assertSelectorExists('[data-guest-error="form"]');
                self::assertInputValueSame('email', 'limit@example.com');
                $this->assertMailsSince(0);
            }

            $connection->reset();
            $event->reset();
            $this->send($browser, $crawler, $person);
            $this->assertMailsSince(1);
            $crawler = $browser->followRedirect();

            // Asked once more counts like the form
            $connection->consume($connection->consume(0)->getRemainingTokens());
            $browser->submit($crawler->filter('[data-guest-registration-sent] button[value="again"]')->form());
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorExists('[data-guest-refusal]');
            $this->assertMailsSince(0);
        } finally {
            // They outlive a test
            $connection->reset();
            $event->reset();
        }
    }

    public function testOnlyWhereItIsAllowedAndForNobodySignedIn(): void
    {
        $browser = self::createClient();
        $this->settings(withoutAccount: false);
        $browser->request('GET', self::EVENT_PAGE);
        self::assertSelectorNotExists('[data-guest-registration]');
        $browser->request('GET', self::FORM);
        self::assertResponseRedirects(self::EVENT_PAGE . '#registration');

        // A link that never existed names nothing
        $browser->request('GET', '/en/registration/NoSuchRegistrationHere');
        self::assertResponseStatusCodeSame(404);
        self::assertSaysOneThing($browser->getCrawler(), 'guest-registration-not-valid', 'Your registration', '/en/events');

        // An event hidden from the public answers as one that does not exist, its links too
        $this->settings();
        $this->forgetMailsTo('hidden@example.com');
        $this->send($browser, $this->form($browser), ['name' => 'Robin Reed', 'email' => 'hidden@example.com']);
        $link = '/en/registration/' . $this->token('hidden@example.com');
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition SET is_draft = true WHERE id = ?', [self::EVENT]);
        $browser->request('GET', self::FORM);
        self::assertResponseStatusCodeSame(404);
        $crawler = $browser->request('GET', $link);
        self::assertResponseStatusCodeSame(404);
        self::assertStringNotContainsString('Robin', $crawler->html());
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition SET is_draft = false WHERE id = ?', [self::EVENT]);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $browser->request('GET', self::FORM);
        self::assertResponseRedirects('/en/join-event/' . self::EVENT);
    }

    /**
     * The session goes on with whoever signs in - the name and address typed before that do not
     */
    public function testSigningInForgetsWhatWasTypedWithoutAnAccount(): void
    {
        $browser = self::createClient();
        $this->settings();
        $this->forgetMailsTo('shared@example.com');
        $this->send($browser, $this->form($browser), ['name' => 'Robin Reed', 'email' => 'shared@example.com']);
        $browser->followRedirect();
        self::assertSelectorTextContains('[data-guest-registration-sent]', 'shared@example.com');
        $session = $browser->getRequest()->getSession();
        self::assertStringNotContainsString('shared@example.com', (string) json_encode($session->all()));
        $key = $session->get('guest_registration_memo');
        self::assertIsString($key);
        $remembered = 'sent_' . $key . '_' . self::EVENT;
        $cache = self::getContainer()->get('guest_registration_memo_cache');
        self::assertTrue($cache->hasItem($remembered));

        $account = new UserAccount(Uuid::uuid7(), 'msp|shared-computer', 'account@example.com', TestClock::now());
        $account->changePassword(password_hash('shared-computer-password', PASSWORD_ARGON2ID));
        self::getContainer()->get(EntityManagerInterface::class)->persist($account);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $browser->request('POST', '/login', ['email' => 'account@example.com', 'password' => 'shared-computer-password', '_csrf_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects();

        self::assertFalse($browser->getRequest()->getSession()->has('guest_registration_memo'));
        self::assertFalse($cache->hasItem($remembered));
    }

    /**
     * Switched off meanwhile: the link says so instead of offering what would be refused. What was typed is only text on it
     */
    public function testALinkWaitingForItsConfirmationWhileTheSwitchIsOff(): void
    {
        $browser = self::createClient();
        $this->settings();
        $this->forgetMailsTo('zoe@example.com');
        $name = 'Zoe "Q" <img src=x onerror=alert(1)>';
        $this->send($browser, $this->form($browser), ['name' => $name, 'email' => 'zoe@example.com']);
        $link = '/en/registration/' . $this->token('zoe@example.com');

        $this->settings(withoutAccount: false);
        $browser->request('GET', $link);
        self::assertSelectorExists('[data-guest-not-offered]');
        self::assertSelectorExists('a[href^="/en/join-event/' . self::EVENT . '"]');
        self::assertSelectorNotExists('[data-guest-confirm]');
        // It deletes at once: asks first, in the apps too
        self::assertSelectorExists('form[data-turbo-confirm^="Delete this request? "][data-native-confirm-button="Delete"][data-native-confirm-style="destructive"] [data-guest-forget]');

        $this->settings();
        $browser->submit($browser->request('GET', $link)->filter('[data-guest-confirm]')->form());
        self::assertResponseRedirects($link, 303);
        $browser->followRedirect();
        self::assertSelectorTextContains('[data-guest-name]', $name);
        self::assertInputValueSame('name', $name);
        self::assertSelectorNotExists('img[src=x]');

        $browser->submit($browser->request('GET', $link)->filter('[data-testid="guest-change-cancel"] button[value="cancel"]')->form());
        self::assertResponseRedirects(self::EVENT_PAGE);
        self::assertSame(0, $this->people());
    }

    /**
     * Their account's verified address made it: offered, never connected by itself
     */
    public function testAnAccountIsOfferedItsOwnRegistrationByAVerifiedAddressOnly(): void
    {
        $browser = self::createClient();
        $this->settings();
        $database = self::getContainer()->get(Connection::class);
        $email = $database->fetchOne('SELECT ua.email FROM user_account ua INNER JOIN player p ON p.user_id = ua.user_id WHERE p.id = ?', [PlayerFixture::PLAYER_REGULAR]);
        self::assertIsString($email);
        $this->forgetMailsTo(strtolower($email));
        $this->send($browser, $this->form($browser), ['name' => 'Robin Reed', 'email' => $email]);
        $crawler = $browser->request('GET', '/en/registration/' . $this->token($email));
        $browser->submit($crawler->filter('[data-guest-confirm]')->form());

        $database->executeStatement('UPDATE user_account SET email_verified_at = NULL WHERE email = ?', [$email]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', self::EVENT_PAGE);
        self::assertSelectorNotExists('[data-own-guest-registration]');

        $database->executeStatement('UPDATE user_account SET email_verified_at = ' . TestClock::SQL_NOW . ' WHERE email = ?', [$email]);
        $crawler = $browser->request('GET', self::EVENT_PAGE);
        self::assertSelectorTextContains('[data-own-guest-registration]', 'Robin Reed');
        self::assertStringContainsString('/en/claim/', (string) $crawler->filter('[data-own-guest-registration] a')->attr('href'));
        self::assertNull($database->fetchOne('SELECT player_id FROM competition_participant WHERE competition_id = ?', [self::EVENT]));

        // Connecting comes first, registering once more is the quiet way
        self::assertCount(1, $crawler->filter('[data-own-guest-registration] ~ [data-own-guest-else] ~ [data-registration-action].btn-outline-secondary'));
        self::assertSelectorNotExists('[data-registration-action].btn-primary');
    }

    public function testTheOrganiserSwitchesItOn(): void
    {
        $browser = self::createClient();
        $this->settings(withoutAccount: false);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $settings = '/en/manage-event-registration/' . self::EVENT;
        $crawler = $browser->request('GET', $settings);
        self::assertCount(1, $crawler->filter('form.mng-switched .mng-switch-input'), 'A second page switch, off as this one starts, hides all sections of the form');
        $form = $crawler->filter('form.mng-switched')->form();
        self::assertArrayNotHasKey('withoutAccount', (array) ($form->getPhpValues()['competition_registration_form'] ?? []));

        $browser->submit($form, ['competition_registration_form[withoutAccount]' => '1']);
        self::assertResponseRedirects();
        $browser->followRedirect();
        self::assertSelectorExists('[name="competition_registration_form[withoutAccount]"][checked]');
        self::assertSelectorNotExists('[data-guest-needs-date]');
        $browser->restart();
        $browser->request('GET', self::EVENT_PAGE);
        self::assertSelectorExists('[data-guest-registration]');

        // Without a date nothing would ever delete the addresses: not offered, and the organiser reads why
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition SET date_from = NULL, date_to = NULL WHERE id = ?', [self::EVENT]);
        $browser->request('GET', self::EVENT_PAGE);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-guest-registration]');
        $browser->request('GET', self::FORM);
        self::assertResponseRedirects(self::EVENT_PAGE . '#registration');
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', $settings);
        self::assertSelectorExists('[data-guest-needs-date] a[href*="' . self::EVENT . '"]');
    }

    /** Mails since the last question - the kernel, and so the log of mails, is kept between the requests */
    private function assertMailsSince(int $expected): void
    {
        $sent = count(array_filter(self::getMailerEvents(), static fn (MessageEvent $event): bool => $event->isQueued()));
        self::assertSame($expected, $sent - $this->mailsAsked);
        $this->mailsAsked = $sent;
    }

    /** The empty form - past "Check your e-mail" of this browser */
    private function form(KernelBrowser $browser): Crawler
    {
        $crawler = $browser->request('GET', self::FORM);
        $sent = $crawler->filter('[data-guest-registration-sent] button[value="other"]');

        if ($sent->count() === 0) {
            return $crawler;
        }

        $browser->submit($sent->form());

        return $browser->followRedirect();
    }

    private function settings(
        bool $withoutAccount = true,
        bool $byRound = false,
        bool $leftOut = false,
        RegistrationDivisionQuestion $divisionQuestion = RegistrationDivisionQuestion::Off,
    ): void {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ChangeCompetitionRegistrationSettings(
            competitionId: self::EVENT,
            registrationManaged: true,
            capacity: null,
            registrationOpensAt: null,
            registrationClosesAt: null,
            timezone: 'Europe/Prague',
            entryFeeText: null,
            paymentInstructions: null,
            roundChoice: new RoundChoiceSettings($byRound, $divisionQuestion, [new RoundPlaces(self::ROUND, null, $leftOut)]),
            withoutAccount: $withoutAccount,
        ));
    }

    /**
     * @param array<string, string|list<string>> $fields
     */
    private function send(KernelBrowser $browser, Crawler $crawler, array $fields): Crawler
    {
        $token = $crawler->filter('[data-guest-registration-form] input[name="_token"]')->attr('value');

        return $browser->request('POST', self::FORM, ['_token' => $token, 'country' => '', 'cf-turnstile-response' => TurnstileHttpMock::PASSING_GUEST_TOKEN, ...$fields]);
    }

    /** As the person has it: from the e-mail - the database has only its hash */
    private function token(string $email): string
    {
        $mail = array_find(array_reverse(self::getMailerMessages()), static fn (object $mail): bool => $mail instanceof TemplatedEmail && $mail->getTo()[0]->getAddress() === strtolower($email));
        self::assertInstanceOf(TemplatedEmail::class, $mail);
        self::assertSame(1, preg_match('~/en/registration/(\w+)~', (string) $mail->getHtmlBody(), $link));

        return $link[1];
    }

    /** The counter of the day outlives a test */
    private function forgetMailsTo(string $email): void
    {
        self::getContainer()->get('limiter.guest_registration_email')->create($email)->reset();
    }

    private function people(): mixed
    {
        return self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM competition_participant WHERE competition_id = ? AND deleted_at IS NULL', [self::EVENT]);
    }
}
