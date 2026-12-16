<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Message\UpdatePlayerLocale;
use SpeedPuzzling\Web\Services\Native\NativeLanguage;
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

    /**
     * The HTTP libraries of the apps' shells, which do not carry the app's user agent: when a page's load is interrupted,
     * Hotwire Android asks for its address again with the player's cookies, to look for a redirect. Nobody reads that
     * answer. CFNetwork is the iOS counterpart, skipped as a precaution (not seen doing it).
     */
    private const array SHELL_HTTP_CLIENTS = ['okhttp/', 'CFNetwork/'];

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

        $userAgent = (string) $event->getRequest()->headers->get('User-Agent');

        if (array_any(self::SHELL_HTTP_CLIENTS, static fn (string $client): bool => str_contains($userAgent, $client))) {
            return;
        }

        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile !== null) {
            $request = $event->getRequest();
            $locale = $request->getLocale();

            // In the apps the language is chosen in the menu (NativeLanguageController), never by opening a page: the
            // tabs keep pages of the language before, and the next request of one of them undid the choice. Only a
            // player without a language yet takes one: what they chose before signing in, else the page's
            if (PlatformDetector::fromRequest($request)->isNativeApp()) {
                if ($profile->locale !== null) {
                    return;
                }

                $locale = NativeLanguage::chosen($profile, $request) ?? $locale;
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
