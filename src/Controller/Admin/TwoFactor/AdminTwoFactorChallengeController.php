<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\TwoFactor;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\EventSubscriber\AdminTwoFactorSubscriber;
use SpeedPuzzling\Web\Message\VerifyAdminTwoFactorCode;
use SpeedPuzzling\Web\Repository\AdminTwoFactorRepository;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\AdminTwoFactor\AdminTwoFactorCookie;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The code of the authenticator app (or a backup code), once per device every 30 days
 */
final class AdminTwoFactorChallengeController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly AdminTwoFactorRepository $adminTwoFactorRepository,
        private readonly AdminTwoFactorCookie $cookie,
        private readonly RateLimiterFactoryInterface $adminTwoFactorLimiter,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route(path: '/admin/two-factor/code', name: AdminTwoFactorSubscriber::CHALLENGE_ROUTE, methods: ['GET', 'POST'])]
    #[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
    public function __invoke(Request $request, #[CurrentUser] UserAccount $user): Response
    {
        $return = ReturnUrl::tryFrom($request->query->getString('return'))?->path;
        $twoFactor = $this->adminTwoFactorRepository->findByUserId($user->userId);

        if ($twoFactor === null) {
            return $this->redirectToRoute(AdminTwoFactorSubscriber::SETUP_ROUTE, array_filter(['return' => $return]), Response::HTTP_SEE_OTHER);
        }

        $error = null;

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid('submit', $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            $error = $this->check($user, $request->request->getString('code'));

            if ($error === null) {
                $response = $this->redirect($return ?? $this->generateUrl('admin_moderation_dashboard'), Response::HTTP_SEE_OTHER);
                $response->headers->setCookie($this->cookie->issue($twoFactor, $request));

                return $response;
            }
        }

        $response = $this->render('admin/two_factor/challenge.html.twig', [
            'error' => $error,
        ], new Response(status: $error === null ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function check(UserAccount $user, #[\SensitiveParameter] string $code): null|string
    {
        if (trim($code) === '') {
            return 'Enter the code.';
        }

        $attempts = $this->adminTwoFactorLimiter->create($user->userId);
        $limit = $attempts->consume();

        if ($limit->isAccepted() === false) {
            return 'Too many tries. Wait an hour and try again.';
        }

        $passed = $this->messageBus->dispatch(new VerifyAdminTwoFactorCode($user->userId, $code))
            ->last(HandledStamp::class)?->getResult();

        if ($passed === true) {
            $attempts->reset();

            return null;
        }

        if ($limit->getRemainingTokens() === 0) {
            // Whoever is at this page is signed in as the admin already
            $this->logger->warning('Many wrong two-factor codes for an admin.', ['user_id' => $user->userId]);
        }

        return 'That code is not right, or it was used already. Wait for the next one in the app and try again.';
    }
}
