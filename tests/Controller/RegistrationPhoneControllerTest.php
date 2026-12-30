<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestDouble\TurnstileHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\RegistrationPhoneQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestions;
use SpeedPuzzling\Web\Value\RoundChoiceSettings;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The phone number a registration may ask for (docs/features/competitions-management/registration.md "Phone number"): in the
 * settings, on the three forms, and changed later by the person themselves.
 */
final class RegistrationPhoneControllerTest extends WebTestCase
{
    private const string EVENT = CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024;
    private const string SETTINGS = '/en/manage-event-registration/' . self::EVENT;
    private const string GUEST = '/en/register-without-account/' . self::EVENT;
    private const string JOIN = '/en/join-event/' . self::EVENT;
    private const string CHOOSE = '/en/choose-rounds/' . self::EVENT;
    private const string PHONE = '012 345 678';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        // The query below and the page share one connection, and the Turnstile double keeps its answer
        $this->browser->disableReboot();
    }

    public function testNobodyIsAskedUntilTheOrganiserWantsIt(): void
    {
        $this->settings();
        self::assertStringNotContainsString('phone number', $this->browser->request('GET', self::GUEST)->filter('main')->text());
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', self::JOIN);
        self::assertSelectorNotExists('[name="phone"], [data-registration-confirm] form[novalidate], [data-testid="registration-privacy"]');

        $crawler = $this->browser->request('GET', self::SETTINGS);
        self::assertSame('off', $crawler->filter('[name="competition_registration_form[phoneQuestion]"] option[selected]')->attr('value'));
        self::assertSelectorNotExists('[data-phone-needs-date]');
        $this->browser->submit($crawler->selectButton('Save changes')->form(), ['competition_registration_form[phoneQuestion]' => 'required']);
        self::assertResponseRedirects(self::SETTINGS);
        self::assertSame('required', $this->database()->fetchOne('SELECT registration_phone_question FROM competition WHERE id = ?', [self::EVENT]));

        $this->browser->request('GET', self::JOIN);
        self::assertSelectorExists('#registration-phone[required]');

        // Without a day there is nothing to count the sixty days from
        $this->database()->executeStatement('UPDATE competition SET date_from = NULL, date_to = NULL WHERE id = ?', [self::EVENT]);
        $this->browser->request('GET', self::SETTINGS);
        self::assertSelectorTextContains('[data-phone-needs-date]', 'has no date yet');
        $this->browser->request('GET', self::JOIN);
        self::assertSelectorNotExists('[name="phone"]');
    }

    public function testWithoutAnAccount(): void
    {
        self::getContainer()->get('limiter.guest_registration_email')->create('phone@example.com')->reset();
        $this->settings(RegistrationPhoneQuestion::Required);
        $crawler = $this->browser->request('GET', self::GUEST);
        self::assertSelectorTextContains('label[for="registration-phone"]', 'Phone number');
        self::assertSelectorTextSame('#registration-phone-why', 'Only the organisers see it, to reach you about this event.');
        $fold = $crawler->filter('[data-testid="registration-privacy"]')->text();
        self::assertStringContainsString('Never your e-mail address or phone number.', $fold);
        self::assertStringContainsString('We remove your e-mail address and phone number from it 60 days after the event', $fold);

        $crawler = $this->guest($crawler, '');
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextSame('[data-registration-mistakes="1"] a[href="#registration-phone"]', 'Please write your phone number.');
        self::assertSelectorExists('#registration-phone[aria-invalid="true"][aria-describedby="registration-phone-error"]');

        $crawler = $this->guest($crawler, 'call me');
        self::assertSelectorTextSame('#registration-phone-error', 'Please check the phone number.');
        self::assertInputValueSame('phone', 'call me');

        $this->guest($crawler, self::PHONE);
        self::assertResponseRedirects(self::GUEST, 303);
        $mail = $this->mail();
        self::assertSame(1, preg_match('~/en/registration/\w+~', $mail, $link));
        $this->browser->submit($this->browser->request('GET', $link[0])->filter('[data-guest-confirm]')->form());
        self::assertSame([self::PHONE], $this->phones());
        self::assertStringNotContainsString(self::PHONE, $mail . $this->mail(), 'Never in an e-mail');

        // Changed by the link; needed, so it cannot be emptied
        $crawler = $this->browser->request('GET', $link[0]);
        self::assertStringContainsString('Change my name, country or phone number', $crawler->filter('[data-testid="guest-change-person"]')->text());
        self::assertStringContainsString('remove your e-mail address and phone number', $crawler->filter('[data-testid="guest-change-cancel"]')->text());
        $crawler = $this->browser->submit($crawler->filter('[data-testid="guest-change-person"] form')->form(), ['phone' => '']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[data-testid="guest-change-person"][open]');
        self::assertSelectorTextSame('#registration-phone-error', 'Please write your phone number.');
        self::assertSame([self::PHONE], $this->phones());
        $this->browser->submit($crawler->filter('[data-testid="guest-change-person"] form')->form(), ['phone' => '999 888 777']);
        self::assertSame(['999 888 777'], $this->phones());

        // Not on the event's page, not to somebody else
        $this->browser->request('GET', '/en/events/czech-nationals-2024');
        self::assertStringNotContainsString('999 888 777', (string) $this->browser->getResponse()->getContent());
    }

    public function testJoiningWithAnAccount(): void
    {
        $this->settings(RegistrationPhoneQuestion::Optional);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', self::JOIN);
        self::assertSelectorNotExists('#registration-phone[required]');
        self::assertStringContainsString('the phone number you write here', $crawler->filter('[data-testid="registration-privacy"]')->text(), 'Asked for: said who gets it');
        self::assertStringContainsString('We remove your phone number 60 days after the event', $crawler->filter('[data-testid="registration-privacy"]')->text());

        $this->browser->submit($crawler->filter('[data-registration-confirm] form')->form(), ['phone' => '12']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[data-registration-mistakes="1"] a[href="#registration-phone"]');
        self::assertInputValueSame('phone', '12');

        $this->browser->submit($this->browser->getCrawler()->filter('[data-registration-confirm] form')->form(), ['phone' => self::PHONE]);
        self::assertResponseStatusCodeSame(302);
        self::assertSame([self::PHONE], $this->phones());
    }

    public function testChoosingRoundsAsksOnceAndTheNumberIsChangedBelowThem(): void
    {
        $this->settings(RegistrationPhoneQuestion::Required, byRound: true);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', self::CHOOSE);
        self::assertSelectorNotExists('[data-testid="registration-change-phone"]');
        $crawler = $this->choose($crawler, ['phone' => '']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[data-registration-mistakes="1"] a[href="#registration-phone"]');
        self::assertSelectorExists('input[name="rounds[]"][checked]', 'What was ticked stays');
        $this->choose($crawler, ['phone' => self::PHONE]);
        self::assertResponseRedirects();
        self::assertSame([self::PHONE], $this->phones());

        // Registered: asked no more, changed in a form of its own
        $crawler = $this->browser->request('GET', self::CHOOSE);
        self::assertCount(1, $crawler->filter('[name="phone"]'));
        $this->choose($crawler, []);
        self::assertResponseRedirects();
        self::assertSame([self::PHONE], $this->phones(), 'A later change of rounds leaves it alone');

        // Each has a Save of its own that loads the page anew: it asks before it loses what is changed in the other
        self::assertSame(['Your rounds', 'My phone number'], $this->partsThatAsk($this->browser->request('GET', self::CHOOSE)));

        $form = '[data-testid="registration-change-phone"] form';
        $crawler = $this->browser->submit($this->browser->request('GET', self::CHOOSE)->filter($form)->form(), ['phone' => '']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[data-testid="registration-change-phone"][open] #registration-phone[aria-invalid="true"]');
        self::assertSelectorExists('input[name="rounds[]"][checked]', 'The rounds stay as they are');
        self::assertSame([false, true], $crawler->filter('[data-controller~="leave-question"]')->each(static fn (Crawler $guard): bool => $guard->attr('data-leave-question-refused-value') === 'true'), 'Only the refused form is not saved');
        $this->browser->submit($crawler->filter($form)->form(), ['phone' => '999 888 777']);
        self::assertResponseRedirects(self::CHOOSE, 303);
        self::assertSame(['999 888 777'], $this->phones());
        self::assertStringContainsString('Your phone number is saved.', $this->browser->followRedirect()->text());

        // Switched off by the organiser: what is there can still be removed, then nothing is left of it
        $this->settings(byRound: true);
        $this->browser->submit($this->browser->request('GET', self::CHOOSE)->filter($form)->form(), ['phone' => '']);
        self::assertSame([], $this->phones());
        $this->browser->request('GET', self::CHOOSE);
        self::assertSelectorNotExists('[name="phone"]');
    }

    private function settings(RegistrationPhoneQuestion $phone = RegistrationPhoneQuestion::Off, bool $byRound = false): void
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
            questions: new RegistrationQuestions(phoneQuestion: $phone),
        ));
    }

    private function guest(Crawler $page, string $phone): Crawler
    {
        return $this->browser->request('POST', self::GUEST, [
            '_token' => $page->filter('[data-guest-registration-form] input[name="_token"]')->attr('value'),
            'name' => 'Robin Reed',
            'email' => 'phone@example.com',
            'country' => '',
            'phone' => $phone,
            'cf-turnstile-response' => TurnstileHttpMock::PASSING_GUEST_TOKEN,
        ]);
    }

    /**
     * @param array<string, string> $fields
     */
    private function choose(Crawler $page, array $fields): Crawler
    {
        return $this->browser->request('POST', self::CHOOSE, $fields + [
            '_token' => $page->filter('.rr-page input[name="_token"]')->attr('value'),
            'rounds' => [CompetitionRoundFixture::ROUND_CZECH_FINAL],
        ]);
    }

    /**
     * @return list<mixed>
     */
    private function phones(): array
    {
        return $this->database()->fetchFirstColumn('SELECT phone FROM competition_participant WHERE competition_id = ? AND phone IS NOT NULL', [self::EVENT]);
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    /**
     * @return list<string> the parts of the page whose form asks at the Save of another, by the name the question gives them
     */
    private function partsThatAsk(Crawler $page): array
    {
        return $page->filter('form[data-saves-part]')->each(static function (Crawler $form): string {
            $guard = $form->closest('[data-controller~="leave-question"]') ?? new Crawler();

            return preg_match('~Your changes in “([^”]+)” would be lost~', $guard->html(''), $part) === 1 ? $part[1] : '';
        });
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
