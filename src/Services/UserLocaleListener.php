<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\EventSubscriber\NativeAuthPageSubscriber;
use SpeedPuzzling\Web\Message\UpdatePlayerLocale;
use SpeedPuzzling\Web\Services\Native\NativeLanguage;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * The player's saved language follows the language of the pages they open. An address without a language ("/detect-timezone",
 * "/-/time") says nothing about it: its request runs in the fallback English and changes nothing.
 */
#[AsEventListener]
readonly final class UserLocaleListener
{
    /**
     * An auth page (NativeAuthPageSubscriber) works out a language itself and may save it. This route default says that
     * it must not, e.g. on a page opened from a link of another account.
     */
    public const string KEEPS_PLAYER_LOCALE = '_keeps_player_locale';

    /**
     * An address without a language that says something to a person, or leads to a page in one, sets this route default:
     * it answers in the reader's language (PreferredLocale). Its answer must never be shared-cached.
     */
    public const string SPEAKS_PLAYER_LOCALE = '_speaks_player_locale';

    public function __construct(
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private MessageBusInterface $messageBus,
        private PreferredLocale $preferredLocale,
        private LocaleSwitcher $localeSwitcher,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if ($event->isMainRequest() === false) {
            // don't do anything if it's not the main request
            return;
        }

        $request = $event->getRequest();

        if ($request->attributes->get(self::SPEAKS_PLAYER_LOCALE) === true) {
            // The switcher tells the translator and the addresses the answer leads to; it resets between requests
            $locale = $this->preferredLocale->of($request);
            $request->setLocale($locale);
            $this->localeSwitcher->setLocale($locale);

            return;
        }

        if ($request->attributes->get(self::KEEPS_PLAYER_LOCALE) === true || self::hasLanguage($request) === false) {
            return;
        }

        // An app's HTTP client repeating an interrupted page load: the address is an old one, not the player's choice
        if (PlatformDetector::isAppHttpClient($request)) {
            return;
        }

        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile !== null) {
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

    /** Written into the address, or worked out by an auth page */
    private static function hasLanguage(Request $request): bool
    {
        $parameters = $request->attributes->get('_route_params');

        return (is_array($parameters) && isset($parameters['_locale']))
            || $request->attributes->get(NativeAuthPageSubscriber::ROUTE_DEFAULT) === true;
    }
}
