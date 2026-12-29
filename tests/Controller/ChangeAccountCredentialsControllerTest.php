<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\EmailSuppression;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The two native credential-settings pages (issue #147), at the HTTP layer:
 * who may open them at all, and that the current-password gate is really in
 * front of them rather than only inside the handler.
 */
final class ChangeAccountCredentialsControllerTest extends WebTestCase
{
    private const string CURRENT_PASSWORD = 'the-current-passphrase';

    public function testChangePasswordPageIsClosedToAnonymousVisitors(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/edit-profile/change-password');

        self::assertResponseStatusCodeSame(302);
        self::assertSame(
            [],
            array_filter(
                $browser->getResponse()->headers->getCookies(),
                static fn ($cookie): bool => $cookie->getName() === 'PHPSESSID',
            ),
            'An anonymous bounce must not hand out a session cookie of its own',
        );
    }

    public function testChangeEmailPageIsClosedToAnonymousVisitors(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/edit-profile/change-email');

        self::assertResponseStatusCodeSame(302);
    }

    public function testCorrectCurrentPasswordChangesThePassword(): void
    {
        $browser = self::createClient();
        $userAccount = $this->seedSignedInAccount($browser);

        $crawler = $browser->request('GET', '/en/edit-profile/change-password');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Change password')->form();
        $browser->submit($form, [
            $form->getName() . '[currentPassword]' => self::CURRENT_PASSWORD,
            $form->getName() . '[newPassword]' => 'a-brand-new-passphrase',
        ]);

        self::assertResponseRedirects('/en/settings/security');

        $hasher = $browser->getContainer()->get(UserPasswordHasherInterface::class);
        $reloaded = $browser->getContainer()->get(UserAccountRepository::class)
            ->findByUserId($userAccount->userId);

        self::assertNotNull($reloaded);
        self::assertTrue($hasher->isPasswordValid($reloaded, 'a-brand-new-passphrase'));
        self::assertFalse($hasher->isPasswordValid($reloaded, self::CURRENT_PASSWORD));
    }

    public function testWrongCurrentPasswordIsRefusedAtTheForm(): void
    {
        $browser = self::createClient();
        $userAccount = $this->seedSignedInAccount($browser);

        $crawler = $browser->request('GET', '/en/edit-profile/change-password');
        $form = $crawler->selectButton('Change password')->form();

        $crawler = $browser->submit($form, [
            $form->getName() . '[currentPassword]' => 'not-the-current-passphrase',
            $form->getName() . '[newPassword]' => 'a-brand-new-passphrase',
        ]);

        // 422, not 200: Turbo Drive discards a 200 answer to a form submission and the error with it
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('not your current password', $crawler->filter('form')->text());

        $hasher = $browser->getContainer()->get(UserPasswordHasherInterface::class);
        $reloaded = $browser->getContainer()->get(UserAccountRepository::class)
            ->findByUserId($userAccount->userId);

        self::assertNotNull($reloaded);
        self::assertTrue($hasher->isPasswordValid($reloaded, self::CURRENT_PASSWORD));
    }

    /**
     * Somebody who signs in with Google or Apple only: their address stopped working, and there is no password to ask for
     */
    public function testAnAccountWithoutAPasswordChangesItsBouncingAddress(): void
    {
        $browser = self::createClient();
        $userAccount = $this->seedSignedInAccount($browser);
        $previousEmail = $userAccount->email;
        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->getConnection()->executeStatement('UPDATE user_account SET password = NULL WHERE user_id = :user', ['user' => $userAccount->userId]);
        $entityManager->persist(new EmailSuppression(Uuid::uuid7(), $previousEmail, TestClock::now(), 'General', 'smtp; 550 5.1.1 user unknown', 'unread_digest'));
        $entityManager->flush();
        $entityManager->clear();
        // Signed in as it is without the password: losing it ends a session
        $withoutPassword = $browser->getContainer()->get(UserAccountRepository::class)->findByUserId($userAccount->userId);
        self::assertNotNull($withoutPassword);
        $browser->loginUser($withoutPassword, 'main');

        $crawler = $browser->request('GET', '/en/edit-profile/change-email');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-email-undeliverable]'));
        self::assertCount(0, $crawler->filter('main input[type="password"]'));
        self::assertStringContainsString('sign-in links go to ' . $previousEmail, $crawler->filter('.page-intro')->text());

        // The address itself is checked as for everybody
        $form = $crawler->selectButton('Change email address')->form();
        $browser->submit($form, [$form->getName() . '[newEmail]' => 'no address']);
        self::assertResponseStatusCodeSame(422);

        $browser->submit($form, [$form->getName() . '[newEmail]' => 'works.again@example.com']);
        self::assertResponseRedirects('/en/settings/security');
        $messages = self::getMailerMessages();
        self::assertCount(1, $messages);
        self::assertInstanceOf(Email::class, $messages[0]);
        self::assertSame('works.again@example.com', $messages[0]->getTo()[0]->getAddress());

        $entityManager->clear();
        $reloaded = $browser->getContainer()->get(UserAccountRepository::class)->findByUserId($userAccount->userId);
        self::assertNotNull($reloaded);
        self::assertSame('works.again@example.com', $reloaded->email);
        self::assertNull($reloaded->emailVerifiedAt);
        self::assertCount(0, $browser->request('GET', '/en/faq')->filter('[data-email-undeliverable]'));
    }

    public function testTheCurrentPasswordCannotBeGuessedThroughEitherPage(): void
    {
        $browser = self::createClient();
        $userAccount = $this->seedSignedInAccount($browser);
        $wrongPasswords = $browser->getContainer()->get('limiter.current_password_wrong');
        $wrongPasswords->create($userAccount->getUserIdentifier())->consume(9);

        $change = function (string $path, string $button, string $field, string $value, string $current) use ($browser): string {
            $form = $browser->request('GET', $path)->selectButton($button)->form();
            $crawler = $browser->submit($form, [
                $form->getName() . '[currentPassword]' => $current,
                $form->getName() . '[' . $field . ']' => $value,
            ]);
            self::assertResponseStatusCodeSame(422);

            return $crawler->filter('form')->text();
        };

        $password = ['/en/edit-profile/change-password', 'Change password', 'newPassword', 'a-brand-new-passphrase'];
        $email = ['/en/edit-profile/change-email', 'Change email address', 'newEmail', 'guessed@example.com'];

        self::assertStringContainsString('not your current password', $change(...[...$password, 'wrong-guess-number-10']));

        // Used up: even the right one is not looked at, on both pages
        self::assertStringContainsString('Too many wrong passwords', $change(...[...$password, self::CURRENT_PASSWORD]));
        self::assertStringContainsString('Too many wrong passwords', $change(...[...$email, self::CURRENT_PASSWORD]));
    }

    /**
     * Every new address gets an e-mail, and "already registered" tells who has an account
     */
    public function testNewAddressesAreLimitedAndAWrongPasswordIsNone(): void
    {
        $browser = self::createClient();
        $userAccount = $this->seedSignedInAccount($browser);
        $limiter = $browser->getContainer()->get('limiter.account_email_change')->create($userAccount->getUserIdentifier());
        $limiter->consume(4);

        $change = function (string $email, string $password) use ($browser): void {
            $form = $browser->request('GET', '/en/edit-profile/change-email')->selectButton('Change email address')->form();
            $browser->submit($form, [
                $form->getName() . '[currentPassword]' => $password,
                $form->getName() . '[newEmail]' => $email,
            ]);
        };

        $change('limited.1@example.com', 'wrong');
        self::assertResponseStatusCodeSame(422);
        $change('limited.1@example.com', self::CURRENT_PASSWORD);
        self::assertResponseRedirects('/en/settings/security');

        $change('limited.2@example.com', self::CURRENT_PASSWORD);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('changed your address several times', $browser->getCrawler()->filter('form')->text());
        $browser->getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertSame('limited.1@example.com', $browser->getContainer()->get(UserAccountRepository::class)->findByUserId($userAccount->userId)?->email);
    }

    public function testChangingTheEmailNeedsTheCurrentPasswordAndReVerifies(): void
    {
        $browser = self::createClient();
        $userAccount = $this->seedSignedInAccount($browser);
        $newEmail = sprintf('changed+%s@example.com', bin2hex(random_bytes(4)));

        $crawler = $browser->request('GET', '/en/edit-profile/change-email');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Change email address')->form();
        $browser->submit($form, [
            $form->getName() . '[newEmail]' => $newEmail,
            $form->getName() . '[currentPassword]' => self::CURRENT_PASSWORD,
        ]);

        self::assertResponseRedirects('/en/settings/security');

        $reloaded = $browser->getContainer()->get(UserAccountRepository::class)
            ->findByUserId($userAccount->userId);

        self::assertNotNull($reloaded);
        self::assertSame($newEmail, $reloaded->email);
        // The new address is unproven until its own link is clicked
        self::assertNull($reloaded->emailVerifiedAt);

        // ... and that link goes to the NEW inbox
        $messages = self::getMailerMessages();
        self::assertCount(1, $messages);
        self::assertInstanceOf(Email::class, $messages[0]);
        self::assertSame($newEmail, $messages[0]->getTo()[0]->getAddress());
    }

    public function testWrongCurrentPasswordDoesNotChangeTheEmail(): void
    {
        $browser = self::createClient();
        $userAccount = $this->seedSignedInAccount($browser);
        $originalEmail = $userAccount->email;

        $crawler = $browser->request('GET', '/en/edit-profile/change-email');
        $form = $crawler->selectButton('Change email address')->form();

        $crawler = $browser->submit($form, [
            $form->getName() . '[newEmail]' => sprintf('nope+%s@example.com', bin2hex(random_bytes(4))),
            $form->getName() . '[currentPassword]' => 'not-the-current-passphrase',
        ]);

        // 422, not 200: Turbo Drive discards a 200 answer to a form submission and the error with it
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('not your current password', $crawler->filter('form')->text());

        $reloaded = $browser->getContainer()->get(UserAccountRepository::class)
            ->findByUserId($userAccount->userId);

        self::assertNotNull($reloaded);
        self::assertSame($originalEmail, $reloaded->email);
        self::assertCount(0, self::getMailerMessages());
    }

    private function seedSignedInAccount(KernelBrowser $browser): UserAccount
    {
        $email = sprintf('credentials+%s@example.com', bin2hex(random_bytes(4)));
        $userId = 'msp|' . bin2hex(random_bytes(4));

        $userAccount = new UserAccount(Uuid::uuid7(), $userId, $email, TestClock::now());
        $userAccount->changePassword(password_hash(self::CURRENT_PASSWORD, PASSWORD_ARGON2ID));
        $userAccount->markEmailVerified(TestClock::now());

        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($userAccount);
        $entityManager->persist(
            new Player(Uuid::uuid7(), 'CRED' . bin2hex(random_bytes(2)), $userId, null, TestClock::now()),
        );
        $entityManager->flush();

        $browser->loginUser($userAccount, 'main');

        return $userAccount;
    }
}
