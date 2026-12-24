<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use SpeedPuzzling\Web\Services\GuestRegistrationMemo;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * The session goes on with whoever signs in - the name and address typed for a registration without an account before it do
 * not (docs/features/competitions-management/registration.md "Without an account")
 */
final readonly class ForgetGuestRegistrationOnLoginSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private GuestRegistrationMemo $memo,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            LoginSuccessEvent::class => 'onLoginSuccess',
        ];
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        // A token signs in on every API request, and a stateless one may not touch the session
        if ($event->getRequest()->attributes->getBoolean('_stateless')) {
            return;
        }

        $this->memo->forgetAll($event->getRequest());
    }
}
