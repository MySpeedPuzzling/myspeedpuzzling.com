<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\FormData\ExcelImportFormData;
use SpeedPuzzling\Web\FormType\ExcelImportFormType;
use SpeedPuzzling\Web\Query\GetLeagueRosterTargets;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportStash;
use SpeedPuzzling\Web\Services\ParticipantImport\Roster\RosterUpload;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ParticipantFileFormat;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * "Upload your ticket exports" of a league (docs/features/leagues/roster-import.md): 1-3 files - a tickets or orders
 * export and the questionnaire answers - joined on the order number in the request; only the joined table is kept
 * (ParticipantImportStash, the league's own scope), then the preview. Nothing is written to the league here.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeagueRosterImportController extends AbstractController
{
    public function __construct(
        private readonly GetLeagueRosterTargets $getLeagueRosterTargets,
        private readonly RosterUpload $rosterUpload,
        private readonly ParticipantImportStash $stash,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/soupiska',
            'en' => '/en/manage-league/{leagueId}/roster',
            'es' => '/es/manage-league/{leagueId}/roster',
            'ja' => '/ja/manage-league/{leagueId}/roster',
            'fr' => '/fr/manage-league/{leagueId}/roster',
            'de' => '/de/manage-league/{leagueId}/roster',
        ],
        name: 'league_roster_import',
        requirements: ['leagueId' => '[0-9a-fA-F-]{36}'],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_EDIT, $leagueId);
        $targets = $this->getLeagueRosterTargets->byId($leagueId);

        $formData = new ExcelImportFormData();
        $form = $this->createForm(ExcelImportFormType::class, $formData, [
            'action' => $this->generateUrl('league_roster_import', ['leagueId' => $leagueId]),
        ]);
        $form->handleRequest($request);
        $errors = [];

        if ($form->isSubmitted() && $form->isValid()) {
            foreach ($formData->file as $file) {
                if (ParticipantFileFormat::fromFileName($file->getClientOriginalName()) === null) {
                    $errors[] = new TranslatableMessage('league_roster.join.not_recognised', ['%file%' => mb_substr($file->getClientOriginalName(), 0, 100)]);
                }
            }

            $table = $errors === [] ? $this->rosterUpload->join($formData->file) : null;
            $errors = $table !== null && $table->isUsable() === false ? $table->errors : $errors;
            $player = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();

            if ($errors === [] && $table !== null) {
                $stashed = $this->stash->keepRoster($table, $table->toCsv(), ParticipantImportStash::leagueScope($leagueId), $player->playerId);

                if ($stashed !== null) {
                    return $this->redirectToRoute('league_roster_preview', [
                        'leagueId' => $leagueId,
                        'token' => $stashed->token,
                    ], Response::HTTP_SEE_OTHER);
                }

                $errors[] = new TranslatableMessage('competition.participants.import.upload.failed');
            }
        }

        $response = null;

        if ($errors !== [] || ($form->isSubmitted() && $form->isValid() === false)) {
            $response = new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $response ??= new Response();
        $response->headers->set('Cache-Control', 'private, no-store');

        return $this->render('league_roster/import.html.twig', [
            'league' => $targets,
            'form' => $form->createView(),
            'errors' => $errors,
        ], $response);
    }
}
