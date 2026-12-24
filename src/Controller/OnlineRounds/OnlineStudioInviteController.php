<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineOrganiserApi;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The control room's old "Invite to the studio" (contract phase-1b.md §5 `online_studio_invite`) - retired
 * (design/stage-and-broadcast.md §5.3, §10 A3): it moved the finisher into the round's public watch-page meeting, where
 * nobody of the event saw them. The control room brings people to the participants' stage instead (`online_stage_act`
 * `ask_guest`). A control room opened before the deploy still posts here: after the same authorisation as ever (401 /
 * 403 / CSRF unchanged) it gets a clear 409 `studio_retired` - its generic error - and nothing is created. Reloaded, it
 * shows "Bring to the stage". The phone's studio code and `online_studio_end` stay for invitations still open at the
 * deploy (removed after 28 Feb, docs/TODO.md).
 */
final class OnlineStudioInviteController extends AbstractController
{
    public const string RETIRED = 'studio_retired';

    public function __construct(
        private readonly OnlineOrganiserApi $api,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-kola/{roundId}/studio/pozvanky',
            'en' => '/en/online-rounds/{roundId}/studio-invites',
            'es' => '/es/online-rounds/{roundId}/studio-invites',
            'ja' => '/ja/online-rounds/{roundId}/studio-invites',
            'fr' => '/fr/online-rounds/{roundId}/studio-invites',
            'de' => '/de/online-rounds/{roundId}/studio-invites',
        ],
        name: 'online_studio_invite',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $roundId): JsonResponse
    {
        $access = $this->api->authorise($request, $roundId, review: false, write: true);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        return OfficialResultsApi::error(self::RETIRED, JsonResponse::HTTP_CONFLICT);
    }
}
