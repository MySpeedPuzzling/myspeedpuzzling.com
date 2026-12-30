<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Message\ChangeParticipantNames;
use SpeedPuzzling\Web\Message\LeaveCompetition;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestDouble\TurnstileHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\ParticipantNameOrder;
use SpeedPuzzling\Web\Value\ParticipantNamesShown;
use SpeedPuzzling\Web\Value\RegistrationQuestions;
use SpeedPuzzling\Web\Value\RoundChoiceSettings;
use SpeedPuzzling\Web\Value\SupportContact;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Who gets my data?" and the organiser's own words at a registration, with an account and without one
 * (docs/features/competitions-management/registration.md).
 */
final class RegistrationPrivacyControllerTest extends WebTestCase
{
    private const string EVENT = CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024;
    private const string SETTINGS = '/en/manage-event-registration/' . self::EVENT;
    private const string GUEST = '/en/register-without-account/' . self::EVENT;
    private const string JOIN = '/en/join-event/' . self::EVENT;
    private const string CHOOSE = '/en/choose-rounds/' . self::EVENT;
    private const string TEXT = "We keep a list <of our own>.\nAsk us.";

    public function testTheOrganiserAddsATextAndTheTickNeedsOne(): void
    {
        $browser = self::createClient();
        $this->settings(null);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', self::SETTINGS);
        self::assertCount(1, $crawler->filter('form.mng-switched .mng-switch-input'), 'A second page switch hides all sections of the form');

        $crawler = $this->save($browser, $crawler, ['privacyText' => '  ', 'privacyTick' => '1']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('There is nothing to read yet', $crawler->filter('#registration-privacy')->text());
        self::assertSame([null, false], $this->saved());

        $this->save($browser, $crawler, ['privacyText' => ' ' . self::TEXT . ' ', 'privacyTick' => '1']);
        self::assertResponseRedirects(self::SETTINGS);
        self::assertSame([self::TEXT, true], array_map(static fn (mixed $value): mixed => is_string($value) ? str_replace("\r", '', $value) : $value, $this->saved()));
        $browser->followRedirect();
        self::assertSelectorExists('[name="competition_registration_form[privacyTick]"][checked]');

        // The event wizard does not ask for it: nothing is said, nothing is lost
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ChangeCompetitionRegistrationSettings(self::EVENT, true, null, null, null, 'Europe/Prague', null, null));
        self::assertNotNull($this->saved()[0]);
    }

    public function testWithoutAnAccountEverybodyReadsWhoGetsTheData(): void
    {
        $browser = self::createClient();
        $this->settings(null, true);
        self::getContainer()->get('limiter.guest_registration_email')->create('privacy@example.com')->reset();

        $crawler = $browser->request('GET', self::GUEST);
        self::assertStringContainsString('60 days after the event', $crawler->filter('[data-testid="registration-privacy"]')->text());
        self::assertSelectorNotExists('[data-testid="registration-privacy"][open]');
        self::assertSelectorNotExists('#registration-privacy-text');
        self::assertSelectorNotExists('[name="privacy_read"]');

        $this->settings(self::TEXT, true);
        $crawler = $browser->request('GET', self::GUEST);
        self::assertStringContainsString('We keep a list &lt;of our own&gt;.<br', $crawler->filter('#registration-privacy-text')->html());
        self::assertSelectorExists('.rp-tick a[href="#registration-privacy-text"][data-turbo="false"]');
        self::assertSelectorExists('.rp-tick .field-star');

        $crawler = $this->guest($browser, $crawler, []);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[data-registration-mistakes="1"] a[href="#registration-privacy-read"]');
        self::assertSelectorExists('#registration-privacy-read[aria-invalid="true"]');
        self::assertInputValueSame('name', 'Robin Reed');
        self::assertSame(0, $this->requests());

        // Another mistake does not take the tick away
        $crawler = $this->guest($browser, $crawler, ['privacy_read' => '1', 'name' => '']);
        self::assertSelectorExists('#registration-privacy-read[checked]');

        $this->guest($browser, $crawler, ['privacy_read' => '1']);
        self::assertResponseRedirects(self::GUEST, 303);
        $mail = $this->mail();
        self::assertStringNotContainsString('We keep a list', $mail, 'Before the confirmation nothing but the link');
        self::assertSame(1, preg_match('~/en/registration/\w+~', $mail, $link));

        // Confirmed: the moment goes along, and the words of the organiser stand in the e-mail
        $browser->submit($browser->request('GET', $link[0])->filter('[data-guest-confirm]')->form());
        self::assertNotNull($this->tickedAt('name', 'Robin Reed'));
        $mail = $this->mail();
        self::assertGreaterThan(strpos($mail, 'Keep this e-mail'), strpos($mail, 'We keep a list &lt;of our own&gt;.<br'), 'Last: a long text never pushes the button down');
        self::assertNotFalse(strpos($mail, 'Keep this e-mail'));

        // Cancelled: gone with the address
        $participantId = self::getContainer()->get(Connection::class)->fetchOne("SELECT id FROM competition_participant WHERE competition_id = ? AND name = 'Robin Reed'", [self::EVENT]);
        self::assertIsString($participantId);
        $browser->submit($browser->request('GET', $link[0])->filter('[data-testid="guest-change-cancel"] button[name="action"]')->form());
        self::assertNull($this->tickedAt('id', $participantId));
    }

