<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Query\GetOnlinePeople;
use SpeedPuzzling\Web\Services\LiveVideo\StudioGuestsLeftAlone;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\Lounge\LoungeWall;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use SpeedPuzzling\Web\Services\Stage\OnlineStageView;
use SpeedPuzzling\Web\Services\Stage\StageAccess;
use SpeedPuzzling\Web\Services\Stage\StageAudience;
use SpeedPuzzling\Web\Services\Stage\StageDraftTeam;
use SpeedPuzzling\Web\Services\Stage\StageInviteSignal;
use SpeedPuzzling\Web\Services\Stage\StageMutedGuests;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use SpeedPuzzling\Web\Value\StageScene;
use SpeedPuzzling\Web\Value\StageSourceKind;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The stage of the link's day as everybody sees it (docs/features/online-competitions/venue-parts.md §3) -
 * `GET /api/compete/{token}/stage` → `{stage: null}` (no online round, no stage that day), `{stage: null, refused}`
 * (StageAccess, decided on every read: `taken_out`, `closed`, `still_solving` - with `live` and `voices`: who puzzles
 * hears the hosts, lounge_talk_panel.js) or `{stage: OnlineStageView's answer, live, voices, me}`: the same for everybody
 * of the day (ids only - names come from `people`), only the slide on air by a link of minutes, a host the link's player
 * blocked without a picture.
 *
 * **A draft event** (an organiser's test run): the picture of its stage is for its team only (StageDraftTeam, Jan
 * 2026-12-25) - every other link reads `stage: null` with `live` and `voices`: whoever has a link of the test run hears its
 * hosts, as they will on the day (decided 2026-12-29).
 *
 * `changesAtMs` beside `live` where there is no stage: when to ask again - the last host on the Stage counts as gone then, with
 * nobody left to signal it (OnlineStageView::hostsGoneAtMs()). Never another moment of the stage; the stage carries its own.
 *
 * `voices` (venue-parts.md §3 "As built: A - Stage"): the hall ids of the hosts on the Stage and of the guests standing
 * whom this viewer may see - the only stage voices any page plays (host_voices.js) - minus the guests who turned their
 * own microphone off: their hall ids are `muted` (StageMutedGuests - the tiles say "Muted"), and `me.muted` tells the
 * guest's own page to publish no microphone. `me.audience`: how many watch now
 * (StageAudience), only with an invitation or while the person stands there. Every read that is not refused, and a
 * solver's `?hear=1`, counts the link as watching - of a draft too: it hears the stage.
 *
 * A read of its own, beside `venue` (§0 lists the stage in `venue`): it keeps the lounge's answer as it is, and the
 * stage is cached and signalled on its own (`online.stage`). Read on that signal (spread over 2 s, at most once per 3 s),
 * every 20 s without a live stream and every 30 s anyway (assets/online/stage_panel.js). The read also ends its person's
 * studio invitation when no host's studio page is there any more (StudioGuestsLeftAlone).
 *
 * In the scene Live the answer also carries `wall` (venue-parts.md §3 "As built: Live"): the puzzle cameras this viewer may
 * watch = LoungeWall::forViewer() (participant ids - `people` gives the video ids), and only for somebody who solved the
 * round's puzzle; somebody solving never gets this far (`still_solving`). Its reads are the board and the people
 * directory, both shared answers (Redis, 2 s and 3 s): no statement while warm - LoungeAccess::isFilmingInAdvance() is one.
 */
final class ApiStageController extends AbstractController
{
    public function __construct(
        private readonly OnlineParticipantApi $api,
        private readonly LoungeAccess $loungeAccess,
        private readonly StageAccess $stageAccess,
        private readonly OnlineStageView $onlineStageView,
        private readonly GetOnlinePeople $getOnlinePeople,
        private readonly LoungeWall $loungeWall,
        private readonly StageInviteSignal $stageInviteSignal,
        private readonly StudioGuestsLeftAlone $studioGuestsLeftAlone,
        private readonly StageAudience $stageAudience,
        private readonly StageMutedGuests $stageMutedGuests,
        private readonly StageDraftTeam $stageDraftTeam,
    ) {
    }

    #[Route(path: '/api/compete/{token}/stage', name: 'compete_api_stage', methods: ['GET'])]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $refusal = $this->api->admit($request, $token);

        if ($refusal !== null) {
            return $refusal;
        }

        $access = $this->api->access($token);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        // On air in a studio no host's page is in any more: off air like after a "Thank you" - one read of the signal
        // store, a statement only for a studio guest (StudioGuestsLeftAlone)
        $this->studioGuestsLeftAlone->endIfAlone($access->competition->id->toString(), $access->participant->id->toString());

