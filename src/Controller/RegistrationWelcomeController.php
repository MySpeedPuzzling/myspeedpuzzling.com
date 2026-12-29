<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\EventSubscriber\NativeAuthPageSubscriber;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The screen a fresh registrant lands on (issue #147): says hello, asks what to do first and has the field for the code of
 * the confirmation e-mail, which can be skipped (docs/features/email-confirmation.md).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class RegistrationWelcomeController extends AbstractController
{
    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: '/welcome',
        name: 'registration_welcome',
        defaults: [NativeAuthPageSubscriber::ROUTE_DEFAULT => true],
        methods: ['GET'],
    )]
    public function __invoke(): Response
    {
        return $this->render('registration_welcome.html.twig', [
            'confirmation' => $this->retrieveLoggedUserProfile->getProfile()?->emailConfirmation,
        ]);
    }
}
