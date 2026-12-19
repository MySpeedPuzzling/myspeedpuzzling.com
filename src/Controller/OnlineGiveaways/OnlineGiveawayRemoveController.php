<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineGiveaways;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\RemoveOnlineGiveaway;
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
 * "Remove" on the hosts' page (venue-parts.md §6) → RemoveOnlineGiveaway; 303 back to the page.
 */
final class OnlineGiveawayRemoveController extends AbstractController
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
            'cs' => '/online-souteze/{competitionId}/darky/{giveawayId}/odebrat',
            'en' => '/en/online-competitions/{competitionId}/giveaways/{giveawayId}/remove',
            'es' => '/es/online-competitions/{competitionId}/giveaways/{giveawayId}/remove',
            'ja' => '/ja/online-competitions/{competitionId}/giveaways/{giveawayId}/remove',
            'fr' => '/fr/online-competitions/{competitionId}/giveaways/{giveawayId}/remove',
            'de' => '/de/online-competitions/{competitionId}/giveaways/{giveawayId}/remove',
        ],
        name: 'online_giveaway_remove',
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

        if ($profile !== null && $this->giveawayFormIsFresh($request, $this->translator)) {
            $this->dispatchForHost(new RemoveOnlineGiveaway(
                giveawayId: $giveaway->id->toString(),
                competitionId: $competitionId,
                hostPlayerId: $profile->playerId,
            ), $competitionId, $this->messageBus, $this->signal, $this->translator, 'online_giveaways.flash.removed');
        }

        return $this->backToGiveaways($competitionId);
    }
}
