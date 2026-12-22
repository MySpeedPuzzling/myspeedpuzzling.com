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
use SpeedPuzzling\Web\Services\Stage\StageInviteSignal;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use SpeedPuzzling\Web\Value\StageScene;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The stage of the link's day as everybody sees it (docs/features/online-competitions/venue-parts.md §3) -
 * `GET /api/compete/{token}/stage` → `{stage: null}` (no online round, no stage that day, a draft event - its stage is
 * for its hosts only), `{stage: null, refused}` (StageAccess, decided on every read: `taken_out`, `closed`,
 * `still_solving` - with `live`: are the hosts on air, for "Hear the talk") or `{stage: OnlineStageView's answer}`: the same for everybody of the day (ids only - names come
 * from `people`), only the slide on air by a link of minutes, a host the link's player blocked without a picture.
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

        // Decided on every read: taken out, a closed lounge, still solving = no stage (StageAccess)
        $refused = $this->stageAccess->refusal($access, $day);

        if ($refused !== null) {
            return $this->api->json([
                'stage' => null,
                'refused' => $refused,
                // Still solving: whether the hosts may be heard - the page asks only with "Hear the talk" on
                ...($refused === StageAccess::STILL_SOLVING ? ['live' => $this->onlineStageView->isLive($day, $access->competition)] : []),
            ]);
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
        $stage = $this->onlineStageView->forViewer($day, $access->competition, $blocked, $blockersOf);
        // A host asked this person to the stage (§3 "People on the stage"): the invitation's id from the cache (one read,
        // no statement; the row decides on the answer - ApiStageAnswerController)
        $invite = $this->stageInviteSignal->open($day, $access->participant->id->toString());

        if (($stage['scene'] ?? null) !== StageScene::Live->value) {
            return $this->api->json(['stage' => $stage, 'me' => ['invite' => $invite]]);
        }

        return $this->api->json([
            'stage' => $stage,
            // The Live scene's puzzle cameras: the lounge's Puzzle wall of this viewer, never part of the shared answer - and
            // only while the hosts are on air: a Live scene chosen Off air shows nothing of the wall
            'wall' => $stage['live'] && $this->mayWatchTheWall($access) ? $this->loungeWall->forViewer($access, $blocked, $blockersOf) : [],
            'me' => ['invite' => $invite],
        ]);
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
