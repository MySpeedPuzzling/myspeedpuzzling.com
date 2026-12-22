<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use SpeedPuzzling\Web\Attribute\NotInNativeApp;
use SpeedPuzzling\Web\Attribute\OnlyInNativeApp;
use SpeedPuzzling\Web\Exceptions\NotAvailableInNativeApp;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\StoreBilling\StoreBillingSettings;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * No purchase route in the native apps (docs/features/mobile-apps/README.md D5): a controller carrying
 * #[NotInNativeApp] answers 404 to an app user agent - before any security check, argument or form, so guests,
 * players and members all get the same answer. Live components have no controller class of their own, so the ones
 * that only serve purchases are listed here.
 *
 * The other way round, #[OnlyInNativeApp] (the in-app purchase endpoints, H §12.1): 404 to the web and to an app that
 * does not advertise the bridge component the route serves - and, for the store purchase routes, to a platform whose
 * store billing is switched off (StoreBillingSettings::sellsIn()).
 */
final readonly class NativeAppPurchaseGuardSubscriber implements EventSubscriberInterface
{
    /**
     * Live component names (the `_live_component` request attribute) of the referral program: only for the app versions
     * reviewed with it. No live component sells anything; one that does needs a list of its own, refused in every app.
     */
    public const array REFERRAL_PROGRAM_LIVE_COMPONENTS = [
        // "Know someone who sent you here?" of the membership page and the apps' paywall
        'ReferralCodeInput',
    ];

    public function __construct(
        private StoreBillingSettings $storeBillingSettings,
        private PlatformDetector $platformDetector,
    ) {
    }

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

        foreach ($event->getAttributes(OnlyInNativeApp::class) as $onlyInApp) {
            if (
                !PlatformDetector::fromRequest($request)->isNativeApp()
                || ($onlyInApp->bridgeComponent !== null && !PlatformDetector::requestHasBridgeComponent($request, $onlyInApp->bridgeComponent))
                || (
                    $onlyInApp->bridgeComponent === PlatformDetector::STORE_SUBSCRIPTION_COMPONENT
                    && !$this->storeBillingSettings->sellsIn(PlatformDetector::fromRequest($request))
                )
            ) {
                throw new NotFoundHttpException('Only available in the app.');
            }
        }

        if (!PlatformDetector::fromRequest($request)->isNativeApp()) {
            return;
        }

        $liveComponent = $request->attributes->get('_live_component');

        if (in_array($liveComponent, self::REFERRAL_PROGRAM_LIVE_COMPONENTS, true) && !$this->platformDetector->showsReferralProgram()) {
            throw new NotAvailableInNativeApp();
        }

        foreach ($event->getAttributes(NotInNativeApp::class) as $notInApp) {
            if (!$notInApp->exceptReferralProgramApps || !$this->platformDetector->showsReferralProgram()) {
                throw new NotAvailableInNativeApp();
            }
        }
    }
}
