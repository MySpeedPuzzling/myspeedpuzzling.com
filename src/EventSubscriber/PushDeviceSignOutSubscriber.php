<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use SpeedPuzzling\Web\Message\SignOutPushDevice;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\PushInstallationCookie;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Signing out in the app: this phone stops getting the player's pushes (docs/features/mobile-apps/push-notifications.md
 * "Devices"). The installation is known from the cookie the registration set; the handler removes it only when it is
 * the signed-out player's. The cookie itself stays - the next player to sign in on this phone registers it again.
 */
final readonly class PushDeviceSignOutSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            LogoutEvent::class => 'onLogout',
        ];
    }

    public function onLogout(LogoutEvent $event): void
    {
        $installationId = PushInstallationCookie::read($event->getRequest());
        $userId = $event->getToken()?->getUserIdentifier();

        if ($installationId === null || $userId === null || $userId === '') {
            return;
        }

        $player = $this->playerRepository->findByUserId($userId);

        if ($player === null) {
            return;
        }

        $this->messageBus->dispatch(new SignOutPushDevice($player->id->toString(), $installationId));
    }
}
