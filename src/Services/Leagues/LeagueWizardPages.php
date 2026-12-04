<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Query\GetLeagueWizardState;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueWizardState;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * What every league wizard page shares (creation-wizard.md "A league"): the league read for a player who may edit it
 * (LEAGUE_EDIT - 403 otherwise, also for an unknown league: its existence is not told) with the nights of events the
 * player may not COMPETITION_EDIT masked, and the organiser-page response headers.
 */
readonly final class LeagueWizardPages
{
    public function __construct(
        private GetLeagueWizardState $getLeagueWizardState,
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    public function state(string $leagueId): LeagueWizardState
    {
        if ($this->authorizationChecker->isGranted(LeagueEditVoter::LEAGUE_EDIT, strtolower($leagueId)) === false) {
            throw new AccessDeniedHttpException();
        }

        try {
            $state = $this->getLeagueWizardState->byId($leagueId);
        } catch (LeagueNotFound) {
            throw new NotFoundHttpException();
        }

        // A league may hold nights of events outside its home, linked by whoever edits them: the wizard reads, changes
        // and publishes only the events this player may COMPETITION_EDIT (as PublishCompetitionController)
        $editable = [];
        $nights = [];

        foreach ($state->nights as $night) {
            $editable[$night->competitionId] ??= $this->authorizationChecker->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $night->competitionId);
            $nights[] = $editable[$night->competitionId] ? $night : $night->managedBySomeoneElse();
        }

        return in_array(false, $editable, true) ? $state->withNights($nights) : $state;
    }

    /**
     * Organiser pages are never cached nor indexed
     */
    public static function private(Response $response): Response
    {
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
