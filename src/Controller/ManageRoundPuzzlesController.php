<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetLeaguesOfRounds;
use SpeedPuzzling\Web\Query\GetRoundPuzzlesForManagement;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\Leagues\PuzzleCopyNights;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ManageRoundPuzzlesController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRoundRepository $competitionRoundRepository,
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly GetRoundPuzzlesForManagement $getRoundPuzzlesForManagement,
        private readonly ClockInterface $clock,
        private readonly GetLeaguesOfRounds $getLeaguesOfRounds,
        private readonly PuzzleCopyNights $puzzleCopyNights,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    /**
     * @param null|array{roundPuzzleId: string, message: string, hideMode: string, revealMode: string, revealAt: string} $revealError
     *        a refused "Change reveal" (ChangeRoundPuzzleRevealController forwards here) - its card opens again with
     *        the error and what was typed
     */
    #[Route(
        path: [
            'cs' => '/sprava-puzzli-kola/{roundId}',
            'en' => '/en/manage-round-puzzles/{roundId}',
            'es' => '/es/manage-round-puzzles/{roundId}',
            'ja' => '/ja/manage-round-puzzles/{roundId}',
            'fr' => '/fr/manage-round-puzzles/{roundId}',
            'de' => '/de/manage-round-puzzles/{roundId}',
        ],
        name: 'manage_round_puzzles',
    )]
    public function __invoke(string $roundId, null|array $revealError = null): Response
    {
        $round = $this->competitionRoundRepository->get($roundId);
        $competitionId = $round->competition->id->toString();
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);

        $competition = $this->getCompetitionEvents->byId($competitionId);
        $puzzles = $this->getRoundPuzzlesForManagement->ofRound($roundId);

        $viewerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

        return $this->render('manage_round_puzzles.html.twig', [
            'competition' => $competition,
            'round' => $round,
            'puzzles' => $puzzles,
            'reveal_error' => $revealError,
            'now' => $this->clock->now(),
            // Several puzzles and one result on a league night: right when everybody solves them all, wrong for a rotation
            'asks_one_result' => count($puzzles) > 1 && $round->puzzleFormat === RoundPuzzleFormat::Total && $this->getLeaguesOfRounds->ofRounds([$roundId]) !== [],
            'can_copy' => $viewerId !== null && PuzzleCopyNights::anyToChoose($this->puzzleCopyNights->of($round, $viewerId)),
        ]);
    }
}
