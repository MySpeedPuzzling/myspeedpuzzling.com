<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Security;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Security\UserAccountProvider;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class UserAccountProviderTest extends KernelTestCase
{
    private UserAccountProvider $provider;
    private UserAccountRepository $userAccountRepository;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->provider = $container->get(UserAccountProvider::class);
        $this->userAccountRepository = $container->get(UserAccountRepository::class);
        $this->entityManager = $container->get(EntityManagerInterface::class);
    }

    public function testLoadUserByIdentifierResolvesTheUserIdString(): void
    {
        $this->createUserAccount('auth0|provider1', 'provider.one@example.com');

        $userAccount = $this->provider->loadUserByIdentifier('auth0|provider1');

        self::assertSame('auth0|provider1', $userAccount->getUserIdentifier());
        self::assertSame('provider.one@example.com', $userAccount->email);
    }

    public function testLoadUserByIdentifierThrowsForUnknownUserId(): void
    {
        $this->expectException(UserNotFoundException::class);

        $this->provider->loadUserByIdentifier('msp|does-not-exist');
    }

    public function testLoadUserByIdentifierDoesNotResolveEmails(): void
    {
        // The provider identifier is the user_id string; email login lives in the
        // authenticator's UserBadge loader only (badge identifier != user identifier)
        $this->createUserAccount('auth0|provider2', 'provider.two@example.com');

        $this->expectException(UserNotFoundException::class);

        $this->provider->loadUserByIdentifier('provider.two@example.com');
    }

    public function testRefreshUserReloadsFromDatabase(): void
    {
        $userAccount = $this->createUserAccount('msp|provider3', 'provider.three@example.com');
        $this->entityManager->clear();

        $refreshed = $this->provider->refreshUser($userAccount);

        self::assertSame('msp|provider3', $refreshed->getUserIdentifier());
        self::assertNotSame($userAccount, $refreshed);
    }

    public function testSigningOutEverywhereEndsASessionOpenedBefore(): void
    {
        $inSession = $this->createUserAccount('msp|provider-gen', 'provider.gen@example.com');
        $this->entityManager->clear();
        $userAccount = $this->provider->loadUserByIdentifier('msp|provider-gen');
        $userAccount->signOutEverywhere();
        $this->entityManager->flush();

        // One opened since then goes on
        self::assertSame($userAccount, $this->provider->refreshUser($userAccount));

        $this->expectException(UserNotFoundException::class);
        $this->provider->refreshUser($inSession);
    }

    /**
     * A session holds the account as it was serialized: the release that brought the field must not sign everybody out
     */
    public function testASessionFromBeforeTheSessionGenerationGoesOn(): void
    {
        $serialized = serialize($this->createUserAccount('msp|provider-old', 'provider.old@example.com'));
        $withoutTheField = str_replace('s:17:"sessionGeneration";i:0;', '', $serialized, $removed);
        self::assertSame(1, $removed);
        $withoutTheField = preg_replace_callback(
            '~^(O:\\d+:"[^"]+":)(\\d+)~',
            static fn (array $match): string => $match[1] . ((int) $match[2] - 1),
            $withoutTheField,
        );
        $this->entityManager->clear();
        $inSession = unserialize((string) $withoutTheField);
        self::assertInstanceOf(UserAccount::class, $inSession);

        self::assertSame('provider.old@example.com', $this->provider->refreshUser($inSession)->email);
    }

    public function testRefreshUserRejectsForeignUserClasses(): void
    {
        // UnsupportedUserException, not a crash: ContextListener relies on it to try
        // the next provider (and to drop a session token no provider supports)
        $this->expectException(UnsupportedUserException::class);

        $this->provider->refreshUser(new InMemoryUser('someone', null));
    }

    public function testSupportsClassOnlyUserAccount(): void
    {
        self::assertTrue($this->provider->supportsClass(UserAccount::class));
        self::assertFalse($this->provider->supportsClass(InMemoryUser::class));
    }

    public function testUpgradePasswordPersistsImmediately(): void
    {
        $userAccount = $this->createUserAccount('auth0|provider4', 'provider.four@example.com');

        $this->provider->upgradePassword($userAccount, '$argon2id$fresh-hash');

        // The upgrade happens inside the security listener where no Messenger
        // transaction exists - it must be flushed already (D10)
        $this->entityManager->clear();
        $reloaded = $this->userAccountRepository->findByUserId('auth0|provider4');

        self::assertNotNull($reloaded);
        self::assertSame('$argon2id$fresh-hash', $reloaded->password);
    }

    public function testUpgradePasswordIgnoresForeignUserClasses(): void
    {
        $this->provider->upgradePassword(new InMemoryUser('someone', 'old-password'), 'new-hash');

        $this->expectNotToPerformAssertions();
    }

    private function createUserAccount(string $userId, string $email): UserAccount
    {
        $userAccount = new UserAccount(Uuid::uuid7(), $userId, $email, TestClock::now());

        $this->entityManager->persist($userAccount);
        $this->entityManager->flush();

        return $userAccount;
    }
}
