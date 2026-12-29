<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Query\GetEventSetupFacts;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundToRun;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The "More" tab of an event: everything set up once or rarely, each with what is set now and the way to its page
 * (docs/features/organizer-pages.md "An event").
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ManageCompetitionMoreController extends AbstractController
{
    public function __construct(
        private readonly GetEventSetupFacts $getEventSetupFacts,
        private readonly OnlineRoundToRun $onlineRoundToRun,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-udalosti/{competitionId}/dalsi',
            'en' => '/en/manage-event/{competitionId}/more',
            'es' => '/es/manage-event/{competitionId}/more',
            'ja' => '/ja/manage-event/{competitionId}/more',
            'fr' => '/fr/manage-event/{competitionId}/more',
            'de' => '/de/manage-event/{competitionId}/more',
        ],
        name: 'manage_competition_more',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $competitionId): Response
    {
        // Read before the access check: a missing event (a deleted draft) is 404, not 403
        $setup = $this->getEventSetupFacts->of($competitionId);
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);

        return $this->render('event_manage/more.html.twig', [
            'competition_id' => $competitionId,
            'setup' => $setup,
            // The one the Overview's card leads to - an event without online timing costs no statement more
            'control_round' => $setup->usesOnlineTiming ? $this->onlineRoundToRun->ofEvent($competitionId) : null,
        ]);
    }
}
