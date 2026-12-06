<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\NativeAppPurchaseCanaryTest;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * A reset link never switches accounts silently (PasswordResetController): the form names the account it resets, and a
 * visitor signed in to another account is asked first - someone could send their own reset link, and in the apps the
 * link opens the app, where the form is a sheet without an address bar. Same on the web and in both apps.
 */
final class PasswordResetAccountSwitchTest extends WebTestCase
{
    private const string NEW_PASSWORD = 'a-brand-new-passphrase';

    /**
     * @return iterable<string, array{null|string}>
     */
    public static function clients(): iterable
    {
        yield 'web' => [null];

        foreach (NativeAppPurchaseCanaryTest::APP_USER_AGENTS as $platform => $userAgent) {
            yield $platform => [$userAgent];
        }
    }

    #[DataProvider('clients')]
    public function testSignedOutTheFormNamesTheAccountAndSavingSignsIn(null|string $userAgent): void
    {
        $browser = $this->client($userAgent);
        $email = $this->seedAccount($browser);
        $resetPath = $this->resetPath($browser, $email);

        $crawler = $browser->request('GET', $resetPath);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString($email, $crawler->filter('[data-testid="password-reset-account"]')->text());
        self::assertCount(0, $crawler->filter('[data-testid="password-reset-switch"]'));

        $this->submitNewPassword($browser, $crawler);

        self::assertResponseRedirects('/en/my-profile', 303);
        self::assertSame($email, $this->signedInEmail());
    }

    #[DataProvider('clients')]
    public function testSignedInToTheSameAccountTheFormComesAtOnce(null|string $userAgent): void
    {
        $browser = $this->client($userAgent);
        $email = $this->seedAccount($browser);
        $resetPath = $this->resetPath($browser, $email);
        $account = self::getContainer()->get(UserAccountRepository::class)->findByEmail($email);
        self::assertNotNull($account);
        $browser->loginUser($account, 'main');

        $crawler = $browser->request('GET', $resetPath);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="password-reset-switch"]'));
        $this->submitNewPassword($browser, $crawler);

        self::assertResponseRedirects('/en/my-profile', 303);
        self::assertSame($email, $this->signedInEmail());
    }

    #[DataProvider('clients')]
    public function testSignedInToAnotherAccountStayKeepsTheSessionAndTheLink(null|string $userAgent): void
    {
        $browser = $this->client($userAgent);
        $email = $this->seedAccount($browser);
        $resetPath = $this->resetPath($browser, $email);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $current = $this->regularPlayersEmail();

        $crawler = $browser->request('GET', $resetPath);

        // Asked first: who is signed in, which account the link resets - and no form yet
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="password-reset-switch"]'));
        self::assertStringContainsString($email, $crawler->filter('[data-testid="password-reset-switch-continue"]')->text());
        self::assertCount(0, $crawler->filter('form input[type="password"]'));
        self::assertSame('/en/my-profile', $crawler->filter('[data-testid="password-reset-switch-stay"]')->attr('href'));

        // A POST without Continue changes nothing either
        $browser->request('POST', $resetPath, ['reset_password_form' => ['plainPassword' => self::NEW_PASSWORD]]);
        self::assertResponseRedirects($resetPath, 303);
        $crawler = $browser->followRedirect();
        self::assertCount(1, $crawler->filter('[data-testid="password-reset-switch"]'));

        // Stay: still the same player, the password unchanged, and the link still works afterwards
        $browser->request('GET', '/en/my-profile');
        self::assertSame($current, $this->signedInEmail());
        self::assertFalse($this->passwordIs($email, self::NEW_PASSWORD));

        $browser->getCookieJar()->clear();
        $crawler = $browser->request('GET', $resetPath);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="password-reset-account"]'), 'The link was not used up');
    }

    #[DataProvider('clients')]
    public function testSignedInToAnotherAccountContinueResetsAndSwitches(null|string $userAgent): void
    {
        $browser = $this->client($userAgent);
        $email = $this->seedAccount($browser);
        $resetPath = $this->resetPath($browser, $email);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', $resetPath);
        $crawler = $browser->click($crawler->filter('[data-testid="password-reset-switch-continue"]')->link());

        self::assertResponseIsSuccessful();
        self::assertStringContainsString($email, $crawler->filter('[data-testid="password-reset-account"]')->text());
        $this->submitNewPassword($browser, $crawler);

        self::assertResponseRedirects('/en/my-profile', 303);
        self::assertSame($email, $this->signedInEmail());
        self::assertTrue($this->passwordIs($email, self::NEW_PASSWORD));
    }

    private function client(null|string $userAgent): KernelBrowser
    {
        return self::createClient(server: $userAgent === null ? [] : ['HTTP_USER_AGENT' => $userAgent]);
    }

    private function submitNewPassword(KernelBrowser $browser, Crawler $crawler): void
    {
        $form = $crawler->selectButton('Save and sign in')->form();
        $browser->submit($form, [$form->getName() . '[plainPassword]' => self::NEW_PASSWORD]);
    }

    private function signedInEmail(): null|string
    {
        $user = self::getContainer()->get(TokenStorageInterface::class)->getToken()?->getUser();

        return $user instanceof UserAccount ? $user->email : null;
    }

    private function passwordIs(string $email, string $password): bool
    {
        $account = self::getContainer()->get(UserAccountRepository::class)->findByEmail($email);
        self::assertNotNull($account);

        return self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($account, $password);
    }

    private function regularPlayersEmail(): string
    {
        $player = self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertNotNull($player->userId);
        $account = self::getContainer()->get(UserAccountRepository::class)->findByUserId($player->userId);
        self::assertNotNull($account);

        return $account->email;
    }

    private function resetPath(KernelBrowser $browser, string $email): string
    {
        // Fresh client IP per request: the per-IP limiter's cache outlives the test
        $browser->setServerParameter('REMOTE_ADDR', sprintf('203.0.113.%d', random_int(1, 254)));
        $browser->request('POST', '/password-reset', ['email' => $email, '_token' => 'csrf-token'], [], ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects('/password-reset/sent', 303);

        $message = array_last(self::getMailerMessages());
        self::assertInstanceOf(Email::class, $message);
        self::assertSame(1, preg_match('#(/password-reset/[0-9a-f]{64})#', (string) $message->getHtmlBody(), $matches));

        return $matches[1];
    }

    private function seedAccount(KernelBrowser $browser): string
    {
        $email = sprintf('reset.switch+%s@example.com', bin2hex(random_bytes(4)));
        $userAccount = new UserAccount(Uuid::uuid7(), 'msp|' . bin2hex(random_bytes(4)), $email, TestClock::now());
        $userAccount->changePassword(password_hash('the-real-password', PASSWORD_ARGON2ID));

        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($userAccount);
        $entityManager->flush();

        return $email;
    }
}
