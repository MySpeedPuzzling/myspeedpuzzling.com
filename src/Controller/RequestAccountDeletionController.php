<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Message\RequestAccountDeletion;
use SpeedPuzzling\Web\Message\SendAccountDeletionLink;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use SpeedPuzzling\Web\Value\AccountDeletionToken;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Danger zone" step one: e-mails the signed-in user a link that opens the
 * last-chance page (docs/features/account-deletion.md). Nothing is deleted
 * here - and nothing can be, the link is the second factor.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class RequestAccountDeletionController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'request_account_deletion';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
        private readonly RateLimiterFactoryInterface $accountDeletionRequestLimiter,
    ) {
    }

    #[Route(
        path: '/request-account-deletion',
        name: 'request_account_deletion',
        defaults: [UserLocaleListener::SPEAKS_PLAYER_LOCALE => true],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, #[CurrentUser] UserAccount $userAccount): Response
    {
        if (!$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $rateLimit = $this->accountDeletionRequestLimiter
            ->create($userAccount->userId)
            ->consume();

        if ($rateLimit->isAccepted() === false) {
            $this->addFlash('warning', $this->translator->trans('edit_profile.danger_zone.too_many_requests'));

            return $this->redirectToRoute('settings_delete_account');
        }

        try {
            $envelope = $this->messageBus->dispatch(
                new RequestAccountDeletion(userId: $userAccount->userId),
            );

            /** @var HandledStamp $handledStamp */
            $handledStamp = $envelope->last(HandledStamp::class);
            $token = $handledStamp->getResult();
            assert($token instanceof AccountDeletionToken);

            $this->messageBus->dispatch(
                new SendAccountDeletionLink(
                    userId: $userAccount->userId,
                    token: $token->toString(),
                    fallbackLocale: $request->getLocale(),
                ),
            );
        } catch (HandlerFailedException $exception) {
            $this->logger->error('Could not issue an account deletion link', [
                'exception' => $exception,
            ]);

            $this->addFlash('danger', $this->translator->trans('edit_profile.danger_zone.failed'));

            return $this->redirectToRoute('settings_delete_account');
        }

        $this->addFlash('stays', $this->translator->trans('edit_profile.danger_zone.sent', [
            '%email%' => $userAccount->email,
        ]));

        return $this->redirectToRoute('settings_delete_account');
    }
}
