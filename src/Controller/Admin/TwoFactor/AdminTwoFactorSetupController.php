<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\TwoFactor;

use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\EventSubscriber\AdminTwoFactorSubscriber;
use SpeedPuzzling\Web\Message\EnableAdminTwoFactor;
use SpeedPuzzling\Web\Repository\AdminTwoFactorRepository;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\AdminTwoFactor\AdminTwoFactorCookie;
use SpeedPuzzling\Web\Services\AdminTwoFactor\Totp;
use SpeedPuzzling\Web\Services\ShelfLabelQrCode;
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
 * An admin's first visit of /admin: scan the QR code, type the first code. The secret waits in the session until then.
 */
final class AdminTwoFactorSetupController extends AbstractController
{
    private const string SESSION_SECRET = '_admin_two_factor_secret';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly AdminTwoFactorRepository $adminTwoFactorRepository,
        private readonly AdminTwoFactorCookie $cookie,
    ) {
    }

    #[Route(path: '/admin/two-factor/setup', name: AdminTwoFactorSubscriber::SETUP_ROUTE, methods: ['GET', 'POST'])]
    #[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
    public function __invoke(Request $request, #[CurrentUser] UserAccount $user): Response
    {
        $return = ReturnUrl::tryFrom($request->query->getString('return'))?->path;

        if ($this->adminTwoFactorRepository->findByUserId($user->userId) !== null) {
            return $this->redirectToRoute('admin_two_factor', array_filter(['return' => $return]), Response::HTTP_SEE_OTHER);
        }

        $session = $request->getSession();
        $secret = $session->get(self::SESSION_SECRET);

        if (!is_string($secret)) {
            $secret = Totp::newSecret();
            $session->set(self::SESSION_SECRET, $secret);
        }

        $error = null;

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid('submit', $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            $code = (string) preg_replace('/\s+/', '', $request->request->getString('code'));
            $backupCodes = $this->messageBus->dispatch(new EnableAdminTwoFactor($user->userId, $secret, $code))
                ->last(HandledStamp::class)?->getResult();

            if (is_array($backupCodes)) {
                $session->remove(self::SESSION_SECRET);
                $session->set(AdminTwoFactorController::SESSION_BACKUP_CODES, $backupCodes);
                $response = $this->redirectToRoute('admin_two_factor', array_filter(['return' => $return]), Response::HTTP_SEE_OTHER);
                $this->trustThisDevice($response, $request, $user);

                return $response;
            }

            $error = 'That code is not right. Wait for the next one in the app and try again.';
        }

        $response = $this->render('admin/two_factor/setup.html.twig', [
            'qr' => ShelfLabelQrCode::draw(Totp::setupUrl($secret, $user->email, 'MySpeedPuzzling')),
            'secret' => trim(chunk_split($secret, 4, ' ')),
            'error' => $error,
        ], new Response(status: $error === null ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function trustThisDevice(Response $response, Request $request, UserAccount $user): void
    {
        $twoFactor = $this->adminTwoFactorRepository->findByUserId($user->userId);

        if ($twoFactor !== null) {
            $response->headers->setCookie($this->cookie->issue($twoFactor, $request));
        }
    }
}
