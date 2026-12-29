<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Query\GetOnlinePeople;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\Lounge\LoungeLapses;
use SpeedPuzzling\Web\Services\Lounge\LoungeTablesTidy;
use SpeedPuzzling\Web\Services\Lounge\LoungeVenue;
use SpeedPuzzling\Web\Services\Lounge\LoungeWall;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoKeys;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The lounge of the link's day as everybody sees it (docs/features/online-competitions/venue-parts.md §0 "New reads",
 * §4) - `GET /api/compete/{token}/venue` → `{lounge: null}` without an online round, else `{ageMs, lounge: LoungeVenue's shared
 * answer, wall: LoungeWall's, me: {refused, voice, hand, video, camera, cameraDevice, cameraAsItWas}}`: `lounge` is the same for everybody of the day (ids only - names come from
 * `people`) less the voices and hands of whom the link's player blocked (not heard either); `me` is the link's own: why they may not be in now (`still_solving`, `closed`, `taken_out`, null), whether
 * their microphone is open and their place in line (1 = first, null = no hand).
 *
 * Read on the data-free `online.venue` signal (spread over 2 s, at most once per 3 s) and every 7-8 s without a live
 * stream (assets/online/lounge_panel.js).
 */
final class ApiVenueController extends AbstractController
{
    public function __construct(
        private readonly OnlineParticipantApi $api,
        private readonly LoungeAccess $loungeAccess,
        private readonly LoungeVenue $loungeVenue,
        private readonly GetOnlinePeople $getOnlinePeople,
        private readonly LiveVideoKeys $liveVideoKeys,
        private readonly LiveVideoSettings $liveVideoSettings,
        private readonly LoungeWall $loungeWall,
        private readonly LoungeLapses $loungeLapses,
        private readonly LoungeTablesTidy $loungeTablesTidy,
    ) {
    }

    #[Route(path: '/api/compete/{token}/venue', name: 'compete_api_venue', methods: ['GET'])]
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

        $day = $this->loungeAccess->dayOf($access);

        if ($day === null) {
            return $this->api->json(['lounge' => null]);
        }

        // Whom the link's player blocked is neither listed, heard nor seen; no camera that might show a puzzle the
        // link's person still solves today (LoungeVenue::forViewer())
        $player = $access->participant->player?->id->toString();
        // ... and at a table (F3) a block counts both ways: who blocked them is not at any table they see either
        $relations = $player === null ? null : $this->getOnlinePeople->relationsOf($player);
        $blocked = $relations['blocked'] ?? [];
        $blockers = $relations['blockers'] ?? [];
        $self = strtolower($access->participant->id->toString());
        $lounge = $this->loungeVenue->forViewer($day, $blocked, $self, $access->round, $player, $blockers);
        // A camera lapsed since (its device silent): whoever reads first has every page hear of it
        $this->loungeLapses->tell($day, $this->loungeVenue->lapsedOf($day));
        // A table due to close, a seat that no longer counts: whoever reads first tidies the rows (F3)
        $this->loungeTablesTidy->tidyIfDue($day);
        $place = array_search($self, $lounge['hands'], true);
        $cameraOn = false;

        foreach ($lounge['cameras'] as $camera) {
            $cameraOn = $cameraOn || $camera['id'] === $self;
        }

        $refusal = $this->loungeAccess->refusal($access, $day);
        $cameraStaysOff = $this->loungeAccess->cameraStaysOffFor($access->participant);
        $camera = $cameraOn ? 'on' : (in_array($self, $this->loungeVenue->stoppedOf($day), true) ? 'stopped' : 'off');
        // Their round is without the box picture and not over: nobody sees anybody's table yet (LoungeAccess)
        $cameraWaits = $this->loungeAccess->tablesKeptBackAmong($day, [$self]) !== [];
        $recordedToday = $this->loungeAccess->recordedRoundOfToday($day, $access->participant);

