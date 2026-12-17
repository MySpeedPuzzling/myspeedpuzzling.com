<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Query\GetLeagueRosterTargets;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Results\LeagueRoster\LeagueRosterPlan;
use SpeedPuzzling\Web\Results\LeagueRoster\LeagueRosterTargets;
use SpeedPuzzling\Web\Results\LeagueRoster\LeagueRosterTeamPlan;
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

        $choices = $this->stash->choices($token, $scope);
        $plan = $this->planner->plan($roster, $targets, $choices);
        $notEditable = [];

        foreach ($plan->events as $event) {
            if (!$this->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $event->event->id)) {
                // event id => name: only its name is shown - none of its people (review 6)
                $notEditable[$event->event->id] = $event->event->name;
            }
        }

        $response = new Response();
        $response->headers->set('Cache-Control', 'private, no-store');

        return $this->render('league_roster/preview.html.twig', [
            'league' => $targets,
            'roster' => $roster,
            'plan' => $plan,
            'token' => $token,
            'ticket_types' => self::ticketTypes($plan, $targets, $choices),
            'choices' => $choices,
            'not_editable' => $notEditable,
            'csrf_token_id' => self::CSRF_TOKEN_ID,
        ], $response);
    }

    /**
     * The ticket types the files named: what each title says by itself, and what its teams still wait for - those first.
     *
     * @param array<mixed> $choices
     *
     * @return list<array{key: string, title: string, division: null|string, venue: null|string, missing: list<string>}>
     */
    private static function ticketTypes(LeagueRosterPlan $plan, LeagueRosterTargets $targets, array $choices): array
    {
        $types = [];

        foreach ($plan->teams as $row) {
            if ($row->team->title === '') {
                continue;
            }

            $key = ColumnMapping::ticketKey($row->team->title);

            if (!isset($types[$key])) {
                $chosen = is_array($choices['tickets'] ?? null) && is_array($choices['tickets'][$key] ?? null) ? $choices['tickets'][$key]['division'] ?? null : null;
                $read = LeagueRosterPlanner::readFromTitle($row->team->title, is_string($chosen) && $chosen !== '' ? $chosen : null, $targets);
                $types[$key] = [
                    'key' => $key,
                    'title' => $row->team->title,
                    'division' => $targets->divisionName($read['division']),
                    'venue' => $read['event'] !== null ? $targets->venue($read['event'])['name'] ?? null : null,
                    'missing' => [],
                ];
            }

            if ($row->status === LeagueRosterTeamPlan::NEEDS_CHOICE && $row->orderToConfirm === false) {
                $types[$key]['missing'] = array_values(array_unique([
                    ...$types[$key]['missing'],
                    ...$row->divisionId === null && $targets->divisions !== [] ? ['division'] : [],
                    ...$row->eventId === null ? ['venue'] : [],
                ]));
            }
        }

        // No division first, then no venue, then the ones that need nothing
        $order = static fn (array $type): int => in_array('division', $type['missing'], true) ? 0 : ($type['missing'] !== [] ? 1 : 2);
        usort($types, static fn (array $one, array $other): int => $order($one) <=> $order($other));

        return $types;
    }
}
