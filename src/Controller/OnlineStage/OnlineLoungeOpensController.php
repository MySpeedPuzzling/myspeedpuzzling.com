<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineStage;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Controller\Leagues\ManageLeagueWeeksController;
use SpeedPuzzling\Web\Message\ChangeLoungeOpens;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Value\LoungeOpens;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "The lounge opens" on the "Stage and spectators" card (venue-parts.md §4 "As built: when it opens"): `opens` = finished |
 * first_start | nobody - ChangeLoungeOpens, which tells the open pages itself. The event's hosts, the token and the way
 * back as for the card's switches (OnlineStageSettingsController); a choice nobody knows changes nothing.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OnlineLoungeOpensController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/salonek/otevreni',
            'en' => '/en/online-competitions/{competitionId}/lounge/opens',
            'es' => '/es/online-competitions/{competitionId}/lounge/opens',
            'ja' => '/ja/online-competitions/{competitionId}/lounge/opens',
            'fr' => '/fr/online-competitions/{competitionId}/lounge/opens',
            'de' => '/de/online-competitions/{competitionId}/lounge/opens',
        ],
        name: 'online_lounge_opens',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);

        $competitionId = strtolower($competitionId);
        $opens = LoungeOpens::tryFrom($request->request->getString('opens'));

        if ($this->isCsrfTokenValid(OnlineStageSettingsController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            $this->addFlash('warning', $this->translator->trans('online_stage.settings.flash.expired'));
        } elseif ($opens !== null) {
            $this->messageBus->dispatch(new ChangeLoungeOpens($competitionId, $opens));
            $this->addFlash('success', $this->translator->trans($opens === LoungeOpens::Nobody ? 'online_stage.settings.flash.saved' : 'online_stage.settings.lounge.saved'));
            // Turbo loses the "#" of a redirect
            $this->addFlash(ManageLeagueWeeksController::LANDING_FLASH, OnlineStageSettingsController::ANCHOR);
        }

        return $this->redirect($this->generateUrl('online_links', ['competitionId' => $competitionId]) . '#' . OnlineStageSettingsController::ANCHOR, Response::HTTP_SEE_OTHER);
    }
}
