<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaConsentWithdrawal;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The person withdrew their consent to the online competition's evidence photos of this entry
 * (docs/features/online-competitions/media-consent-withdrawal.md): recorded - no new photo of the entry is taken - and
 * every photo and finish burst deleted from object storage and its row. Answers the deletion's counts; `complete:
 * false` = some objects stayed (store failure or a second store not configured) - call again. Idempotent. 404 unknown
 * participant.
 */
final class DeleteParticipantOnlineMediaController extends AbstractController
{
    public function __construct(
        private readonly OnlineMediaConsentWithdrawal $onlineMediaConsentWithdrawal,
    ) {
    }

    #[Route(
        path: '/internal-api/competition-participants/{participantId}/online-media',
        requirements: ['participantId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['DELETE'],
    )]
    public function __invoke(string $participantId): JsonResponse
    {
        return new JsonResponse($this->onlineMediaConsentWithdrawal->withdraw($participantId)->toArray());
    }
}