        // Not let into the lounge: their page shows nobody's camera, so it is not told which connection one is either - nor
        // anything of a table (F3: nobody solving is at one)
        if ($refusal !== null) {
            $lounge['cameras'] = array_map(static fn (array $camera): array => [...$camera, 'connection' => null], $lounge['cameras']);
            $lounge['tables'] = [];
            $lounge['tablesOpenable'] = false;
        }

        $table = $refusal === null ? $this->loungeVenue->tableOf($day, $self, $blocked, $access->round, $player, $lounge['cameras'], $blockers) : null;

        // How long ago the shared answer was built: the page counts it as of then, not as of its read
        $ageMs = max(0, $this->api->nowMs() - $lounge['builtAtMs']);
        unset($lounge['builtAtMs']);

        return $this->api->json([
            'ageMs' => $ageMs,
            'lounge' => $lounge,
            // The Puzzle wall (F2): those of the link's round still solving, whose camera this viewer may watch
            // ... who blocked the player: read with their other relations above, one statement for the cameras, the tables
            // and the wall together
            'wall' => $this->loungeWall->forViewer($access, $day, $blocked, static fn (): array => $blockers),
            'me' => [
                'id' => $self,
                'refused' => $refusal,
                'voice' => in_array($self, $lounge['voices'], true),
                'hand' => $place === false ? null : $place + 1,
                // Without a hall for them (no video on this server, no entry): chat only - no microphone, no hand. A
                // simple-timer round has one (a talking camera, OnlineRound::hasHall())
                'video' => $this->liveVideoKeys->mayBeInTheHall($access),
                // ... though the round has one: somebody who solved it in advance (the words for chat only differ)
                'roundVideo' => $access->onlineRound?->hasHall() === true && $this->liveVideoSettings->isAvailable(),
                // Their camera for the lounge (F2): `on` (the lounge may see it), `stopped` (a host stopped it), `off`
                'camera' => $camera,
                // ... not while a round they solved in advance has not ended: its name, told to them alone (AdvanceCamera)
                'cameraStaysOff' => $cameraStaysOff,
                // ... nor while their round without the box picture is not over - only then, no key otherwise
                ...($cameraWaits ? ['cameraWaits' => true] : []),
                // ... and once it has: their page says that the camera can be turned on again - until they used the camera
                // button that day (a device of theirs is kept with the row, shown or turned off)
                'cameraAgain' => $refusal === null && $cameraStaysOff === null && $cameraWaits === false && $recordedToday && $camera === 'off' && $this->loungeVenue->cameraDeviceOf($day, $self) === null,
                // ... and the device it is shown from: on another one it is off (their laptop never takes over the camera of
                // their phone by itself)
                'cameraDevice' => $cameraOn ? $this->loungeVenue->cameraDeviceOf($day, $self) : null,
                // May "Camera as it was" ask by itself (lounge_panel.js)? Only after their round ran - in the lounge after
                // their Done or the round's end, never while they wait for it (their puzzle would be on it at GO) - and
                // never over their own last "off" (from any of their devices) nor a host's Allow after a stop, nor once it was
                // shown from a device of theirs (another one shows it now, or that one was gone: their own tap brings it
                // back), nor while another round of theirs runs or starts within a minute (ShowLoungeCamera would refuse it),
                // nor for who recorded a round of today in advance: told that it is off, they turn it on (`cameraAgain`)
                'cameraAsItWas' => $refusal === null
                    && $cameraStaysOff === null
                    && $cameraWaits === false
                    && $recordedToday === false
                    && $access->entry !== null
                    && in_array($access->clock?->status, [RoundClock::RUNNING, RoundClock::ENDED], true)
                    && !in_array($self, $this->loungeVenue->turnedOffOf($day), true)
                    && $this->loungeVenue->cameraDeviceOf($day, $self) === null
                    && $this->loungeAccess->stillSolvingAmong($day, [$self]) === [],
                // Their table (F3, LoungeVenue::tableOf()): null, or `{id, status: sitting|knocking, knocks, voices,
                // cameras, seats, moderator}` - the page leaves the hall for it only on the person's tap
                'table' => $table,
            ],
        ]);
    }
}
