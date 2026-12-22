<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\TwoFactor;

use SpeedPuzzling\Web\Message\ResetTwoFactor;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\TwoFactorRepository;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * A player who lost their phone and has no backup codes wrote to support: turned off by the address of their account.
 * Never an admin's - one admin session must not open the other's; that one is the console command.
 */
final class ResetPlayerTwoFactorController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly UserAccountRepository $userAccountRepository,
        private readonly PlayerRepository $playerRepository,
        private readonly TwoFactorRepository $twoFactorRepository,
    ) {
    }

    #[Route(path: '/admin/two-factor', name: 'admin_two_factor_reset', methods: ['GET', 'POST'])]
    #[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
    public function __invoke(Request $request): Response
    {
        $error = null;

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid('submit', $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            $userAccount = $this->userAccountRepository->findByEmail(trim($request->request->getString('email')));

            $error = match (true) {
                $userAccount === null => 'No account with this e-mail address.',
                $this->playerRepository->findByUserId($userAccount->userId)?->isAdmin === true => 'This is an admin - only the console command can reset it.',
                $this->twoFactorRepository->findByUserId($userAccount->userId) === null => 'This account does not have two-factor sign-in.',
                default => null,
            };

            if ($error === null) {
                $this->messageBus->dispatch(new ResetTwoFactor($userAccount->userId));
                $this->addFlash('success', 'Two-factor sign-in turned off. The player got an e-mail about it.');

                return $this->redirectToRoute('admin_two_factor_reset', status: Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render('admin/two_factor_reset.html.twig', [
            'error' => $error,
            'email' => $request->request->getString('email'),
        ], new Response(status: $error === null ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}
