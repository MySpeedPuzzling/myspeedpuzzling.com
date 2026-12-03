<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Query\GetParticipantOnlineMedia;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * What is stored of one competition entry's online-competition evidence - the read before a withdrawal of the consent
 * deletes it (docs/features/online-competitions/media-consent-withdrawal.md): the entry, its competition, whether the
 * consent was withdrawn, and per round with an online entry the rows, bytes and rows per kind. 404 unknown participant.
 */
final class GetParticipantOnlineMediaController extends AbstractController
{
    public function __construct(
        private readonly GetParticipantOnlineMedia $getParticipantOnlineMedia,
    ) {
    }

    #[Route(
        path: '/internal-api/competition-participants/{participantId}/online-media',
        requirements: ['participantId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $participantId): JsonResponse
    {
        $response = new JsonResponse($this->getParticipantOnlineMedia->summary($participantId)->toArray());
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
