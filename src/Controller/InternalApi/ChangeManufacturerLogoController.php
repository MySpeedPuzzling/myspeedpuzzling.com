<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\ChangeManufacturerLogo;
use SpeedPuzzling\Web\Query\GetAdminManufacturers;
use SpeedPuzzling\Web\Services\InternalApi\Base64ImageInput;
use SpeedPuzzling\Web\Value\MergeDecisionSource;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Gives a brand its logo or replaces it (`logoBase64`) - there is no upload form for it.
 */
final class ChangeManufacturerLogoController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly GetAdminManufacturers $getAdminManufacturers,
        private readonly Base64ImageInput $base64ImageInput,
        #[Autowire(env: 'INTERNAL_API_REVIEWER_PLAYER_ID')]
        private readonly string $reviewerPlayerId,
    ) {
    }

    #[Route(
        path: '/internal-api/manufacturers/{manufacturerId}/logo',
        requirements: ['manufacturerId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['PUT'],
    )]
    public function __invoke(string $manufacturerId, Request $request): JsonResponse
    {
        if ($this->reviewerPlayerId === '') {
            throw new BadRequestHttpException(
                'INTERNAL_API_REVIEWER_PLAYER_ID is not configured - no player to credit the logo to.',
            );
        }

        // 404 for an unknown brand before the image is looked at
        $this->getAdminManufacturers->byId($manufacturerId);

        $input = InternalApiInput::fromRequest($request, ['logoBase64', 'decisionNote']);
        $decisionNote = $input->string('decisionNote');
        $logo = $this->base64ImageInput->read($input, 'logoBase64', required: true);

        try {
            $input->throwIfInvalid();

            if ($logo !== null) {
                $this->messageBus->dispatch(new ChangeManufacturerLogo(
                    manufacturerId: $manufacturerId,
                    reviewerId: $this->reviewerPlayerId,
                    logo: $logo,
                    decisionSource: MergeDecisionSource::InternalApi,
                    decisionNote: $decisionNote,
                ));
            }
        } finally {
            if ($logo !== null && is_file($logo->getPathname())) {
                unlink($logo->getPathname());
            }
        }

        return new JsonResponse($this->getAdminManufacturers->byId($manufacturerId)->toArray());
    }
}
