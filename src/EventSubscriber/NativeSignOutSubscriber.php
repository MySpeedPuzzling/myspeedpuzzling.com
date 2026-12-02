<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use SpeedPuzzling\Web\Controller\Native\NativeTabController;
use SpeedPuzzling\Web\Services\PlatformDetector;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Signing out in the apps lands on the guest welcome page as a fresh tab root (`native_signed_out`, shown with
 * `replace_root` - docs/features/mobile-apps/README.md), not on the web homepage pushed over the signed-in pages.
 * Runs after Symfony's DefaultLogoutListener (64) made the redirect and before the cookie subscribers (-64) add to it:
 * only the target changes.
 */
final readonly class NativeSignOutSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            LogoutEvent::class => ['onLogout', 32],
        ];
    }

    public function onLogout(LogoutEvent $event): void
    {
        $request = $event->getRequest();
        $response = $event->getResponse();

        if (!$response instanceof RedirectResponse || PlatformDetector::fromRequest($request)->isNativeApp() === false) {
            return;
        }

        $response->setTargetUrl($this->urlGenerator->generate('native_signed_out', [
            '_locale' => $request->getPreferredLanguage(NativeTabController::LOCALES) ?? 'en',
        ]));
    }
}
