<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Controller\Leagues\ManageLeagueWeeksController;
use SpeedPuzzling\Web\Exceptions\OnlineRoundNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineTimingNotAvailable;
use SpeedPuzzling\Web\Message\ChangeOnlineRoundJoining;
use SpeedPuzzling\Web\Message\DisableOnlineJoin;
use SpeedPuzzling\Web\Message\EnableOnlineJoin;
use SpeedPuzzling\Web\Message\RegenerateOnlineJoinLink;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Value\OnlineJoinCloses;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The "Join link" card's buttons on the Online timing page (docs/features/online-competitions/join-link.md §3.4):
 * `action` = enable (EnableOnlineJoin), disable (DisableOnlineJoin - the link is dead at once, a new one on the next
 * switch-on), regenerate (RegenerateOnlineJoinLink, confirmed in the page) or round (ChangeOnlineRoundJoining: the
 * round's `join_open` + `join_closes`). Organisers who may manage online timing (ONLINE_ROUNDS_MANAGE). A stateless CSRF
 * token (the forms' own id); an expired one changes nothing and says so. Always a 303 back to the page the card is on
 * (`return`, validated - else the event's personal links page), at the card.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OnlineJoinLinkSettingsController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'submit';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/odkaz-k-prihlaseni',
            'en' => '/en/online-competitions/{competitionId}/join-link',
            'es' => '/es/online-competitions/{competitionId}/join-link',
            'ja' => '/ja/online-competitions/{competitionId}/join-link',
            'fr' => '/fr/online-competitions/{competitionId}/join-link',
            'de' => '/de/online-competitions/{competitionId}/join-link',
        ],
        name: 'online_join_link_settings',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);

        $back = ReturnUrl::tryFrom($request->request->getString('return'));
        $backUrl = ($back !== null ? (string) $back : $this->generateUrl('online_links', ['competitionId' => $competitionId])) . '#online-join-link';

        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            $this->addFlash('warning', $this->translator->trans('online_rounds.join_link.flash.expired'));

            return $this->redirect($backUrl, Response::HTTP_SEE_OTHER);
        }

        $action = $request->request->getString('action');

        try {
            $message = match ($action) {
                'enable' => new EnableOnlineJoin($competitionId),
                'disable' => new DisableOnlineJoin($competitionId),
                'regenerate' => new RegenerateOnlineJoinLink($competitionId),
                'round' => new ChangeOnlineRoundJoining(
                    competitionId: $competitionId,
                    roundId: $request->request->getString('roundId'),
                    joinOpen: $request->request->getBoolean('joinOpen'),
                    joinCloses: OnlineJoinCloses::tryFrom($request->request->getString('joinCloses')) ?? OnlineJoinCloses::AtStart,
                ),
                default => null,
            };

            if ($message !== null) {
                $this->messageBus->dispatch($message);
                $this->addFlash('success', $this->translator->trans('online_rounds.join_link.flash.' . $action));
                // Turbo loses the "#" of a redirect
                $this->addFlash(ManageLeagueWeeksController::LANDING_FLASH, $action === 'round' ? 'setting-join-round' : 'online-join-link');
            }
        } catch (OnlineTimingNotAvailable | OnlineRoundNotFound) {
            $this->addFlash('warning', $this->translator->trans('online_rounds.join_link.flash.unavailable'));
        }

        return $this->redirect($backUrl, Response::HTTP_SEE_OTHER);
    }
}
