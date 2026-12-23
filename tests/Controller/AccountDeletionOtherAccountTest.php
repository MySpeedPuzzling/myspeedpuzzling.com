<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\AccountDeletedController;
use SpeedPuzzling\Web\Controller\ConfirmAccountDeletionController;
use SpeedPuzzling\Web\Entity\AccountDeletionRequest;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Repository\AccountDeletionRequestRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\NativeAppPurchaseCanaryTest;
use SpeedPuzzling\Web\Tests\OneThingPageAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\AccountDeletionToken;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Session\SessionFactoryInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * The e-mailed deletion link opens the apps (NativeAppLinks, App Store 5.1.1(v)), where the page has no address bar -
 * so it never deletes an account the visitor may take for their own without saying so (ConfirmAccountDeletionController):
 * signed in to ANOTHER account than the link's, the page asks first, and only a recorded Continue (a POST, CSRF bound to
 * this link, in the session for the account that gave it) lets the deletion POST through. Signed out or signed in to the
 * link's own account nothing changed. Same on the web and in both apps.
 */
final class AccountDeletionOtherAccountTest extends WebTestCase
{
    use OneThingPageAssertions;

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
    public function testSignedOutTheLinkDeletesAsBefore(null|string $userAgent): void
    {
        $browser = $this->client($userAgent);
        [$leaving, $player] = $this->seedAccountWithPlayer($browser);
        $path = $this->deletionPath($browser, $leaving);

        $crawler = $browser->request('GET', $path);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="account-deletion-other-account"]'));
        self::assertCount(0, $crawler->filter('[data-testid="account-deletion-other-account-notice"]'));
        self::assertCount(1, $crawler->filter('form input[name="confirm"]'));
        self::assertSame([], $browser->getResponse()->headers->getCookies(), 'No session for a signed-out visitor (#164)');

        $this->confirm($browser, $path);

        self::assertResponseRedirects('/account-deleted');
        self::assertNull($this->reloadAccount($browser, $leaving));
        self::assertNull($this->reloadPlayer($browser, $player));

