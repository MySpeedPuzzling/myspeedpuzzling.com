<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Query\GetLeagueWizardState;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueWizardState;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * What every league wizard page shares (creation-wizard.md "A league"): the league read for a player who may edit it
 * (LEAGUE_EDIT - 403 otherwise, 404 for an unknown league) and the organiser-page response headers.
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
            return $this->getLeagueWizardState->byId($leagueId);
        } catch (LeagueNotFound) {
            throw new NotFoundHttpException();
        }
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
