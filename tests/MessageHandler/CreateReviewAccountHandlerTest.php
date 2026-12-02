<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Exceptions\EmailAlreadyRegistered;
use SpeedPuzzling\Web\Exceptions\MembershipNotFound;
use SpeedPuzzling\Web\Exceptions\NonUniquePlayerCode;
use SpeedPuzzling\Web\Message\CreateReviewAccount;
use SpeedPuzzling\Web\Query\GetPlayerMembership;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Repository\MembershipRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\ContentDigestFrequency;
use SpeedPuzzling\Web\Value\FeatureRequestEmails;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Store review demo accounts (docs/features/mobile-apps/releasing.md "Store review demo accounts"), dispatched through
 * the bus so the nested GrantMembership runs the way it does from the console.
 */
final class CreateReviewAccountHandlerTest extends KernelTestCase
{
    public function testLifetimeReviewAccountIsVerifiedPrivateAndQuiet(): void
    {
        self::bootKernel();

        $playerId = self::create('App-Review@MySpeedPuzzling.com', 'appreview', 'App Review', new DateTimeImmutable('2199-12-31'));

        $account = self::getContainer()->get(UserAccountRepository::class)->findByEmail('app-review@myspeedpuzzling.com');
        self::assertNotNull($account);
        self::assertNotNull($account->emailVerifiedAt);
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($account, 'review-password'));

        $player = self::getContainer()->get(PlayerRepository::class)->get($playerId);
        self::assertSame($account->userId, $player->userId);
        self::assertSame('appreview', $player->code);
        self::assertSame('App Review', $player->name);
        self::assertSame('en', $player->locale);
        self::assertNull($player->country);
        self::assertTrue($player->isPrivate);
        self::assertTrue($player->rankingOptedOut);
        self::assertFalse($player->newsletterEnabled);
        self::assertSame(ContentDigestFrequency::Off, $player->contentDigestFrequency);
        self::assertFalse($player->emailNotificationsEnabled);
        self::assertFalse($player->resultEmailsEnabled);
        self::assertSame(FeatureRequestEmails::None, $player->featureRequestEmails);
        self::assertFalse($player->partnerFinderEmails);
        self::assertFalse($player->borrowRequestEmails);
        self::assertFalse($player->listingRequestEmails);
        self::assertFalse($player->importEmails);

        $membership = self::getContainer()->get(MembershipRepository::class)->getByPlayerId($playerId);
        self::assertTrue($membership->hasLifetimeGrant());
        self::assertNull($membership->stripeSubscriptionId);

        $profile = self::getContainer()->get(GetPlayerProfile::class)->byUserId($account->userId);
        self::assertTrue($profile->activeMembership);
    }

    public function testExpiredReviewAccountHasAnEndedMembershipAndNoTrial(): void
    {
        self::bootKernel();

        $playerId = self::create('app-review-expired@myspeedpuzzling.com', 'appreview2', 'App Review (expired)', new DateTimeImmutable('2025-01-31'));

        $membership = self::getContainer()->get(GetPlayerMembership::class)->byId($playerId);
        self::assertFalse($membership->isActive(TestClock::now()));
        self::assertFalse($membership->hasLifetimeGrant());

        $player = self::getContainer()->get(PlayerRepository::class)->get($playerId);
        assert($player->userId !== null);
        $profile = self::getContainer()->get(GetPlayerProfile::class)->byUserId($player->userId);
        self::assertFalse($profile->activeMembership);
        // The membership row exists, so the free trial is gone - the store's "expired subscription" path
        self::assertFalse($profile->freeTrialAvailable);
    }

    public function testNewReviewAccountWasNeverAMember(): void
    {
        self::bootKernel();

        $playerId = self::create('app-review-new@myspeedpuzzling.com', 'appreview3', 'App Review (new)', null);

        try {
            self::getContainer()->get(MembershipRepository::class)->getByPlayerId($playerId);
            self::fail('A review account created without a membership has none.');
        } catch (MembershipNotFound) {
            // expected
        }

        $player = self::getContainer()->get(PlayerRepository::class)->get($playerId);
        assert($player->userId !== null);
        $profile = self::getContainer()->get(GetPlayerProfile::class)->byUserId($player->userId);
        self::assertFalse($profile->activeMembership);
        self::assertTrue($profile->freeTrialAvailable);
    }

    public function testAnEmailRegisteredAlreadyIsRefused(): void
    {
        self::bootKernel();

        try {
            self::create(' Player1@SpeedPuzzling.cz ', 'brandnewcode', 'App Review', null);
            self::fail('An existing e-mail must be refused.');
        } catch (HandlerFailedException $e) {
            self::assertInstanceOf(EmailAlreadyRegistered::class, $e->getPrevious());
        }

        self::assertSame(PlayerFixture::PLAYER_REGULAR_NAME, self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR)->name);
    }

    public function testATakenCodeIsRefusedNotReplaced(): void
    {
        self::bootKernel();

        try {
            self::create('play-review@myspeedpuzzling.com', 'player1', 'Play Review', null);
            self::fail('A taken code must be refused.');
        } catch (HandlerFailedException $e) {
            self::assertInstanceOf(NonUniquePlayerCode::class, $e->getPrevious());
        }

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertNull(self::getContainer()->get(UserAccountRepository::class)->findByEmail('play-review@myspeedpuzzling.com'));
    }

    public function testAPlainPasswordIsNeverStoredAsTheHash(): void
    {
        self::bootKernel();

        try {
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new CreateReviewAccount(
                email: 'play-review@myspeedpuzzling.com',
                passwordHash: 'review-password',
                name: 'Play Review',
                code: 'playreview',
                locale: 'en',
                country: null,
                membershipEndsAt: null,
            ));
            self::fail('A plain password must be refused.');
        } catch (HandlerFailedException $e) {
            self::assertInstanceOf(\InvalidArgumentException::class, $e->getPrevious());
        }
    }

    private static function create(string $email, string $code, string $name, null|DateTimeImmutable $membershipEndsAt): string
    {
        $envelope = self::getContainer()->get(MessageBusInterface::class)->dispatch(new CreateReviewAccount(
            email: $email,
            passwordHash: self::hash('review-password'),
            name: $name,
            code: $code,
            locale: 'en',
            country: null,
            membershipEndsAt: $membershipEndsAt,
        ));

        // Read back from the database, not from what the handler left in memory
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $playerId = $envelope->last(HandledStamp::class)?->getResult();
        assert(is_string($playerId));

        return $playerId;
    }

    private static function hash(string $password): string
    {
        $account = new UserAccount(Uuid::uuid7(), 'msp|hash', 'hash@example.com', TestClock::now());

        return self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($account, $password);
    }
}
