<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use League\Bundle\OAuth2ServerBundle\Model\AccessToken;
use League\Bundle\OAuth2ServerBundle\Model\Client;
use League\Bundle\OAuth2ServerBundle\Model\RefreshToken;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\AccountDeletionRequest;
use SpeedPuzzling\Web\Entity\EmailSuppression;
use SpeedPuzzling\Web\Entity\LoginLinkRequest;
use SpeedPuzzling\Web\Entity\OAuth2\OAuth2UserConsent;
use SpeedPuzzling\Web\Entity\OauthIdentity;
use SpeedPuzzling\Web\Entity\PersonalAccessToken;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\ResetPasswordRequest;
use SpeedPuzzling\Web\Entity\TwoFactor;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Exceptions\EmailAlreadyRegistered;
use SpeedPuzzling\Web\Exceptions\EmailChangeUndoTokenExpired;
use SpeedPuzzling\Web\Exceptions\InvalidEmailChangeUndoToken;
use SpeedPuzzling\Web\Message\ChangeAccountEmail;
use SpeedPuzzling\Web\Message\RegisterUser;
use SpeedPuzzling\Web\Message\RegisterWithOauthIdentity;
use SpeedPuzzling\Web\Message\SendEmailChangeNotice;
use SpeedPuzzling\Web\Message\UndoEmailChange;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Results\EmailChangeUndone;
use SpeedPuzzling\Web\Services\ValidatePasswordResetToken;
use SpeedPuzzling\Web\Tests\DataFixtures\OAuth2ClientFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\EmailSuppressionSource;
use SpeedPuzzling\Web\Value\OauthProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The notice to the address an account had and its "Put my address back" (docs/features/auth-hardening/email-change-notice.md)
 */
final class UndoEmailChangeHandlerTest extends KernelTestCase
{
    private const string PASSWORD = 'the-owners-passphrase';

    private MessageBusInterface $messageBus;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testTheOldAddressIsToldAndTakesTheAccountBack(): void
    {
        $userId = $this->account('owner@example.com');
        $this->change($userId, 'taken.over@example.com');

        $notice = $this->onlyNotice();
        self::assertSame('owner@example.com', $notice->previousEmail);
        self::assertSame('taken.over@example.com', $notice->newEmail);

        $undone = $this->undo($notice);

        $account = $this->reload($userId);
        self::assertSame('owner@example.com', $account->email);
        self::assertNotNull($account->emailVerifiedAt, 'The link came to this mailbox');
        self::assertSame(1, $account->sessionGeneration, 'Every open session ends');
        self::assertSame(1, $account->rememberMeGeneration, 'Every remember-me cookie ends');
        self::assertFalse(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($account, self::PASSWORD));

        self::assertSame('owner@example.com', $undone->email);
        self::assertNotNull($undone->passwordResetToken);
        self::assertSame($userId, self::getContainer()->get(ValidatePasswordResetToken::class)->validate($undone->passwordResetToken->toString())->userId);

        self::assertCount(1, $this->notices(), 'Nobody confirmed the other address: it hears nothing');
        self::assertSame(1, $this->events($userId, 'email_change_undone'));

        // Once
        $this->assertRefusedWith(InvalidEmailChangeUndoToken::class, new UndoEmailChange((string) $notice->undoToken));
    }

    public function testAnAddressNobodyConfirmedIsNotTold(): void
    {
        $userId = $this->account('typo.of.a.stranger@example.com', confirmed: false);
        $this->change($userId, 'right@example.com');

        self::assertCount(0, $this->notices());
        self::assertSame(0, $this->openUndos($userId));
    }

    /**
     * @return iterable<string, array{EmailSuppressionSource, null|string, int}>
     */
    public static function suppressions(): iterable
    {
        yield 'no such mailbox' => [EmailSuppressionSource::HardBounce, 'smtp; 550 5.1.1 user unknown', 0];
        yield 'no such domain' => [EmailSuppressionSource::DomainNotFound, null, 0];
        yield 'blocked by hand' => [EmailSuppressionSource::Manual, null, 0];
        yield 'a full inbox may have room again' => [EmailSuppressionSource::MailboxFull, null, 1];
        yield 'our mail was refused, not the address' => [EmailSuppressionSource::HardBounce, 'smtp; 550 5.7.1 blocked', 1];
        yield 'nobody said why' => [EmailSuppressionSource::HardBounce, null, 1];
    }