        $crawler = $browser->followRedirect();
        self::assertCount(0, $crawler->filter('[data-testid="account-deleted-other-account"]'));
        self::assertStringContainsString('Your account has been deleted', $crawler->filter('main')->text());
        self::assertSame([], $browser->getResponse()->headers->getCookies(), 'Still no session for a signed-out visitor');
    }

    #[DataProvider('clients')]
    public function testSignedInToTheLinksOwnAccountItDeletesAndSignsOut(null|string $userAgent): void
    {
        $browser = $this->client($userAgent);
        [$leaving] = $this->seedAccountWithPlayer($browser);
        $path = $this->deletionPath($browser, $leaving);
        $browser->loginUser($leaving, 'main');

        $crawler = $browser->request('GET', $path);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="account-deletion-other-account"]'));
        self::assertCount(1, $crawler->filter('form input[name="confirm"]'));

        $this->confirm($browser, $path);

        self::assertResponseRedirects('/account-deleted');
        self::assertNull($this->reloadAccount($browser, $leaving));
        self::assertNull($this->signedInEmail());

        // The goodbye page tells the apps' tabs the player is signed out (msp-native-auth, auth-state)
        $crawler = $browser->followRedirect();
        self::assertResponseIsSuccessful();

        if ($userAgent !== null) {
            self::assertSame('out', $crawler->filter('meta[name="msp-native-auth"]')->attr('content'));
        }
    }

    /**
     * The load-bearing case: a direct deletion POST - ticked box, valid (stateless) CSRF token - from a visitor signed in
     * to another account deletes nothing without the recorded Continue.
     */
    #[DataProvider('clients')]
    public function testSignedInToAnotherAccountItAsksFirstAndDeletesNothing(null|string $userAgent): void
    {
        $browser = $this->client($userAgent);
        [$leaving, $player] = $this->seedAccountWithPlayer($browser);
        $path = $this->deletionPath($browser, $leaving);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $current = $this->regularPlayersEmail();

        $crawler = $browser->request('GET', $path);

        // Asked first: which account the link deletes, who is signed in - and no deletion form yet
        self::assertResponseIsSuccessful();
        self::assertSame('same-origin', $browser->getResponse()->headers->get('Referrer-Policy'));
        self::assertCount(1, $crawler->filter('[data-testid="account-deletion-other-account"]'));
        self::assertStringContainsString($leaving->email, $crawler->filter('main')->text());
        self::assertStringContainsString('Leaving Soon', $crawler->filter('main')->text());
        self::assertSaysOneThing($crawler, 'account-deletion-other-account', 'This link deletes another account', '/en/my-profile', $path);
        self::assertStringContainsString($leaving->email, $crawler->filter('[data-testid="account-deletion-other-account-continue"]')->text());
        self::assertCount(0, $crawler->filter('form input[name="confirm"]'));
        self::assertSame('/en/my-profile', $crawler->filter('[data-testid="account-deletion-other-account-stay"]')->attr('href'));

        // The deletion POST itself goes back to the question
        $this->confirm($browser, $path);
        self::assertResponseRedirects($path, 303);
        $crawler = $browser->followRedirect();
        self::assertCount(1, $crawler->filter('[data-testid="account-deletion-other-account"]'));

        // Stay: nothing deleted, still the same player, and the link still works afterwards
        self::assertNotNull($this->reloadAccount($browser, $leaving));
        self::assertNotNull($this->reloadPlayer($browser, $player));
        $browser->request('GET', '/en/my-profile');
        self::assertSame($current, $this->signedInEmail());

        $browser->getCookieJar()->clear();
        $crawler = $browser->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('form input[name="confirm"]'), 'The link was not used up');
    }

    #[DataProvider('clients')]
    public function testSignedInToAnotherAccountContinueThenDeletesOnlyTheLinksAccount(null|string $userAgent): void
    {
        $browser = $this->client($userAgent);
        [$leaving, $player] = $this->seedAccountWithPlayer($browser);
        $path = $this->deletionPath($browser, $leaving);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $current = $this->regularPlayersEmail();

        $crawler = $browser->request('GET', $path);
        $browser->submit($crawler->filter('[data-testid="account-deletion-other-account-continue"]')->form());

        // Continue is a POST that records the consent, then back to the page - now the last-chance page, saying who stays
        self::assertResponseRedirects($path, 303);
        $crawler = $browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="account-deletion-other-account"]'));
        self::assertCount(1, $crawler->filter('form input[name="confirm"]'));
        $notice = $crawler->filter('[data-testid="account-deletion-other-account-notice"]');
        self::assertCount(1, $notice);
        self::assertStringContainsString($leaving->email, $notice->text());
        self::assertNotNull($this->reloadAccount($browser, $leaving), 'Continue deletes nothing yet');

        // Without the box ticked it still deletes nothing
        $this->confirm($browser, $path, ticked: false);
        self::assertResponseStatusCodeSame(422);
        self::assertNotNull($this->reloadAccount($browser, $leaving));

        $this->confirm($browser, $path);

        self::assertResponseRedirects('/account-deleted');
        self::assertNull($this->reloadAccount($browser, $leaving));
        self::assertNull($this->reloadPlayer($browser, $player));
        self::assertSame($current, $this->signedInEmail(), 'The other account stays signed in');
        self::assertNull($this->sessionValue($browser, ConfirmAccountDeletionController::SWITCH_SESSION_KEY), 'The consent is used up');

        // The goodbye page names the account that went and the one still signed in - never "Your account has been deleted"
        $crawler = $browser->followRedirect();
        self::assertResponseIsSuccessful();
        $main = $crawler->filter('main')->text();
        self::assertSaysOneThing($crawler, 'account-deleted-other-account', 'The account has been deleted', '/en/my-profile');
        self::assertStringContainsString($leaving->email, $main);
        self::assertStringContainsString('Leaving Soon', $main);
        self::assertStringContainsString("You're still signed in as", $crawler->filter('[data-testid="account-deleted-other-account"] .one-thing-note')->text());
        self::assertStringNotContainsString('Your account has been deleted', $main);
        self::assertStringNotContainsString('create a new account', $main);
        self::assertSame('/en/my-profile', $crawler->filter('[data-testid="account-deleted-to-profile"]')->attr('href'));

        // Once: opened again it is the plain goodbye page
        $crawler = $browser->request('GET', '/account-deleted');
        self::assertCount(0, $crawler->filter('[data-testid="account-deleted-other-account"]'));

        $browser->request('GET', '/en/edit-profile');
        self::assertResponseIsSuccessful();
    }

    /**
     * The deletion form: a plain form on the web (as always), through Turbo in the apps - a plain WebView POST answered
     * with a page loads it without Hotwire's bridge and the tab's next visit fails (Android walk 2026-12-07). The
     * goodbye page replaces the last-chance page, so Back never returns to a used link.
     */
    #[DataProvider('clients')]
    public function testTheDeletionFormGoesThroughTurboOnlyInTheApps(null|string $userAgent): void
    {
        $browser = $this->client($userAgent);
        [$leaving] = $this->seedAccountWithPlayer($browser);
        $path = $this->deletionPath($browser, $leaving);

        $form = $browser->request('GET', $path)->filter('form[action="' . $path . '"]');
        self::assertCount(1, $form);

        if ($userAgent === null) {
            self::assertSame('false', $form->attr('data-turbo'));
            self::assertNull($form->attr('data-turbo-action'));
        } else {
            self::assertNull($form->attr('data-turbo'));
            self::assertSame('replace', $form->attr('data-turbo-action'));
        }
    }

    /**
     * The consent lasts 10 minutes: an older one - or one whose expiry is not a number - counts for nothing
     */
    #[DataProvider('clients')]
    public function testAnExpiredOrMalformedConsentIsRefused(null|string $userAgent): void
    {
        $browser = $this->client($userAgent);
        [$leaving] = $this->seedAccountWithPlayer($browser);
        $path = $this->deletionPath($browser, $leaving);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', $path);
        $browser->submit($crawler->filter('[data-testid="account-deletion-other-account-continue"]')->form());
        $consent = $this->sessionValue($browser, ConfirmAccountDeletionController::SWITCH_SESSION_KEY);
        self::assertIsArray($consent);
        self::assertIsInt($consent['expires_at']);
        $givenAt = $consent['expires_at'] - 600;

        foreach (['ten minutes and a second ago' => $givenAt - 1, 'expired just now' => $givenAt, 'not a number' => 'never', 'a numeric string' => (string) ($givenAt + 3600)] as $case => $expiresAt) {
            $this->putIntoSession($browser, ConfirmAccountDeletionController::SWITCH_SESSION_KEY, ['expires_at' => $expiresAt] + $consent);

            $crawler = $browser->request('GET', $path);
            self::assertCount(1, $crawler->filter('[data-testid="account-deletion-other-account"]'), $case);
            self::assertCount(0, $crawler->filter('form input[name="confirm"]'), $case);

            $this->confirm($browser, $path);
            self::assertResponseRedirects($path, 303, $case);
            self::assertNotNull($this->reloadAccount($browser, $leaving), $case);
        }
    }

    /**
     * The goodbye page of a signed-out visitor and of the account's own browser stays as it was - and a marker left in
     * the session for another account does not change it
     */
    #[DataProvider('clients')]
    public function testTheOwnAccountsGoodbyePageIsUnchanged(null|string $userAgent): void
    {
        $browser = $this->client($userAgent);
        [$leaving] = $this->seedAccountWithPlayer($browser);
        $path = $this->deletionPath($browser, $leaving);
        $browser->loginUser($leaving, 'main');

        $this->confirm($browser, $path);
        self::assertResponseRedirects('/account-deleted');
        $crawler = $browser->followRedirect();

        self::assertCount(0, $crawler->filter('[data-testid="account-deleted-other-account"]'));
        self::assertStringContainsString('Your account has been deleted', $crawler->filter('main')->text());
        self::assertStringContainsString('create a new account', $crawler->filter('main')->text());

        // A marker naming somebody else than who is signed in now: the plain page
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->putIntoSession($browser, AccountDeletedController::OTHER_ACCOUNT_SESSION_KEY, [
            'email' => 'someone@example.com',
            'player' => 'Someone',
            'signed_in_user_id' => 'not-the-signed-in-account',
            'expires_at' => TestClock::now()->getTimestamp() + 60,
        ]);
        $crawler = $browser->request('GET', '/account-deleted');
        self::assertCount(0, $crawler->filter('[data-testid="account-deleted-other-account"]'));
        self::assertStringContainsString('Your account has been deleted', $crawler->filter('main')->text());
    }

    /**
     * The marker is for the redirect right after the deletion: one left behind (the redirect never followed) neither
     * names the other account later nor stays in the session once read; one without an expiry counts for nothing
     */
    #[DataProvider('clients')]
    public function testAnOldOtherAccountMarkerIsIgnoredAndDropped(null|string $userAgent): void
    {
        $browser = $this->client($userAgent);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/my-profile');
        $regular = self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertNotNull($regular->userId);
        $signedIn = self::getContainer()->get(UserAccountRepository::class)->findByUserId($regular->userId);
        self::assertNotNull($signedIn);

        $marker = ['email' => 'someone@example.com', 'player' => 'Someone', 'signed_in_user_id' => $signedIn->userId];

        foreach (['expired' => ['expires_at' => TestClock::now()->getTimestamp() - 1], 'no expiry' => []] as $case => $expiry) {
            $this->putIntoSession($browser, AccountDeletedController::OTHER_ACCOUNT_SESSION_KEY, $marker + $expiry);

            $crawler = $browser->request('GET', '/account-deleted');
            self::assertCount(0, $crawler->filter('[data-testid="account-deleted-other-account"]'), $case);
            self::assertStringNotContainsString('someone@example.com', $crawler->filter('main')->text(), $case);
            self::assertNull($this->sessionValue($browser, AccountDeletedController::OTHER_ACCOUNT_SESSION_KEY), $case . ': dropped once read');
        }

        // A fresh one for this account does name it - the check above is about the expiry, not the shape
        $this->putIntoSession($browser, AccountDeletedController::OTHER_ACCOUNT_SESSION_KEY, $marker + ['expires_at' => TestClock::now()->getTimestamp() + 60]);
        $crawler = $browser->request('GET', '/account-deleted');
        self::assertCount(1, $crawler->filter('[data-testid="account-deleted-other-account"]'));
    }

    /**
     * Nothing in the link can stand for the consent: a crafted query still gets the question.
     */
    #[DataProvider('clients')]
    public function testACraftedLinkCannotSkipTheQuestion(null|string $userAgent): void
    {
        $browser = $this->client($userAgent);
        [$leaving] = $this->seedAccountWithPlayer($browser);
        $path = $this->deletionPath($browser, $leaving);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        foreach (['?switch=1', '?confirm=1', '?' . ConfirmAccountDeletionController::SWITCH_FIELD . '=1'] as $query) {
            $crawler = $browser->request('GET', $path . $query);

            self::assertResponseIsSuccessful($query);
            self::assertCount(1, $crawler->filter('[data-testid="account-deletion-other-account"]'), $query);
            self::assertCount(0, $crawler->filter('form input[name="confirm"]'), $query);
        }

        self::assertNotNull($this->reloadAccount($browser, $leaving));
    }

    #[DataProvider('clients')]
    public function testContinueWithoutOrWithAWrongCsrfTokenIsRefused(null|string $userAgent): void
    {
        $browser = $this->client($userAgent);
        [$leaving] = $this->seedAccountWithPlayer($browser);
        [$otherLeaving] = $this->seedAccountWithPlayer($browser);
        $path = $this->deletionPath($browser, $leaving);
        $otherPath = $this->deletionPath($browser, $otherLeaving);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // A real Continue token - of another deletion link's question - does not count for this one
        $otherToken = (string) $browser->request('GET', $otherPath)
            ->filter('input[name="' . ConfirmAccountDeletionController::SWITCH_FIELD . '"]')->attr('value');
        self::assertNotSame('', $otherToken);
        $browser->request('GET', $path);

        foreach (['missing' => [], 'wrong' => [ConfirmAccountDeletionController::SWITCH_FIELD => 'not-the-token'], 'another link' => [ConfirmAccountDeletionController::SWITCH_FIELD => $otherToken]] as $case => $body) {
            $browser->request('POST', $path, $body);
            self::assertResponseRedirects($path, 303, $case);

            $crawler = $browser->followRedirect();
            self::assertCount(1, $crawler->filter('[data-testid="account-deletion-other-account"]'), $case);
            self::assertCount(0, $crawler->filter('form input[name="confirm"]'), $case);

            // ... and the deletion POST after it still goes back to the question
            $this->confirm($browser, $path);
            self::assertResponseRedirects($path, 303, $case);
        }

        self::assertNotNull($this->reloadAccount($browser, $leaving));
        self::assertNotNull($this->reloadAccount($browser, $otherLeaving));
    }

    /**
     * The consent belongs to the account that gave it: signed in as somebody else afterwards (the same browser, the
     * same session data), the question comes again and the deletion POST is refused.
     */
    #[DataProvider('clients')]
    public function testAConsentDoesNotCarryOverToAnotherSignedInAccount(null|string $userAgent): void
    {
        $browser = $this->client($userAgent);
        [$leaving] = $this->seedAccountWithPlayer($browser);
        $path = $this->deletionPath($browser, $leaving);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', $path);
        $browser->submit($crawler->filter('[data-testid="account-deletion-other-account-continue"]')->form());
        $crawler = $browser->followRedirect();
        self::assertCount(1, $crawler->filter('form input[name="confirm"]'), 'Confirmed by the first account');
        $consent = $this->sessionValue($browser, ConfirmAccountDeletionController::SWITCH_SESSION_KEY);
        self::assertIsArray($consent);

        // Another account in the same browser, carrying the first account's consent in its session
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->putIntoSession($browser, ConfirmAccountDeletionController::SWITCH_SESSION_KEY, $consent);

        $crawler = $browser->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="account-deletion-other-account"]'));
        self::assertCount(0, $crawler->filter('form input[name="confirm"]'));

        $this->confirm($browser, $path);
        self::assertResponseRedirects($path, 303);
        self::assertNotNull($this->reloadAccount($browser, $leaving));
    }

    /**
     * The page is locale-free and negotiates its language (NativeAuthPageSubscriber): opened by a signed-in player - in
     * the apps nearly always - it must not overwrite the language saved on their profile
     * (UserLocaleListener::KEEPS_PLAYER_LOCALE).
     */
    #[DataProvider('clients')]
    public function testOpeningItSignedInKeepsThePlayersSavedLanguage(null|string $userAgent): void
    {
        $browser = $this->client($userAgent);
        [$leaving] = $this->seedAccountWithPlayer($browser);
        $path = $this->deletionPath($browser, $leaving);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $player = $browser->getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        $player->changeLocale('cs');
        $browser->getContainer()->get(EntityManagerInterface::class)->flush();

        $browser->setServerParameter('HTTP_ACCEPT_LANGUAGE', 'de');
        $crawler = $browser->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertSame('cs', $this->savedLocaleOfTheRegularPlayer($browser), 'the question');

        // ... and all the way through: Continue, the last-chance page, the deletion, B's goodbye page (B is signed in there)
        $browser->submit($crawler->filter('[data-testid="account-deletion-other-account-continue"]')->form());
        $browser->followRedirect();
        self::assertSame('cs', $this->savedLocaleOfTheRegularPlayer($browser), 'the last-chance page');

        $this->confirm($browser, $path);
        self::assertResponseRedirects('/account-deleted');
        $crawler = $browser->followRedirect();
        self::assertCount(1, $crawler->filter('[data-testid="account-deleted-other-account"]'));
        self::assertSame('cs', $this->savedLocaleOfTheRegularPlayer($browser), 'the goodbye page');
    }

    private function savedLocaleOfTheRegularPlayer(KernelBrowser $browser): null|string
    {
        $browser->getContainer()->get(EntityManagerInterface::class)->clear();

        return $browser->getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR)->locale;
    }

    private function confirm(KernelBrowser $browser, string $path, bool $ticked = true): Crawler
    {
        // The deletion form's own CSRF token is stateless (same-origin), as on the page
        $fields = ['_token' => 'csrf-token'];

        if ($ticked) {
            $fields['confirm'] = '1';
        }

        return $browser->request('POST', $path, $fields, [], ['HTTP_ORIGIN' => 'http://localhost']);
    }

    private function client(null|string $userAgent): KernelBrowser
    {
        return self::createClient(server: ['HTTP_ACCEPT_LANGUAGE' => 'en'] + ($userAgent === null ? [] : ['HTTP_USER_AGENT' => $userAgent]));
    }

    private function deletionPath(KernelBrowser $browser, UserAccount $userAccount): string
    {
        $token = AccountDeletionToken::generate();

        $browser->getContainer()->get(AccountDeletionRequestRepository::class)->save(new AccountDeletionRequest(
            Uuid::uuid7(),
            $userAccount,
            $token->selector,
            $token->hashedVerifier(),
            TestClock::now()->modify('-30 minutes'),
            TestClock::now()->modify('+30 minutes'),
        ));
        $browser->getContainer()->get(EntityManagerInterface::class)->flush();

        return '/delete-account/' . $token->toString();
    }

    private function signedInEmail(): null|string
    {
        $user = self::getContainer()->get(TokenStorageInterface::class)->getToken()?->getUser();

        return $user instanceof UserAccount ? $user->email : null;
    }

    private function regularPlayersEmail(): string
    {
        $player = self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertNotNull($player->userId);
        $account = self::getContainer()->get(UserAccountRepository::class)->findByUserId($player->userId);
        self::assertNotNull($account);

        return $account->email;
    }

    private function reloadAccount(KernelBrowser $browser, UserAccount $userAccount): null|UserAccount
    {
        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        return $entityManager->find(UserAccount::class, $userAccount->id);
    }

    private function reloadPlayer(KernelBrowser $browser, Player $player): null|Player
    {
        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        return $entityManager->find(Player::class, $player->id);
    }

    private function sessionValue(KernelBrowser $browser, string $key): mixed
    {
        $session = $this->openSession($browser);
        $value = $session->get($key);
        $session->save();

        return $value;
    }

    private function putIntoSession(KernelBrowser $browser, string $key, mixed $value): void
    {
        $session = $this->openSession($browser);
        $session->set($key, $value);
        $session->save();
    }

    private function openSession(KernelBrowser $browser): SessionInterface
    {
        /** @var SessionFactoryInterface $factory */
        $factory = self::getContainer()->get('session.factory');
        $session = $factory->createSession();
        $cookie = $browser->getCookieJar()->get($session->getName(), '/', 'localhost') ?? $browser->getCookieJar()->get($session->getName());
        self::assertNotNull($cookie, 'The browser holds a session');
        $session->setId($cookie->getValue());
        $session->start();

        return $session;
    }

    /**
     * @return array{UserAccount, Player}
     */
    private function seedAccountWithPlayer(KernelBrowser $browser): array
    {
        $userId = 'msp|' . bin2hex(random_bytes(4));
        $email = sprintf('other.account+%s@example.com', bin2hex(random_bytes(4)));

        $userAccount = new UserAccount(Uuid::uuid7(), $userId, $email, TestClock::now());
        $userAccount->changePassword(password_hash('a-properly-long-passphrase', PASSWORD_ARGON2ID));
        $player = new Player(Uuid::uuid7(), 'OA' . bin2hex(random_bytes(2)), $userId, 'Leaving Soon', TestClock::now());

        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($userAccount);
        $entityManager->persist($player);
        $entityManager->flush();

        return [$userAccount, $player];
    }
}