    public function testWithAnAccountOnlyTheOrganisersOwnTextIsShownAndAsked(): void
    {
        $browser = self::createClient();
        $this->settings(null, true);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', self::JOIN);
        self::assertSelectorNotExists('[data-testid="registration-privacy"]');
        self::assertSelectorNotExists('[data-registration-confirm] form[novalidate]');

        $this->settings('https://club.example/privacy', true);
        $crawler = $browser->request('GET', self::JOIN);
        self::assertSelectorExists('.rp-tick a[href="https://club.example/privacy"][target="_blank"]');
        self::assertSelectorExists('.rp-tick .field-star', 'Nobody gets on without it');
        $browser->submit($crawler->filter('[data-registration-confirm] form')->form());
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[data-registration-mistakes="1"] a[href="#registration-privacy-read"]');
        self::assertSelectorExists('#registration-privacy-read[aria-invalid="true"]');
        self::assertSame(0, $this->rowsOfAdmin());

        $browser->submitForm('Register as Admin User (Czechia)', ['privacy_read' => '1']);
        self::assertResponseStatusCodeSame(302);
        self::assertSame(1, $this->rowsOfAdmin());
        self::assertNotNull($this->tickedAt('player_id', PlayerFixture::PLAYER_ADMIN));

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new LeaveCompetition(self::EVENT, PlayerFixture::PLAYER_ADMIN));
        self::assertNull($this->tickedAt('player_id', PlayerFixture::PLAYER_ADMIN));
    }

    /** An address among the organiser's words is a link, and the tick leads straight to it when it is the only one */
    public function testAnAddressInASentenceIsALink(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $this->settings("We keep a <list>.\nMore: https://club.example/privacy?a=1&b=2.", true);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', self::JOIN);
        self::assertStringEndsWith(
            'We keep a &lt;list&gt;.<br>
More: <a href="https://club.example/privacy?a=1&amp;b=2" target="_blank" rel="noopener nofollow ugc">https://club.example/privacy?a=1&amp;b=2</a>.',
            trim($crawler->filter('#registration-privacy-text')->html()),
        );
        self::assertSelectorTextSame('.rp-tick a[href="https://club.example/privacy?a=1&b=2"][target="_blank"][rel="noopener nofollow ugc"]', 'club.example/privacy?a=1&b=2');

        $browser->submitForm('Register as Admin User (Czechia)', ['privacy_read' => '1']);
        self::assertResponseRedirects();
        self::assertStringContainsString('More: <a href="https://club.example/privacy?a=1&amp;b=2"', $this->mail());

        // Without an account the same, and with two addresses the tick leads to the words
        $this->settings('https://club.example/privacy and https://other.example', true);
        $browser->getCookieJar()->clear();
        $crawler = $browser->request('GET', self::GUEST);
        self::assertCount(2, $crawler->filter('#registration-privacy-text a'));
        self::assertSelectorExists('.rp-tick a[href="#registration-privacy-text"]');
    }

    public function testTheFirstChoiceOfRoundsAsksAndALaterChangeDoesNot(): void
    {
        $browser = self::createClient();
        $this->settings(self::TEXT, true, byRound: true);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', self::CHOOSE);
        self::assertSelectorExists('.rp-tick .field-star');
        $crawler = $this->choose($browser, $crawler, []);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[data-registration-mistakes="1"] a[href="#registration-privacy-read"]');
        self::assertSelectorExists('input[name="rounds[]"][value="' . CompetitionRoundFixture::ROUND_CZECH_FINAL . '"][checked]', 'What was ticked stays');
        self::assertSame(0, $this->rowsOfAdmin());

        $this->choose($browser, $crawler, ['privacy_read' => '1']);
        self::assertResponseRedirects();
        self::assertNotNull($this->tickedAt('player_id', PlayerFixture::PLAYER_ADMIN));

        $browser->request('GET', self::CHOOSE);
        self::assertSelectorNotExists('[name="privacy_read"]');
        $this->choose($browser, $browser->getCrawler(), []);
        self::assertResponseRedirects();
        self::assertNotNull($this->tickedAt('player_id', PlayerFixture::PLAYER_ADMIN), 'A later change keeps it');
    }

    /** What everybody sees is said as the event's public pages show it (participant-names-privacy.md) */
    public function testANameShownShortenedIsNotPromisedInFull(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $this->settings(self::TEXT);

        foreach (['' => 'can see your name, country', 'after_event' => 'After the event your name is shortened', 'always' => 'can see your shortened name'] as $shown => $words) {
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new ChangeParticipantNames(self::EVENT, ParticipantNamesShown::tryFrom($shown), ParticipantNameOrder::FirstLast));
            $said = $browser->request('GET', self::GUEST)->filter('[data-testid="registration-privacy"]')->text();
            self::assertStringContainsString($words, $said);
            self::assertStringContainsString('and later your results', $said);
            self::assertStringContainsString('write to the organisers or to ' . SupportContact::EMAIL, $said);
            self::assertStringNotContainsString('Your profile stands next to it', $said);
        }

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        self::assertStringContainsString('Your profile stands next to it', $browser->request('GET', self::JOIN)->filter('[data-testid="registration-privacy"]')->text());
    }

    private function settings(null|string $text, bool $tick = false, bool $byRound = false): void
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
            roundChoice: new RoundChoiceSettings($byRound, places: []),
            withoutAccount: true,
            questions: new RegistrationQuestions($text, $tick && $text !== null),
        ));
    }

    /**
     * @param array<string, string> $fields
     */
    private function save(KernelBrowser $browser, Crawler $page, array $fields): Crawler
    {
        $values = [];

        foreach ($fields as $name => $value) {
            $values["competition_registration_form[$name]"] = $value;
        }

        return $browser->submit($page->selectButton('Save changes')->form(), $values);
    }

    /**
     * @param array<string, string> $fields
     */
    private function guest(KernelBrowser $browser, Crawler $page, array $fields): Crawler
    {
        return $browser->request('POST', self::GUEST, $fields + [
            '_token' => $page->filter('[data-guest-registration-form] input[name="_token"]')->attr('value'),
            'name' => 'Robin Reed',
            'email' => 'privacy@example.com',
            'country' => '',
            'cf-turnstile-response' => TurnstileHttpMock::PASSING_GUEST_TOKEN,
        ]);
    }

    /**
     * @param array<string, string> $fields
     */
    private function choose(KernelBrowser $browser, Crawler $page, array $fields): Crawler
    {
        return $browser->request('POST', self::CHOOSE, $fields + [
            '_token' => $page->filter('.rr-page input[name="_token"]')->attr('value'),
            'rounds' => [CompetitionRoundFixture::ROUND_CZECH_FINAL],
        ]);
    }

    /**
     * @return array{mixed, mixed}
     */
    private function saved(): array
    {
        $row = self::getContainer()->get(Connection::class)->fetchNumeric('SELECT registration_privacy_text, registration_privacy_tick FROM competition WHERE id = ?', [self::EVENT]);
        self::assertIsArray($row);

        return [$row[0], $row[1]];
    }

    private function tickedAt(string $column, string $value): mixed
    {
        $row = self::getContainer()->get(Connection::class)->fetchNumeric("SELECT privacy_ticked_at FROM competition_participant WHERE competition_id = ? AND $column = ?", [self::EVENT, $value]);
        self::assertIsArray($row, 'The row is there');

        return $row[0];
    }

    private function requests(): mixed
    {
        return self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM guest_registration WHERE competition_id = ?', [self::EVENT]);
    }

    private function rowsOfAdmin(): mixed
    {
        return self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM competition_participant WHERE competition_id = ? AND player_id = ?', [self::EVENT, PlayerFixture::PLAYER_ADMIN]);
    }

    /** The newest e-mail */
    private function mail(): string
    {
        $mails = self::getMailerMessages();
        $mail = end($mails);
        self::assertInstanceOf(TemplatedEmail::class, $mail);

        return (string) $mail->getHtmlBody();
    }
}
