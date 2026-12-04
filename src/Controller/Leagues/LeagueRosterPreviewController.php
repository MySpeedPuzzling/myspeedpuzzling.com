<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Query\GetLeagueRosterTargets;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportStash;
use SpeedPuzzling\Web\Services\ParticipantImport\Roster\LeagueRosterPlanner;
use SpeedPuzzling\Web\Value\ColumnMapping;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A league roster's preview (docs/features/leagues/roster-import.md "Preview"): every team with its division, venue and
 * side (asked when the files do not say), what each venue's participant list gets and what the league's teams get.
 * The choices are posted to league_roster_choices and kept with the upload; the confirm is league_roster_confirm.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeagueRosterPreviewController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'league_roster';
    public const string TOKEN_REQUIREMENT = '[0-9a-f]{32}';

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly GetLeagueRosterTargets $getLeagueRosterTargets,
        private readonly ParticipantImportStash $stash,
        private readonly LeagueRosterPlanner $planner,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/soupiska/{token}',
            'en' => '/en/manage-league/{leagueId}/roster/{token}',
            'es' => '/es/manage-league/{leagueId}/roster/{token}',
            'ja' => '/ja/manage-league/{leagueId}/roster/{token}',
            'fr' => '/fr/manage-league/{leagueId}/roster/{token}',
            'de' => '/de/manage-league/{leagueId}/roster/{token}',
        ],
        name: 'league_roster_preview',
        requirements: ['leagueId' => '[0-9a-fA-F-]{36}', 'token' => self::TOKEN_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $leagueId, string $token): Response
    {
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_EDIT, $leagueId);
        $targets = $this->getLeagueRosterTargets->byId($leagueId);
        $scope = ParticipantImportStash::leagueScope($leagueId);
        $stashed = $this->stash->describe($token, $scope);
        $roster = $stashed !== null && $stashed->appliedAt === null ? $this->stash->roster($token, $scope) : null;

        if ($roster === null) {
            $this->addFlash('warning', $this->translator->trans('league_roster.preview.gone'));

            return $this->redirectToRoute('league_roster_import', ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
        }

        $plan = $this->planner->plan($roster, $targets, $this->stash->choices($token, $scope));
        $notEditable = [];

        foreach ($plan->events as $event) {
            if (!$this->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $event->event->id)) {
                // event id => name: only its name is shown - none of its people (review 6)
                $notEditable[$event->event->id] = $event->event->name;
            }
        }

        // ticket key => title, the ticket types the files named
        $titles = [];

        foreach ($roster->teams as $team) {
            if ($team->title !== '') {
                $titles[ColumnMapping::ticketKey($team->title)] = $team->title;
            }
        }

        $response = new Response();
        $response->headers->set('Cache-Control', 'private, no-store');

        return $this->render('league_roster/preview.html.twig', [
            'league' => $targets,
            'roster' => $roster,
            'plan' => $plan,
            'token' => $token,
            'titles' => $titles,
            'choices' => $this->stash->choices($token, $scope),
            'not_editable' => $notEditable,
            'csrf_token_id' => self::CSRF_TOKEN_ID,
        ], $response);
    }
}
