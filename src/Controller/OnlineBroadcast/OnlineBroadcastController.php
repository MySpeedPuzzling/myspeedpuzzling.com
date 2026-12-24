<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineBroadcast;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\Stage\StageDays;
use SpeedPuzzling\Web\Services\Stage\StageSignal;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The Broadcast's director page of an event day (docs/features/online-competitions/venue-parts.md §3 "As built: B",
 * design stage-and-broadcast.md §4.2): the program's preview, the scenes (Host, Presentation, Results, Live, Break),
 * "Put the broadcast on air" / "Take it off air", Next / Back over the event's one slide deck, a shared screen, the
 * overlays and "Hide from the broadcast" for the Stage's hosts and guests
 * (assets/controllers/online_broadcast_controller.js). Its sources come from the hall: the page publishes nothing but a
 * screen the director shares.
 *
 * The event's hosts only (COMPETITION_EDIT + ONLINE_ROUNDS_MANAGE), a draft event too. While the event's "Broadcast"
 * switch is off the page says so and links the switch (Online timing, "Stage and spectators") - nothing else. Never
 * cached; the video's SDK gets our host, never the page.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OnlineBroadcastController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRepository $competitionRepository,
        private readonly StageDays $stageDays,
        private readonly LiveVideoSettings $liveVideoSettings,
        private readonly OnlineStageSettingsRepository $settingsRepository,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/vysilani',
            'en' => '/en/online-competitions/{competitionId}/broadcast',
            'es' => '/es/online-competitions/{competitionId}/broadcast',
            'ja' => '/ja/online-competitions/{competitionId}/broadcast',
            'fr' => '/fr/online-competitions/{competitionId}/broadcast',
            'de' => '/de/online-competitions/{competitionId}/broadcast',
        ],
        name: 'online_broadcast',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        $competition = $this->competitionRepository->get($competitionId);
        $competitionId = $competition->id->toString();
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);

        // From a round (the old "Public broadcast" link of a round): that round's day
        $scope = $request->query->getString('day');
        $roundId = strtolower($request->query->getString('round'));

        if ($scope === '' && $roundId !== '') {
            foreach ($this->stageDays->allOf($competitionId) as $one) {
                if (in_array($roundId, $one->roundIds(), true)) {
                    $scope = $one->scope;
                }
            }
        }

        $day = $this->stageDays->pick($competitionId, $scope === '' ? null : $scope);

        $response = $this->render('online_broadcast/page.html.twig', [
            'competition' => $competition,
            'day' => $day,
            'days' => $this->stageDays->allOf($competitionId),
            'enabled' => $this->settingsRepository->switchesOf($competitionId)->broadcastEnabled,
            'video' => $day !== null && $this->liveVideoSettings->isAvailable(),
            'topic' => StageSignal::hostsTopic($competitionId),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        return $response;
    }
}
