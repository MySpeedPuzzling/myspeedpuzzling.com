<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Exceptions\RankingPersonNotFound;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Service\Attribute\Required;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What every organiser page of a ranking over time does (docs/features/leagues/ranking.md): only for who may edit the
 * ranking, never stored by anybody, and one token for all its forms.
 */
abstract class RankingController extends AbstractController
{
    protected LeagueRankingRepository $rankings;
    protected MessageBusInterface $messageBus;
    protected TranslatorInterface $translator;
    private LeagueLiveUpdates $leagueLiveUpdates;

    #[Required]
    public function setUp(LeagueRankingRepository $rankings, MessageBusInterface $messageBus, TranslatorInterface $translator, LeagueLiveUpdates $leagueLiveUpdates): void
    {
        $this->rankings = $rankings;
        $this->messageBus = $messageBus;
        $this->translator = $translator;
        $this->leagueLiveUpdates = $leagueLiveUpdates;
    }

    public static function tokenId(string $leagueId): string
    {
        return 'ranking-' . strtolower($leagueId);
    }

    protected function editable(string $leagueId): League
    {
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_EDIT, strtolower($leagueId));

        return $this->rankings->ranking($leagueId);
    }

    /**
     * The ranking a posted form is about.
     */
    protected function posted(Request $request, string $leagueId): League
    {
        $league = $this->editable($leagueId);

        if ($this->isCsrfTokenValid(self::tokenId($leagueId), $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        return $league;
    }

    protected function change(object $message, string $leagueId, null|string $saidAfter): void
    {
        $this->messageBus->dispatch($message);
        $this->leagueLiveUpdates->changed(strtolower($leagueId));

        if ($saidAfter !== null) {
            $this->addFlash('success', $this->translator->trans($saidAfter));
        }
    }

    /**
     * @param array<string, mixed> $parameters
     */
    protected function page(string $template, League $league, array $parameters, int $status = Response::HTTP_OK): Response
    {
        $response = new Response(status: $status);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $this->render('league_ranking/' . $template, ['league' => $league, 'token' => $this->renderTokenOf($league), ...$parameters], $response);
    }

    /**
     * @param array<string, string> $parameters
     */
    protected function to(string $route, string $leagueId, array $parameters = []): Response
    {
        return $this->redirectToRoute($route, ['leagueId' => strtolower($leagueId), ...$parameters], Response::HTTP_SEE_OTHER);
    }

    /**
     * The page of the first of these people who is still there - of two who became one, the one with the account stays.
     */
    protected function toPerson(League $league, string ...$personIds): Response
    {
        foreach ($personIds as $personId) {
            try {
                return $this->to('ranking_person', $league->id->toString(), ['personId' => $this->rankings->person($league, $personId)->id->toString()]);
            } catch (RankingPersonNotFound) {
                // The other one
            }
        }

        return $this->to('ranking_people', $league->id->toString());
    }

    private function renderTokenOf(League $league): string
    {
        return self::tokenId($league->id->toString());
    }
}
