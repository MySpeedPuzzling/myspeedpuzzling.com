<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\AccountEmailChange;
use SpeedPuzzling\Web\Entity\OauthIdentity;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Message\UndoEmailChange;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Tests\OneThingPageAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\EmailChangeUndoToken;
use SpeedPuzzling\Web\Value\OauthProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Put my address back" (docs/features/auth-hardening/email-change-notice.md)
 */
final class UndoEmailChangeControllerTest extends WebTestCase
{
    use OneThingPageAssertions;

    private const array ENGLISH = ['HTTP_ACCEPT_LANGUAGE' => 'en'];

    /**
     * Mail scanners open every link
     */
    public function testOpeningTheLinkOnlyAsks(): void
    {
        $browser = self::createClient();
        $account = $this->account($browser);
        $path = '/undo-email-change/' . $this->undoOf($browser, $account);

        $crawler = $browser->request('GET', $path, server: self::ENGLISH);

        self::assertResponseIsSuccessful();
        $page = self::assertSaysOneThing($crawler, 'undo-email-change', 'Put your old address back?', $path, '/')->text();
        self::assertStringContainsString('from owner@example.com to ta•••@example.org (14 Oct 2026', $page);
        self::assertStringNotContainsString($account->email, (string) $browser->getResponse()->getContent(), 'The old mailbox may be a stranger\'s by now');
        self::assertSame([], $browser->getResponse()->headers->getCookies());
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertSame('same-origin', $browser->getResponse()->headers->get('Referrer-Policy'));
        self::assertSame('taken.over@example.org', $this->reload($browser, $account)->email);
    }

    public function testTheButtonPutsItBackAndLeadsToANewPassword(): void
    {
        $browser = self::createClient();
        $account = $this->account($browser);
        $crawler = $browser->request('GET', '/undo-email-change/' . $this->undoOf($browser, $account), server: self::ENGLISH);

        $browser->submit($crawler->filter('[data-testid="undo-email-change-form"]')->form());

        self::assertResponseStatusCodeSame(303);
        self::assertMatchesRegularExpression('~^/password-reset/[0-9a-f]{64}$~', (string) $browser->getResponse()->headers->get('Location'));
        self::assertSame('owner@example.com', $this->reload($browser, $account)->email);

        $crawler = $browser->followRedirect();
        self::assertStringContainsString('owner@example.com is your address again', $crawler->filter('[data-flash="stays"]')->text());
        $form = $crawler->selectButton('Save and sign in')->form();
        $browser->submit($form, [$form->getName() . '[plainPassword]' => 'only-the-owner-knows-this']);
        self::assertResponseRedirects();
        $browser->request('GET', '/en/settings/security');
        self::assertResponseIsSuccessful();
    }

    /**
     * It has no password whose change would end its sessions
     */
    public function testAnOpenSessionOfAnAccountWithoutAPasswordEnds(): void
    {
        $browser = self::createClient();
        $account = $this->account($browser, password: false);
        $token = $this->undoOf($browser, $account);
        $browser->loginUser($account, 'main');
        $browser->request('GET', '/en/settings/security');
        self::assertResponseIsSuccessful();

        // From another device
        $browser->getContainer()->get(MessageBusInterface::class)->dispatch(new UndoEmailChange($token));

        $browser->request('GET', '/en/settings/security');
        self::assertResponseStatusCodeSame(302);
        self::assertStringContainsString('/login', (string) $browser->getResponse()->headers->get('Location'));
    }

    public function testWithoutAPasswordItLeadsToTheUsualSignIn(): void
    {
        $browser = self::createClient();
        $account = $this->account($browser, password: false);
        // Signed in on this very device: it is signed out like every other
        $browser->loginUser($account, 'main');

        $browser->request('POST', '/undo-email-change/' . $this->undoOf($browser, $account), server: self::ENGLISH);

        self::assertResponseStatusCodeSame(303);
        $browser->followRedirect();
        while ($browser->getResponse()->isRedirection()) {
            $browser->followRedirect();
        }
        self::assertStringContainsString('/login', $browser->getRequest()->getPathInfo());
        self::assertStringContainsString('Sign in as you did before', $browser->getCrawler()->filter('[data-flash="stays"]')->text());
    }

    public function testDeadLinksHelp(): void
    {
        $browser = self::createClient();
        $account = $this->account($browser);
        $expired = $this->undoOf($browser, $account, '-8 days');

        foreach (
            [
            [str_repeat('ab', 32), 'This link does not work'],
            ['cut0ff', 'This link does not work'],
            [$expired, 'It\'s too late for this link'],
            ] as [$token, $title]
        ) {
            $crawler = $browser->request('GET', '/undo-email-change/' . $token, server: self::ENGLISH);
            self::assertResponseIsSuccessful();
            self::assertSaysOneThing($crawler, 'undo-email-change-dead', $title, '/en/contact');

            // Turbo Drive throws a page away that answers a form with 200
            $browser->request('POST', '/undo-email-change/' . $token, server: self::ENGLISH);
            self::assertResponseStatusCodeSame(422);
        }

        self::assertSame('taken.over@example.org', $this->reload($browser, $account)->email);
    }

    public function testAnAddressAnotherAccountHasByNowIsSaidSo(): void
    {
        $browser = self::createClient();
        $account = $this->account($browser);
        $token = $this->undoOf($browser, $account);
        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new UserAccount(Uuid::uuid7(), 'msp|' . Uuid::uuid7()->toString(), 'owner@example.com', TestClock::now()));
        $entityManager->flush();

        $crawler = $browser->request('POST', '/undo-email-change/' . $token, server: self::ENGLISH);

        self::assertResponseStatusCodeSame(422);
        self::assertSaysOneThing($crawler, 'undo-email-change-dead', 'We can\'t put this address back', '/en/contact');
        self::assertSame('taken.over@example.org', $this->reload($browser, $account)->email);
    }

    private function account(KernelBrowser $browser, bool $password = true): UserAccount
    {
        $userId = 'msp|' . Uuid::uuid7()->toString();
        $account = new UserAccount(Uuid::uuid7(), $userId, 'taken.over@example.org', TestClock::now()->modify('-1 year'));

        if ($password) {
            $account->changePassword(password_hash('the-owners-passphrase', PASSWORD_ARGON2ID));
        }

        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($account);
        $entityManager->persist(new Player(Uuid::uuid7(), 'UC' . bin2hex(random_bytes(3)), $userId, null, TestClock::now()));

        if ($password === false) {
            $entityManager->persist(new OauthIdentity(
                Uuid::uuid7(),
                $account,
                OauthProvider::Google,
                Uuid::uuid7()->toString(),
                'owner@example.com',
                TestClock::now()->modify('-1 year'),
            ));
        }

        $entityManager->flush();

        return $account;
    }

    private function undoOf(KernelBrowser $browser, UserAccount $account, string $changed = '-1 hour'): string
    {
        $token = EmailChangeUndoToken::generate();
        $changedAt = TestClock::now()->modify($changed);
        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new AccountEmailChange(
            Uuid::uuid7(),
            $account,
            'owner@example.com',
            $token->selector,
            $token->hashedVerifier(),
            $changedAt,
            $changedAt->modify('+7 days'),
        ));
        $entityManager->flush();

        return $token->toString();
    }

    private function reload(KernelBrowser $browser, UserAccount $account): UserAccount
    {
        $browser->getContainer()->get(EntityManagerInterface::class)->clear();
        $reloaded = $browser->getContainer()->get(UserAccountRepository::class)->findByUserId($account->userId);
        self::assertNotNull($reloaded);

        return $reloaded;
    }
}
