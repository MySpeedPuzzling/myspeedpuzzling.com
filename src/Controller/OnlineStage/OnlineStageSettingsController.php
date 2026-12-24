<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineStage;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Controller\Leagues\ManageLeagueWeeksController;
use SpeedPuzzling\Web\Message\ChangeOnlineStageSettings;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\Broadcast\BroadcastSeatKeys;
use SpeedPuzzling\Web\Services\Broadcast\ProgramKeys;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\Stage\StageDays;
use SpeedPuzzling\Web\Services\Stage\StageSignal;
use SpeedPuzzling\Web\Value\StageSwitch;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The "Stage and spectators" card of the Online timing page (venue-parts.md §3 "As built: A0"): one of the event's three
 * switches turned on or off (`switch` = spectators | broadcast | screen_share, `on`), the others as they are -
 * ChangeOnlineStageSettings. The event's
 * hosts (ONLINE_ROUNDS_MANAGE = COMPETITION_EDIT), drafts too. A stateless CSRF token; an expired one changes nothing and
 * says so. After the commit every day's stage pages read again (StageSignal); "Broadcast" off takes the program link's
 * participant out of the event's halls (ProgramKeys::removeOf() - the link itself is forgotten by the handler). Always a
 * 303 back to the card.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OnlineStageSettingsController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'submit';
    public const string ANCHOR = 'online-stage-card';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly StageDays $stageDays,
        private readonly StageSignal $stageSignal,
        private readonly OnlineStageSettingsRepository $settingsRepository,
        private readonly ProgramKeys $programKeys,
        private readonly BroadcastSeatKeys $seatKeys,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/scena/nastaveni',
            'en' => '/en/online-competitions/{competitionId}/stage/settings',
            'es' => '/es/online-competitions/{competitionId}/stage/settings',
            'ja' => '/ja/online-competitions/{competitionId}/stage/settings',
            'fr' => '/fr/online-competitions/{competitionId}/stage/settings',
            'de' => '/de/online-competitions/{competitionId}/stage/settings',
        ],
        name: 'online_stage_settings',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);

        $competitionId = strtolower($competitionId);
        $backUrl = $this->generateUrl('online_links', ['competitionId' => $competitionId]) . '#' . self::ANCHOR;
        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

        if ($playerId === null || $this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            $this->addFlash('warning', $this->translator->trans('online_stage.settings.flash.expired'));

            return $this->redirect($backUrl, Response::HTTP_SEE_OTHER);
        }

        // Only the switch the host turned: the handler merges it into the stored ones under the lock
        $switch = StageSwitch::tryFrom($request->request->getString('switch'));

        if ($switch === null) {
            return $this->redirect($backUrl, Response::HTTP_SEE_OTHER);
        }

        $on = $request->request->getBoolean('on');
        $programTokenHash = $switch === StageSwitch::Broadcast && $on === false ? $this->settingsRepository->ofCompetition($competitionId)?->programTokenHash : null;
        $this->messageBus->dispatch(new ChangeOnlineStageSettings($competitionId, $playerId, $switch, $on));

        if ($programTokenHash !== null) {
            $this->programKeys->removeOf($competitionId, $programTokenHash);
        }

        // The handler revoked the link seats and took the hosts' seats off the air: every seat's participant leaves the halls now
        if ($switch === StageSwitch::Broadcast && $on === false) {
            $this->seatKeys->removeAllOf($competitionId);
        }

        foreach ($this->stageDays->allOf($competitionId) as $day) {
            $this->stageSignal->changed($day);
        }

        $this->addFlash('success', $this->translator->trans('online_stage.settings.flash.saved'));
        // Turbo loses the "#" of a redirect
        $this->addFlash(ManageLeagueWeeksController::LANDING_FLASH, self::ANCHOR);

        return $this->redirect($backUrl, Response::HTTP_SEE_OTHER);
    }
}
