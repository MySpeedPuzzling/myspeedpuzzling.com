<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Security;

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
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * The sign-in link's POST is never signed in when another site sends it (SignInLinkCrossSiteGuard): login CSRF - a page
 * elsewhere posting its own valid link would skip the "You're signed in as X" question. Sent back to the link page as a
 * GET instead, where the usual rules apply. Our own page's POST (same-origin), old browsers without the headers and the
 * apps' WebViews sign in as before.
 */
final class SignInLinkCrossSiteGuardTest extends WebTestCase
{
    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function crossSiteHeaders(): iterable
    {
        yield 'Sec-Fetch-Site cross-site' => [['HTTP_SEC_FETCH_SITE' => 'cross-site']];
        yield 'Sec-Fetch-Site same-site (a sibling subdomain)' => [['HTTP_SEC_FETCH_SITE' => 'same-site']];
        yield 'Origin of another site, no Sec-Fetch-Site' => [['HTTP_ORIGIN' => 'https://evil.example']];
        yield 'Sec-Fetch-Site wins over a same Origin' => [['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_ORIGIN' => 'http://localhost']];
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function ownHeaders(): iterable
    {
        yield 'Sec-Fetch-Site same-origin' => [['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ORIGIN' => 'http://localhost']];
        yield 'Sec-Fetch-Site none' => [['HTTP_SEC_FETCH_SITE' => 'none']];
        yield 'own Origin, no Sec-Fetch-Site' => [['HTTP_ORIGIN' => 'http://localhost']];
        yield 'no headers (an old browser)' => [[]];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('crossSiteHeaders')]
    public function testACrossSitePostSignsNobodyInAndGoesBackToTheLinkPage(array $headers): void
    {
        $browser = self::createClient();
        $url = $this->linkFor($browser, $this->seedAccount($browser));
        $browser->getCookieJar()->clear();

        $browser->request('POST', '/login-link/check', $this->fieldsOf($url), [], $headers);

        self::assertResponseRedirects($this->pathOf($url), 303);
        self::assertNull($this->signedInEmail(), 'Not signed in');
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('ownHeaders')]
    public function testOurOwnPostStillSignsIn(array $headers): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser);
        $url = $this->linkFor($browser, $email);
        $browser->getCookieJar()->clear();

        $browser->request('POST', '/login-link/check', $this->fieldsOf($url), [], $headers);

        self::assertTrue($browser->getResponse()->isRedirect());
        self::assertSame($email, $this->signedInEmail());
    }

    public function testInTheAppsTheirOwnPostStillSignsInAndACrossSiteOneDoesNot(): void
    {
        foreach (NativeAppPurchaseCanaryTest::APP_USER_AGENTS as $platform => $userAgent) {
            self::ensureKernelShutdown();
            $browser = self::createClient(server: ['HTTP_USER_AGENT' => $userAgent]);
            $email = $this->seedAccount($browser);
            $url = $this->linkFor($browser, $email);

            $browser->request('POST', '/login-link/check', $this->fieldsOf($url), [], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
            self::assertResponseRedirects($this->pathOf($url), 303, $platform);
            self::assertNull($this->signedInEmail(), $platform);

            // The page's own submit (the WebView posts same-origin)
            $crawler = $browser->request('GET', $url, server: ['HTTP_SEC_FETCH_SITE' => 'none']);
            $form = $crawler->filter('#sign-in-link-check-form')->form();
            $browser->request('POST', '/login-link/check', $form->getValues(), [], ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ORIGIN' => 'http://localhost']);

            self::assertTrue($browser->getResponse()->isRedirect(), $platform);
            self::assertSame($email, $this->signedInEmail(), $platform);
        }
    }

    /**
     * The case the guard is for: signed in as somebody, a page elsewhere posts its own link. The visitor lands on the
     * question instead and stays who they were.
     */
    public function testSignedInToAnotherAccountACrossSitePostEndsOnTheQuestion(): void
    {
        $browser = self::createClient();
        $url = $this->linkFor($browser, $this->seedAccount($browser));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('POST', '/login-link/check', $this->fieldsOf($url), [], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
        self::assertResponseRedirects($this->pathOf($url), 303);

        $crawler = $browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="sign-in-link-switch"]'));
        self::assertSame($this->regularPlayersEmail(), $this->signedInEmail());
    }

    public function testACrossSitePostWithoutTheLinkFieldsGoesToTheRequestForm(): void
    {
        $browser = self::createClient();

        $browser->request('POST', '/login-link/check', ['user' => 'x'], [], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);

        self::assertResponseRedirects('/login-link', 303);
    }

    /**
     * @return array{user: string, expires: string, hash: string}
     */
    private function fieldsOf(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertIsString($query['user'] ?? null);
        self::assertIsString($query['expires'] ?? null);
        self::assertIsString($query['hash'] ?? null);

        return ['user' => $query['user'], 'expires' => $query['expires'], 'hash' => $query['hash']];
    }

    /** The link's path + query, as the guard's redirect builds it */
    private function pathOf(string $url): string
    {
        return self::getContainer()->get(UrlGeneratorInterface::class)->generate('sign_in_link_check', $this->fieldsOf($url));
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

    private function seedAccount(KernelBrowser $browser): string
    {
        $email = sprintf('crosssite+%s@example.com', bin2hex(random_bytes(4)));
        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new UserAccount(Uuid::uuid7(), 'msp|' . bin2hex(random_bytes(4)), $email, TestClock::now()));
        $entityManager->flush();

        return $email;
    }

    /**
     * Asks for a link through the real form (in this browser / WebView) and returns the URL from the e-mail.
     */
    private function linkFor(KernelBrowser $browser, string $email): string
    {
        // Fresh client IP per request: the per-IP limiter's cache outlives the test
        $browser->setServerParameter('REMOTE_ADDR', sprintf('198.51.100.%d', random_int(1, 254)));
        $browser->request('POST', '/login-link', ['email' => $email, '_token' => 'csrf-token'], [], ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects('/login-link/sent', 303);

        $message = self::getMailerMessages()[0] ?? null;
        self::assertInstanceOf(Email::class, $message);
        self::assertSame(1, preg_match('#(https?://[^"\s]*/login-link/check\?[^"\s]+)#', (string) $message->getHtmlBody(), $matches));

        return html_entity_decode($matches[1]);
    }
}
