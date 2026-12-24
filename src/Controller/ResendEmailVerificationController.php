<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Message\SendEmailVerificationLink;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ResendEmailVerificationController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'resend_email_verification';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
        private readonly RateLimiterFactoryInterface $emailVerificationResendLimiter,
    ) {
    }

    #[Route(
        path: '/resend-email-verification',
        name: 'resend_email_verification',
        defaults: [UserLocaleListener::SPEAKS_PLAYER_LOCALE => true],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, #[CurrentUser] UserAccount $userAccount): Response
    {
        if (!$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $rateLimit = $this->emailVerificationResendLimiter
            ->create($userAccount->userId)
            ->consume();

        if ($rateLimit->isAccepted() === false) {
            $this->addFlash('warning', $this->translator->trans('auth.verify_email.resend_too_many'));

            return $this->back($request);
        }

        try {
            $this->messageBus->dispatch(
                new SendEmailVerificationLink(
                    userId: $userAccount->userId,
                    fallbackLocale: $request->getLocale(),
                ),
            );
        } catch (HandlerFailedException $exception) {
            $this->logger->error('Could not resend the email verification link', [
                'exception' => $exception,
            ]);

            $this->addFlash('danger', $this->translator->trans('auth.verify_email.resend_failed'));

            return $this->back($request);
        }

        $this->addFlash('stays', $this->translator->trans('auth.verify_email.resend_sent'));

        return $this->back($request);
    }

    /**
     * The banner on every page sends the page it was on, edit-profile sends nothing
     */
    private function back(Request $request): RedirectResponse
    {
        $returnUrl = ReturnUrl::tryFrom($request->request->getString('return'));

        if ($returnUrl !== null) {
            return $this->redirect((string) $returnUrl);
        }

        return $this->redirectToRoute('settings_security');
    }
}
