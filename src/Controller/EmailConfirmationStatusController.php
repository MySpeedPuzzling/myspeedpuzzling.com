<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Asked by email_confirmation_controller.js while the page is open: a wrong address is refused within a second or two, and
 * the link may be opened on another device.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class EmailConfirmationStatusController extends AbstractController
{
    public const string CONFIRMED = 'confirmed';

    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: '/confirm-email/status',
        name: 'email_confirmation_status',
        methods: ['GET'],
    )]
    public function __invoke(): JsonResponse
    {
        $confirmation = $this->retrieveLoggedUserProfile->getProfile()?->emailConfirmation;

        return new JsonResponse([
            'step' => $confirmation === null ? self::CONFIRMED : $confirmation->step->value,
            'must_correct' => $confirmation?->mustCorrectTheAddress() === true,
        ], headers: ['Cache-Control' => 'no-store, private']);
    }
}
