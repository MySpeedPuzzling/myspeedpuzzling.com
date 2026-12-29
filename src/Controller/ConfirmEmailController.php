<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\EventSubscriber\NativeAuthPageSubscriber;
use SpeedPuzzling\Web\Services\CheckEmailConfirmationCode;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\EmailConfirmationStep;
use SpeedPuzzling\Web\Value\ReturnUrl;
use SpeedPuzzling\Web\Value\WebmailProvider;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Confirm your e-mail" (docs/features/email-confirmation.md): the 6-digit code of the confirmation e-mail, a new one, or
 * why it did not arrive. The welcome screen's code form posts here too.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ConfirmEmailController extends AbstractController
{
    public const string ROUTE = 'confirm_email';
    public const string CSRF_TOKEN_ID = 'confirm_email';

    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly CheckEmailConfirmationCode $checkEmailConfirmationCode,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: '/confirm-email',
        name: self::ROUTE,
        defaults: [NativeAuthPageSubscriber::ROUTE_DEFAULT => true],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, #[CurrentUser] UserAccount $userAccount): Response
    {
        $return = ReturnUrl::tryFrom($request->query->getString('return'))?->path;
        $goOn = $return ?? $this->generateUrl('hub');
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $confirmation = $profile?->emailConfirmation;

        // Confirmed meanwhile: the link in the e-mail, another device, a second tap on the button
        if ($confirmation === null) {
            return $this->redirect($goOn, Response::HTTP_SEE_OTHER);
        }

        $failure = null;

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            // Before anything the bounce says: whoever has the code has the mailbox
            $failure = $this->checkEmailConfirmationCode->check($userAccount, $request->request->getString('code'));

            if ($failure === null) {
                $this->addFlash('success', $this->translator->trans('email_confirmation.confirmed'));

                return $this->redirect($goOn, Response::HTTP_SEE_OTHER);
            }
        }

        if ($failure === null && in_array($confirmation->step, [EmailConfirmationStep::WrongAddress, EmailConfirmationStep::TryingAgain], true)) {
            return $confirmation->mustCorrectTheAddress()
                ? $this->redirectToRoute(CorrectEmailAddressController::ROUTE, $return === null ? [] : ['return' => $return], Response::HTTP_SEE_OTHER)
                : $this->redirectToRoute('change_account_email', status: Response::HTTP_SEE_OTHER);
        }

        // Blocked by the team: no code is ever sent there
        if ($failure === null && $profile->emailUndeliverable?->blocksAllMail() === true) {
            return $this->redirectToRoute('change_account_email', status: Response::HTTP_SEE_OTHER);
        }

        return $this->render('email_confirmation/confirm.html.twig', [
            'confirmation' => $confirmation,
            'failure' => $failure,
            'webmail' => WebmailProvider::fromEmail($confirmation->email),
            'return_path' => $return,
            'go_on' => $goOn,
            'send_again_in' => $confirmation->secondsBeforeAnother($this->clock->now()),
        ], new Response(status: $failure === null ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}
