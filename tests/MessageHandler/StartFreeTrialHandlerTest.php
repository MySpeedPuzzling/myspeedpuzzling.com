<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\FreeTrialNeedsConfirmedEmail;
use SpeedPuzzling\Web\Exceptions\FreeTrialNotAvailable;
use SpeedPuzzling\Web\Message\ConfirmEmailWithCode;
use SpeedPuzzling\Web\Message\RegisterUser;
use SpeedPuzzling\Web\Message\StartFreeTrial;
use SpeedPuzzling\Web\Query\GetPlayerMembership;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Repository\MembershipRepository;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Services\EmailConfirmationCode;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\FreeTrialConditions;
use SpeedPuzzling\Web\Value\FreeTrial;
use SpeedPuzzling\Web\Value\FreeTrialSource;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

final class StartFreeTrialHandlerTest extends KernelTestCase
{
    use FreeTrialConditions;

    protected function setUp(): void
    {
        // Old enough - each test takes away what it is about
        $this->registeredDaysAgo(self::getContainer()->get(Connection::class), PlayerFixture::PLAYER_REGULAR, 8);
    }

    public function testPlayerWithoutMembershipGetsTenDaysOfMembership(): void
    {
        $container = self::getContainer();
        $now = $container->get(ClockInterface::class)->now();

        self::assertTrue($container->get(GetPlayerProfile::class)->byUserId(PlayerFixture::PLAYER_REGULAR_USER_ID)->freeTrialAvailable);

        $container->get(MessageBusInterface::class)->dispatch(
            new StartFreeTrial(PlayerFixture::PLAYER_REGULAR, FreeTrialSource::OfferModal),
        );

        $membership = $container->get(MembershipRepository::class)->getByPlayerId(PlayerFixture::PLAYER_REGULAR);

        self::assertTrue($membership->isFreeTrial());
        self::assertSame(FreeTrialSource::OfferModal, $membership->trialSource);
        self::assertNull($membership->stripeSubscriptionId);
        self::assertNotNull($membership->trialEndsAt);
        self::assertEquals($membership->trialEndsAt, $membership->grantedUntil, 'The trial is a plain grant');
        self::assertEqualsWithDelta(
            $now->getTimestamp() + FreeTrial::DAYS * 86400,
            $membership->trialEndsAt->getTimestamp(),
            5,
        );

        $profile = $container->get(GetPlayerProfile::class)->byUserId(PlayerFixture::PLAYER_REGULAR_USER_ID);

        self::assertTrue($profile->activeMembership, 'Every membership gate reads this');
        self::assertFalse($profile->freeTrialAvailable);
        self::assertNotNull($profile->freeTrialEndsAt);

        $result = $container->get(GetPlayerMembership::class)->byId(PlayerFixture::PLAYER_REGULAR);
        // Read after the start: the handler takes its own "now" a moment after $now, and if a second ticked
        // over in between, the rest measured from $now would be 10 days + 1 s - rounded up to 11 (CI flake)
        $afterStart = $container->get(ClockInterface::class)->now();

        self::assertTrue($result->isInFreeTrial($afterStart));
        self::assertSame(FreeTrial::DAYS, $result->freeTrialDaysLeft($afterStart));
    }

    public function testTrialCannotBeStartedTwice(): void
    {
        $messageBus = self::getContainer()->get(MessageBusInterface::class);
        $messageBus->dispatch(new StartFreeTrial(PlayerFixture::PLAYER_REGULAR, FreeTrialSource::MembershipPage));

        $this->expectFreeTrialNotAvailable(
            static fn () => $messageBus->dispatch(new StartFreeTrial(PlayerFixture::PLAYER_REGULAR, FreeTrialSource::MembershipPage)),
        );
    }

    public function testPlayerWhoHasMembershipCannotStartTrial(): void
    {
        $messageBus = self::getContainer()->get(MessageBusInterface::class);

        self::assertFalse(self::getContainer()->get(GetPlayerProfile::class)->byUserId(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID)->freeTrialAvailable);

        $this->expectFreeTrialNotAvailable(
            static fn () => $messageBus->dispatch(new StartFreeTrial(PlayerFixture::PLAYER_WITH_STRIPE, FreeTrialSource::MembershipPage)),
        );
    }

    /**
     * Jan 2026-12-02: no waiting period (FreeTrial::MINIMUM_ACCOUNT_AGE_DAYS = 0) - an account registered this very
     * moment can start the trial.
     */
    public function testBrandNewAccountCanStartAtOnce(): void
    {
        $container = self::getContainer();
        $this->registeredDaysAgo($container->get(Connection::class), PlayerFixture::PLAYER_REGULAR, 0);

        $profile = $container->get(GetPlayerProfile::class)->byUserId(PlayerFixture::PLAYER_REGULAR_USER_ID);
        self::assertTrue($profile->canStartFreeTrial());
        self::assertNull($profile->freeTrialOldEnoughAt, 'Nothing to wait for');

        $container->get(MessageBusInterface::class)->dispatch(new StartFreeTrial(PlayerFixture::PLAYER_REGULAR, FreeTrialSource::MembershipPage));

        self::assertTrue($container->get(MembershipRepository::class)->getByPlayerId(PlayerFixture::PLAYER_REGULAR)->isFreeTrial());
    }

    /**
     * docs/features/email-confirmation.md: only accounts created since the rule owe a confirmation
     */
    public function testANewAccountConfirmsItsEmailFirst(): void
    {
        $container = self::getContainer();
        $messageBus = $container->get(MessageBusInterface::class);
        $userId = $messageBus->dispatch(new RegisterUser('trial.waits@example.com', 'a-strong-passphrase-1', 'en'))->last(HandledStamp::class)?->getResult();
        self::assertIsString($userId);
        $profiles = $container->get(GetPlayerProfile::class);
        $profile = $profiles->byUserId($userId);

        self::assertTrue($profile->isOfferedFreeTrial(), 'Offered, with the confirmation in the way');
        self::assertTrue($profile->freeTrialWaitsForConfirmedEmail());
        self::assertFalse($profile->canStartFreeTrial());
        $start = static fn () => $messageBus->dispatch(new StartFreeTrial($profile->playerId, FreeTrialSource::MembershipPage));
        $this->expectFailure(FreeTrialNeedsConfirmedEmail::class, $start);

        $account = $container->get(UserAccountRepository::class)->findByUserId($userId);
        self::assertNotNull($account);
        self::assertTrue($messageBus->dispatch(new ConfirmEmailWithCode($userId, $container->get(EmailConfirmationCode::class)->current($account)))->last(HandledStamp::class)?->getResult());

        $profile = $profiles->byUserId($userId);
        self::assertTrue($profile->canStartFreeTrial());
        self::assertFalse($profile->freeTrialWaitsForConfirmedEmail());
        $start();
        self::assertTrue($container->get(MembershipRepository::class)->getByPlayerId($profile->playerId)->isFreeTrial());
    }

    private function expectFreeTrialNotAvailable(callable $dispatch): void
    {
        $this->expectFailure(FreeTrialNotAvailable::class, $dispatch);
    }

    /**
     * @param class-string<\Throwable> $expected
     */
    private function expectFailure(string $expected, callable $dispatch): void
    {
        try {
            $dispatch();
        } catch (HandlerFailedException $e) {
            self::assertInstanceOf($expected, $e->getPrevious());

            return;
        }

        self::fail($expected . ' was expected');
    }
}
