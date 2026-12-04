<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\LeagueWizard;

use SpeedPuzzling\Web\Services\Leagues\LeagueWizardPages;
use SpeedPuzzling\Web\Value\League\LeagueWizardStep;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Continue setting up" a league (the event wizard's entry lists the player's unpublished leagues): the nights step
 * while the league has none, else its review - which says what is left, each with a link to its step. Read from the
 * league itself; the wizard stores nothing.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeagueWizardContinueController extends AbstractController
{
    public function __construct(
        private readonly LeagueWizardPages $pages,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/pruvodce-ligou/{leagueId}',
            'en' => '/en/league-wizard/{leagueId}',
            'es' => '/es/league-wizard/{leagueId}',
            'ja' => '/ja/league-wizard/{leagueId}',
            'fr' => '/fr/league-wizard/{leagueId}',
            'de' => '/de/league-wizard/{leagueId}',
        ],
        name: 'league_wizard_continue',
        requirements: ['leagueId' => '[0-9a-fA-F-]{36}'],
        methods: ['GET'],
    )]
    public function __invoke(string $leagueId): Response
    {
        $state = $this->pages->state($leagueId);
        $step = $state->weeksCount === 0 ? LeagueWizardStep::Places : LeagueWizardStep::Review;

        return $this->redirectToRoute($step->route(), ['leagueId' => $state->leagueId]);
    }
}
