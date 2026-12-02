<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Message\CreateReviewAccount;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The store review accounts in the state the reviewers test (docs/features/mobile-apps/releasing.md "Store review demo
 * accounts"): the expired one is "not a member, can buy" - no trial offered, since it had a membership.
 */
final class ReviewAccountMembershipPageTest extends WebTestCase
{
    private const string NATIVE_IOS_USER_AGENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MySpeedPuzzling iOS; Hotwire Native iOS; Turbo Native iOS; bridge-components: []';

    public function testExpiredReviewAccountIsOfferedTheSubscriptionNotATrial(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::create($browser, 'app-review-expired@myspeedpuzzling.com', 'appreview2', new DateTimeImmutable('2025-01-31')));

        $browser->request('GET', '/en/membership');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.card-body', 'Your membership expired');
        $this->assertSelectorExists('a[data-membership-plan-target="button"]');
        $this->assertSelectorNotExists('.free-trial-offer');
    }

    public function testExpiredReviewAccountIsNotAMemberInTheApps(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::create($browser, 'app-review-expired@myspeedpuzzling.com', 'appreview2', new DateTimeImmutable('2025-01-31')));

        $browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => self::NATIVE_IOS_USER_AGENT]);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="native-membership"]', 'Your account has no active membership.');
    }

    public function testLifetimeReviewAccountIsAMember(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::create($browser, 'app-review@myspeedpuzzling.com', 'appreview', new DateTimeImmutable('2199-12-31')));

        $browser->request('GET', '/en/membership');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.card-body', 'Lifetime membership');
        $this->assertSelectorNotExists('a[data-membership-plan-target="button"]');
    }

    public function testNewReviewAccountIsOfferedTheTrial(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::create($browser, 'app-review-new@myspeedpuzzling.com', 'appreview3', null));

        $browser->request('GET', '/en/membership');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('.free-trial-offer');
    }

    private static function create(KernelBrowser $browser, string $email, string $code, null|DateTimeImmutable $membershipEndsAt): string
    {
        $container = $browser->getContainer();
        $hash = $container->get(UserPasswordHasherInterface::class)->hashPassword(
            new UserAccount(Uuid::uuid7(), 'msp|hash', 'hash@example.com', TestClock::now()),
            'review-password',
        );

        $envelope = $container->get(MessageBusInterface::class)->dispatch(new CreateReviewAccount(
            email: $email,
            passwordHash: $hash,
            name: 'App Review',
            code: $code,
            locale: 'en',
            country: null,
            membershipEndsAt: $membershipEndsAt,
        ));
        $container->get(EntityManagerInterface::class)->clear();

        $playerId = $envelope->last(HandledStamp::class)?->getResult();
        assert(is_string($playerId));

        return $playerId;
    }
}
