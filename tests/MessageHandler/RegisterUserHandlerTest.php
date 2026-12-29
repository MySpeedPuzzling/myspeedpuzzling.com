<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Exceptions\EmailAlreadyRegistered;
use SpeedPuzzling\Web\Message\RegisterUser;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class RegisterUserHandlerTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private UserAccountRepository $userAccountRepository;
    private PlayerRepository $playerRepository;
    private UserPasswordHasherInterface $passwordHasher;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->messageBus = $container->get(MessageBusInterface::class);
        $this->userAccountRepository = $container->get(UserAccountRepository::class);
        $this->playerRepository = $container->get(PlayerRepository::class);
        $this->passwordHasher = $container->get(UserPasswordHasherInterface::class);
        $this->entityManager = $container->get(EntityManagerInterface::class);
    }

    public function testRegistrationCreatesAccountAndPlayerTogether(): void
    {
        $userId = $this->register(' Register.One@EXAMPLE.com ', 'a-strong-passphrase-1', 'cs');

        self::assertStringStartsWith('msp|', $userId);

        $userAccount = $this->userAccountRepository->findByUserId($userId);
        self::assertNotNull($userAccount);
        self::assertSame('register.one@example.com', $userAccount->email);
        self::assertFalse($userAccount->legacyAuth0);
        self::assertNull($userAccount->emailVerifiedAt);
        self::assertTrue($userAccount->emailConfirmationDue, 'Accounts from before the rule never owe one');

        // Never the plaintext, and the stored hash must actually verify against it
        self::assertNotNull($userAccount->password);
        self::assertNotSame('a-strong-passphrase-1', $userAccount->password);
        self::assertTrue($this->passwordHasher->isPasswordValid($userAccount, 'a-strong-passphrase-1'));

        $player = $this->playerRepository->findByUserId($userId);
        self::assertNotNull($player);
        self::assertSame($userId, $player->userId);
        self::assertNotSame('', $player->code);
        self::assertSame('cs', $player->locale);

        // The audit row must reference the account created in the same transaction
        // (resolved via the identity map - a DB lookup could not see it yet)
        /** @var false|array{user_account_id: null|string} $auditRow */
        $auditRow = $this->entityManager->getConnection()->fetchAssociative(
            "SELECT user_account_id FROM auth_audit_log WHERE event_type = 'registration' AND email = :email",
            ['email' => 'register.one@example.com'],
        );
        self::assertNotFalse($auditRow);
        self::assertSame($userAccount->id->toString(), $auditRow['user_account_id']);
    }

    public function testEmailAlreadyOnAnAccountIsRejectedRegardlessOfCase(): void
    {
        $this->createUserAccount('msp|register2', 'register.two@example.com');

        $this->expectRegistrationRejected(' Register.TWO@Example.COM ');

        // The colliding registration must not have left anything behind
        self::assertSame(1, $this->countAccountsWithEmail('register.two@example.com'));
    }

    public function testMirrorColumnOfALegacyPlayerWithoutAccountReservesNothing(): void
    {
        // A player row without a user_account (production has two, Auth0-era leftovers) has
        // no e-mail: user_account.email is the single source of truth, so the address on its
        // mirror column is free to register - only another ACCOUNT can hold an address.
        $this->createPlayer('auth0|register3', 'reg-legacy-3', locale: null);

        self::assertNull($this->userAccountRepository->findByEmail('legacy.three@example.com'));

        $userId = $this->register('legacy.three@example.com', 'a-strong-passphrase-3', null);

        self::assertSame(1, $this->countAccountsWithEmail('legacy.three@example.com'));
        self::assertNotNull($this->playerRepository->findByUserId($userId));
    }

    public function testRegistrationWithoutLocaleLeavesPlayerLocaleNull(): void
    {
        $userId = $this->register('register.four@example.com', 'a-strong-passphrase-4', null);

        $player = $this->playerRepository->findByUserId($userId);
        self::assertNotNull($player);
        self::assertNull($player->locale);
    }

    public function testRegistrationStoresTheTrimmedName(): void
    {
        $userId = $this->register('register.five@example.com', 'a-strong-passphrase-5', 'en', '  Jane Puzzler ');

        $player = $this->playerRepository->findByUserId($userId);
        self::assertNotNull($player);
        self::assertSame('Jane Puzzler', $player->name);
    }

    public function testRegistrationWithBlankNameLeavesPlayerNameNull(): void
    {
        $userId = $this->register('register.six@example.com', 'a-strong-passphrase-6', 'en', '   ');

        $player = $this->playerRepository->findByUserId($userId);
        self::assertNotNull($player);
        self::assertNull($player->name);
    }

    public function testNewsletterStaysOffUnlessTheBoxWasTicked(): void
    {
        $userId = $this->register('register.seven@example.com', 'a-strong-passphrase-7', 'en');

        $player = $this->playerRepository->findByUserId($userId);
        self::assertNotNull($player);
        self::assertFalse($player->newsletterEnabled);
        self::assertSame(['terms' => false, 'newsletter' => false], $this->registrationAuditMetadata('register.seven@example.com', 'registration'));
    }

    public function testTickedNewsletterBoxSubscribesAndIsRecorded(): void
    {
        $userId = $this->register('register.eight@example.com', 'a-strong-passphrase-8', 'en', newsletter: true, termsAccepted: true);

        $player = $this->playerRepository->findByUserId($userId);
        self::assertNotNull($player);
        self::assertTrue($player->newsletterEnabled);
        // The consent record: when (the audit row's time) and what was ticked
        self::assertSame(['terms' => true, 'newsletter' => true], $this->registrationAuditMetadata('register.eight@example.com', 'registration'));
    }

    /**
     * @return mixed
     */
    private function registrationAuditMetadata(string $email, string $eventType): mixed
    {
        $metadata = $this->entityManager->getConnection()->fetchOne(
            'SELECT metadata FROM auth_audit_log WHERE event_type = :type AND email = :email',
            ['type' => $eventType, 'email' => $email],
        );
        self::assertIsString($metadata);

        return json_decode($metadata, true);
    }

    private function register(string $email, string $plainPassword, null|string $locale, null|string $name = null, bool $newsletter = false, bool $termsAccepted = false): string
    {
        $envelope = $this->messageBus->dispatch(new RegisterUser($email, $plainPassword, $locale, $name, $newsletter, $termsAccepted));

        $handledStamp = $envelope->last(HandledStamp::class);
        self::assertNotNull($handledStamp);

        $userId = $handledStamp->getResult();
        self::assertIsString($userId);

        return $userId;
    }

    private function expectRegistrationRejected(string $email): void
    {
        try {
            $this->messageBus->dispatch(new RegisterUser($email, 'a-strong-passphrase', null));
            self::fail('Expected EmailAlreadyRegistered was not thrown');
        } catch (HandlerFailedException $e) {
            self::assertInstanceOf(EmailAlreadyRegistered::class, $e->getPrevious());
        }
    }

    private function createUserAccount(string $userId, string $email): UserAccount
    {
        $userAccount = new UserAccount(Uuid::uuid7(), $userId, $email, TestClock::now());

        $this->entityManager->persist($userAccount);
        $this->entityManager->flush();

        return $userAccount;
    }

    private function createPlayer(string $userId, string $code, null|string $locale): Player
    {
        $player = new Player(
            Uuid::uuid7(),
            $code,
            $userId,
            null,
            TestClock::now(),
        );

        if ($locale !== null) {
            $player->changeLocale($locale);
        }

        $this->entityManager->persist($player);
        $this->entityManager->flush();

        return $player;
    }

    private function countAccountsWithEmail(string $email): int
    {
        $count = $this->entityManager->createQueryBuilder()
            ->select('COUNT(user_account.id)')
            ->from(UserAccount::class, 'user_account')
            ->where('user_account.email = :email')
            ->setParameter('email', $email)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count;
    }
}
