<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Services\PageAppearance;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use SpeedPuzzling\Web\Value\AppearanceCookie;
use SpeedPuzzling\Web\Value\AppearanceSetting;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Keeps the look chosen on this phone or in this browser (field `look`: auto, light, dark) and goes back to the page in
 * `return` (docs/features/dark-mode.md). Only a cookie: nothing about the player changes, a guest chooses too, and so no
 * message and no CSRF token - a token would start a session for every guest who opens the page with the choice.
 */
final class ChooseAppearanceController extends AbstractController
{
    public function __construct(
        private readonly PageAppearance $pageAppearance,
    ) {
    }

    #[Route(
        path: '/choose-appearance',
        name: 'choose_appearance',
        // For the homepage, where a request without a page to go back to lands
        defaults: [UserLocaleListener::SPEAKS_PLAYER_LOCALE => true],
        methods: ['POST'],
    )]
    public function __invoke(Request $request): RedirectResponse
    {
        if (!$this->pageAppearance->isOffered()) {
            throw $this->createNotFoundException();
        }

        $returnTo = ReturnUrl::tryFrom($request->request->getString('return'))->path ?? $this->generateUrl('homepage');
        $response = new RedirectResponse($returnTo, Response::HTTP_SEE_OTHER);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        $setting = AppearanceSetting::tryFrom($request->request->getString('look'));

        if ($setting !== null) {
            $response->headers->setCookie(AppearanceCookie::of($setting, $request));
        }

        return $response;
    }
}
