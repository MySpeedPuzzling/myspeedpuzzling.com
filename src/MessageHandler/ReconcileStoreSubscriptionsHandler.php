<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\InvalidAppStoreSignedData;
use SpeedPuzzling\Web\Exceptions\StoreApiUnavailable;
use SpeedPuzzling\Web\Exceptions\StoreNotificationInFlight;
use SpeedPuzzling\Web\Exceptions\StorePurchaseGone;
use SpeedPuzzling\Web\Message\HandleStoreNotification;
use SpeedPuzzling\Web\Message\MarkStoreSubscriptionsWarned;
use SpeedPuzzling\Web\Message\ReconcileStoreSubscriptions;
use SpeedPuzzling\Web\Message\SyncStoreSubscription;
use SpeedPuzzling\Web\Query\GetStoreSubscriptionsToReconcile;
use SpeedPuzzling\Web\Repository\StoreNotificationRepository;
use SpeedPuzzling\Web\Services\StoreBilling\Apple\AppStoreServerApi;
use SpeedPuzzling\Web\Services\StoreBilling\Apple\AppStoreSignedDataVerifier;
use SpeedPuzzling\Web\Services\StoreBilling\StoreBillingSettings;
use SpeedPuzzling\Web\Value\StoreEnvironment;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreReconcileReport;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * H §12.7. Only the stores the message names (`--store`): their candidates, their warnings, and Apple's history only
 * with the App Store. Every read goes through SyncStoreSubscription - the same path as a notification, so the reconcile can never
 * decide anything a notification would not. One subscription failing (a store outage) never stops the others; the
 * failures are summed into one warning per run instead of one Sentry issue per subscription.
 */
