<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\EventSubscriber\NativeAuthPageSubscriber;
use SpeedPuzzling\Web\Exceptions\EmailAlreadyRegistered;
use SpeedPuzzling\Web\Exceptions\EmailNeedsNoCorrection;
use SpeedPuzzling\Web\FormData\CorrectEmailAddressFormData;
use SpeedPuzzling\Web\FormType\CorrectEmailAddressFormType;
use SpeedPuzzling\Web\Message\CorrectUndeliverableEmail;
use SpeedPuzzling\Web\Message\SendEmailVerificationLink;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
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

/**
 * The first e-mail to a new account came back (docs/features/email-confirmation.md): why, and the address to correct. Every
 * page leads here until it is done (EmailConfirmationGateSubscriber).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CorrectEmailAddressController extends AbstractController
{
    public const string ROUTE = 'correct_email_address';

    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly RateLimiterFactoryInterface $emailVerificationResendLimiter,
    ) {
    }

    #[Route(
        path: '/confirm-email/address',
        name: self::ROUTE,
        defaults: [NativeAuthPageSubscriber::ROUTE_DEFAULT => true],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, #[CurrentUser] UserAccount $userAccount): Response
    {
        $return = ReturnUrl::tryFrom($request->query->getString('return'))?->path;
        $confirmation = $this->retrieveLoggedUserProfile->getProfile()?->emailConfirmation;

        // Corrected, confirmed or delivered meanwhile
        if ($confirmation === null || $confirmation->mustCorrectTheAddress() === false) {
            return $this->toTheCode($return);
        }

        $data = new CorrectEmailAddressFormData();
        $data->email = $confirmation->email;
        $form = $this->createForm(CorrectEmailAddressFormType::class, $data);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $error = $this->correct($userAccount, $data->email, $request);

            if ($error === null) {
                return $this->toTheCode($return);
            }

            $form->get('email')->addError(new FormError($this->translator->trans($error)));
        }

        return $this->render('email_confirmation/correct_address.html.twig', [
            'form' => $form,
            'confirmation' => $confirmation,
            'return_path' => $return,
        ]);
    }

    /**
     * Null when it is done, the translation key of what went wrong otherwise. The same address sent again is "try it once
     * more": the new e-mail asks the receiving server again.
     */
    private function correct(UserAccount $userAccount, string $email, Request $request): null|string
    {
        if ($this->emailVerificationResendLimiter->create($userAccount->userId)->consume()->isAccepted() === false) {
            return 'auth.verify_email.resend_too_many';
        }

        if (UserAccount::canonicalizeEmail($email) !== $userAccount->email) {
            try {
                $this->messageBus->dispatch(new CorrectUndeliverableEmail($userAccount->userId, $email));
            } catch (HandlerFailedException $exception) {
                $reason = $exception->getPrevious();

                if ($reason instanceof EmailAlreadyRegistered || $reason instanceof UniqueConstraintViolationException) {
                    return 'edit_profile.change_email_taken';
                }

                // Delivered or confirmed in the same moment: the next page knows
                if ($reason instanceof EmailNeedsNoCorrection) {
                    return null;
                }

                throw $exception;
            }
        }

        // After the change is saved, so the code and the link belong to the new address
        $this->messageBus->dispatch(new SendEmailVerificationLink($userAccount->userId, $request->getLocale()));

        return null;
    }

    private function toTheCode(null|string $return): RedirectResponse
    {
        return $this->redirectToRoute(ConfirmEmailController::ROUTE, $return === null ? [] : ['return' => $return], Response::HTTP_SEE_OTHER);
    }
}
