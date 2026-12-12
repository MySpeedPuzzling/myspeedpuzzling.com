<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\RecordPushOpened;
use SpeedPuzzling\Web\Value\PushMessage;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A tap on a push opens its path with `?pushed=<sent_push id>` (PushMessage::withOpenMarker()); this records the open
 * (docs/features/mobile-apps/push-notifications.md "Opens"). At kernel.terminate, like PlayerActivitySubscriber: the
 * page is already sent, so the open costs the player no time, and everything is wrapped - recording must never break
 * opening a push. The page itself is answered exactly as without the marker (no redirect: in the apps a redirect replaces
 * the top screen, a second load for nothing); the layout drops the marker from the address with history.replaceState
 * (assets/push_open_marker.js) and from the language-switcher links.
 *
 * Only a signed-in player's GET on the main firewall; one with a session that ended signs in first and the return URL
 * keeps the marker, so the open is recorded on the way back.
 */
final readonly class PushOpenedSubscriber implements EventSubscriberInterface
{
    private const string MAIN_FIREWALL = 'main';

    public function __construct(
        private Security $security,
        private MessageBusInterface $messageBus,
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
            $request = $event->getRequest();
            $sentPushId = $request->query->get(PushMessage::OPEN_MARKER);

            if (!is_string($sentPushId) || Uuid::isValid($sentPushId) === false || $request->isMethod('GET') === false) {
                return;
            }

            $user = $this->security->getUser();

            if ($user === null) {
                return;
            }

            $firewall = $this->security->getFirewallConfig($request);

            if ($firewall === null || $firewall->getName() !== self::MAIN_FIREWALL) {
                return;
            }

            $this->messageBus->dispatch(new RecordPushOpened($sentPushId, $user->getUserIdentifier()));
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to record a push open', [
                'exception' => $e,
            ]);
        }
    }
}
