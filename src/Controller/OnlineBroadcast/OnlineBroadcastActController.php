<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineBroadcast;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\OnlineStageRefused;
use SpeedPuzzling\Web\Message\ChangeBroadcastShow;
use SpeedPuzzling\Web\Message\SetOnlineStage;
use SpeedPuzzling\Web\Services\Broadcast\BroadcastHostView;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\Stage\StageDays;
use SpeedPuzzling\Web\Services\Stage\StageHostApi;
use SpeedPuzzling\Web\Services\Stage\StageSignal;
use SpeedPuzzling\Web\Value\BroadcastOverlays;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\StageAct;
use SpeedPuzzling\Web\Value\StageKind;
use SpeedPuzzling\Web\Value\StageRefusal;
use SpeedPuzzling\Web\Value\StageScene;
use SpeedPuzzling\Web\Value\StageSource;
use SpeedPuzzling\Web\Value\StageSourceKind;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A director's click on the Broadcast (venue-parts.md §3 "As built: B") - one JSON post `{act, day, …}`:
 * - the Broadcast's StageActs with `version` (the broadcast row's number): `scene` + `scene`, `go_live` ("Put the
 *   broadcast on air"), `off_air`, `slide` + `slideId`, `next`, `back`, `slide_off`, `share` (+ `replace`),
 *   `stop_share`, `seat_on` / `seat_off` + `seatId` → SetOnlineStage with the kind `broadcast`. Join / Leave are the
 *   Stage's (a host is in the Broadcast while on the Stage): 422 here;
 * - `overlay` + `name` (BroadcastOverlays::NAMES) + `on`; `hide` / `show` + `kind` (`host` | `participant`) + `id` →
 *   ChangeBroadcastShow (no number: one switch each, merged).
 * The beat of a director sharing a screen goes to the Stage's act (`online_stage_act`, StagePresence), as every host page's.
 * After the commit `online.stage` reaches the pages (StageSignal); answers BroadcastHostView's state, a refusal 409
 * `{error, message, …state}` (the Broadcast off: `broadcast_off`).
 */
final class OnlineBroadcastActController extends AbstractController
{
    private const array STAGE_ACTS = [
        StageAct::Scene, StageAct::GoLive, StageAct::OffAir, StageAct::Slide, StageAct::Next, StageAct::Back,
        StageAct::SlideOff, StageAct::Share, StageAct::StopShare, StageAct::SeatOn, StageAct::SeatOff,
    ];

    public function __construct(
        private readonly StageHostApi $api,
        private readonly StageDays $stageDays,
        private readonly BroadcastHostView $view,
        private readonly StageSignal $signal,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/vysilani/akce',
            'en' => '/en/online-competitions/{competitionId}/broadcast/act',
            'es' => '/es/online-competitions/{competitionId}/broadcast/act',
            'ja' => '/ja/online-competitions/{competitionId}/broadcast/act',
            'fr' => '/fr/online-competitions/{competitionId}/broadcast/act',
            'de' => '/de/online-competitions/{competitionId}/broadcast/act',
        ],
        name: 'online_broadcast_act',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId): JsonResponse
    {
        $playerId = $this->api->authorise($request, $competitionId, write: true);

        if ($playerId instanceof JsonResponse) {
            return $playerId;
        }

        $body = OfficialResultsApi::body($request);

        if ($body instanceof JsonResponse) {
            return $body;
        }

        $competitionId = strtolower($competitionId);
        $day = $this->stageDays->ofScope($competitionId, is_string($body['day'] ?? null) ? $body['day'] : '');

        if ($day === null) {
            return $this->refused(StageRefusal::UnknownDay, null, $playerId);
        }

        $message = self::message($competitionId, $day->scope, $playerId, $body);

        if ($message === null) {
            return OfficialResultsApi::error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->messageBus->dispatch($message);
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            if ($previous instanceof OnlineStageRefused) {
                return $this->refused($previous->refusal, $day, $playerId);
            }

            throw $failed;
        }

        // The other hosts' pages only: the phones' answer is the Stage's, a director's click never changes it
        $this->signal->broadcastChanged($day);

        return OfficialResultsApi::json($this->view->of($day, $this->stageDays->allOf($competitionId), $playerId));
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function message(string $competitionId, string $scope, string $playerId, array $body): null|SetOnlineStage|ChangeBroadcastShow
    {
        $act = is_string($body['act'] ?? null) ? $body['act'] : '';

        if ($act === 'overlay') {
            $name = is_string($body['name'] ?? null) ? $body['name'] : '';

            return BroadcastOverlays::isName($name) && is_bool($body['on'] ?? null)
                ? new ChangeBroadcastShow($competitionId, $scope, $playerId, $body['on'], overlay: $name)
                : null;
        }

        if ($act === 'hide' || $act === 'show') {
            $kind = is_string($body['kind'] ?? null) ? StageSourceKind::tryFrom($body['kind']) : null;
            $id = is_string($body['id'] ?? null) ? $body['id'] : '';

            return match (true) {
                $id === '' => null,
                $kind === StageSourceKind::Host => new ChangeBroadcastShow($competitionId, $scope, $playerId, $act === 'show', source: StageSource::host($id)),
                $kind === StageSourceKind::Participant => new ChangeBroadcastShow($competitionId, $scope, $playerId, $act === 'show', source: StageSource::participant($id)),
                default => null,
            };
        }

        $stageAct = StageAct::tryFrom($act);
        $version = $body['version'] ?? null;

        if ($stageAct === null || !in_array($stageAct, self::STAGE_ACTS, true) || !is_int($version)) {
            return null;
        }

        $scene = is_string($body['scene'] ?? null) ? StageScene::tryFrom($body['scene']) : null;

        if ($stageAct === StageAct::Scene && $scene === null) {
            return null;
        }

        return new SetOnlineStage(
            competitionId: $competitionId,
            scope: $scope,
            playerId: $playerId,
            act: $stageAct,
            version: $version,
            scene: $scene,
            slideId: is_string($body['slideId'] ?? null) ? $body['slideId'] : null,
            replace: ($body['replace'] ?? false) === true,
            kind: StageKind::Broadcast,
            seatId: is_string($body['seatId'] ?? null) ? $body['seatId'] : null,
        );
    }

    private function refused(StageRefusal $refusal, null|LoungeDay $day, string $playerId): JsonResponse
    {
        $state = $day === null ? [] : $this->view->of($day, $this->stageDays->allOf($day->competitionId), $playerId);

        return OfficialResultsApi::json([
            ...$state,
            'error' => $refusal->value,
            'message' => $this->translator->trans($refusal->translationKey()),
        ], JsonResponse::HTTP_CONFLICT);
    }
}
