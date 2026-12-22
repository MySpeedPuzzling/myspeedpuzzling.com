<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Exceptions\CurrentPasswordDoesNotMatch;
use SpeedPuzzling\Web\FormData\ChangePasswordFormData;
use SpeedPuzzling\Web\FormType\ChangePasswordFormType;
use SpeedPuzzling\Web\Message\ChangeAccountPassword;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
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
 * Change password (issue #147) - the successor to the #161 card, which asked
 * Auth0 to email a reset link.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ChangeAccountPasswordController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
        private readonly RateLimiterFactoryInterface $currentPasswordWrongLimiter,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/upravit-profil/zmenit-heslo',
            'en' => '/en/edit-profile/change-password',
            'es' => '/es/editar-perfil/cambiar-contrasena',
            'ja' => '/ja/プロフィール編集/パスワード変更',
            'fr' => '/fr/modifier-profil/changer-mot-de-passe',
            'de' => '/de/profil-bearbeiten/passwort-aendern',
        ],
        name: 'change_account_password',
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, #[CurrentUser] UserAccount $user): Response
    {
        $data = new ChangePasswordFormData();
        $form = $this->createForm(ChangePasswordFormType::class, $data);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $wrongPasswords = $this->currentPasswordWrongLimiter->create($user->getUserIdentifier());

            if ($wrongPasswords->consume(0)->getRemainingTokens() <= 0) {
                $form->get('currentPassword')->addError(
                    new FormError($this->translator->trans('edit_profile.current_password_too_many')),
                );

                return $this->renderPage($form);
            }

            try {
                $this->messageBus->dispatch(
                    new ChangeAccountPassword(
                        userId: $user->getUserIdentifier(),
                        currentPassword: $data->currentPassword,
                        newPassword: $data->newPassword,
                    ),
                );
            } catch (HandlerFailedException $exception) {
                if ($exception->getPrevious() instanceof CurrentPasswordDoesNotMatch) {
                    $wrongPasswords->consume();

                    $form->get('currentPassword')->addError(
                        new FormError($this->translator->trans('edit_profile.change_password_wrong_current')),
                    );

                    return $this->renderPage($form);
                }

                $this->logger->error('Changing the account password failed', [
                    'exception' => $exception,
                ]);

                $this->addFlash('danger', $this->translator->trans('flashes.password_change_failed'));

                // The form itself is valid, so render() would answer 200 - which Turbo Drive discards, flash included
                return $this->renderPage($form, Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $this->addFlash('success', $this->translator->trans('edit_profile.change_password_saved'));

            return $this->redirectToRoute('settings_security');
        }

        return $this->renderPage($form);
    }

    /**
     * @param FormInterface<ChangePasswordFormData> $form
     */
    private function renderPage(FormInterface $form, int $status = Response::HTTP_OK): Response
    {
        // The form itself, not its view: render() answers 422 for a submitted invalid form, and Turbo Drive
        // silently discards a 200 answer to a form submission - field errors included
        return $this->render('change_account_password.html.twig', [
            'form' => $form,
        ], new Response(status: $status));
    }
}
