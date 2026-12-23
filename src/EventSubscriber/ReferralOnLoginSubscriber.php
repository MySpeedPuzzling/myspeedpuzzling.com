<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Services\Referral\ReferralCookieToAccount;
use SpeedPuzzling\Web\Value\ReferralCookie;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * A guest who opened a referral link and then signed in or registered - by any way in, remember-me included: the account
 * takes over what the browser remembers (docs/features/referral-program.md "Remembered on the account")
 */
final readonly class ReferralOnLoginSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private GetPlayerProfile $getPlayerProfile,
        private ReferralCookieToAccount $referralCookieToAccount,
        private LoggerInterface $logger,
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
        $user = $event->getUser();

        if (!$user instanceof UserAccount || ReferralCookie::fromRequest($event->getRequest()) === null) {
            return;
        }

        try {
            $playerId = $this->getPlayerProfile->byUserId($user->getUserIdentifier())->playerId;
        } catch (PlayerNotFound) {
            // An old account without its player yet - the membership page copies the cookie later
            return;
        } catch (\Throwable $e) {
            $this->logger->warning('A referral link could not be saved at sign-in', ['exception' => $e]);

            return;
        }

        $this->referralCookieToAccount->copy($event->getRequest(), $playerId);
    }
}
