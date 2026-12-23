<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\OnlineRoundNotFound;
use SpeedPuzzling\Web\Query\GetStudioInvites;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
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
 * The host's old studio page of an online round (docs/features/online-competitions/README.md §5.12, contract phase-1b.md
 * §5 `online_studio`, "Public broadcast") - retired (design/stage-and-broadcast.md §5.3, §10 A3): the page answers 302 to
 * the day's Stage (`online_stage` of the round's day) for the event's organisers for whom online rounds are on
 * (COMPETITION_EDIT + ONLINE_ROUNDS_MANAGE), rounds with online timing only, as before. The 302 to the Broadcast comes
 * with it (B1).
 *
 * Asked with `Accept: application/json` it still answers the round's invitations (`{serverNowMs, invites}`,
 * GetStudioInvites: every participant's latest one, its status as of now) for pages opened before the deploy (a studio
 * page, a control room) while invitations of then are open - removed after 28 Feb (docs/TODO.md). Who reads it also ends
 * the guests who are gone (LostStudioGuests) - `ended` with `connectionLostAtMs`. JSON on the official results API's
 * rules (OnlineOrganiserApi); `video_unavailable` 409 without live video. The studio page's read (`?page=studio`) is the
 * sign of a host in the studio (StudioGuestsLeftAlone).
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

        if ($this->onlineRoundRepository->ofRound($round->id->toString()) === null) {
            throw new OnlineRoundNotFound();
        }

        return $this->redirectToRoute('online_stage', ['competitionId' => $competitionId, 'round' => $round->id->toString()]);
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
