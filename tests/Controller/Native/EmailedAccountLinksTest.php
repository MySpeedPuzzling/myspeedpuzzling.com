<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Message\RequestAccountDeletion;
use SpeedPuzzling\Web\Message\SendAccountDeletionLink;
use SpeedPuzzling\Web\Message\SendEmailVerificationLink;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Services\Native\NativeAppLinks;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\NativeAppPurchaseCanaryTest;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\AccountDeletionToken;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Mime\Email;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * The account e-mails' links open the apps (docs/features/mobile-apps/links-and-quick-actions.md, "E-mailed account
 * links"): TestFlight 1191 opened the address confirmation in Safari - `/verify-email` was not in the
 * apple-app-site-association, nor `/password-reset/{token}`. Taken from the mails as sent, so a changed URL (a new path,
 * a locale prefix, a redirect host) fails here instead of on a phone. The account deletion link too (App Store
 * 5.1.1(v): the deletion started in the app is confirmed in the app - AccountDeletionOtherAccountTest for the rest).
 */
final class EmailedAccountLinksTest extends WebTestCase
{
    public function testEveryAccountMailLinksToAPageTheAppsOpenInTheMeTab(): void
    {
        $browser = self::createClient();
        $links = [
            'sign-in link' => $this->signInLinkUrl($browser, $this->seedAccount($browser)),
            'address confirmation' => $this->verificationUrl($this->seedAccount($browser)),
            'password reset' => $this->resetUrl($browser, $this->seedAccount($browser)),
            'account deletion' => $this->deletionUrl($this->seedAccount($browser)),
        ];

        $appLinks = self::getContainer()->get(NativeAppLinks::class);
        $iosGlobs = array_map(static fn (array $component): string => $component['/'], $appLinks->appleComponents());
        $tabPatterns = $appLinks->patternsForTab('profile');

        foreach ($links as $mail => $url) {
            $parts = parse_url($url);
            self::assertIsArray($parts, $mail);
            // Straight to the site - a click-tracking redirect through another host would never reach the app
            self::assertSame('localhost', $parts['host'] ?? null, $mail);
            $path = $parts['path'] ?? '';
            $pathAndQuery = $path . (isset($parts['query']) ? '?' . $parts['query'] : '');

            self::assertTrue(self::matchesAny($path, array_map(self::globToRegex(...), $iosGlobs)), "{$mail}: {$path} is not in the apple-app-site-association");
            self::assertTrue(self::matchesAny($path, array_map(self::androidPatternToRegex(...), $appLinks->androidPathPatterns())), "{$mail}: {$path} is not in the Android App Links filter");
            self::assertTrue(self::matchesAny($pathAndQuery, array_map(static fn (string $pattern): string => '#' . $pattern . '#u', $tabPatterns)), "{$mail}: the path configuration names no tab for {$path}");
        }
    }

    /**
     * Opened in an app the confirmation behaves as on the web: the token's account is confirmed and the page says so,
     * whoever the app is signed in as - it never signs anybody in or out.
     */
    public function testTheConfirmationInTheAppsSignedOutAndSignedInAsSomebodyElse(): void
    {
        foreach (NativeAppPurchaseCanaryTest::APP_USER_AGENTS as $platform => $userAgent) {
            foreach (['signed out' => false, 'signed in as another player' => true] as $case => $signedIn) {
                self::ensureKernelShutdown();
                $browser = self::createClient(server: ['HTTP_USER_AGENT' => $userAgent]);
                $message = $platform . ', ' . $case;
                $account = $this->seedAccount($browser);
                $url = $this->verificationUrl($account);

                if ($signedIn) {
                    TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
                }

                $browser->request('GET', $url);

                self::assertResponseIsSuccessful($message);
                self::assertStringContainsString('Email address confirmed', (string) $browser->getResponse()->getContent(), $message);
                $reloaded = self::getContainer()->get(UserAccountRepository::class)->findByEmail($account);
                self::assertNotNull($reloaded?->emailVerifiedAt, $message);

                $user = self::getContainer()->get(TokenStorageInterface::class)->getToken()?->getUser();

                if ($signedIn) {
                    self::assertInstanceOf(UserAccount::class, $user, $message);
                    self::assertSame(self::regularPlayersEmail(), $user->email, $message . ': the app stays signed in as itself');
                } else {
                    self::assertNull($user, $message . ': a confirmation is not a sign-in');
                }
            }
        }
    }

