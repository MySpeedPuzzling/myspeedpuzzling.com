<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\CancelMembershipSubscription;
use SpeedPuzzling\Web\Message\CreateAffiliatePayout;
use SpeedPuzzling\Web\Message\EnableSavingPaymentMethodOnSubscription;
use SpeedPuzzling\Web\Message\FulfilGiftVoucherPurchase;
use SpeedPuzzling\Web\Message\NotifyAboutFailedPayment;
use SpeedPuzzling\Web\Message\RevokeGiftVouchersOfPayment;
use SpeedPuzzling\Web\Message\SyncRevenue;
use SpeedPuzzling\Web\Message\TerminateMembershipDueToDispute;
use SpeedPuzzling\Web\Message\UpdateMembershipSubscription;
use SpeedPuzzling\Web\Value\GiftVoucherOffer;
use Stripe\Charge;
use Stripe\Checkout\Session;
use Stripe\Dispute;
use Stripe\Invoice;
use Stripe\PaymentIntent;
use Stripe\Subscription;
use Stripe\Webhook;
use Symfony\Component\Messenger\MessageBusInterface;

readonly final class StripeWebhookHandler
{
    public function __construct(
        private string $stripeWebhookSecret,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    public function handleWebhook(string $body, string $signHeader): void
    {
        $event = Webhook::constructEvent($body, $signHeader, $this->stripeWebhookSecret);

        switch ($event->type) {
            case 'customer.subscription.created':
                $subscription = $event->data->object ?? null;

                if ($subscription instanceof Subscription) {
                    $this->handleSubscriptionCreated($subscription);
                }
                break;

            case 'customer.subscription.updated':
                $subscription = $event->data->object ?? null;

                if ($subscription instanceof Subscription) {
                    $this->handleSubscriptionUpdated($subscription);
                }
                break;

            case 'customer.subscription.deleted':
                $subscription = $event->data->object ?? null;

                if ($subscription instanceof Subscription) {
                    $this->handleSubscriptionDeleted($subscription);
                }
                break;

            case 'invoice.payment_succeeded':
                $invoice = $event->data->object ?? null;

                if ($invoice instanceof Invoice) {
                    // In Stripe API v2025+, subscription moved to parent->subscription_details->subscription
                    $subscriptionId = $invoice->parent?->subscription_details->subscription ?? null;

                    if (is_string($subscriptionId)) {
                        $this->handlePaymentSucceeded($subscriptionId);

                        // Create affiliate payout if subscriber has a tribute
                        /** @var null|string $invoiceId */
                        $invoiceId = $invoice->id;
                        if ($invoiceId !== null) {
                            $this->messageBus->dispatch(new CreateAffiliatePayout($subscriptionId, $invoiceId));
                        }
                    }
                }

                break;

            case 'invoice.payment_failed':
                $invoice = $event->data->object ?? null;

                if ($invoice instanceof Invoice) {
                    $this->handlePaymentFailed($invoice);
                }
                break;

            // Visibility only. A SEPA return is lost the moment it is created, so `closed` arrives in the
            // same breath and does the actual work - acting here too would process one dispute twice.
            case 'charge.dispute.created':
                $dispute = $event->data->object ?? null;

                if ($dispute instanceof Dispute) {
                    $this->logger->warning('Stripe dispute opened', [
                        'stripe_dispute_id' => $dispute->id,
                        'dispute_status' => $dispute->status,
                        'dispute_reason' => $dispute->reason,
                    ]);
                }
                break;

            case 'charge.dispute.closed':
                $dispute = $event->data->object ?? null;

                if ($dispute instanceof Dispute) {
                    $this->handleDisputeClosed($dispute);
                }
                break;

            // Gift vouchers (docs/features/gift-vouchers.md): a card pays at once (`completed` with payment_status paid),
            // SEPA and the like later (`async_payment_succeeded`). Subscription checkouts arrive here too - ignored by
            // the session's metadata in FulfilGiftVoucherPurchaseHandler, so only gift sessions go there at all
            case 'checkout.session.completed':
            case 'checkout.session.async_payment_succeeded':
                $session = $event->data->object ?? null;

                if ($session instanceof Session && $this->isGiftVoucherSession($session)) {
                    $this->messageBus->dispatch(new FulfilGiftVoucherPurchase($session->id));
                }
                break;

            case 'checkout.session.async_payment_failed':
                $session = $event->data->object ?? null;

                if ($session instanceof Session && $this->isGiftVoucherSession($session)) {
                    // Nothing was created yet - the buyer sees the failed payment from Stripe
                    $this->logger->info('Gift voucher checkout payment failed', [
                        'checkout_session_id' => $session->id,
                    ]);
                }
                break;

            // A refund from the Dashboard: a gift voucher payment's unused vouchers stop working
            case 'charge.refunded':
                $charge = $event->data->object ?? null;

                if ($charge instanceof Charge) {
                    $paymentIntent = $charge->payment_intent;
                    $paymentIntentId = $paymentIntent instanceof PaymentIntent ? $paymentIntent->id : $paymentIntent;

                    if (is_string($paymentIntentId)) {
                        $this->messageBus->dispatch(new RevokeGiftVouchersOfPayment(
                            paymentIntentId: $paymentIntentId,
                            wholePayment: $charge->refunded === true,
                            reason: 'refund',
                        ));
                    }
                }
                break;

            default:
                $this->logger->error('Unsupported Stripe webhook event', [
                    'event_id' => $event->id,
                    'event_type' => $event->type,
                ]);
        }

        $this->queueRevenueSync($event->type, $event->data->object ?? null);
    }

    /**
     * The revenue dashboard follows within seconds (docs/features/revenue.md "Sync"): every event about money queues one
     * sync for the worker - a subscription event reads only that subscription. Never in the way of the billing above:
     * a queue hiccup is only logged, the 10-minute cron catches up.
     */
    private function queueRevenueSync(string $type, mixed $object): void
    {
        if (!str_starts_with($type, 'customer.subscription.') && !str_starts_with($type, 'invoice.') && !str_starts_with($type, 'charge.') && !str_starts_with($type, 'checkout.session.')) {
            return;
        }

        try {
            $this->messageBus->dispatch(new SyncRevenue(onlyStripeSubscriptionId: $object instanceof Subscription ? $object->id : null));
        } catch (\Throwable $e) {
            $this->logger->info('The revenue sync could not be queued - the cron catches up', [
                'exception' => $e,
            ]);
        }
    }

    private function isGiftVoucherSession(Session $session): bool
    {
        $metadata = $session->metadata?->toArray() ?? [];

        return ($metadata[GiftVoucherOffer::STRIPE_METADATA_KEY] ?? null) === GiftVoucherOffer::STRIPE_METADATA_VALUE;
    }

    private function handleSubscriptionCreated(Subscription $stripeSubscription): void
    {
        $this->messageBus->dispatch(new UpdateMembershipSubscription($stripeSubscription->id));
    }

    private function handleSubscriptionUpdated(Subscription $stripeSubscription): void
    {
        $this->messageBus->dispatch(new UpdateMembershipSubscription($stripeSubscription->id));
    }

    private function handlePaymentSucceeded(string $stripeSubscriptionId): void
    {
        $this->messageBus->dispatch(new UpdateMembershipSubscription($stripeSubscriptionId, isPaymentConfirmed: true));
    }

    private function handleSubscriptionDeleted(Subscription $stripeSubscription): void
    {
        $this->messageBus->dispatch(new CancelMembershipSubscription($stripeSubscription->id));
    }

    private function handleDisputeClosed(Dispute $stripeDispute): void
    {
        $this->messageBus->dispatch(new TerminateMembershipDueToDispute($stripeDispute->id));
    }

    private function handlePaymentFailed(Invoice $invoice): void
    {
        // In Stripe API v2025+, subscription moved to parent->subscription_details->subscription
        $stripeSubscriptionId = $invoice->parent?->subscription_details->subscription ?? null;

        if (!is_string($stripeSubscriptionId)) {
            return;
        }

        if ($invoice->attempt_count === 1) {
            $this->messageBus->dispatch(new NotifyAboutFailedPayment($stripeSubscriptionId));
        }

        // Async, before the player pays the open invoice: a new card paying it becomes the subscription's default.
        // Every failed attempt - the handler skips a subscription that has it on already
        $this->messageBus->dispatch(new EnableSavingPaymentMethodOnSubscription($stripeSubscriptionId));
    }
}
