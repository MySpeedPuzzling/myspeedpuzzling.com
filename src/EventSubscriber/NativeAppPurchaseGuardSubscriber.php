<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use SpeedPuzzling\Web\Attribute\NotInNativeApp;
use SpeedPuzzling\Web\Exceptions\NotAvailableInNativeApp;
use SpeedPuzzling\Web\Services\PlatformDetector;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * No purchase route in the native apps (docs/features/mobile-apps/README.md D5): a controller carrying
 * #[NotInNativeApp] answers 404 to an app user agent - before any security check, argument or form, so guests,
 * players and members all get the same answer. Live components have no controller class of their own, so the ones
 * that only serve purchases are listed here.
 */
final readonly class NativeAppPurchaseGuardSubscriber implements EventSubscriberInterface
{
    /**
     * Live component names (the `_live_component` request attribute) that only serve purchases.
     */
    public const array GUARDED_LIVE_COMPONENTS = [
        // The referral code field of the membership page's checkout
        'ReferralCodeInput',
    ];

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            // Before IsGranted (kernel.controller_arguments) and the argument resolvers
            KernelEvents::CONTROLLER => ['onKernelController', 64],
        ];
    }

    public function onKernelController(ControllerEvent $event): void
    {
        $request = $event->getRequest();

        if (!PlatformDetector::fromRequest($request)->isNativeApp()) {
            return;
        }

        if (
            $event->getAttributes(NotInNativeApp::class) !== []
            || in_array($request->attributes->get('_live_component'), self::GUARDED_LIVE_COMPONENTS, true)
        ) {
            throw new NotAvailableInNativeApp();
        }
    }
}
