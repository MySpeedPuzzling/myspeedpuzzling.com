<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Query\GetPushTargets;
use SpeedPuzzling\Web\Query\GetSubscribedPlayers;
use SpeedPuzzling\Web\Value\PushInstallationCookie;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `push_device_registered(playerId)` - whether the server knows this WebView's app installation as a phone of the player
 * (docs/features/mobile-apps/push-notifications.md). The `push` component registers again whenever it does not: after a
 * sign-out, a dead token or another player on the same phone, the page's own memory of what it sent is stale.
 *
 * `followed_times_in_bell(playerId)` - "New times from puzzlers I follow" is on (docs/features/notifications.md "Settings")
 */
final class PushTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private RequestStack $requestStack,
        readonly private GetPushTargets $getPushTargets,
        readonly private GetSubscribedPlayers $getSubscribedPlayers,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('push_device_registered', $this->isRegistered(...)),
            new TwigFunction('followed_times_in_bell', $this->areFollowedTimesInBell(...)),
        ];
    }

    public function areFollowedTimesInBell(string $playerId): bool
    {
        return $this->getSubscribedPlayers->withFollowedTimesOff([$playerId]) === [];
    }

    public function isRegistered(string $playerId): bool
    {
        $request = $this->requestStack->getMainRequest();
        $installationId = $request !== null ? PushInstallationCookie::read($request) : null;

        return $installationId !== null && $this->getPushTargets->isInstallationOf($installationId, $playerId);
    }
}
