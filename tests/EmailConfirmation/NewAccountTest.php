<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\EmailConfirmation;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\EmailSuppression;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Repository\EmailSuppressionRepository;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Services\EmailConfirmationCode;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\EmailSuppressionSource;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\Mime\Email;

/**
 * A new account until its address is confirmed (docs/features/email-confirmation.md): the code, a first e-mail that came
 * back, and what waits. The account of each test has an address of its own: the limiters count per account and address, and
 * their cache is not rolled back.
 */
final class NewAccountTest extends WebTestCase
{
    private const string IOS = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MySpeedPuzzling iOS/1.4.0; build/1400; Hotwire Native iOS; Turbo Native iOS; bridge-components: [auth-state button top-bar nav-badges share haptic system-browser]';

    public function testTheCodeOnTheWelcomeScreenConfirmsTheAddress(): void
    {
        $browser = self::createClient();
        $email = $this->signUp($browser);
        $message = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $message);
        self::assertSame(1, preg_match('/^(\d{6}) is your MySpeedPuzzling confirmation code$/', (string) $message->getSubject(), $code), 'Readable in the notification');
        self::assertStringContainsString('>' . $code[1] . '<', (string) $message->getHtmlBody(), 'One unbroken run of digits');
        self::assertStringContainsString('/verify-email?', (string) $message->getHtmlBody());

        $crawler = $browser->followRedirect();
        self::assertResponseIsSuccessful();
        $box = $crawler->filter('[data-testid="welcome-code"]');
        self::assertStringContainsString($email, $box->text());
        self::assertSame('enter_code', $box->attr('data-email-confirmation-step-value'));
        self::assertSame('false', $box->filter('form')->attr('data-sign-in-code-focus-value'));
        self::assertCount(1, $crawler->filter('.onboarding-choice.btn-primary'), 'The one coral button is still the first puzzle');
        self::assertCount(0, $box->filter('.btn-primary'));

        $browser->submit($box->filter('form')->form(), ['code' => $code[1]]);

