<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use SpeedPuzzling\Web\Value\StoreKind;
use Symfony\Bridge\Twig\Mime\BodyRenderer;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;

/**
 * The membership e-mails by billing source (H §13.1): a membership billed by the App Store / Google Play is managed and
 * cancelled there - never "on the membership page", never invoices from us. The handlers pass `store` and
 * `storeManageUrl`; without them the Stripe texts stay as they were.
 */
final class StoreBillingMembershipEmailsTest extends KernelTestCase
{
    public function testTheWelcomeOfAStoreSubscriberPointsToTheStore(): void
    {
        $html = $this->render('emails/membership_subscribed.html.twig', [
            'nextBillingPeriod' => '02.01.2027 10:00',
            'store' => StoreKind::AppStore->value,
            'storeManageUrl' => StoreKind::AppStore->managementUrl(),
        ]);

        self::assertStringContainsString('href="https://apps.apple.com/account/subscriptions"', $html);
        self::assertStringContainsString('billed by the App Store', $html);
        self::assertStringNotContainsString('download invoices', $html);
        self::assertStringContainsString('02.01.2027 10:00', $html);
    }

    public function testTheRenewalOfAGooglePlaySubscriberPointsToGooglePlay(): void
    {
        $html = $this->render('emails/subscription_renewed.html.twig', [
            'nextBillingPeriod' => '02.01.2027 10:00',
            'store' => StoreKind::GooglePlay->value,
            'storeManageUrl' => StoreKind::GooglePlay->managementUrl(),
        ]);

        self::assertStringContainsString('play.google.com/store/account/subscriptions', $html);
        self::assertStringNotContainsString('membership page', $html);
    }

    public function testACancelledStoreSubscriptionIsTurnedBackOnInTheStore(): void
    {
        $html = $this->render('emails/membership_cancelled.html.twig', [
            'membershipExpiresAt' => '02.01.2027 10:00',
            'store' => StoreKind::AppStore->value,
            'storeManageUrl' => StoreKind::AppStore->managementUrl(),
            'alreadyEnded' => false,
        ]);

        self::assertStringContainsString('turn renewal back on', $html);
        self::assertStringContainsString('02.01.2027 10:00', $html);
        self::assertStringNotContainsString('membership page', $html);
    }

    public function testAStoreSubscriptionThatAlreadyEndedSaysSo(): void
    {
        // Expired after failed renewals, or refunded - no "active until" left
        $html = $this->render('emails/membership_cancelled.html.twig', [
            'membershipExpiresAt' => '01.12.2026 10:00',
            'store' => StoreKind::GooglePlay->value,
            'storeManageUrl' => StoreKind::GooglePlay->managementUrl(),
            'alreadyEnded' => true,
        ]);

        self::assertStringContainsString('has ended', $html);
        self::assertStringNotContainsString('01.12.2026', $html);
        self::assertStringNotContainsString('remain active', $html);
    }

    public function testStripeTextsAreUnchanged(): void
    {
        $html = $this->render('emails/membership_subscribed.html.twig', ['nextBillingPeriod' => '02.01.2027 10:00']);
        self::assertStringContainsString('download invoices', $html);

        $html = $this->render('emails/membership_cancelled.html.twig', ['membershipExpiresAt' => '02.01.2027 10:00']);
        self::assertStringContainsString('remain active', $html);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function render(string $template, array $context): string
    {
        $email = (new TemplatedEmail())->to('player@example.com')->locale('en')->htmlTemplate($template)->context($context);
        (new BodyRenderer(self::getContainer()->get(Environment::class)))->render($email);

        return (string) $email->getHtmlBody();
    }
}
