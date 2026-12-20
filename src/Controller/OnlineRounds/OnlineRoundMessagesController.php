<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\OnlineRoundNotFound;
use SpeedPuzzling\Web\Query\GetOnlineHostMessages;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The list part of an online round's messages for its hosts (docs/features/online-competitions/venue-parts.md §2
 * "Message the hosts", "A host's message"): `online_rounds/_messages_list.html.twig` alone - what the control room's
 * messages box (`_messages.html.twig`, assets/controllers/online_messages_host_controller.js) fetches on the hosts'
 * data-free signal (OnlineMessageSignal::hostsTopic()) and every 20 s behind it. The moderation page (part F) includes
 * the same box. The event's organisers only (COMPETITION_EDIT + ONLINE_ROUNDS_MANAGE), rounds with online timing; never
 * cached.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OnlineRoundMessagesController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRoundRepository $competitionRoundRepository,
        private readonly OnlineRoundRepository $onlineRoundRepository,
        private readonly GetOnlineHostMessages $getOnlineHostMessages,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-kola/{roundId}/zpravy',
            'en' => '/en/online-rounds/{roundId}/messages',
            'es' => '/es/online-rounds/{roundId}/messages',
            'ja' => '/ja/online-rounds/{roundId}/messages',
            'fr' => '/fr/online-rounds/{roundId}/messages',
            'de' => '/de/online-rounds/{roundId}/messages',
        ],
        name: 'online_round_messages',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $roundId): Response
    {
        $round = $this->competitionRoundRepository->get($roundId);
        $competitionId = $round->competition->id->toString();
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);

        $roundId = $round->id->toString();
        $this->onlineRoundRepository->ofRound($roundId) ?? throw new OnlineRoundNotFound();

        $response = $this->render('online_rounds/_messages_list.html.twig', [
            'round' => $round,
            'messages' => $this->getOnlineHostMessages->ofRound($roundId, RoundClock::fromRound($round, $this->clock->now())->startedAtMs),
            'timezone' => $round->displayTimezone(),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
