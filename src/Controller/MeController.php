<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Controller\Native\NativeSignInGateController;
use SpeedPuzzling\Web\Query\GetMyNumbers;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Me" of the website's bar on a phone (docs/design-system/phone-bar.md): the same page as in the apps, everything that is
 * the player's own. A guest gets the apps' page that says why this place needs an account. It answers whoever asks, only
 * the bar links it. Not for search engines.
 */
final class MeController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private PlatformDetector $platformDetector,
        readonly private GetMyNumbers $getMyNumbers,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/moje-stranka',
            'en' => '/en/me',
            'es' => '/es/yo',
            'ja' => '/ja/マイページ',
            'fr' => '/fr/moi',
            'de' => '/de/ich',
        ],
        name: 'me',
        methods: ['GET'],
    )]
    public function __invoke(): Response
    {
        if ($this->platformDetector->isNativeApp()) {
            return $this->redirectToRoute('native_you');
        }

        $player = $this->retrieveLoggedUserProfile->getProfile();
        $response = $player !== null
            ? $this->render('native/you.html.twig', ['numbers' => $this->getMyNumbers->of($player)])
            : $this->render('native/sign_in_gate.html.twig', [
                'tab' => NativeSignInGateController::PROFILE,
                'reason' => NativeSignInGateController::PROFILE,
            ]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
