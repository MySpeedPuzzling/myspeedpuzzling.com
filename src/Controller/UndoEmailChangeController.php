<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use DateTimeZone;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use SpeedPuzzling\Web\EventSubscriber\NativeAuthPageSubscriber;
use SpeedPuzzling\Web\Exceptions\EmailAlreadyRegistered;
use SpeedPuzzling\Web\Exceptions\EmailChangeUndoTokenExpired;
use SpeedPuzzling\Web\Exceptions\InvalidEmailChangeUndoToken;
use SpeedPuzzling\Web\Message\UndoEmailChange;
use SpeedPuzzling\Web\Results\EmailChangeUndone;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use SpeedPuzzling\Web\Services\ValidateEmailChangeUndoToken;
use SpeedPuzzling\Web\Value\NativeAuthPendingConfirmation;
use SpeedPuzzling\Web\Value\ShortDate;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Put my address back" from the notice to the address an account had (docs/features/auth-hardening/email-change-notice.md).
 *
 * Opening it only shows what would happen - mail scanners open every link -, its button does it. For anybody who has the
 * link: the owner may be locked out, so no sign-in is asked for and the token is the proof. It signs nobody in.
 */
final class UndoEmailChangeController extends AbstractController
{
    public const string ROUTE = 'undo_email_change';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly ValidateEmailChangeUndoToken $validateEmailChangeUndoToken,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: '/undo-email-change/{token}',
        name: self::ROUTE,
        // Looser than the token, like the password reset's: a link cut by the mail program gets a page that helps
        requirements: ['token' => '[0-9a-zA-Z]{1,128}'],
        defaults: [NativeAuthPageSubscriber::ROUTE_DEFAULT => true, UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, #[SensitiveParameter] string $token): Response
    {
        // A full-page POST never answers 200: Turbo Drive throws such a page away
        $deadLinkStatus = $request->isMethod('POST') ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK;

        try {
            $change = $this->validateEmailChangeUndoToken->validate($token);
        } catch (EmailChangeUndoTokenExpired) {
            return $this->deadLink('expired', $deadLinkStatus);
        } catch (InvalidEmailChangeUndoToken) {
            return $this->deadLink('invalid', $deadLinkStatus);
        }

        if ($request->isMethod('POST') === false) {
            return $this->keepReferrerOnSite($this->render('undo_email_change.html.twig', [
                'token' => $token,
                'previous_email' => $change->previousEmail,
                'new_email' => NativeAuthPendingConfirmation::maskEmail($change->userAccount->email) ?? '•••',
                'changed_at' => ShortDate::dayAndTime($change->changedAt->setTimezone(new DateTimeZone('UTC')), $request->getLocale()) . ' UTC',
            ]));
        }

        try {
            $envelope = $this->messageBus->dispatch(new UndoEmailChange($token));
        } catch (HandlerFailedException $exception) {
            $reason = $exception->getPrevious();

            if ($reason instanceof InvalidEmailChangeUndoToken || $reason instanceof EmailChangeUndoTokenExpired) {
                return $this->deadLink('invalid', $deadLinkStatus);
            }

            $this->logger->error('Putting an e-mail address back failed', [
                'exception' => $exception,
                'user_id' => $change->userAccount->userId,
            ]);

            return $this->deadLink($reason instanceof EmailAlreadyRegistered ? 'taken' : 'failed', $deadLinkStatus);
        }

        $undone = $envelope->last(HandledStamp::class)?->getResult();
        assert($undone instanceof EmailChangeUndone);

        $this->addFlash('stays', $this->translator->trans(
            $undone->passwordResetToken === null ? 'undo_email_change.done_sign_in' : 'undo_email_change.done_password',
            ['%email%' => $undone->email],
        ));

        return $undone->passwordResetToken === null
            ? $this->redirectToRoute('login', status: Response::HTTP_SEE_OTHER)
            : $this->redirectToRoute('password_reset', ['token' => $undone->passwordResetToken->toString()], Response::HTTP_SEE_OTHER);
    }

    /**
     * @param 'expired'|'invalid'|'taken'|'failed' $outcome
     */
    private function deadLink(string $outcome, int $status): Response
    {
        return $this->keepReferrerOnSite($this->render('undo_email_change_dead_link.html.twig', [
            'outcome' => $outcome,
        ], new Response(status: $status)));
    }

    private function keepReferrerOnSite(Response $response): Response
    {
        $response->headers->set('Referrer-Policy', 'same-origin');

        return $response;
    }
}
