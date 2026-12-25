<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\LeagueWizard;

use SpeedPuzzling\Web\Query\GetLeaguePublicHead;
use SpeedPuzzling\Web\Results\League\LeaguePublicHead;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueWizardState;
use SpeedPuzzling\Web\Results\WizardNextThing;
use SpeedPuzzling\Web\Services\EventWizard\ReviewReturn;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardPages;
use SpeedPuzzling\Web\Value\League\LeagueWizardStep;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "All set" of a league (creation-wizard.md "All set"): what players see now, and the two things missing - its teams and
 * its puzzles, then sharing its page or publishing it.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeagueWizardDoneController extends AbstractController
{
    public function __construct(
        private readonly LeagueWizardPages $pages,
        private readonly GetLeaguePublicHead $getLeaguePublicHead,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/pruvodce-ligou/{leagueId}/hotovo',
            'en' => '/en/league-wizard/{leagueId}/done',
            'es' => '/es/league-wizard/{leagueId}/done',
            'ja' => '/ja/league-wizard/{leagueId}/done',
            'fr' => '/fr/league-wizard/{leagueId}/done',
            'de' => '/de/league-wizard/{leagueId}/done',
        ],
        name: 'league_wizard_done',
        requirements: ['leagueId' => '[0-9a-fA-F-]{36}'],
        methods: ['GET'],
    )]
    public function __invoke(string $leagueId): Response
    {
        $state = $this->pages->state($leagueId);

        if ($state->hasNights() === false) {
            return $this->redirectToRoute(LeagueWizardStep::Places->route(), ['leagueId' => $state->leagueId]);
        }

        $head = $this->getLeaguePublicHead->byId($state->leagueId);
        $missing = [];

        if ($state->teamsCount === 0) {
            $who = $state->category->value;
            $icon = match ($state->category) {
                RoundCategory::Solo => 'one',
                RoundCategory::Duo => 'pair',
                RoundCategory::Team => 'team',
            };
            $missing[] = new WizardNextThing('teams', $icon, 'league_wizard.done.teams_' . $who, 'league_wizard.teams.' . $who . '.none', 'league_wizard.done.teams_do', LeagueWizardStep::Teams->route(), ['leagueId' => $state->leagueId, ReviewReturn::PARAMETER => ReviewReturn::DONE]);
        }

        if ($state->editableNights() !== [] && $state->nightsWithPuzzles() === 0) {
            $missing[] = new WizardNextThing('puzzles', 'puzzle', 'event_wizard.done.puzzles', 'event_wizard.done.puzzles_help', 'event_wizard.get_ready.link.add_puzzle', LeagueWizardStep::Puzzles->route(), ['leagueId' => $state->leagueId, ReviewReturn::PARAMETER => ReviewReturn::DONE]);
        }

        // Both are what the first night needs: sharing and publishing wait for a free place
        $last = match (true) {
            count($missing) > 1 => null,
            $state->published === false => WizardNextThing::publish(LeagueWizardStep::Review->route(), ['leagueId' => $state->leagueId]),
            $head->isPublic() => WizardNextThing::share($this->generateUrl('league_detail', ['slug' => $head->slug], UrlGeneratorInterface::ABSOLUTE_URL)),
            default => null,
        };

        return LeagueWizardPages::private($this->render('event_wizard/done.html.twig', [
            'name' => $state->name,
            'is_public' => $state->published && $head->isPublic(),
            'status_key' => self::status($state, $head),
            'things' => WizardNextThing::two($missing, $last),
            'manage_url' => $this->generateUrl('league_manage', ['leagueId' => $state->leagueId]),
            'manage_key' => 'event_wizard.done.manage_league',
            'page_url' => $this->generateUrl('league_detail', ['slug' => $head->slug]),
        ]));
    }

    /**
     * What publishing changed for players, told truthfully: public now, public with some events still waiting (for the
     * admins' check, or for their own organiser), waiting for the admins' check, or hidden behind a draft organization
     */
    private static function status(LeagueWizardState $state, LeaguePublicHead $head): string
    {
        return match (true) {
            $state->published === false => 'organizer_tools.flash.saved_as_draft',
            $head->isPublic() && count($head->publicMemberCompetitionIds) === count($head->memberCompetitionIds) => 'league_wizard.review.published',
            $head->isPublic() => 'league_wizard.review.published_events_waiting',
            // The wizard never publishes an organization: a draft one stays a draft
            $state->organizationId !== null && $state->homeDraft => 'league_wizard.review.published_organization_draft',
            default => 'league_wizard.review.published_waiting',
        };
    }
}
