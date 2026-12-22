<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\TwoFactor;

use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\EventSubscriber\AdminTwoFactorSubscriber;
use SpeedPuzzling\Web\Message\RenewAdminTwoFactorBackupCodes;
use SpeedPuzzling\Web\Message\ResetAdminTwoFactor;
use SpeedPuzzling\Web\Repository\AdminTwoFactorRepository;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The admin's own two-factor: the backup codes right after they were made (once), new ones, another authenticator app.
 * Behind the second factor itself like every other admin page.
 */
final class AdminTwoFactorController extends AbstractController
{
    public const string SESSION_BACKUP_CODES = '_admin_two_factor_backup_codes';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly AdminTwoFactorRepository $adminTwoFactorRepository,
    ) {
    }

    #[Route(path: '/admin/two-factor', name: 'admin_two_factor', methods: ['GET', 'POST'])]
    #[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
    public function __invoke(Request $request, #[CurrentUser] UserAccount $user): Response
    {
        $twoFactor = $this->adminTwoFactorRepository->findByUserId($user->userId);

        if ($twoFactor === null) {
            return $this->redirectToRoute(AdminTwoFactorSubscriber::SETUP_ROUTE, status: Response::HTTP_SEE_OTHER);
        }

        $session = $request->getSession();

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid('submit', $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            if ($request->request->getString('action') === 'reset') {
                $this->messageBus->dispatch(new ResetAdminTwoFactor($user->userId));

                return $this->redirectToRoute(AdminTwoFactorSubscriber::SETUP_ROUTE, status: Response::HTTP_SEE_OTHER);
            }

            $session->set(
                self::SESSION_BACKUP_CODES,
                $this->messageBus->dispatch(new RenewAdminTwoFactorBackupCodes($user->userId))->last(HandledStamp::class)?->getResult(),
            );

            return $this->redirectToRoute('admin_two_factor', status: Response::HTTP_SEE_OTHER);
        }

        $response = $this->render('admin/two_factor/manage.html.twig', [
            'new_backup_codes' => $session->remove(self::SESSION_BACKUP_CODES),
            'backup_codes_left' => count($twoFactor->backupCodeHashes),
            'enabled_at' => $twoFactor->enabledAt,
            'continue_to' => ReturnUrl::tryFrom($request->query->getString('return'))->path ?? $this->generateUrl('admin_moderation_dashboard'),
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
