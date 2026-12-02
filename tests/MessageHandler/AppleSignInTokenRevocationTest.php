<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OauthIdentity;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\LinkOauthIdentity;
use SpeedPuzzling\Web\Message\MarkOauthIdentityUsed;
use SpeedPuzzling\Web\Repository\OauthIdentityRepository;
use SpeedPuzzling\Web\Services\SocialLogin\AppleSignInTokenRevoker;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OauthProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * WP15: the Sign in with Apple refresh token is kept from every Apple sign-in and revoked at Apple when the account is
 * deleted - after the deletion committed, and a failing revoke never blocks it.
 */
final class AppleSignInTokenRevocationTest extends KernelTestCase
{
    /** @var list<string> */
    private array $revoked = [];

    private bool $revokeFails = false;

    protected function setUp(): void
    {
        $revoker = $this->createStub(AppleSignInTokenRevoker::class);
        $revoker->method('revoke')->willReturnCallback(function (string $token): void {
            if ($this->revokeFails) {
                throw new \RuntimeException('appleid.apple.com is down');
            }

            $this->revoked[] = $token;
        });
        self::getContainer()->set(AppleSignInTokenRevoker::class, $revoker);
    }

    public function testEveryAppleSignInKeepsTheNewestRefreshToken(): void
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new LinkOauthIdentity(
            userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            provider: OauthProvider::Apple,
            providerUserId: 'apple-revoke-1',
            emailAtLink: null,
            usedForLogin: true,
            appleRefreshToken: 'refresh-1',
        ));
        self::assertSame('refresh-1', $this->identity('apple-revoke-1')->appleRefreshToken);

        $bus->dispatch(new MarkOauthIdentityUsed(OauthProvider::Apple, 'apple-revoke-1', 'refresh-2'));
        self::assertSame('refresh-2', $this->identity('apple-revoke-1')->appleRefreshToken);

        // A sign-in without a token (Apple sent none) keeps the stored one
        $bus->dispatch(new MarkOauthIdentityUsed(OauthProvider::Apple, 'apple-revoke-1'));
        self::assertSame('refresh-2', $this->identity('apple-revoke-1')->appleRefreshToken);
    }

    public function testDeletingTheAccountRevokesTheAppleToken(): void
    {
        $this->appleIdentityOfRegularPlayer('refresh-delete');

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DeletePlayer(PlayerFixture::PLAYER_REGULAR));

        self::assertSame(['refresh-delete'], $this->revoked);
        self::assertNull(self::getContainer()->get(EntityManagerInterface::class)->find(Player::class, PlayerFixture::PLAYER_REGULAR));
    }

    public function testAFailingRevokeNeverBlocksTheDeletion(): void
    {
        $this->appleIdentityOfRegularPlayer('refresh-fails');
        $this->revokeFails = true;

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DeletePlayer(PlayerFixture::PLAYER_REGULAR));

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        self::assertNull($entityManager->find(Player::class, PlayerFixture::PLAYER_REGULAR));
        self::assertNull($entityManager->getRepository(UserAccount::class)->findOneBy(['userId' => PlayerFixture::PLAYER_REGULAR_USER_ID]));
    }

    public function testAnAccountWithoutAStoredAppleTokenRevokesNothing(): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DeletePlayer(PlayerFixture::PLAYER_REGULAR));

        self::assertSame([], $this->revoked);
    }

    private function appleIdentityOfRegularPlayer(string $refreshToken): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $userAccount = $entityManager->getRepository(UserAccount::class)->findOneBy(['userId' => PlayerFixture::PLAYER_REGULAR_USER_ID]);
        self::assertNotNull($userAccount);

        $identity = new OauthIdentity(Uuid::uuid7(), $userAccount, OauthProvider::Apple, 'apple-delete-1', null, TestClock::now());
        $identity->rememberAppleRefreshToken($refreshToken);
        $entityManager->persist($identity);
        $entityManager->flush();
    }

    private function identity(string $providerUserId): OauthIdentity
    {
        $identity = self::getContainer()->get(OauthIdentityRepository::class)->findByProviderUserId(OauthProvider::Apple, $providerUserId);
        self::assertNotNull($identity);
        self::getContainer()->get(EntityManagerInterface::class)->refresh($identity);

        return $identity;
    }
}
