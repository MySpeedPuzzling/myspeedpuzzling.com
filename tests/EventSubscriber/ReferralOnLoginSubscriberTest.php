<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Message\RegisterUserToPlay;
use SpeedPuzzling\Web\Query\GetPendingReferral;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * docs/features/referral-program.md "Remembered on the account": a link opened on the web reaches the account, so the
 * apps know it - opened signed in, or as a guest who signs in afterwards.
 */
final class ReferralOnLoginSubscriberTest extends WebTestCase
{
    public function testALinkOpenedSignedInIsOnTheAccountAtOnce(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $browser->request('GET', '/en/faq?ref=player1');

        self::assertResponseRedirects('/en/faq');
        self::assertSame(PlayerFixture::PLAYER_REGULAR, self::getContainer()->get(GetPendingReferral::class)->ofPlayer(PlayerFixture::PLAYER_WITH_FAVORITES)?->playerId);
    }

    public function testAGuestsLinkReachesTheAccountWhenTheySignIn(): void
    {
        $browser = self::createClient();
        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $email = sprintf('referral.login+%s@example.com', bin2hex(random_bytes(4)));
        $account = new UserAccount(Uuid::uuid7(), 'msp|referral-login', $email, TestClock::now());
        $account->changePassword(password_hash('referral-login-password', PASSWORD_ARGON2ID));
        $entityManager->persist($account);
        $entityManager->flush();
        $browser->getContainer()->get(MessageBusInterface::class)->dispatch(new RegisterUserToPlay('msp|referral-login', null));
        $playerId = $browser->getContainer()->get(PlayerRepository::class)->findByUserId('msp|referral-login')?->id->toString();
        self::assertNotNull($playerId);

        $browser->request('GET', '/en/faq?ref=player1');
        self::assertResponseRedirects('/en/faq');
        self::assertNull(self::getContainer()->get(GetPendingReferral::class)->ofPlayer($playerId));

        $browser->request('POST', '/login', ['email' => $email, 'password' => 'referral-login-password', '_csrf_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects('/en/my-profile');
        self::assertSame(PlayerFixture::PLAYER_REGULAR, self::getContainer()->get(GetPendingReferral::class)->ofPlayer($playerId)?->playerId);
    }
}