    /**
     * Opened in an app the reset form is the sign-in funnel's sheet (NativePathConfiguration::MODAL_ROUTES); saving
     * signs the app's WebView in and lands on the profile, as on the web.
     */
    public function testThePasswordResetInTheAppsSignsTheAppIn(): void
    {
        foreach (NativeAppPurchaseCanaryTest::APP_USER_AGENTS as $platform => $userAgent) {
            self::ensureKernelShutdown();
            $browser = self::createClient(server: ['HTTP_USER_AGENT' => $userAgent]);
            $account = $this->seedAccount($browser);
            $path = (string) parse_url($this->resetUrl($browser, $account), PHP_URL_PATH);

            $crawler = $browser->request('GET', $path);
            self::assertResponseIsSuccessful($platform);
            $form = $crawler->selectButton('Save and sign in')->form();
            $browser->submit($form, [$form->getName() . '[plainPassword]' => 'a-brand-new-passphrase']);

            self::assertResponseRedirects('/en/my-profile', 303, $platform);
            $user = self::getContainer()->get(TokenStorageInterface::class)->getToken()?->getUser();
            self::assertInstanceOf(UserAccount::class, $user, $platform);
            self::assertSame($account, $user->email, $platform);
        }
    }

    private static function regularPlayersEmail(): string
    {
        $player = self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertNotNull($player->userId);
        $account = self::getContainer()->get(UserAccountRepository::class)->findByUserId($player->userId);
        self::assertNotNull($account);

        return $account->email;
    }

    private function signInLinkUrl(KernelBrowser $browser, string $email): string
    {
        // Fresh client IP per request: the per-IP limiter's cache outlives the test
        $browser->setServerParameter('REMOTE_ADDR', sprintf('198.51.100.%d', random_int(1, 254)));
        $browser->request('POST', '/login-link', ['email' => $email, '_token' => 'csrf-token'], [], ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseStatusCodeSame(303);

        return $this->linkFromLastMail('#(https?://[^"\s]*/login-link/check\?[^"\s]+)#');
    }

    private function verificationUrl(string $email): string
    {
        $account = self::getContainer()->get(UserAccountRepository::class)->findByEmail($email);
        self::assertNotNull($account);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new SendEmailVerificationLink($account->userId, 'en'));

        return $this->linkFromLastMail('#(https?://[^"\s]*/verify-email\?[^"\s]+)#');
    }

    private function resetUrl(KernelBrowser $browser, string $email): string
    {
        $browser->setServerParameter('REMOTE_ADDR', sprintf('203.0.113.%d', random_int(1, 254)));
        $browser->request('POST', '/password-reset', ['email' => $email, '_token' => 'csrf-token'], [], ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects('/password-reset/sent', 303);

        return $this->linkFromLastMail('#(https?://[^"\s]*/password-reset/[0-9a-f]{64})#');
    }

    private function deletionUrl(string $email): string
    {
        $account = self::getContainer()->get(UserAccountRepository::class)->findByEmail($email);
        self::assertNotNull($account);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $handled = $bus->dispatch(new RequestAccountDeletion($account->userId))->last(HandledStamp::class);
        self::assertInstanceOf(HandledStamp::class, $handled);
        $token = $handled->getResult();
        self::assertInstanceOf(AccountDeletionToken::class, $token);
        $bus->dispatch(new SendAccountDeletionLink($account->userId, $token->toString(), 'en'));

        return $this->linkFromLastMail('#(https?://[^"\s]*/delete-account/[0-9a-f]{64})#');
    }

    private function linkFromLastMail(string $regex): string
    {
        $messages = self::getMailerMessages();
        $message = array_last($messages);
        self::assertInstanceOf(Email::class, $message);
        self::assertSame(1, preg_match($regex, (string) $message->getHtmlBody(), $matches), 'The mail carries the link');

        return html_entity_decode($matches[1]);
    }

    private function seedAccount(KernelBrowser $browser): string
    {
        $email = sprintf('app.links+%s@example.com', bin2hex(random_bytes(4)));
        $userAccount = new UserAccount(Uuid::uuid7(), 'msp|' . bin2hex(random_bytes(4)), $email, TestClock::now());
        $userAccount->changePassword(password_hash('the-real-password', PASSWORD_ARGON2ID));

        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($userAccount);
        $entityManager->flush();

        return $email;
    }

    /**
     * @param list<string> $regexes
     */
    private static function matchesAny(string $subject, array $regexes): bool
    {
        foreach ($regexes as $regex) {
            if (preg_match($regex, $subject) === 1) {
                return true;
            }
        }

        return false;
    }

    /** AASA: `*` any characters, `?` exactly one, the whole path */
    private static function globToRegex(string $glob): string
    {
        $regex = '';

        foreach (preg_split('//u', $glob, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            $regex .= match ($char) {
                '*' => '.*',
                '?' => '.',
                default => preg_quote($char, '#'),
            };
        }

        return '#^' . $regex . '$#u';
    }

    /** Android pathPattern: `.` any character, `.*` any characters, the whole path */
    private static function androidPatternToRegex(string $pattern): string
    {
        $regex = '';

        foreach (preg_split('//u', $pattern, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            $regex .= match ($char) {
                '.' => '.',
                '*' => '*',
                default => preg_quote($char, '#'),
            };
        }

        return '#^' . $regex . '$#u';
    }
}