        $day = $this->loungeAccess->dayOf($access);

        if ($day === null) {
            return $this->api->json(['stage' => null]);
        }

        // Decided on every read: taken out, the day over, still solving = no stage (StageAccess)
        $refused = $this->stageAccess->refusal($access, $day);
        $participantId = $access->participant->id->toString();

        if ($refused !== null && $refused !== StageAccess::STILL_SOLVING) {
            return $this->api->json(['stage' => null, 'refused' => $refused]);
        }

        if ($refused === StageAccess::STILL_SOLVING) {
            // Who puzzles hears the hosts (lounge_talk_panel.js asks with `hear=1`): counted as watching, and the voices
            // alone - no picture, no id of anybody beyond them (§3 "Who sees and hears it")
            if ($request->query->getBoolean('hear')) {
                $this->stageAudience->seen($day, $participantId, $this->api->nowMs());
            }

            // The hosts alone from the shared answer - no statement; the viewer's blocks only while a guest stands there
            $shared = $this->onlineStageView->of($day);
            $guestStands = array_filter($shared['spotlight'] ?? [], static fn (array $ref): bool => $ref['kind'] === StageSourceKind::Participant->value) !== [];
            $stage = $guestStands ? $this->viewersStage($access, $day) : $shared;

            return $this->api->json(['stage' => null, 'refused' => $refused, 'live' => ($stage['live'] ?? false) === true, 'voices' => $this->voicesOf($day, $stage, $this->mutedOf($day, $stage)), 'changesAtMs' => $this->onlineStageView->hostsGoneAtMs($day)]);
        }

        $player = $access->participant->player?->id->toString();
        $blocked = $player === null ? [] : $this->getOnlinePeople->relationsOf($player)['blocked'];

        // Who blocked the player: one statement for the stage's guests and the Live scene's wall together, only when one of
        // them shows somebody
        $blockers = null;
        $blockersOf = $player === null ? null : function () use ($player, &$blockers): array {
            return $blockers ??= $this->getOnlinePeople->blockersOf(strtolower($player));
        };
        // A guest who blocked this person is not on their stage, as in the lounge - asked only while somebody stands there
        $stage = $this->onlineStageView->forViewer($day, $access->competition, $blocked, $blockersOf, draftTeam: true);
        $muted = $this->mutedOf($day, $stage);
        $voices = $this->voicesOf($day, $stage, $muted);
        $live = ($stage['live'] ?? false) === true;

        // Who watches: whoever has the stage or hears it
        $this->stageAudience->seen($day, $participantId, $this->api->nowMs());

        // The picture of a draft's stage: its team's links only (no statement for a published event). Everybody else with a
        // link: the voices and nothing else - nobody can ask them onto it either (StageGuestRules)
        if ($this->stageDraftTeam->mayHaveStage($access->competition, $access->participant) === false) {
            return $this->api->json(['stage' => null, 'live' => $live, 'voices' => $voices, 'changesAtMs' => $this->onlineStageView->hostsGoneAtMs($day)]);
        }

        // A host asked this person to the stage (§3 "People on the stage"): the invitation's id from the cache (one read,
        // no statement; the row decides on the answer - ApiStageAnswerController)
        $invite = $this->stageInviteSignal->open($day, $participantId);
        $standing = in_array(strtolower($participantId), $stage['guests'] ?? [], true);
        $me = [
            'invite' => $invite,
            // What the prompt tells (§4.1 "The prompt tells the truth"): how many others watch - only for whom it is about
            ...($invite !== null || $standing ? ['audience' => $this->stageAudience->count($day, $this->api->nowMs(), $participantId)] : []),
            // On the stage with their own microphone off: their page publishes the camera alone
            ...($standing ? ['muted' => isset($muted[strtolower($participantId)])] : []),
            // Their round is without the box picture and not over: heard, not seen (LoungeAccess) - only then, no key otherwise
            ...(($invite !== null || $standing) && $this->loungeAccess->tablesKeptBackAmong($day, [$participantId]) !== [] ? ['cameraWaits' => true] : []),
        ];
        $mutedVideos = self::mutedVideosOf($stage, $muted);

        if (($stage['scene'] ?? null) !== StageScene::Live->value) {
            return $this->api->json(['stage' => $stage, 'live' => $live, 'voices' => $voices, 'muted' => $mutedVideos, 'me' => $me]);
        }

