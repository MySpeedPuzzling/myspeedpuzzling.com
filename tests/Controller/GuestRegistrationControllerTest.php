<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Controller\NewsletterSubscribeController;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\TurnstileHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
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

        // Refused with what is wrong; what was typed stays
        $this->send($browser, $crawler, ['name' => 'Robin <b>Reed</b>', 'email' => 'robin']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#guest-email-error');
        self::assertInputValueSame('name', 'Robin <b>Reed</b>');
        $crawler = $this->send($browser, $crawler, ['name' => 'Robin Reed', 'email' => 'first@example.com']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[data-guest-error="rounds"]');

        $this->send($browser, $crawler, ['name' => 'Robin Reed', 'email' => 'first@example.com', 'rounds' => [self::ROUND]]);
        self::assertResponseRedirects(self::FORM, 303);
        $this->assertMailsSince(1);
        $browser->followRedirect();
        self::assertSelectorTextContains('main, body', 'first@example.com');

        // Opening the link - a mail scanner does it too - changes nothing, and nothing keeps or indexes the page
        $link = '/en/registration/' . $this->token('first@example.com');
        $crawler = $browser->request('GET', $link);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-guest-registration-state="pending"]');
        self::assertSame(0, $this->people());
        self::assertResponseHeaderSame('Referrer-Policy', 'same-origin');
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex, nofollow');
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));

        $browser->submit($crawler->filter('[data-guest-confirm]')->form());
        self::assertResponseRedirects($link, 303);
        $crawler = $browser->followRedirect();
        self::assertSelectorExists('[data-guest-registration-state="registered"] [data-my-round="reserved"]');
        self::assertSelectorExists('[data-guest-connect]');
        self::assertSame(1, $this->people());

        $browser->submit($crawler->filter('[data-guest-change="person"] form')->form(['name' => 'Robin Reedman', 'country' => 'ca']));
        self::assertResponseRedirects($link, 303);
        $crawler = $browser->followRedirect();
        self::assertSelectorTextContains('h1', 'Robin Reedman');

        // Never the address in public
        self::assertStringNotContainsString('first@example.com', (string) $browser->request('GET', self::EVENT_PAGE)->html());

        $browser->submit($crawler->filter('[data-guest-change="cancel"] button[value="cancel"]')->form());
        self::assertResponseRedirects();
        self::assertSame(0, $this->people());
        $browser->request('GET', $link);
        self::assertResponseStatusCodeSame(404);
        self::assertSelectorExists('[data-guest-registration-state="not_valid"]');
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
            $this->send($browser, $browser->request('GET', self::FORM), ['name' => 'Robin Reed', 'email' => 'same@example.com']);
            self::assertResponseRedirects(self::FORM, 303);
            $this->assertMailsSince(1);
            $answers[$state] = $browser->followRedirect()->filter('.card')->html();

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

        // The robot is answered like everybody else
        $this->send($browser, $browser->request('GET', self::FORM), [...$person, NewsletterSubscribeController::HONEYPOT_FIELD => 'https://example.com']);
        self::assertResponseRedirects(self::FORM, 303);
        $this->assertMailsSince(0);
        $browser->followRedirect();

        $browser->request('POST', self::FORM, [...$person, '_token' => 'forged']);
        self::assertResponseStatusCodeSame(422);
        $this->assertMailsSince(0);

        // The check of another form does not count here
        $this->send($browser, $browser->request('GET', self::FORM), [...$person, 'cf-turnstile-response' => TurnstileHttpMock::PASSING_JOIN_TOKEN]);
        self::assertResponseStatusCodeSame(422);
        $this->assertMailsSince(0);

        for ($mail = 1; $mail <= 5; $mail++) {
            $this->send($browser, $browser->request('GET', self::FORM), $person);
            self::assertResponseRedirects(self::FORM, 303);
            $browser->followRedirect();
            $this->assertMailsSince(1);
        }

        // Not said: it would tell that somebody asked for the address before
        $this->send($browser, $browser->request('GET', self::FORM), $person);
        self::assertResponseRedirects(self::FORM, 303);
        $this->assertMailsSince(0);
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

        // An event hidden from the public answers as one that does not exist, its links too
        $this->settings();
        $this->forgetMailsTo('hidden@example.com');
        $this->send($browser, $browser->request('GET', self::FORM), ['name' => 'Robin Reed', 'email' => 'hidden@example.com']);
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
     * Switched off meanwhile: the link says so instead of offering what would be refused. What was typed is only text on it
     */
    public function testALinkWaitingForItsConfirmationWhileTheSwitchIsOff(): void
    {
        $browser = self::createClient();
        $this->settings();
        $this->forgetMailsTo('zoe@example.com');
        $name = 'Zoe "Q" <img src=x onerror=alert(1)>';
        $this->send($browser, $browser->request('GET', self::FORM), ['name' => $name, 'email' => 'zoe@example.com']);
        $link = '/en/registration/' . $this->token('zoe@example.com');

        $this->settings(withoutAccount: false);
        $browser->request('GET', $link);
        self::assertSelectorExists('[data-guest-not-offered]');
        self::assertSelectorNotExists('[data-guest-confirm]');
        self::assertSelectorExists('[data-guest-forget]');

        $this->settings();
        $browser->submit($browser->request('GET', $link)->filter('[data-guest-confirm]')->form());
        self::assertResponseRedirects($link, 303);
        $browser->followRedirect();
        self::assertSelectorTextContains('h1', $name);
        self::assertInputValueSame('name', $name);
        self::assertSelectorNotExists('img[src=x]');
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
        $this->send($browser, $browser->request('GET', self::FORM), ['name' => 'Robin Reed', 'email' => $email]);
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
        self::assertSelectorExists('[data-guest-needs-date]');
    }

    /** Mails since the last question - the kernel, and so the log of mails, is kept between the requests */
    private function assertMailsSince(int $expected): void
    {
        $sent = count(array_filter(self::getMailerEvents(), static fn (MessageEvent $event): bool => $event->isQueued()));
        self::assertSame($expected, $sent - $this->mailsAsked);
        $this->mailsAsked = $sent;
    }

    private function settings(bool $withoutAccount = true, bool $byRound = false): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ChangeCompetitionRegistrationSettings(
            competitionId: self::EVENT,
            registrationManaged: true,
            capacity: null,
            registrationOpensAt: null,
            registrationClosesAt: null,
            timezone: 'Europe/Prague',
            entryFeeText: null,
            paymentInstructions: null,
            roundChoice: new RoundChoiceSettings($byRound, places: [new RoundPlaces(self::ROUND, null, false)]),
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
