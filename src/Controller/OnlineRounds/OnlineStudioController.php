<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\OnlineRoundNotFound;
use SpeedPuzzling\Web\Query\GetStudioInvites;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\LiveVideo\LostStudioGuests;
use SpeedPuzzling\Web\Services\LiveVideo\StudioGuestsLeftAlone;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineOrganiserApi;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\StudioInviteStatus;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The host's studio of an online round (docs/features/online-competitions/README.md §5.12 "The studio flow", contract
 * phase-1b.md §5 `online_studio`) - **the page is retired** (design stage-and-broadcast.md §5.3, venue-parts.md §3 "As
 * built: B"): it redirects 302 to the round's day on the Broadcast (`online_broadcast`) while the event's Broadcast is
 * on, else on the Stage (`online_stage`). Organisers of the event for whom online rounds are on (COMPETITION_EDIT +
 * ONLINE_ROUNDS_MANAGE), rounds with online timing only, like the control room.
 *
 * Asked with `Accept: application/json` it answers the round's invitations (`{serverNowMs, invites}`, GetStudioInvites:
 * every participant's latest one, its status as of now) - read by the studio page and by the control room's console
 * while video is on. Who reads it also ends the guests who are gone (LostStudioGuests) - `ended` with
 * `connectionLostAtMs`. JSON on the official results API's rules (OnlineOrganiserApi); `video_unavailable` 409 without
 * live video. The studio page's read (`?page=studio`) is the sign of a host in the studio (StudioGuestsLeftAlone).
 */
final class OnlineStudioController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRoundRepository $competitionRoundRepository,
        private readonly OnlineRoundRepository $onlineRoundRepository,
        private readonly OnlineOrganiserApi $api,
        private readonly LiveVideoSettings $liveVideoSettings,
        private readonly GetStudioInvites $getStudioInvites,
        private readonly LostStudioGuests $lostStudioGuests,
        private readonly StudioGuestsLeftAlone $studioGuestsLeftAlone,
        private readonly ClockInterface $clock,
        private readonly OnlineStageSettingsRepository $settingsRepository,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-kola/{roundId}/studio',
            'en' => '/en/online-rounds/{roundId}/studio',
            'es' => '/es/online-rounds/{roundId}/studio',
            'ja' => '/ja/online-rounds/{roundId}/studio',
            'fr' => '/fr/online-rounds/{roundId}/studio',
            'de' => '/de/online-rounds/{roundId}/studio',
        ],
        name: 'online_studio',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $roundId): Response
    {
        if (OnlineOrganiserApi::wantsJson($request)) {
            return $this->invites($request, $roundId);
        }

        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_REMEMBERED');

        $round = $this->competitionRoundRepository->get($roundId);
        $competitionId = $round->competition->id->toString();
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);

        $this->onlineRoundRepository->ofRound($round->id->toString()) ?? throw new OnlineRoundNotFound();

        // The "Public broadcast" page is retired (design stage-and-broadcast.md §5.3): its round's day on the Broadcast while
        // that is on, else on the Stage - a saved link or an old tab still leads somewhere useful
        $broadcast = $this->settingsRepository->switchesOf($competitionId)->broadcastEnabled;

        return $this->redirectToRoute($broadcast ? 'online_broadcast' : 'online_stage', ['competitionId' => $competitionId, 'round' => $round->id->toString()]);
    }

    private function invites(Request $request, string $roundId): JsonResponse
    {
        $access = $this->api->authorise($request, $roundId, review: false);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        if ($this->liveVideoSettings->isAvailable() === false || $access['onlineRound']->videoEnabled === false) {
            return OfficialResultsApi::error('video_unavailable', JsonResponse::HTTP_CONFLICT);
        }

        $now = $this->clock->now();
        $round = $access['round'];

        // The host's studio page itself (its own address), never the control room's console: a host in the studio
        if ($request->query->get('page') === 'studio') {
            $this->studioGuestsLeftAlone->hostLooked($round->id->toString());
        }
        $invites = $this->getStudioInvites->latestOfRound($round->id->toString(), $now);
        $joinedAtMs = [];

        foreach ($invites as $invite) {
            if ($invite['status'] === StudioInviteStatus::Joined->value && $invite['answeredAtMs'] !== null) {
                $joinedAtMs[$invite['participantId']] = $invite['answeredAtMs'];
            }
        }

        if ($this->lostStudioGuests->endOf($round->competition->id->toString(), $round->id->toString(), $joinedAtMs)) {
            $invites = $this->getStudioInvites->latestOfRound($round->id->toString(), $now);
        }

        return OfficialResultsApi::json([
            'serverNowMs' => RoundClock::milliseconds($now),
            'invites' => $invites,
        ]);
    }
}