        return $this->api->json([
            'stage' => $stage,
            'live' => $live,
            'voices' => $voices,
            'muted' => $mutedVideos,
            // The Live scene's puzzle cameras: the lounge's Puzzle wall of this viewer, never part of the shared answer - and
            // only while the hosts are on air: a Live scene chosen Off air shows nothing of the wall
            'wall' => $stage['live'] && $this->mayWatchTheWall($access) ? $this->loungeWall->forViewer($access, $day, $blocked, $blockersOf) : [],
            'me' => $me,
        ]);
    }

    /**
     * The stage with the viewer's blocks both ways (a guest the viewer blocked, or who blocked them, is not on it) - for the
     * voices alone, so a draft's too
     *
     * @return null|array<string, mixed>
     */
    private function viewersStage(OnlineAccessContext $access, LoungeDay $day): null|array
    {
        $player = $access->participant->player?->id->toString();

        if ($player === null) {
            return $this->onlineStageView->forViewer($day, $access->competition, [], draftTeam: true);
        }

        return $this->onlineStageView->forViewer(
            $day,
            $access->competition,
            $this->getOnlinePeople->relationsOf($player)['blocked'],
            fn (): array => $this->getOnlinePeople->blockersOf(strtolower($player)),
            draftTeam: true,
        );
    }

    /**
     * Whose microphones this viewer hears of the stage (§7): the hosts on it - from the shared answer, so a host the viewer
     * blocked keeps the voice (a host speaks for the event) - and the guests standing whom this viewer may see (a guest
     * blocked either way is not in their answer). Their ids in the day's hall, an explicit list - never a prefix like
     * `h:*`, never a commentator seat. Nothing while the stage is not live; of a draft for every link. A guest who turned their
     * own microphone off is not heard (`$muted`)
     *
     * @param null|array<string, mixed> $viewers the viewer's answer (OnlineStageView::forViewer())
     * @param array<string, true> $muted participant ids (mutedOf())
     * @return list<string>
     */
    private function voicesOf(LoungeDay $day, null|array $viewers, array $muted): array
    {
        if ($viewers === null || ($viewers['live'] ?? false) !== true) {
            return [];
        }

        $voices = [];

        foreach ($this->onlineStageView->of($day)['cameras'] ?? [] as $ref) {
            if ($ref['kind'] === StageSourceKind::Host->value && is_string($ref['video'])) {
                $voices[] = $ref['video'];
            }
        }

        $spotlight = $viewers['spotlight'] ?? [];

        foreach (is_array($spotlight) ? $spotlight : [] as $ref) {
            if (
                is_array($ref) && ($ref['kind'] ?? null) === StageSourceKind::Participant->value && is_string($ref['video'] ?? null)
                && !isset($muted[strtolower(is_string($ref['id'] ?? null) ? $ref['id'] : '')])
            ) {
                $voices[] = $ref['video'];
            }
        }

        return array_values(array_unique($voices));
    }

    /**
     * The guests on this viewer's stage who turned their own microphone off (StageMutedGuests - shared, no statement while
     * nobody stands there)
     *
     * @param null|array<string, mixed> $stage
     * @return array<string, true> participant id (lower case) => muted
     */
    private function mutedOf(LoungeDay $day, null|array $stage): array
    {
        $guests = is_array($stage['guests'] ?? null) ? array_values(array_filter($stage['guests'], 'is_string')) : [];

        return array_fill_keys($this->stageMutedGuests->among($day, $guests), true);
    }

    /**
     * The hall ids of the muted guests on this viewer's stage - their tiles say "Muted"
     *
     * @param null|array<string, mixed> $stage
     * @param array<string, true> $muted
     * @return list<string>
     */
    private static function mutedVideosOf(null|array $stage, array $muted): array
    {
        $videos = [];

        foreach ($muted === [] || !is_array($stage['spotlight'] ?? null) ? [] : $stage['spotlight'] as $ref) {
            if (is_array($ref) && is_string($ref['video'] ?? null) && is_string($ref['id'] ?? null) && isset($muted[strtolower($ref['id'])])) {
                $videos[] = $ref['video'];
            }
        }

        return $videos;
    }

    /**
     * Only who solved the puzzle of the link's round watches others solve it: entered (or solved it in advance), not
     * solving (StageAccess said so already), not filming a solve in advance now. Somebody not entered, or waiting for a
     * later round, sees the hosts and the results only
     */
    private function mayWatchTheWall(OnlineAccessContext $access): bool
    {
        return ($access->entry !== null || $access->solvedInAdvance) && $this->loungeAccess->isFilmingInAdvance($access->participant) === false;
    }
}
