<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineGiveaways;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\DrawOnlineGiveaway;
use SpeedPuzzling\Web\Repository\OnlineGiveawayRepository;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\OnlineGiveaways\OnlineGiveawaySignal;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Draw" on the hosts' page (venue-parts.md §6 "Steps" 3) → DrawOnlineGiveaway with `winners_count` (default 1). The
 * server draws; 303 back to the giveaway.
 */
final class OnlineGiveawayDrawController extends AbstractController
{
    use AnswersTheGiveawayHost;

    public function __construct(
        private readonly OnlineGiveawayRepository $giveawayRepository,
        private readonly MessageBusInterface $messageBus,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly OnlineGiveawaySignal $signal,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/darky/{giveawayId}/losovat',
            'en' => '/en/online-competitions/{competitionId}/giveaways/{giveawayId}/draw',
            'es' => '/es/online-competitions/{competitionId}/giveaways/{giveawayId}/draw',
            'ja' => '/ja/online-competitions/{competitionId}/giveaways/{giveawayId}/draw',
            'fr' => '/fr/online-competitions/{competitionId}/giveaways/{giveawayId}/draw',
            'de' => '/de/online-competitions/{competitionId}/giveaways/{giveawayId}/draw',
        ],
        name: 'online_giveaway_draw',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT, 'giveawayId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId, string $giveawayId): Response
    {
        // The access first: an id of an event this host does not run is a 403, never a hint whether it exists
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);
        $giveaway = $this->giveawayRepository->getOfCompetition($competitionId, $giveawayId);
        $competitionId = $giveaway->competition->id->toString();
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $giveawayId = $giveaway->id->toString();

        if ($profile === null || $this->giveawayFormIsFresh($request, $this->translator) === false) {
            return $this->backToGiveaways($competitionId, $giveawayId);
        }

        $count = $request->request->getString('winners_count');

        $this->dispatchForHost(new DrawOnlineGiveaway(
            giveawayId: $giveawayId,
            competitionId: $competitionId,
            hostPlayerId: $profile->playerId,
            count: $count === '' ? 1 : (is_numeric($count) ? (int) $count : 0),
        ), $competitionId, $this->messageBus, $this->signal, $this->translator, 'online_giveaways.flash.drawn');

        return $this->backToGiveaways($competitionId, $giveawayId);
    }
}
