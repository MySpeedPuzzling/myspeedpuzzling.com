<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\EventSubscriber\NativeAuthPageSubscriber;
use SpeedPuzzling\Web\EventSubscriber\TwoFactorSubscriber;
use SpeedPuzzling\Web\Repository\TwoFactorRepository;
use SpeedPuzzling\Web\Services\TwoFactor\CheckTwoFactorCode;
use SpeedPuzzling\Web\Services\TwoFactor\TwoFactorCookie;
use SpeedPuzzling\Web\Services\TwoFactor\TwoFactorPending;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The code of the authenticator app (or a backup code) after signing in on a new device - once per device every 30 days.
 * One of the sign-in pages: no locale in the address. In the apps a page of the tab, not a sheet (NativePathConfiguration).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class TwoFactorChallengeController extends AbstractController
{
    public function __construct(
        private readonly TwoFactorRepository $twoFactorRepository,
        private readonly TwoFactorCookie $cookie,
        private readonly TwoFactorPending $twoFactorPending,
        private readonly CheckTwoFactorCode $checkTwoFactorCode,
    ) {
    }

    #[Route(
        path: '/two-factor',
        name: TwoFactorSubscriber::CHALLENGE_ROUTE,
        defaults: [NativeAuthPageSubscriber::ROUTE_DEFAULT => true],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, #[CurrentUser] UserAccount $user): Response
    {
        $return = ReturnUrl::tryFrom($request->query->getString('return'))?->path;
        $twoFactor = $this->twoFactorRepository->findByUserId($user->userId);

        // Given already (a second tab), or turned off meanwhile
        if ($twoFactor === null || $this->twoFactorPending->isPending() === false) {
            return $this->redirect($return ?? $this->generateUrl('my_profile'), Response::HTTP_SEE_OTHER);
        }

        $failure = null;

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid('submit', $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            $failure = $this->checkTwoFactorCode->check($user->userId, $request->request->getString('code'));

            if ($failure === null) {
                $response = $this->redirect($return ?? $this->generateUrl('my_profile'), Response::HTTP_SEE_OTHER);
                $response->headers->setCookie($this->cookie->issue($twoFactor, $request));

                return $response;
            }
        }

        return $this->render('two_factor/challenge.html.twig', [
            'failure' => $failure,
            'backup' => $request->query->getBoolean('backup'),
            'return_path' => $return,
        ], new Response(status: $failure === null ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}
