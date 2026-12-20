<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\Leagues\LeaguePublicRenderer;
use SpeedPuzzling\Web\Services\Leagues\LeagueSnapshots;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingReader;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingRuleBook;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Where a person's points in a ranking over time come from (docs/features/leagues/ranking.md): what a row of the public
 * table opens, and the same as a page for whoever follows the link. The person is the ranking's own id - found only among
 * the people this viewer sees in the table, so somebody blocked is a 404 and a private player a name. An unpublished
 * ranking: its organisers, as its page.
 */
final class RankingPersonPointsController extends AbstractController
{
    public function __construct(
        private readonly LeaguePublicRenderer $leaguePublicRenderer,
        private readonly RankingReader $rankingReader,
        private readonly RankingRuleBook $ruleBook,
        private readonly LeagueSnapshots $leagueSnapshots,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/ligy/{slug}/lide/{personId}',
            'en' => '/en/leagues/{slug}/people/{personId}',
            'es' => '/es/ligas/{slug}/people/{personId}',
            'ja' => '/ja/リーグ/{slug}/people/{personId}',
            'fr' => '/fr/ligues/{slug}/people/{personId}',
            'de' => '/de/ligen/{slug}/people/{personId}',
        ],
        name: 'ranking_person_points',
        requirements: ['personId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $slug, string $personId): Response
    {
        $head = $this->leaguePublicRenderer->headBySlug($slug);

        if ($head->ranking === null || ($head->isPublic() === false && ($head->published || $this->getUser() === null || $this->isGranted(LeagueEditVoter::LEAGUE_EDIT, $head->id) === false))) {
            throw new LeagueNotFound();
        }

        $viewerPlayerId = $this->getUser() !== null ? $this->retrieveLoggedUserProfile->getProfile()?->playerId : null;
        $ranking = $head->ranking;
        $places = fn (): array => $this->rankingReader->places($head->id, $ranking);
        $person = $this->rankingReader->person($head->isPublic() ? $this->leagueSnapshots->places($head, $places) : $places(), strtolower($personId), $viewerPlayerId) ?? throw $this->createNotFoundException();
        $inFrame = $request->headers->get('Turbo-Frame') === 'ranking-person-' . $person->personId;

        $response = $this->render($inFrame ? 'league/ranking/person_frame.html.twig' : 'league/ranking/person.html.twig', [
            'head' => $head,
            'person' => $person,
            'lines' => $this->rankingReader->lines($head->id, $head->ranking, $person->personId),
            'rules' => $this->ruleBook->resolve($head->ranking->rules),
        ]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
