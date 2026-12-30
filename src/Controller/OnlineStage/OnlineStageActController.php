<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineStage;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\OnlineStageRefused;
use SpeedPuzzling\Web\Message\ArrangeOnlineSlides;
use SpeedPuzzling\Web\Message\HoldOnlineSlide;
use SpeedPuzzling\Web\Message\RemoveOnlineSlide;
use SpeedPuzzling\Web\Message\SetOnlineStage;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\Stage\StageDays;
use SpeedPuzzling\Web\Services\Stage\StageGuestActs;
use SpeedPuzzling\Web\Services\Stage\StageHostApi;
use SpeedPuzzling\Web\Services\Stage\StageHostView;
use SpeedPuzzling\Web\Services\Stage\StagePresence;
use SpeedPuzzling\Web\Services\Stage\StageSignal;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\StageAct;
use SpeedPuzzling\Web\Value\StageKind;
use SpeedPuzzling\Web\Value\StageRefusal;
use SpeedPuzzling\Web\Value\StageScene;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A host's click on the stage page (venue-parts.md §3) - one JSON post `{act, day, …}` (the field is `act`, never
 * `action`):
 * - a StageAct (`scene` + `scene`, `go_live`, `off_air`, `join`, `leave`, `slide` + `slideId`, `next`, `back`, `share`
 *   (+ `replace`), `stop_share`, `slide_off`, `seat_on` / `seat_off` + `seatId`) with `version`, the number of the state it
 *   was made on → SetOnlineStage; `kind` = `stage` (left out: every page of the release before) or `broadcast` - which act
 *   each takes is StageActPolicy's (the Stage refuses a scene, Go live and Off air: `scene_retired`, 409 with the state);
 * - `arrange` + `order` → ArrangeOnlineSlides (order only); `hold` + `slideId`, `held` → HoldOnlineSlide (one slide's
 *   "Not before the start"); `remove` + `slideId` → RemoveOnlineSlide;
 * - `beat` + `camera`, `microphone`, `screen` (every StagePresence::BEAT_MS while the page is open), `away` + the same
 *   (the page went without the host asking: a reload - kept for StagePresence::AWAY_GRACE_MS) and `left` (the host asked
 *   to go - gone at once) - the host's presence in the cache only, never Postgres; a signal only when the stage shows
 *   something else now. `tab` (the page's random id): `away` / `left` count only from the page that beat last.
 * After the commit `online.stage` reaches the pages (StageSignal). Answers the page's new state (StageHostView); a
 * refusal 409 `{error, message, …state}` - the page shows the stage as it is now.
 */
final class OnlineStageActController extends AbstractController
{
    public function __construct(
        private readonly StageHostApi $api,
        private readonly StageDays $stageDays,
        private readonly StageHostView $stageHostView,
        private readonly StagePresence $stagePresence,
        private readonly StageSignal $signal,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
        private readonly StageGuestActs $stageGuestActs,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/scena/akce',
            'en' => '/en/online-competitions/{competitionId}/stage/act',
            'es' => '/es/online-competitions/{competitionId}/stage/act',
            'ja' => '/ja/online-competitions/{competitionId}/stage/act',
            'fr' => '/fr/online-competitions/{competitionId}/stage/act',
            'de' => '/de/online-competitions/{competitionId}/stage/act',
        ],
        name: 'online_stage_act',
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
            return $this->refused(StageRefusal::UnknownDay, null);
        }

        $act = is_string($body['act'] ?? null) ? $body['act'] : '';
        $date = StageDays::dateOf($day)->format('Y-m-d');

        if ($act === 'beat' || $act === 'away' || $act === 'left') {
            $nowMs = RoundClock::milliseconds($this->clock->now());
            $camera = ($body['camera'] ?? false) === true;
            $screen = ($body['screen'] ?? false) === true;
            $microphone = ($body['microphone'] ?? false) === true;
            // The page's own random id (a duplicated tab, the old tab of a reload): only the page beating now may go
            $tab = is_string($body['tab'] ?? null) && preg_match('/^[A-Za-z0-9-]{8,64}$/', $body['tab']) === 1 ? $body['tab'] : null;
            // ... and its device's id (kept across a reload): one host's two devices are two fields (StagePresence)
            $device = is_string($body['device'] ?? null) ? strtolower($body['device']) : '';

            match ($act) {
                'beat' => $this->stagePresence->beat($competitionId, $date, $playerId, $camera, $screen, $nowMs, $microphone, $tab, $device, is_bool($body['muted'] ?? null) ? $body['muted'] : null),
                'away' => $this->stagePresence->away($competitionId, $date, $playerId, $camera, $screen, $nowMs, $microphone, $tab, $device),
                default => $this->stagePresence->left($competitionId, $date, $playerId, $nowMs, $tab, $device),
            };

            $this->signal->beat($day);

            return OfficialResultsApi::json(['ok' => true]);
        }

        // People on the stage (§3): "Ask to the stage" + `participantId`, "Thank you" + `inviteId` (StageGuestActs)
        if ($act === 'ask_guest' || $act === 'thank_guest') {
            $refusal = $act === 'ask_guest'
                ? $this->stageGuestActs->ask($day, strtolower(is_string($body['participantId'] ?? null) ? $body['participantId'] : ''), $playerId)
                : $this->stageGuestActs->thank($day, is_string($body['inviteId'] ?? null) ? $body['inviteId'] : '', $playerId);

            $state = $this->stageHostView->of($day, $this->stageDays->allOf($competitionId), $playerId);

            return $refusal === null ? OfficialResultsApi::json($state) : OfficialResultsApi::json([
                ...$state,
                'error' => $refusal,
                'message' => $this->translator->trans('online_stage.guests.refused.' . (in_array($refusal, StageGuestActs::REFUSALS, true) ? $refusal : 'other')),
            ], JsonResponse::HTTP_CONFLICT);
        }

        try {
            $message = match ($act) {
                'arrange' => new ArrangeOnlineSlides($competitionId, $playerId, self::ids($body['order'] ?? null)),
                'hold' => is_bool($body['held'] ?? null) ? new HoldOnlineSlide($competitionId, $playerId, is_string($body['slideId'] ?? null) ? $body['slideId'] : '', $body['held']) : null,
                'remove' => new RemoveOnlineSlide($competitionId, $playerId, is_string($body['slideId'] ?? null) ? $body['slideId'] : ''),
                default => self::stageMessage($competitionId, $day->scope, $playerId, $act, $body),
            };

            if ($message === null) {
                return OfficialResultsApi::error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
            }

            $this->messageBus->dispatch($message);
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            if ($previous instanceof OnlineStageRefused) {
                return $this->refused($previous->refusal, $day, $playerId);
            }

            throw $failed;
        }

        $this->signal->changed($day);

        return OfficialResultsApi::json($this->stageHostView->of($day, $this->stageDays->allOf($competitionId), $playerId));
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function stageMessage(string $competitionId, string $scope, string $playerId, string $act, array $body): null|SetOnlineStage
    {
        $stageAct = StageAct::tryFrom($act);
        $version = $body['version'] ?? null;

        if ($stageAct === null || !is_int($version)) {
            return null;
        }

        $scene = is_string($body['scene'] ?? null) ? StageScene::tryFrom($body['scene']) : null;

        if ($stageAct === StageAct::Scene && $scene === null) {
            return null;
        }

        $kind = array_key_exists('kind', $body) ? (is_string($body['kind']) ? StageKind::tryFrom($body['kind']) : null) : StageKind::Stage;

        if ($kind === null) {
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
            kind: $kind,
            seatId: is_string($body['seatId'] ?? null) ? $body['seatId'] : null,
        );
    }

    /**
     * @return list<string>
     */
    private static function ids(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }

    private function refused(StageRefusal $refusal, null|LoungeDay $day, null|string $playerId = null): JsonResponse
    {
        $state = $day === null || $playerId === null ? [] : $this->stageHostView->of($day, $this->stageDays->allOf($day->competitionId), $playerId);

        return OfficialResultsApi::json([
            ...$state,
            'error' => $refusal->value,
            'message' => $this->translator->trans($refusal->translationKey()),
        ], JsonResponse::HTTP_CONFLICT);
    }
}
