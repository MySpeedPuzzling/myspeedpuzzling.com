<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\PlatformDetector;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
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

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        // After Symfony's DefaultLogoutListener (64) has set the redirect response
        return [
            LogoutEvent::class => ['onLogout', -64],
        ];
    }

    public function onLogout(LogoutEvent $event): void
    {
        $response = $event->getResponse();

        if ($response === null || PlatformDetector::fromRequest($event->getRequest())->isNativeApp()) {
            return;
        }

        // @phpstan-ignore clock.systemTime (compared with `msp-rendered-at`, which is real time too, and its expiry by the browser)
        $now = new DateTimeImmutable();

        $response->headers->setCookie(new Cookie(
            self::COOKIE_NAME,
            $now->format('U'),
            $now->modify(self::KEPT_FOR),
            secure: $event->getRequest()->isSecure(),
            httpOnly: false,
            sameSite: Cookie::SAMESITE_LAX,
        ));
    }
}
