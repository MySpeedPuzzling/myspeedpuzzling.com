<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\PlatformDetector;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Leaves the time of the last sign-out in the browser. A browser shows its own copy of a page on Back, without asking us -
 * also a signed-in page after the sign-out, to whoever sits at a shared computer next. A page made before that time asks
 * the server again instead (templates/_signed_out_check.html.twig).
 *
 * Readable by the page's script on purpose: it holds a time, nothing about the player. Not in the apps: they have no
 * browser history.
 */
final readonly class SignedOutMarkSubscriber implements EventSubscriberInterface
{
    public const string COOKIE_NAME = 'msp_signed_out';

    private const string KEPT_FOR = '+30 days';

    private const string SIGNED_OUT = '_signed_out_here';

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        // On the answer the request ends with, not on the sign-out's own redirect: deleting the account signs out too and
        // then answers with a page of its own (ConfirmAccountDeletionController)
        return [
            LogoutEvent::class => 'onLogout',
            KernelEvents::RESPONSE => 'onKernelResponse',
        ];
    }

    public function onLogout(LogoutEvent $event): void
    {
        $event->getRequest()->attributes->set(self::SIGNED_OUT, true);
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();

        if ($request->attributes->has(self::SIGNED_OUT) === false || PlatformDetector::fromRequest($request)->isNativeApp()) {
            return;
        }

        // @phpstan-ignore clock.systemTime (compared with `msp-rendered-at`, which is real time too, and its expiry by the browser)
        $now = new DateTimeImmutable();

        $event->getResponse()->headers->setCookie(new Cookie(
            self::COOKIE_NAME,
            $now->format('U'),
            $now->modify(self::KEPT_FOR),
            secure: $request->isSecure(),
            httpOnly: false,
            sameSite: Cookie::SAMESITE_LAX,
        ));
    }
}