        self::assertResponseRedirects('/welcome');
        self::assertCount(0, $browser->followRedirect()->filter('[data-testid="welcome-code"]'));
        $account = $this->account($email);
        self::assertNotNull($account->emailVerifiedAt);
        self::assertFalse($account->emailConfirmationDue);
        $browser->request('GET', '/confirm-email?return=/en/stopwatch');
        self::assertResponseRedirects('/en/stopwatch', message: 'Nothing left to do there');
    }

    public function testAWrongCodeIsSaidAtTheFieldAndTheTriesRunOut(): void
    {
        $browser = self::createClient();
        $email = $this->signUp($browser);
        $right = self::getContainer()->get(EmailConfirmationCode::class)->current($this->account($email));
        $wrong = str_pad((string) (((int) $right + 1) % 1_000_000), 6, '0', STR_PAD_LEFT);
        $form = $browser->request('GET', '/confirm-email')->filter('form[action="/confirm-email"]')->form();

        $crawler = $browser->submit($form, ['code' => '12']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Enter the 6 digits', $crawler->filter('#confirmation-code-error')->text());

        for ($try = 1; $try <= 10; $try++) {
            $crawler = $browser->submit($form, ['code' => $wrong]);
            self::assertResponseStatusCodeSame(422);
            self::assertStringContainsString("That code isn't right", $crawler->filter('#confirmation-code-error')->text());
        }

        $crawler = $browser->submit($form, ['code' => $right]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Open the link in the e-mail instead', $crawler->filter('#confirmation-code-error')->text());
        self::assertNull($this->account($email)->emailVerifiedAt);
    }

    public function testAFirstEmailThatCameBackAsksForAnotherAddressBeforeAnythingElse(): void
    {
        $browser = self::createClient();
        $wrong = $this->signUp($browser);
        $browser->request('GET', '/en/stopwatch');
        self::assertResponseIsSuccessful('Nothing is asked for while nothing is wrong');
        self::assertSame(['step' => 'enter_code', 'must_correct' => false], $this->stepOf($browser));

        $this->bounced($wrong, 'smtp; 550-5.1.1 The email account that you tried to reach does not exist.');

        self::assertSame(['step' => 'wrong_address', 'must_correct' => true], $this->stepOf($browser));
        $browser->request('GET', '/en/stopwatch?mode=race');
        self::assertResponseRedirects('/confirm-email/address?return=/en/stopwatch?mode%3Drace', 303);
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'), 'Back does not bring the redirect again');

        $crawler = $browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString("example.com says this address doesn't exist. Is there a typo?", $crawler->filter('[data-testid="email-wrong-address"]')->text());
        self::assertSame($wrong, $crawler->filter('input[type="email"]')->attr('value'), 'Ready to correct');
        self::assertCount(0, $crawler->filter('[data-email-undeliverable]'), 'Said once');
        self::assertStringContainsString('This address is right, try again', $crawler->filter('main')->text());
        self::assertCount(1, $crawler->filter('main a[href="/logout"]'));

        $right = $this->randomEmail('corrected');
        $browser->submit($crawler->selectButton('Save and send the code')->form(), ['correct_email_address_form[email]' => $right]);

        self::assertResponseRedirects('/confirm-email?return=/en/stopwatch?mode%3Drace', 303);
        self::assertQueuedEmailCount(2, message: 'The one of the sign-up and this one');
        self::assertEmailAddressContains(self::getMailerMessage(1) ?? new Email(), 'to', $right);
        $crawler = $browser->followRedirect();
        self::assertStringContainsString($right, $crawler->filter('.auth-sent-email')->text());
        self::assertSame('/en/stopwatch?mode=race', $crawler->selectLink('Not now')->attr('href'));

        $browser->request('GET', '/en/stopwatch');
        self::assertResponseIsSuccessful('The new address is not known to be wrong');
        self::assertNull(self::getContainer()->get(UserAccountRepository::class)->findByEmail($wrong));
    }

    public function testTheAddressIsRightTryAgain(): void
    {
        $browser = self::createClient();
        $email = $this->signUp($browser);
        // Refused a while ago, or the answer to the new e-mail would be the same second
        $this->bounced($email, 'smtp; 550 5.5.0 mailbox unavailable', '-10 minutes');
        $this->sentAt($email, '-11 minutes');
        $crawler = $browser->request('GET', '/confirm-email/address');

        $browser->submit($crawler->selectButton('This address is right, try again')->form());
        self::assertQueuedEmailCount(2, message: 'The one of the sign-up and this one');
        self::assertResponseRedirects('/confirm-email', 303);
        $browser->followRedirect();
        self::assertResponseRedirects('/confirm-email/address', 303);
        $crawler = $browser->followRedirect();
        self::assertStringContainsString('Waiting for the answer from example.com', $crawler->filter('[data-testid="email-trying-again"]')->text());
        self::assertSame('trying_again', $this->stepOf($browser)['step']);

        // No answer within a minute: nothing says it is wrong any more
        $this->sentAt($email, '-2 minutes');
        self::assertSame(['step' => 'enter_code', 'must_correct' => false], $this->stepOf($browser));
        $browser->request('GET', '/en/stopwatch');
        self::assertResponseIsSuccessful();

        $form = $browser->request('GET', '/confirm-email')->filter('form[action="/confirm-email"]')->form();
        $browser->submit($form, ['code' => self::getContainer()->get(EmailConfirmationCode::class)->current($this->account($email))]);
        self::assertResponseRedirects('/en/hub');
        self::assertNull(self::getContainer()->get(EmailSuppressionRepository::class)->findByEmail($email), 'Notifications go out again');
    }

    /**
     * What an open page does goes through: a result being saved, a window, a poll, a file
     */
    public function testOnlyOpeningAPageIsHeldUp(): void
    {
        $browser = self::createClient();
        $email = $this->signUp($browser);
        $this->bounced($email, 'smtp; 550 5.1.1 user unknown');

        foreach (['/en/contact', '/en/faq', '/en/privacy-policy', '/en/settings/delete-account', '/confirm-email/address', '/undo-email-change/abc'] as $open) {
            $browser->request('GET', $open);
            self::assertResponseIsSuccessful($open);
        }

        $browser->request('GET', '/en/hub', server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful('A frame');
        $browser->request('GET', '/en/hub', server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseIsSuccessful('A script');
        $browser->request('POST', '/resend-email-verification');
        self::assertResponseStatusCodeSame(403, 'A form reaches its controller');

        // The apps ask for pages like a browser
        $browser->request('GET', '/en/hub', server: ['HTTP_USER_AGENT' => self::IOS]);
        self::assertResponseRedirects('/confirm-email/address?return=/en/hub', 303);
        $browser->followRedirect();
        self::assertResponseIsSuccessful();

        $browser->request('GET', '/logout');
        $browser->request('GET', '/en/hub');
        self::assertFalse(str_starts_with((string) $browser->getResponse()->headers->get('Location'), '/confirm-email'), 'A guest is asked nothing');
    }

    public function testReasonsThatDoNotProveTheAddressWrongHoldNobodyUp(): void
    {
        $browser = self::createClient();
        $email = $this->signUp($browser);

        foreach (
            [
            'smtp; 552 5.2.2 Mailbox is over quota' => 'The inbox is full.',
            'smtp; 550 5.7.1 Client host blocked' => "example.com is blocking our e-mails right now. It's nothing you did",
            'smtp; 554 Transaction failed' => "didn't say clearly why",
            ] as $answer => $words
        ) {
            $this->bounced($email, $answer);

            $crawler = $browser->request('GET', '/en/stopwatch');
            self::assertResponseIsSuccessful();
            self::assertStringContainsString($words, $crawler->filter('[data-email-undeliverable]')->text());
            $crawler = $browser->request('GET', '/confirm-email');
            self::assertResponseIsSuccessful();
            self::assertStringContainsString($words, $crawler->filter('[data-testid="email-not-accepted"]')->text());
            self::assertCount(1, $crawler->filter('input[name="code"]'), 'It may have arrived after all');
            $browser->request('GET', '/confirm-email/address');
            self::assertResponseRedirects('/confirm-email', message: 'Changing the address takes the password then');
        }
    }

    /**
     * Jan, 2026-12-29: "i do not want to block/lock of existing users"
     */
    public function testAnAccountFromBeforeTheRuleIsNeverHeldUp(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE user_account SET email_verified_at = NULL WHERE email = :email', ['email' => PlayerFixture::PLAYER_REGULAR_EMAIL]);
        $this->bounced(PlayerFixture::PLAYER_REGULAR_EMAIL, 'smtp; 550 5.1.1 user unknown');
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/faq');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString("says this address doesn't exist", $crawler->filter('[data-email-undeliverable]')->text());
        self::assertSame(['step' => 'wrong_address', 'must_correct' => false], $this->stepOf($browser));
        $browser->request('GET', '/confirm-email/address');
        self::assertResponseRedirects('/confirm-email');
        $browser->followRedirect();
        self::assertResponseRedirects('/en/edit-profile/change-email', message: 'Where the password is asked for');

        $token = $browser->request('GET', '/en/membership')->filter('form[action="/en/membership/start-free-trial"] input[name="_token"]')->attr('value');
        $browser->request('POST', '/en/membership/start-free-trial', ['_token' => $token, 'source' => 'membership_page']);
        self::assertResponseRedirects('/en/membership/free-trial', message: 'The trial starts as before');
    }

    public function testTheFreeTrialWaitsForTheConfirmation(): void
    {
        $browser = self::createClient();
        $email = $this->signUp($browser);

        $crawler = $browser->request('GET', '/en/membership');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('form[action="/en/membership/start-free-trial"]'));
        self::assertSame('/confirm-email?return=/en/membership', $crawler->filter('.free-trial-offer a.btn')->attr('href'));
        self::assertCount(1, $crawler->filter('#membersExclusiveModal .modal-footer a[href^="/confirm-email?return="]'), 'The window behind every lock');
        $receipts = $crawler->filter('[data-testid="membership-receipts-to"]');
        self::assertStringContainsString("Receipts go to {$email}.", $receipts->text());
        self::assertSame('/confirm-email?return=/en/membership', $receipts->filter('a')->attr('href'));
        self::assertCount(1, $crawler->filter('a[data-membership-plan-target="button"]'), 'Buying waits for nothing');
        self::assertCount(0, $crawler->filter('[data-announcement-modal="free_trial_offer"]'));

        // A page from before, or another tab
        $this->due($email, false);
        $token = $browser->request('GET', '/en/membership')->filter('form[action="/en/membership/start-free-trial"] input[name="_token"]')->attr('value');
        $this->due($email, true);
        $browser->request('POST', '/en/membership/start-free-trial', ['_token' => $token, 'source' => 'membership_page']);
        self::assertResponseRedirects('/confirm-email?return=/en/membership', 303);

        $form = $browser->request('GET', '/confirm-email?return=/en/membership')->filter('form[action^="/confirm-email"]')->form();
        $browser->submit($form, ['code' => self::getContainer()->get(EmailConfirmationCode::class)->current($this->account($email))]);
        self::assertResponseRedirects('/en/membership');
        $crawler = $browser->followRedirect();
        self::assertCount(1, $crawler->filter('.free-trial-offer form'), 'A tap of its own starts it');
        self::assertCount(0, $crawler->filter('[data-testid="membership-receipts-to"]'));
    }

    private function signUp(KernelBrowser $browser): string
    {
        $email = $this->randomEmail('new');
        // Registration is throttled per address of the network, and its cache is not rolled back
        $browser->setServerParameter('REMOTE_ADDR', sprintf('198.51.100.%d', random_int(1, 254)));
        $form = $browser->request('GET', '/register')->selectButton('Create account')->form();
        $terms = $form[$form->getName() . '[termsAccepted]'];
        self::assertInstanceOf(ChoiceFormField::class, $terms);
        $terms->tick();
        $browser->submit($form, [
            $form->getName() . '[email]' => $email,
            $form->getName() . '[plainPassword]' => 'a-properly-long-passphrase',
        ]);
        self::assertResponseRedirects('/welcome');

        return $email;
    }

    private function randomEmail(string $prefix): string
    {
        return sprintf('%s+%s@example.com', $prefix, bin2hex(random_bytes(6)));
    }

    private function account(string $email): UserAccount
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $account = self::getContainer()->get(UserAccountRepository::class)->findByEmail($email);
        self::assertNotNull($account);

        return $account;
    }

    private function bounced(string $email, string $answer, string $at = '+1 second'): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->getConnection()->executeStatement('DELETE FROM email_suppression WHERE email = :email', ['email' => $email]);
        $entityManager->persist(new EmailSuppression(Uuid::uuid7(), $email, TestClock::now()->modify($at), 'General', $answer, 'verify_email', EmailSuppressionSource::HardBounce));
        $entityManager->flush();
    }

    private function due(string $email, bool $due): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE user_account SET email_confirmation_due = :due WHERE email = :email',
            ['due' => $due ? 'true' : 'false', 'email' => $email],
        );
    }

    private function sentAt(string $email, string $at): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE user_account SET email_confirmation_sent_at = :at WHERE email = :email',
            ['at' => TestClock::now()->modify($at)->format('Y-m-d H:i:sO'), 'email' => $email],
        );
    }

    /**
     * @return array{step: string, must_correct: bool}
     */
    private function stepOf(KernelBrowser $browser): array
    {
        $browser->request('GET', '/confirm-email/status', server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseIsSuccessful();
        /** @var array{step: string, must_correct: bool} $status */
        $status = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        return $status;
    }
}
