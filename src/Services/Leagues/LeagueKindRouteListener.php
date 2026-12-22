<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Value\League\LeagueKind;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * A page of a season opened for a ranking over time, or the other way round (LeagueKindGuard): the same page of its own
 * kind where there is one, otherwise not found. After the access rules (IsGranted runs first), so it tells nobody
 * anything about a league they may not manage.
 */
#[AsEventListener(event: KernelEvents::CONTROLLER_ARGUMENTS, priority: -10)]
readonly final class LeagueKindRouteListener
{
    public function __construct(
        private LeagueKindGuard $guard,
        private UrlGeneratorInterface $urlGenerator,
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    public function __invoke(ControllerArgumentsEvent $event): void
    {
        $request = $event->getRequest();
        $route = $request->attributes->get('_route');
        $leagueId = $request->attributes->get('leagueId');
        $kind = is_string($route) ? LeagueKindGuard::kindOfRoute($route) : null;

        if ($kind === null || !is_string($leagueId) || LeagueKindGuard::isRefusedByTheReader($route)) {
            return;
        }

        $actual = $this->guard->kindOf($leagueId);

        // Somebody who may not manage it learns nothing of its kind: the page's own check refuses them
        if ($actual === null || $actual === $kind || (LeagueKindGuard::isInternalApi($route) === false && $this->authorizationChecker->isGranted(LeagueEditVoter::LEAGUE_MANAGE, strtolower($leagueId)) === false)) {
            return;
        }

        $name = explode('.', $route)[0];
        $counterpart = $actual === LeagueKind::Rolling
            ? LeagueKindGuard::SEASON_ROUTES[$name] ?? null
            : array_find_key(LeagueKindGuard::SEASON_ROUTES, static fn (null|string $ranking): bool => $ranking === $name);

        if ($counterpart === null || !$request->isMethod(Request::METHOD_GET)) {
            throw new LeagueNotFound();
        }

        $url = $this->urlGenerator->generate($counterpart, ['leagueId' => $leagueId]);
        $event->setController(static fn (): RedirectResponse => new RedirectResponse($url));
        $event->setArguments([]);
    }
}