    #[DataProvider('suppressions')]
    public function testOnlyAnAddressThatCannotWorkIsNotTold(EmailSuppressionSource $source, null|string $answer, int $notices): void
    {
        $userId = $this->account('gone@example.com');
        $this->entityManager->persist(new EmailSuppression(Uuid::uuid7(), 'gone@example.com', TestClock::now(), 'General', $answer, null, $source));
        $this->entityManager->flush();

        $this->change($userId, 'works@example.com');

        self::assertCount($notices, $this->notices());
        self::assertSame($notices, $this->openUndos($userId));
    }

    /**
     * Whoever took the account over confirms their address and changes it once more, to void the owner's link
     */
    public function testALaterChangeDoesNotVoidTheOwnersUndo(): void
    {
        $userId = $this->account('owner@example.com');
        $this->change($userId, 'first@example.com');
        $this->confirm($userId);
        $this->later('+1 hour');
        $this->change($userId, 'second@example.com');
        $this->confirm($userId);

        [$owners, $theirs] = $this->notices();
        self::assertSame('owner@example.com', $owners->previousEmail);
        self::assertSame('first@example.com', $theirs->previousEmail);

        // Even using their own link first does not help
        $this->undo($theirs);
        self::assertSame('first@example.com', $this->reload($userId)->email);

        $this->undo($owners);
        self::assertSame('owner@example.com', $this->reload($userId)->email);
        self::assertSame(0, $this->openUndos($userId));
    }

    public function testTheOwnersUndoEndsEveryLaterOne(): void
    {
        $userId = $this->account('owner@example.com');
        $this->change($userId, 'first@example.com');
        $this->confirm($userId);
        $this->later('+1 hour');
        $this->change($userId, 'second@example.com');
        [$owners, $theirs] = $this->notices();

        $this->undo($owners);

        $this->assertRefusedWith(InvalidEmailChangeUndoToken::class, new UndoEmailChange((string) $theirs->undoToken));
        self::assertSame('owner@example.com', $this->reload($userId)->email);
    }

    /**
     * There and back leaves the owner's address unconfirmed, so the next change sends no notice - the first one still works
     */
    public function testChangingThereAndBackDoesNotVoidTheOwnersUndo(): void
    {
        $userId = $this->account('owner@example.com');
        $this->change($userId, 'theirs@example.com');
        $this->later('+1 minute');
        $this->change($userId, 'owner@example.com');
        $this->later('+1 minute');
        $this->change($userId, 'theirs@example.com');

        $this->undo($this->onlyNotice());

        self::assertSame('owner@example.com', $this->reload($userId)->email);
    }

    public function testTheOldAddressIsHeldWhileItCanBePutBack(): void
    {
        $userId = $this->account('owner@example.com');
        $other = $this->account('somebody.else@example.com');
        $this->change($userId, 'taken.over@example.com');

        $changeOfAnother = new ChangeAccountEmail($other, 'Owner@example.com', self::PASSWORD);
        $this->assertRefusedWith(EmailAlreadyRegistered::class, $changeOfAnother);
        $this->assertRefusedWith(EmailAlreadyRegistered::class, new RegisterUser('owner@example.com', self::PASSWORD, 'en', termsAccepted: true));
        $this->assertRefusedWith(EmailAlreadyRegistered::class, new RegisterWithOauthIdentity(OauthProvider::Facebook, 'held-1', 'owner@example.com', false, null, 'en', termsAccepted: true));

        // Not from the account itself
        $this->change($userId, 'owner@example.com');
        self::assertSame('owner@example.com', $this->reload($userId)->email);
        $this->change($userId, 'taken.over@example.com');

        $this->later('+8 days');
        $this->messageBus->dispatch($changeOfAnother);
        self::assertSame('owner@example.com', $this->reload($other)->email);
    }

