<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineGiveaways;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\OnlineGiveawayNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineGiveawayRefused;
use SpeedPuzzling\Web\Message\ChooseGiveawayPrize;
use SpeedPuzzling\Web\Services\OnlineGiveaways\OnlineGiveawaySignal;
use SpeedPuzzling\Web\Services\OnlineGiveaways\OnlineGiveawayWins;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The winner chooses their prize on the round's results page (docs/features/online-competitions/venue-parts.md §6 "Who
 * sees what", "As built: choosing on the results page") - a second door to ChooseGiveawayPrize, the personal link stays.
 * Only a signed-in player, and only for a win of a row proven to be theirs (OnlineGiveawayWins::ofPlayerInEvent()): the
 * participant comes from that row, never from the form, so a winner id of somebody else's win is refused like an unknown
 * one. The handler keeps every rule (one choice, turns, the last piece under the lock, `out`). Always 303 back to the
 * results page the form came from (ReturnUrl - an event has two results routes), with a flash; the phones are told after a
 * choice (OnlineGiveawaySignal).
 */
final class OnlineGiveawayChooseOnResultsController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'online_giveaway_choose';

    public function __construct(
        private readonly OnlineGiveawayWins $onlineGiveawayWins,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly OnlineGiveawaySignal $signal,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/darky/muj-darek',
            'en' => '/en/online-competitions/{competitionId}/giveaways/my-prize',
            'es' => '/es/online-competitions/{competitionId}/giveaways/my-prize',
            'ja' => '/ja/online-competitions/{competitionId}/giveaways/my-prize',
            'fr' => '/fr/online-competitions/{competitionId}/giveaways/my-prize',
            'de' => '/de/online-competitions/{competitionId}/giveaways/my-prize',
        ],
        name: 'online_giveaway_choose_on_results',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId): RedirectResponse
    {
        $competitionId = strtolower($competitionId);
        $back = new RedirectResponse((string) (ReturnUrl::tryFrom($request->request->getString('return')) ?? $this->generateUrl('events')), Response::HTTP_SEE_OTHER);
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            return $back;
        }

        if (!$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token'))) {
            $this->addFlash('danger', $this->translator->trans('online_giveaways.flash.expired'));

            return $back;
        }

        $winnerId = strtolower($request->request->getString('winner'));
        $prizeId = strtolower($request->request->getString('prize'));
        $win = null;

        foreach ($this->onlineGiveawayWins->ofPlayerInEvent($competitionId, $profile->playerId) as $own) {
            if ($own['winnerId'] === $winnerId) {
                $win = $own;
            }
        }

        if ($win === null || $prizeId === '') {
            $this->addFlash('warning', $this->translator->trans('compete.winner.refused'));

            return $back;
        }

        try {
            $this->messageBus->dispatch(new ChooseGiveawayPrize(
                winnerId: $winnerId,
                competitionId: $competitionId,
                prizeId: $prizeId,
                participantId: $win['participantId'],
            ));
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            if ($previous instanceof OnlineGiveawayRefused || $previous instanceof OnlineGiveawayNotFound) {
                $gone = $previous instanceof OnlineGiveawayRefused && $previous->reason === 'gone';
                $this->addFlash('warning', $this->translator->trans($gone ? 'compete.winner.refused_gone' : 'compete.winner.refused'));

                return $back;
            }

            throw $failed;
        }

        $this->signal->changed($competitionId);
        $chosen = array_values(array_filter($win['prizes'], static fn (array $prize): bool => $prize['id'] === $prizeId))[0]['name'] ?? '';
        $this->addFlash('success', $this->translator->trans('compete.winner.your_prize', ['%prize%' => $chosen]));

        return $back;
    }
}
