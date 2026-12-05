<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Message\RevokeRememberMeCookies;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * A sign-out must not undo itself. The logout response deletes the remember-me cookie, but a request that is still on
 * its way (an app's badge poll, a tab preload, anything a slow network held) carries the old copy - and a signature
 * cookie stays valid until it expires, so that request signed the player straight back in and handed the browser a
 * fresh cookie and session after the deletion. Bumping the account's sign-out generation, which the cookie is signed
 * with (config/packages/security.php), makes every cookie issued before this sign-out worthless.
 *
 * Scope: all of the account's remember-me cookies, not only this device's - a signature cookie names no device.
 * Other devices keep their sessions and get a cookie of the new generation with their next daily renewal
 * (SlidingLoginCookiesSubscriber); only a device whose session ended before that falls back to signing in again.
 *
 * Priority -32: after SessionLogoutListener (0) destroyed this device's session, so a request that loads the account
 * after the bump can no longer find that session.
 *
 * Not for a cross-site request (`Sec-Fetch-Site: cross-site`): /logout is a plain GET without a CSRF token, so any other
 * site can sign a visitor out with a link or an image. That stays what it always was - this device only (its session
 * and the cookie deleted in the answer); a foreign page must not end the remember-me of all the player's devices.
 */
final readonly class RevokeRememberMeOnSignOutSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            LogoutEvent::class => ['onLogout', -32],
        ];
    }

    public function onLogout(LogoutEvent $event): void
    {
        $user = $event->getToken()?->getUser();

        if (!$user instanceof UserAccount || $event->getRequest()->headers->get('Sec-Fetch-Site') === 'cross-site') {
            return;
        }

        // The sign-out itself (session destroyed, cookies deleted in the answer) must happen even when this fails
        try {
            $this->messageBus->dispatch(new RevokeRememberMeCookies($user->userId));
        } catch (\Throwable $e) {
            $this->logger->error('Sign-out could not revoke the remember-me cookies', ['exception' => $e]);
        }
    }
}
