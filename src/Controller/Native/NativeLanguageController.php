<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\EventSubscriber\NativeAuthPageSubscriber;
use SpeedPuzzling\Web\Message\UpdatePlayerLocale;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The language row of the apps' menu (docs/features/mobile-apps/native-chrome.md "Choosing the language"): the only
 * thing that changes the language of an app. Saved on the player and in the `msp_locale` cookie (a guest, and after
 * signing out). From the ☰ sheet the sheet closes and the page under it loads again, which
 * NativeLanguageRedirectSubscriber answers in the new language; `keep` (typed text or a running clock under the sheet,
 * assets/native_language.js) only closes it. The pushed More page and the old shells' header menu name where to go.
 */
final class NativeLanguageController extends AbstractController
{
    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: '/native/{_locale}/language',
        name: 'native_language',
        requirements: ['_locale' => 'en|cs|de|es|fr|ja'],
        methods: ['POST'],
    )]
    public function __invoke(Request $request): RedirectResponse
    {
        $locale = $request->getLocale();
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile !== null && $profile->locale !== $locale) {
            $this->messageBus->dispatch(new UpdatePlayerLocale(playerId: $profile->playerId, locale: $locale));
        }

        $target = match (true) {
            $request->request->getBoolean('sheet') === false => ReturnUrl::tryFrom($request->request->getString('return'))->path
                ?? $this->generateUrl('native_tab', ['tab' => 'home']),
            $request->request->getBoolean('keep') => NativeHistoricalLocationController::RESUME,
            default => NativeHistoricalLocationController::REFRESH,
        };

        $response = new RedirectResponse($target, Response::HTTP_SEE_OTHER);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->setCookie(NativeAuthPageSubscriber::localeCookie($locale, $request));

        return $response;
    }
}
