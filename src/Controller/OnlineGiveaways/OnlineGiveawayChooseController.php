<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineGiveaways;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\ChooseGiveawayPrize;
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
 * A host chooses for a winner ("told us by e-mail", `prize_choice` = the prize's id) or skips their turn (`skip_turn`)
 * on the hosts' page (venue-parts.md §6 "Steps" 4) → ChooseGiveawayPrize; 303 back to the giveaway.
 */
final class OnlineGiveawayChooseController extends AbstractController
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
            'cs' => '/online-souteze/{competitionId}/darky/vyherci/{winnerId}/vybrat',
            'en' => '/en/online-competitions/{competitionId}/giveaways/winners/{winnerId}/choose',
            'es' => '/es/online-competitions/{competitionId}/giveaways/winners/{winnerId}/choose',
            'ja' => '/ja/online-competitions/{competitionId}/giveaways/winners/{winnerId}/choose',
            'fr' => '/fr/online-competitions/{competitionId}/giveaways/winners/{winnerId}/choose',
            'de' => '/de/online-competitions/{competitionId}/giveaways/winners/{winnerId}/choose',
        ],
        name: 'online_giveaway_choose',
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
            $skip = $request->request->getBoolean('skip_turn');
            $prizeId = $request->request->getString('prize_choice');

            $this->dispatchForHost(new ChooseGiveawayPrize(
                winnerId: $winner->id->toString(),
                competitionId: $competitionId,
                prizeId: $skip ? null : $prizeId,
                hostPlayerId: $profile->playerId,
            ), $competitionId, $this->messageBus, $this->signal, $this->translator, $skip ? 'online_giveaways.flash.skipped' : 'online_giveaways.flash.chosen');
        }

        return $this->backToGiveaways($competitionId, $winner->giveaway->id->toString());
    }
}
