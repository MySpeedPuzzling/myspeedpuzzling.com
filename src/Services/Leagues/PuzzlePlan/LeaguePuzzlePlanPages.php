<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\PuzzlePlan;

use SpeedPuzzling\Web\Entity\LeaguePuzzleSetItem;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlan;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlanCell;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueNamesToConfirmList;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\Leagues\LeagueNamesToConfirm;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

/**
 * What the puzzle plan's controllers share (docs/features/leagues/puzzle-plan.md "The page"): who may open it, the page
 * itself - shown again with a refusal's words (422) - and the way back to it after a change (303). Organisers only,
 * never cached.
 */
readonly final class LeaguePuzzlePlanPages
{
    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
        private CsrfTokenManagerInterface $csrfTokenManager,
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private LeaguePuzzlePlanReader $leaguePuzzlePlanReader,
        private LeagueNamesToConfirm $leagueNamesToConfirm,
        private UrlGeneratorInterface $urlGenerator,
        private Environment $twig,
    ) {
    }

    /**
     * @throws AccessDeniedException
     */
    public function plan(string $leagueId): LeaguePuzzlePlan
    {
        if ($this->authorizationChecker->isGranted(LeagueEditVoter::LEAGUE_MANAGE, strtolower($leagueId)) === false) {
            throw new AccessDeniedException();
        }

        return $this->leaguePuzzlePlanReader->read(strtolower($leagueId), $this->viewerId());
    }

    /**
     * The same for a form of the page: its token as well.
     *
     * @throws AccessDeniedException
     */
    public function planForChange(Request $request, string $leagueId): LeaguePuzzlePlan
    {
        if ($this->csrfTokenManager->isTokenValid(new CsrfToken('league-puzzle-plan-' . strtolower($leagueId), $request->request->getString('_token'))) === false) {
            throw new AccessDeniedException();
        }

        return $this->plan($leagueId);
    }

    public function viewerId(): null|string
    {
        return $this->retrieveLoggedUserProfile->getProfile()?->playerId;
    }

    public function page(LeaguePuzzlePlan $plan, null|string $error = null): Response
    {
        return self::private(new Response($this->twig->render('league_manage/puzzle_plan.html.twig', [
            'plan' => $plan,
            'blocks' => $plan->blocks(),
            'current_week_id' => self::currentWeekId($plan),
            'used_by_night' => self::usedByNight($plan),
            'default_copies' => LeaguePuzzleSetItem::DEFAULT_COPIES,
            'max_copies' => LeaguePuzzleSetItem::MAX_COPIES,
            'names_to_confirm' => $this->namesToConfirm($plan),
            'error' => $error,
        ]), $error !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    private function namesToConfirm(LeaguePuzzlePlan $plan): null|LeagueNamesToConfirmList
    {
        $teamNames = [];

        foreach ($plan->teams as $team) {
            $teamNames[$team->id] = $team->name;
        }

        $toConfirm = array_intersect_key($plan->teamsView->toConfirm, $teamNames);

        return $toConfirm !== [] ? $this->leagueNamesToConfirm->ofTeams($toConfirm, $teamNames, (string) $this->viewerId()) : null;
    }

    public function back(string $leagueId): RedirectResponse
    {
        return new RedirectResponse($this->urlGenerator->generate('league_puzzle_plan', ['leagueId' => $leagueId]), Response::HTTP_SEE_OTHER);
    }

    public static function private(Response $response): Response
    {
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    /**
     * For the picker: "set key|round id" => letter => copies in use that night.
     *
     * @return array<string, array<string, int>>
     */
    private static function usedByNight(LeaguePuzzlePlan $plan): array
    {
        $used = [];

        foreach ($plan->nights as $night) {
            foreach ($plan->sets as $setKey => $set) {
                foreach ($set->puzzles as $puzzle) {
                    $used[$setKey . '|' . $night->roundId][$puzzle->letter] = $plan->used($night, (string) $setKey, $puzzle->id);
                }
            }
        }

        return $used;
    }

    /**
     * The week a phone opens on: the first with a night to come, else the last one.
     */
    private static function currentWeekId(LeaguePuzzlePlan $plan): null|string
    {
        foreach (array_keys($plan->weeks) as $weekId) {
            foreach ($plan->teams as $team) {
                $cell = $team->cells[$weekId] ?? null;

                if ($cell instanceof LeaguePuzzlePlanCell && $plan->nights[$cell->roundId]->started === false) {
                    return (string) $weekId;
                }
            }
        }

        $weekIds = array_keys($plan->weeks);

        return $weekIds !== [] ? (string) end($weekIds) : null;
    }
}