    /**
     * Google vouches for the address: it is the owner's own and nobody makes them wait. Then it cannot be put back any more
     */
    public function testAnAddressAnotherAccountHasByNowIsNotPutBack(): void
    {
        $userId = $this->account('owner@example.com');
        $this->change($userId, 'taken.over@example.com');
        $this->messageBus->dispatch(new RegisterWithOauthIdentity(OauthProvider::Google, 'owner-1', 'owner@example.com', true, null, 'en', termsAccepted: true));

        $this->assertRefusedWith(EmailAlreadyRegistered::class, new UndoEmailChange((string) $this->notices()[0]->undoToken));

        $account = $this->reload($userId);
        self::assertSame('taken.over@example.com', $account->email);
        self::assertSame(0, $account->sessionGeneration);
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($account, self::PASSWORD));
    }

    public function testWaysInAddedAroundTheChangeEndAndOlderOnesStay(): void
    {
        $userId = $this->account('owner@example.com');
        $before = TestClock::now()->modify('-3 days');
        $sameDay = TestClock::now()->modify('-1 hour');
        $this->identity($userId, OauthProvider::Google, 'their.old.one@example.com', $before);
        $this->identity($userId, OauthProvider::Microsoft, 'Owner@Example.com', $sameDay);
        $this->identity($userId, OauthProvider::Apple, 'somebody@example.com', $sameDay);
        $this->identity($userId, OauthProvider::Facebook, null, $sameDay);
        $this->twoFactor($userId, $sameDay);
        $this->apiAccess($userId, 'old', $before);
        $this->apiAccess($userId, 'new', $sameDay);

        $this->change($userId, 'taken.over@example.com');
        $this->undo($this->onlyNotice());

        $connection = $this->entityManager->getConnection();
        self::assertSame(['google'], $connection->fetchFirstColumn('SELECT provider FROM oauth_identity i JOIN user_account a ON a.id = i.user_account_id WHERE a.user_id = :user ORDER BY provider', ['user' => $userId]));
        self::assertSame(3, $this->events($userId, 'oauth_identity_unlinked'), 'The address a provider names proves nothing');
        self::assertSame(0, $connection->fetchOne('SELECT COUNT(*) FROM admin_two_factor f JOIN user_account a ON a.id = f.user_account_id WHERE a.user_id = :user', ['user' => $userId]));
        self::assertSame(['old'], $connection->fetchFirstColumn('SELECT t.name FROM personal_access_token t JOIN player p ON p.id = t.player_id WHERE p.user_id = :user AND t.revoked_at IS NULL', ['user' => $userId]));
        self::assertSame(['old'], $connection->fetchFirstColumn('SELECT c.client_identifier FROM oauth2_user_consent c JOIN player p ON p.id = c.player_id WHERE p.user_id = :user', ['user' => $userId]));
    }

    /**
     * A token somebody got under a permission from long ago looks like any other and would renew itself
     */
    public function testEveryConnectedAppIsSignedOut(): void
    {
        $userId = $this->account('owner@example.com');
        $this->apiAccess($userId, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID, TestClock::now()->modify('-1 year'));
        $owners = $this->appTokens($userId);
        $others = $this->appTokens($this->account('somebody.else@example.com'));

        $this->change($userId, 'taken.over@example.com');
        self::assertSame([false, false], $this->areRevoked($owners));

        $this->undo($this->onlyNotice());

        self::assertSame([true, true], $this->areRevoked($owners));
        self::assertSame([false, false], $this->areRevoked($others));
        self::assertSame(1, $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM oauth2_user_consent c JOIN player p ON p.id = c.player_id WHERE p.user_id = :user', ['user' => $userId]), 'Connecting the app again takes one tap');
    }

    public function testTwoFactorFromBeforeStays(): void
    {
        $userId = $this->account('owner@example.com');
        $this->twoFactor($userId, TestClock::now()->modify('-1 month'));

        $this->change($userId, 'taken.over@example.com');
        $this->undo($this->onlyNotice());

        self::assertSame(1, $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM admin_two_factor f JOIN user_account a ON a.id = f.user_account_id WHERE a.user_id = :user', ['user' => $userId]));
    }

    public function testAnAccountWithoutAPasswordStaysSo(): void
    {
        $userId = $this->account('owner@example.com', password: false);
        $this->identity($userId, OauthProvider::Google, 'owner@example.com', TestClock::now()->modify('-1 year'));

        $this->change($userId, 'taken.over@example.com');
        $undone = $this->undo($this->onlyNotice());

        self::assertNull($undone->passwordResetToken);
        $account = $this->reload($userId);
        self::assertNull($account->password);
        self::assertSame(1, $account->sessionGeneration, 'No password whose change would end them');
    }

    public function testWithNoWayInLeftAPasswordIsChosen(): void
    {
        $userId = $this->account('owner@example.com', password: false);
        $this->identity($userId, OauthProvider::Google, 'somebody@example.com', TestClock::now());

        $this->change($userId, 'taken.over@example.com');
        $undone = $this->undo($this->onlyNotice());

        self::assertNotNull($undone->passwordResetToken);
    }

    public function testLinksWaitingInEitherMailboxEnd(): void
    {
        $userId = $this->account('owner@example.com');
        $this->waitingLinks($userId, 'a');
        self::assertSame([1, 1, 1], $this->countWaitingLinks($userId));

        $this->change($userId, 'taken.over@example.com');
        self::assertSame([0, 0, 0], $this->countWaitingLinks($userId), 'What waits in the old mailbox');

        $this->waitingLinks($userId, 'b');
        $this->undo($this->onlyNotice());
        self::assertSame([1, 0, 0], $this->countWaitingLinks($userId), 'Only the new password of the undo itself');
        self::assertSame(0, $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM reset_password_request WHERE selector = :selector', ['selector' => 'reset-b']));
    }

    public function testAfterSevenDaysItIsTooLate(): void
    {
        $userId = $this->account('owner@example.com');
        $this->change($userId, 'new@example.com');
        $this->later('+7 days');

        $this->assertRefusedWith(EmailChangeUndoTokenExpired::class, new UndoEmailChange((string) $this->onlyNotice()->undoToken));
        self::assertSame('new@example.com', $this->reload($userId)->email);
    }

    /**
     * Without a link: two mailboxes would take the account from each other for ever
     */
    public function testTheConfirmedAddressThatLostIsToldWithoutALink(): void
    {
        $userId = $this->account('old@example.com');
        $this->change($userId, 'new@example.com');
        $this->confirm($userId);
        $this->undo($this->onlyNotice());

        $notices = $this->notices();
        self::assertCount(2, $notices);
        self::assertSame('new@example.com', $notices[1]->previousEmail);
        self::assertSame('old@example.com', $notices[1]->newEmail);
        self::assertNull($notices[1]->undoToken);
    }

    private function account(string $email, bool $confirmed = true, bool $password = true): string
    {
        $userId = 'msp|' . Uuid::uuid7()->toString();
        $account = new UserAccount(Uuid::uuid7(), $userId, $email, TestClock::now()->modify('-1 year'));

        if ($confirmed) {
            $account->markEmailVerified(TestClock::now()->modify('-1 year'));
        }

        if ($password) {
            $account->changePassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($account, self::PASSWORD));
        }

        $this->entityManager->persist($account);
        $this->entityManager->persist(new Player(Uuid::uuid7(), 'UE' . bin2hex(random_bytes(4)), $userId, null, TestClock::now()));
        $this->entityManager->flush();

        return $userId;
    }

    private function change(string $userId, string $newEmail): void
    {
        $this->messageBus->dispatch(new ChangeAccountEmail($userId, $newEmail, self::PASSWORD));
        $this->entityManager->clear();
    }

    private function confirm(string $userId): void
    {
        $this->reload($userId)->markEmailVerified(TestClock::now());
        $this->entityManager->flush();
        $this->entityManager->clear();
    }

    private function undo(SendEmailChangeNotice $notice): EmailChangeUndone
    {
        $undone = $this->messageBus->dispatch(new UndoEmailChange((string) $notice->undoToken))->last(HandledStamp::class)?->getResult();
        $this->entityManager->clear();
        self::assertInstanceOf(EmailChangeUndone::class, $undone);

        return $undone;
    }

    private function later(string $by): void
    {
        // A MockClock moves on at once
        self::getContainer()->get(ClockInterface::class)->sleep(TestClock::now()->modify($by)->getTimestamp() - TestClock::now()->getTimestamp());
    }

    private function reload(string $userId): UserAccount
    {
        $this->entityManager->clear();
        $account = self::getContainer()->get(UserAccountRepository::class)->findByUserId($userId);
        self::assertNotNull($account);

        return $account;
    }

    private function onlyNotice(): SendEmailChangeNotice
    {
        self::assertCount(1, $this->notices());

        return $this->notices()[0];
    }

    /**
     * @return list<SendEmailChangeNotice>
     */
    private function notices(): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        assert($transport instanceof InMemoryTransport);
        $notices = [];

        foreach ($transport->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof SendEmailChangeNotice) {
                $notices[] = $envelope->getMessage();
            }
        }

        return $notices;
    }

    private function openUndos(string $userId): int
    {
        $count = $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM account_email_change c JOIN user_account a ON a.id = c.user_account_id WHERE a.user_id = :user', ['user' => $userId]);
        assert(is_int($count));

        return $count;
    }

    private function events(string $userId, string $type): int
    {
        $count = $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM auth_audit_log l JOIN user_account a ON a.id = l.user_account_id WHERE a.user_id = :user AND l.event_type = :type', ['user' => $userId, 'type' => $type]);
        assert(is_int($count));

        return $count;
    }

    private function identity(string $userId, OauthProvider $provider, null|string $email, DateTimeImmutable $linkedAt): void
    {
        $this->entityManager->persist(new OauthIdentity(Uuid::uuid7(), $this->reload($userId), $provider, bin2hex(random_bytes(8)), $email, $linkedAt));
        $this->entityManager->flush();
    }

    private function twoFactor(string $userId, DateTimeImmutable $enabledAt): void
    {
        $this->entityManager->persist(new TwoFactor(Uuid::uuid7(), $this->reload($userId), 'encrypted', [], $enabledAt, 0));
        $this->entityManager->flush();
    }

    /**
     * @param 'old'|'new'|OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID $name
     */
    private function apiAccess(string $userId, string $name, DateTimeImmutable $at): void
    {
        $player = $this->entityManager->getRepository(Player::class)->findOneBy(['userId' => $userId]);
        self::assertNotNull($player);
        $this->entityManager->persist(new PersonalAccessToken(Uuid::uuid7(), $player, $name, hash('sha256', $userId . $name), 'msp_pat_', $at, $at));
        $this->entityManager->persist(new OAuth2UserConsent(Uuid::uuid7(), $player, $name, ['profile:read'], $at));
        $this->entityManager->flush();
    }

    /**
     * @return array{string, string} the access token and the refresh token of an app
     */
    private function appTokens(string $userId): array
    {
        $player = $this->entityManager->getRepository(Player::class)->findOneBy(['userId' => $userId]);
        $client = $this->entityManager->find(Client::class, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID);
        assert($player !== null && $client !== null);

        $access = new AccessToken(bin2hex(random_bytes(40)), TestClock::now()->modify('+1 hour'), $client, $player->id->toString(), []);
        $refresh = new RefreshToken(bin2hex(random_bytes(40)), TestClock::now()->modify('+1 month'), $access);
        $this->entityManager->persist($access);
        $this->entityManager->persist($refresh);
        $this->entityManager->flush();

        return [$access->getIdentifier(), $refresh->getIdentifier()];
    }

    /**
     * @param array{string, string} $tokens
     * @return array{mixed, mixed}
     */
    private function areRevoked(array $tokens): array
    {
        $connection = $this->entityManager->getConnection();

        return [
            $connection->fetchOne('SELECT revoked FROM oauth2_access_token WHERE identifier = ?', [$tokens[0]]),
            $connection->fetchOne('SELECT revoked FROM oauth2_refresh_token WHERE identifier = ?', [$tokens[1]]),
        ];
    }

    private function waitingLinks(string $userId, string $suffix): void
    {
        $account = $this->reload($userId);
        $now = TestClock::now();
        $this->entityManager->persist(new ResetPasswordRequest(Uuid::uuid7(), $account, 'reset-' . $suffix, 'x', $now, $now->modify('+1 hour')));
        $this->entityManager->persist(new LoginLinkRequest(Uuid::uuid7(), $account, 'login-' . $suffix, $now, $now->modify('+1 hour')));
        $this->entityManager->persist(new AccountDeletionRequest(Uuid::uuid7(), $account, 'delete-' . $suffix, 'x', $now, $now->modify('+1 hour')));
        $this->entityManager->flush();
        $this->entityManager->clear();
    }

    /**
     * @return array{int, int, int} new password, sign-in link or code, deletion
     */
    private function countWaitingLinks(string $userId): array
    {
        $count = function (string $table) use ($userId): int {
            $rows = $this->entityManager->getConnection()->fetchOne("SELECT COUNT(*) FROM {$table} r JOIN user_account a ON a.id = r.user_account_id WHERE a.user_id = :user", ['user' => $userId]);
            assert(is_int($rows));

            return $rows;
        };

        return [$count('reset_password_request'), $count('login_link_request'), $count('account_deletion_request')];
    }

    /**
     * @param class-string<\Throwable> $expected
     */
    private function assertRefusedWith(string $expected, object $message): void
    {
        try {
            $this->messageBus->dispatch($message);
            self::fail(sprintf('Expected %s was not thrown', $expected));
        } catch (HandlerFailedException $exception) {
            self::assertInstanceOf($expected, $exception->getPrevious());
        }
    }
}
