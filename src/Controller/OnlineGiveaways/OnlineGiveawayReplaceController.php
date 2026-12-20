<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineGiveaways;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\ReplaceGiveawayWinner;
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
 * "Draw another one instead" on the hosts' page (venue-parts.md §6 "Steps" 3) → ReplaceGiveawayWinner; 303 back.
 */
final class OnlineGiveawayReplaceController extends AbstractController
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
            'cs' => '/online-souteze/{competitionId}/darky/vyherci/{winnerId}/nahradit',
            'en' => '/en/online-competitions/{competitionId}/giveaways/winners/{winnerId}/replace',
            'es' => '/es/online-competitions/{competitionId}/giveaways/winners/{winnerId}/replace',
            'ja' => '/ja/online-competitions/{competitionId}/giveaways/winners/{winnerId}/replace',
            'fr' => '/fr/online-competitions/{competitionId}/giveaways/winners/{winnerId}/replace',
            'de' => '/de/online-competitions/{competitionId}/giveaways/winners/{winnerId}/replace',
        ],
        name: 'online_giveaway_replace',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT, 'winnerId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId, string $winnerId): Response
    {
        // The access first: an id of an event this host does not run is a 403, never a hint whether it exists
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);
        $winner = $this->giveawayRepository->getWinnerOfCompetition($competitionId, $winnerId);
        $competitionId = $winner->giveaway->competition->id->toString();
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile !== null && $this->giveawayFormIsFresh($request, $this->translator)) {
            $this->dispatchForHost(new ReplaceGiveawayWinner(
                winnerId: $winner->id->toString(),
                competitionId: $competitionId,
                hostPlayerId: $profile->playerId,
            ), $competitionId, $this->messageBus, $this->signal, $this->translator, 'online_giveaways.flash.replaced');
        }

        return $this->backToGiveaways($competitionId, $winner->giveaway->id->toString());
    }
}
