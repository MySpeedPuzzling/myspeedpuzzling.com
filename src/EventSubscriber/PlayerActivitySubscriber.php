<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use DateTimeZone;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\RecordPlayerActivity;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Value\ClientDevice;
use SpeedPuzzling\Web\Value\Platform;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Records "this player was active today" - the raw fact behind DAU/retention
 * analytics (docs/features/activity-analytics.md). Runs at kernel.terminate:
 * the response is already flushed, so it adds zero request latency and cannot
 * interfere with response cache headers.
 *
 * Also records the platform (web, iOS app, Android app - PlatformDetector)
 * so app users can be told from web users.
 *
 * Cost per request is one cache read: a Redis marker per user per UTC day
 * per device (ClientDevice: an app or a kind of web device) short-circuits
 * every request after the first from it (a second one the same day still gets
 * through and sets its flag), and the DB upsert underneath is idempotent - correct even when the
 * marker is gone (Redis restart, TTL edge). Everything is wrapped: activity tracking must never
 * break or slow a request.
 */
final readonly class PlayerActivitySubscriber implements EventSubscriberInterface
{
    private const string MAIN_FIREWALL = 'main';
    private const int MARKER_TTL_SECONDS = 26 * 3600;

    public function __construct(
        private Security $security,
        private MessageBusInterface $messageBus,
        private CacheItemPoolInterface $playerActivityCache,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::TERMINATE => 'onTerminate',
        ];
    }

    public function onTerminate(TerminateEvent $event): void
    {
        try {
            $user = $this->security->getUser();

            if ($user === null) {
                return;
            }

            // Web sessions only: the api/internal_api firewalls are a different
            // population (PAT/OAuth2 clients track last_used_at already)
            $firewall = $this->security->getFirewallConfig($event->getRequest());

            if ($firewall === null || $firewall->getName() !== self::MAIN_FIREWALL) {
                return;
            }

            // From the terminating request itself: at kernel.terminate the request stack may already be empty
            $platform = PlatformDetector::fromRequest($event->getRequest());

            $device = ClientDevice::fromRequest($event->getRequest());

            if ($platform === Platform::Web && self::isFetchedByAnApp($event->getRequest())) {
                return;
            }

            $day = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Ymd');
            $marker = $this->playerActivityCache->getItem(
                sha1($user->getUserIdentifier()) . '-' . $day . '-' . $device->value,
            );

            if ($marker->isHit()) {
                return;
            }

            $this->messageBus->dispatch(new RecordPlayerActivity(
                $user->getUserIdentifier(),
                $platform,
                $device,
                PlatformDetector::appVersionWithBuild((string) $event->getRequest()->headers->get('User-Agent', '')),
            ));

            // Only after a successful dispatch - a failed write retries on the next request
            $marker->set(true);
            $marker->expiresAfter(self::MARKER_TTL_SECONDS);
            $this->playerActivityCache->save($marker);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to record player activity', [
                'exception' => $e,
            ]);
        }
    }

    /**
     * Requests the app shells make beside their web views: they may carry the session cookie (Hotwire Native Android
     * shares the web view's cookies with its HTTP client) but not our user agent, so they look like the web. The path
     * configuration, fetched at every launch, marked nearly every Android app player as "on the web too" that day
     * (2026-12-02 to the fix). Nothing is lost by skipping them: the app's pages follow with the app's user agent.
     */
    private static function isFetchedByAnApp(Request $request): bool
    {
        return str_starts_with($request->getPathInfo(), '/native/')
            || preg_match('~okhttp/|CFNetwork/|Dalvik/~', (string) $request->headers->get('User-Agent', '')) === 1;
    }
}
