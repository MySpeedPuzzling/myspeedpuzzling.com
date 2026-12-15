<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Message\UpdatePlayerLocale;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsEventListener]
readonly final class UserLocaleListener
{
    /**
     * A route without a language of its own (e.g. the native apps' /native/tab/* start URLs) sets this default:
     * its request's fallback locale must not overwrite the player's language.
     */
    public const string KEEPS_PLAYER_LOCALE = '_keeps_player_locale';

    public function __construct(
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if ($event->isMainRequest() === false) {
            // don't do anything if it's not the main request
            return;
        }

        if ($event->getRequest()->attributes->get(self::KEEPS_PLAYER_LOCALE) === true) {
            return;
        }

        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile !== null) {
            $request = $event->getRequest();
            $locale = $request->getLocale();

            // In the apps the language is chosen in the menu (NativeLanguageController), never by opening a page: the
            // tabs keep pages of the language before, and the next request of one of them undid the choice. Only a
            // player without a language yet takes the page's
            if ($profile->locale !== null && PlatformDetector::fromRequest($request)->isNativeApp()) {
                return;
            }

            if ($locale !== $profile->locale) {
                $this->messageBus->dispatch(
                    new UpdatePlayerLocale(
                        playerId: $profile->playerId,
                        locale: $locale,
                    ),
                );
            }
        }
    }
}