#[AsMessageHandler]
readonly final class ReconcileStoreSubscriptionsHandler
{
    /** Apple pages the history by 20; a day of a small app is far below this */
    private const int MAX_HISTORY_PAGES = 50;

    public function __construct(
        private GetStoreSubscriptionsToReconcile $getStoreSubscriptionsToReconcile,
        private StoreNotificationRepository $storeNotificationRepository,
        private AppStoreServerApi $appStoreServerApi,
        private AppStoreSignedDataVerifier $appStoreVerifier,
        private StoreBillingSettings $settings,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ReconcileStoreSubscriptions $message): StoreReconcileReport
    {
        $now = $this->clock->now();

        if ($this->settings->sellingBlockedByLegalTexts()) {
            $this->logger->warning('A store selling switch is on, but LEGAL_TEXTS_V2 is off - the apps sell nothing until the Terms with the in-app subscription section are published');
        }

        // The history first: a notification caught up here syncs its subscription, often one of the candidates below.
        // Only when the run includes the App Store - a Google-only run (App Store paused) never calls Apple
        [$historyRead, $historyCaughtUp, $historyFailed] = $message->includes(StoreKind::AppStore)
            ? $this->catchUpAppleHistory($now, $message->historyHours)
            : [false, 0, 0];

        $synced = 0;
        $failed = $historyFailed;

        foreach ($this->getStoreSubscriptionsToReconcile->candidates($now, $this->settings->acceptSandbox, $message->stores) as $candidate) {
            try {
                $this->messageBus->dispatch(new SyncStoreSubscription(
                    store: $candidate['store'],
                    storeKey: $candidate['store_key'],
                    environmentHint: $candidate['environment'],
                ));
                $synced++;
            } catch (HandlerFailedException $exception) {
                if ($exception->getWrappedExceptions(StorePurchaseGone::class, true) !== []) {
                    // Final - nothing to retry, nothing to warn about (review S2)
                    $this->logger->info('Store reconcile: the store no longer knows a subscription', [
                        'store' => $candidate['store']->value,
                        'exception' => $exception,
                    ]);

                    continue;
                }

                $failed++;
                $this->logger->info('Store reconcile could not sync a subscription', [
                    'store' => $candidate['store']->value,
                    'exception' => $exception,
                ]);
            }
        }

        if ($failed > 0) {
            $this->logger->warning('Store reconcile: some store subscriptions could not be read again - the next run retries them', [
                'failed' => $failed,
                'synced' => $synced,
            ]);
        }

        $unacknowledged = $this->getStoreSubscriptionsToReconcile->unacknowledgedTooLong($now, $this->settings->acceptSandbox, $message->stores);

        if ($unacknowledged !== []) {
            $this->logger->warning('Google Play purchases still unacknowledged after 48 hours - Google refunds them after three days', [
                'store_subscription_ids' => $unacknowledged,
            ]);
        }

        $unmapped = $this->getStoreSubscriptionsToReconcile->unmappedTooLong($now, $message->stores);

        if ($unmapped !== []) {
            $this->logger->warning('Paid store subscriptions without a player after 48 hours - assign them on /admin/store-subscriptions', [
                'store_subscription_ids' => $unmapped,
            ]);
        }

        $pending = $this->getStoreSubscriptionsToReconcile->pendingTooLong($now, $message->stores);

        if ($pending !== []) {
            $this->logger->warning('Store purchases still pending after 48 hours', [
                'store_subscription_ids' => $pending,
            ]);
        }

        // Each row is warned about once (review S6) - a row that stays unmapped for months is one Sentry issue, not one
        // per run
        $warned = array_values(array_unique([...$unacknowledged, ...$unmapped, ...$pending]));

        if ($warned !== []) {
            $this->messageBus->dispatch(new MarkStoreSubscriptionsWarned($warned));
        }

        return new StoreReconcileReport(
            synced: $synced,
            syncFailed: $failed,
            historyCaughtUp: $historyCaughtUp,
            historyRead: $historyRead,
            unacknowledged: count($unacknowledged),
            unmapped: count($unmapped),
            pending: count($pending),
        );
    }

    /**
     * Get Notification History (H §12.7, row A13): every notification Apple sent in the window that we never finished -
     * our endpoint was down, the bot-blocker refused it, Apple gave up retrying. Google has no history: Pub/Sub keeps
     * redelivering for 7 days, and the candidates' re-read covers the rest.
     *
     * @return array{bool, int, int} read, caught up, failed
     */
    private function catchUpAppleHistory(\DateTimeImmutable $now, int $hours): array
    {
        if ($this->appStoreServerApi->isConfigured() === false) {
            return [false, 0, 0];
        }

        $environments = $this->settings->acceptSandbox
            ? [StoreEnvironment::Production, StoreEnvironment::Sandbox]
            : [StoreEnvironment::Production];
        $from = $now->modify(sprintf('-%d hours', max(1, $hours)));
        $read = true;
        $caughtUp = 0;
        $failed = 0;

        foreach ($environments as $environment) {
            $paginationToken = null;

            for ($page = 0; $page < self::MAX_HISTORY_PAGES; $page++) {
                try {
                    $answer = $this->appStoreServerApi->notificationHistory($from, $now, $environment, $paginationToken);
                } catch (StoreApiUnavailable $exception) {
                    $read = false;
                    $this->logger->info('Store reconcile could not read the App Store notification history', [
                        'environment' => $environment->value,
                        'exception' => $exception,
                    ]);

                    break;
                }

                $items = is_array($answer['notificationHistory'] ?? null) ? $answer['notificationHistory'] : [];

                foreach ($items as $item) {
                    $signedPayload = is_array($item) ? ($item['signedPayload'] ?? null) : null;

                    if (!is_string($signedPayload)) {
                        continue;
                    }

                    $outcome = $this->catchUp($signedPayload);

                    if ($outcome === true) {
                        $caughtUp++;
                    } elseif ($outcome === false) {
                        $failed++;
                    }
                }

                $paginationToken = is_string($answer['paginationToken'] ?? null) ? $answer['paginationToken'] : null;

                if (($answer['hasMore'] ?? false) !== true || $paginationToken === null) {
                    break;
                }
            }
        }

        return [$read, $caughtUp, $failed];
    }

    /**
     * @return null|bool null = nothing to do (done before, or not ours), true = processed now, false = failed
     */
    private function catchUp(string $signedPayload): null|bool
    {
        try {
            $notification = $this->appStoreVerifier->verifyNotification($signedPayload);
        } catch (InvalidAppStoreSignedData $exception) {
            $this->logger->info('Store reconcile skipped an App Store history notification that does not verify', [
                'exception' => $exception,
            ]);

            return null;
        }

        $known = $this->storeNotificationRepository->find(StoreKind::AppStore, $notification->notificationId);

        if ($known !== null && $known->isDone()) {
            return null;
        }

        try {
            $this->messageBus->dispatch(HandleStoreNotification::fromAppStore($notification));
        } catch (HandlerFailedException $exception) {
            // The webhook is processing the same notification right now - nothing to do here (review S6)
            if ($exception->getWrappedExceptions(StoreNotificationInFlight::class, true) !== []) {
                return null;
            }

            $this->logger->info('Store reconcile could not process an App Store history notification', [
                'notification_type' => $notification->type,
                'exception' => $exception,
            ]);

            return false;
        }

        return true;
    }
}
