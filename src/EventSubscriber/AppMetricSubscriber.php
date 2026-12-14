<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use DateTimeZone;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\CountAppMetric;
use SpeedPuzzling\Web\Value\AppMetric;
use SpeedPuzzling\Web\Value\ClientDevice;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The daily counts of AppMetric: a controller leaves a note on the request, it is counted here after the response has
 * gone out - a page never waits for it and never fails because of it.
 *
 * Robots and prefetches are left out where they say so; what is left is still a count of requests, not of people.
 */
final readonly class AppMetricSubscriber implements EventSubscriberInterface
{
    private const string ATTRIBUTE = '_app_metric';
    private const int MARKER_TTL_SECONDS = 26 * 3600;

    public function __construct(
        private MessageBusInterface $messageBus,
        // The day markers of PlayerActivitySubscriber live there too - another key prefix
        private CacheItemPoolInterface $playerActivityCache,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param null|string $oncePerDayFor whose (a player id): counted once a day for them and this kind of device
     */
    public static function note(Request $request, AppMetric $metric, string $segment = '', null|string $oncePerDayFor = null): void
    {
        $request->attributes->set(self::ATTRIBUTE, [$metric, $segment, $oncePerDayFor]);
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::TERMINATE => 'onTerminate',
        ];
    }

    public function onTerminate(TerminateEvent $event): void
    {
        $request = $event->getRequest();
        $note = $request->attributes->get(self::ATTRIBUTE);

        if (!is_array($note) || !($note[0] ?? null) instanceof AppMetric || self::isRobotOrPrefetch($request)) {
            return;
        }

        $segment = is_string($note[1] ?? null) ? $note[1] : '';
        $oncePerDayFor = is_string($note[2] ?? null) ? $note[2] : null;

        try {
            $device = ClientDevice::fromRequest($request);

            if ($oncePerDayFor === null) {
                $this->messageBus->dispatch(new CountAppMetric($note[0], $device, $segment));

                return;
            }

            $day = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Ymd');
            $marker = $this->playerActivityCache->getItem(sprintf('metric-%s-%s-%s-%s', $note[0]->value, sha1($oncePerDayFor), $day, $device->value));

            if ($marker->isHit()) {
                return;
            }

            $this->messageBus->dispatch(new CountAppMetric($note[0], $device, $segment));

            $marker->set(true);
            $marker->expiresAfter(self::MARKER_TTL_SECONDS);
            $this->playerActivityCache->save($marker);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to count an app metric', [
                'exception' => $e,
                'metric' => $note[0]->value,
            ]);
        }
    }

    private static function isRobotOrPrefetch(Request $request): bool
    {
        $purpose = $request->headers->get('Sec-Purpose', '') . $request->headers->get('X-Sec-Purpose', '');

        return str_contains($purpose, 'prefetch')
            || preg_match('~bot\b|crawl|spider|preview|facebookexternalhit|curl/|python~i', (string) $request->headers->get('User-Agent', '')) === 1;
    }
}
