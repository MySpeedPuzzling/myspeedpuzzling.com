<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use DateTimeImmutable;
use LogicException;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineBroadcastSeat;
use SpeedPuzzling\Web\Exceptions\CommentatorSeatClosed;
use SpeedPuzzling\Web\Exceptions\LiveVideoBanned;
use SpeedPuzzling\Web\Exceptions\NotStandingOnStage;
use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Message\RemoveFromLiveVideo;
use SpeedPuzzling\Web\Repository\LiveVideoBanRepository;
use SpeedPuzzling\Web\Repository\LiveVideoMemberRepository;
use SpeedPuzzling\Web\Repository\OnlineBroadcastSeatRepository;
use SpeedPuzzling\Web\Services\Stage\StageMeetingRemoval;
use SpeedPuzzling\Web\Value\LiveVideoIdentity;
use SpeedPuzzling\Web\Value\LiveVideoRoomKind;
use SpeedPuzzling\Web\Value\LiveVideoKey;
use SpeedPuzzling\Web\Value\LiveVideoRole;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The keys of the live video rooms (docs/features/online-competitions/venue.md §2.3-2.4) - what the key endpoints call
 * once they checked the right to a key. RealtimeKitKeys makes them: the hall of the event day, the round's studio,
 * `p:{random}` for every device of a participant (the page tells the camera device by what it publishes), `h:{random}` for
 * hosts, `s:` for viewers, `l:` for a participant who only listens, `k:` for the Broadcast's commentator seats. No name goes there.
 * The Stage and the Broadcast (venue-parts.md §3 "As built: A0") add their own keys - stageWatcher(), stageGuest(),
 * stageHost(), program(), commentator() - each asked only by the endpoint that checked its right first (PRs S, B2, B3);
 * a page's `room` never names the stage meeting (LiveVideoRoomKind::askable()).
 * A participant a host kept out (LiveVideoBan) gets no key. The ban is looked at once more when the key is made: a ban of
 * the same moment deleted the participants it knew, not the one this request was making.
 * Who is behind an id - a name, or nobody for somebody the viewer blocked - the pages read from us (OnlinePeople).
 */
final readonly class LiveVideoKeys
{
    // The program page's key (design stage-and-broadcast.md §6.3): the day's last round end + 1 h, at most 6 h
    public const int PROGRAM_AFTER_LAST_ROUND_SECONDS = 3600;
    public const int PROGRAM_KEY_MAX_SECONDS = 6 * 3600;

    public function __construct(
        private LiveVideoSettings $settings,
        private RealtimeKitKeys $realtimeKitKeys,
        private LiveVideoVoices $liveVideoVoices,
        private LiveVideoBanRepository $liveVideoBanRepository,
        private LiveVideoMemberRepository $liveVideoMemberRepository,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private StageMeetingRemoval $stageMeetingRemoval,
        private OnlineBroadcastSeatRepository $seatRepository,
    ) {
    }

    /**
     * In a round whose cameras stay with the photos (OnlineRound::puzzlersOnlyListen()) a key that hears and sees the hosts
     * and can send nothing
     *
     * @throws LiveVideoBanned
     * @throws RealtimeKitRequestFailed
     */
    public function participant(OnlineAccessContext $context, LiveVideoRoomKind $room): LiveVideoKey
    {
        $round = $context->round ?? throw new LogicException('A video key needs the round the personal link is about');
        $participant = $context->participant;

        if ($this->isBanned($context)) {
            throw new LiveVideoBanned();
        }

        $scope = LiveVideoScope::of($room, $round);
        // The voices of the room as they are stored - also of somebody who solves (LoungeAccess::countingAmong()). It decides
        // nothing: a page plays participants' voices only by a list it was given since (compete_video_runtime.js waits for
        // the `heard` of its first venue answer, the hosts' pages start with the hosts alone), and what nobody sends is not heard
        $voices = $this->liveVideoVoices->of($scope);
        $key = $context->onlineRound?->puzzlersOnlyListen() === true
            ? $this->realtimeKitKeys->listenerKey($round, $scope, $participant->id->toString(), $voices)
            : $this->realtimeKitKeys->participantKey($round, $scope, $participant->id->toString(), $voices);

        if ($this->isBanned($context)) {
            $this->messageBus->dispatch(new RemoveFromLiveVideo(
                competitionId: $context->competition->id->toString(),
                participantIds: [$participant->id->toString()],
            ));

            throw new LiveVideoBanned();
        }

        return $key;
    }

    /**
     * A participant's key of a lounge's table (F3, venue-parts.md §4 "As built: F3") - the caller checked the seat
     * (LoungeTables, read fresh) and asks again after the key is made: the same participant number as in the day's hall,
     * everybody of the table heard (`*`)
     *
     * @throws LiveVideoBanned
     * @throws RealtimeKitRequestFailed
     */
    public function atTable(OnlineAccessContext $context, string $tableId): LiveVideoKey
    {
        $round = $context->round ?? throw new LogicException('A video key needs the round the personal link is about');

        if ($this->isBanned($context)) {
            throw new LiveVideoBanned();
        }

        $scope = LiveVideoScope::table($tableId);

        return $this->realtimeKitKeys->participantKey($round, $scope, $context->participant->id->toString(), $this->liveVideoVoices->of($scope));
    }

    /**
     * A host's key of a table they visit (F3) - the caller recorded the visit first, so the table sees "A moderator is here"
     * before the host can hear anything
     *
     * @throws RealtimeKitRequestFailed
     */
    public function moderatorAtTable(string $playerId, CompetitionRound $round, string $tableId): LiveVideoKey
    {
        $scope = LiveVideoScope::table($tableId);

        return $this->realtimeKitKeys->key(
            $round,
            $scope,
            $this->realtimeKitKeys->hostIdentity($round->competition, $playerId),
            LiveVideoRole::Host,
            $this->liveVideoVoices->of($scope),
        );
    }

    /**
     * Whether the link's person can be in the hall's video at all - the conditions of the hall key
     * (ApiVideoTokenController: live video on, the link's round online with a hall, an entry in it). Without it the lounge
     * is chat only for them (venue-parts.md §4): no microphone, no hand. A simple-timer round has a hall too
     * (OnlineRound::hasHall(), venue-parts.md §3 "As built: A4") - a talking camera, never a puzzle's.
     */
    public function mayBeInTheHall(OnlineAccessContext $context): bool
    {
        return $this->settings->isAvailable()
            && $context->onlineRound !== null
            && $context->onlineRound->hasHall()
            && $context->entry !== null;
    }

    /**
     * The one rule of a lounge voice (venue-parts.md §4), for the person's own Microphone (AskToSpeak) and a host's Let
     * speak alike: decided by the round of the person's personal link (OnlineAccess - the round they are entered in that
     * day), its video and their entry there (mayBeInTheHall()) - their id in the hall's video, or null = nobody could hear
     * them (`not_in_room`)
     */
    public function hallIdentityOf(OnlineAccessContext $context): null|string
    {
        if ($context->round === null || !$this->mayBeInTheHall($context)) {
            return null;
        }

        return $this->identityOf($context->round, $context->participant->id->toString());
    }

    /**
     * The id a participant of the round carries in the video rooms of its day (a voice is allowed by it) - null before
     * their first key: nobody is there to be heard yet
     */
    public function identityOf(CompetitionRound $round, string $participantId): null|string
    {
        return $this->liveVideoMemberRepository->numberOf($participantId, new DateTimeImmutable(LiveVideoScope::day($round)));
    }

    /**
     * A host's id in the event's video rooms - null when they never had a key there (a table's Leave has nobody to take out)
     */
    public function hostIdentityOf(string $competitionId, string $playerId): null|string
    {
        return $this->realtimeKitKeys->knownHostIdentity($competitionId, $playerId);
    }

    /**
     * Asked twice on purpose: a host may ban them while the key is being made
     *
     * @phpstan-impure
     */
    private function isBanned(OnlineAccessContext $context): bool
    {
        return $this->liveVideoBanRepository->isBanned(
            $context->competition->id->toString(),
            $context->participant->id->toString(),
            $context->participant->player?->id->toString(),
            $this->clock->now(),
        );
    }

    /**
     * @param bool $calls the page calls the hall (the control room): its microphone is heard also while the stage is off
     *     air or somebody solves (LiveVideoIdentity::call()). Not said = the stage's
     *
     * @throws RealtimeKitRequestFailed
     */
    public function moderator(string $playerId, CompetitionRound $round, LiveVideoRoomKind $room, bool $calls = false): LiveVideoKey
    {
        $scope = LiveVideoScope::of($room, $round);
        $identity = $this->realtimeKitKeys->hostIdentity($round->competition, $playerId);

        return $this->realtimeKitKeys->key(
            $round,
            $scope,
            $calls && $room === LiveVideoRoomKind::Hall ? LiveVideoIdentity::call($identity) : $identity,
            LiveVideoRole::Host,
            $this->liveVideoVoices->of($scope),
        );
    }

    /**
     * @throws RealtimeKitRequestFailed
     */
    public function spectator(CompetitionRound $round): LiveVideoKey
    {
        return $this->realtimeKitKeys->viewer($round);
    }

    /**
     * A spectator of the public Stage ("Watch the stage"): a hidden viewer of the day's public stage meeting, hearing
     * everybody there (only the hosts on the Stage and the guests standing publish into it). The caller checked the
     * event's "Allow spectators" and its cap first
     *
     * @throws RealtimeKitRequestFailed
     */
    public function stageWatcher(CompetitionRound $round): LiveVideoKey
    {
        return $this->realtimeKitKeys->viewer($round, LiveVideoScope::stage($round), [LiveVideoVoices::EVERYBODY]);
    }

    /**
     * A host's key of the day's public stage meeting - their `h:` id as in the hall, the `host` role (screen share is
     * gated by our server and page). Only while they are on the Stage and spectators are allowed (the caller)
     *
     * @throws RealtimeKitRequestFailed
     */
    public function stageHost(string $playerId, CompetitionRound $round): LiveVideoKey
    {
        return $this->moderator($playerId, $round, LiveVideoRoomKind::Stage);
    }

    /**
     * A guest standing on the Stage, in the day's public stage meeting: their `p:` id of the day as in the hall, the
     * `puzzler` role, everybody heard. Only while StageGuests shows them standing (the caller, ApiStagePublicKeyController:
     * never while solving, thanked or not asked); wherever standing ends - Thank you, Leave, their round's countdown or
     * start - StageMeetingRemoval deletes them there (RemoveFromLiveVideo with the stage scope), a ban or a take-out in
     * every room. A ban refuses it like the hall's key; standing is asked again after the participant was made
     * (NotStandingOnStage - deleted there again)
     *
     * @throws LiveVideoBanned
     * @throws NotStandingOnStage
     * @throws RealtimeKitRequestFailed
     */
    public function stageGuest(OnlineAccessContext $context): LiveVideoKey
    {
        $round = $context->round ?? throw new LogicException('A video key needs the round the personal link is about');

        if ($this->isBanned($context)) {
            throw new LiveVideoBanned();
        }

        $scope = LiveVideoScope::stage($round);
        $key = $this->realtimeKitKeys->participantKey($round, $scope, $context->participant->id->toString(), [LiveVideoVoices::EVERYBODY]);

        if ($this->isBanned($context)) {
            $this->messageBus->dispatch(new RemoveFromLiveVideo(
                competitionId: $context->competition->id->toString(),
                participantIds: [$context->participant->id->toString()],
            ));

            throw new LiveVideoBanned();
        }

        // Standing is asked again once the participant exists there: a Thank you or their round's countdown while the
        // key was being made left nobody to delete it - the tidy does, and nobody gets the key
        if (in_array(strtolower($context->participant->id->toString()), $this->stageMeetingRemoval->tidy($round, asItIsNow: true), true)) {
            throw new NotStandingOnStage();
        }

        return $key;
    }

    /**
     * The program page for OBS: a hidden viewer **in the hall**, hearing exactly `$voices` - the Stage's list (hosts and
     * guests standing) and the seats on air, never the hall's list (that would hand it the Lounge's open microphones).
     * A hall key can receive every camera there: the program page obeys AdvanceCamera, bans and the wall rule itself
     * (venue-parts.md §3 "As built: B"). So its life is short and its participant known: one id per program link
     * (programIdentity(): `s:` + a hash of the link's stored hash - never the link), recorded as the hall's member like a
     * host's, so Regenerate and "Broadcast" off delete it at RealtimeKit (ProgramKeys::removeOf()); every key until the day's
     * last round ended + PROGRAM_AFTER_LAST_ROUND_SECONDS, at most PROGRAM_KEY_MAX_SECONDS from now
     *
     * @param list<string> $voices exact ids - never `*`
     *
     * @throws RealtimeKitRequestFailed
     */
    public function program(CompetitionRound $round, array $voices, string $tokenHash, DateTimeImmutable $lastRoundEndsAt): LiveVideoKey
    {
        $now = $this->clock->now();
        $until = max(
            $now->getTimestamp() + RealtimeKitKeys::KEY_MIN_SECONDS,
            min($now->getTimestamp() + self::PROGRAM_KEY_MAX_SECONDS, $lastRoundEndsAt->getTimestamp() + self::PROGRAM_AFTER_LAST_ROUND_SECONDS),
        );

        return $this->realtimeKitKeys->key(
            $round,
            LiveVideoScope::hall($round),
            self::programIdentity($tokenHash),
            LiveVideoRole::Viewer,
            self::exactVoices($voices),
            expiresOn: $now->setTimestamp($until),
        );
    }

    /**
     * The program page's id in the halls of its event for one program link - a viewer's `s:` + 16 hex, like every other
     * id in the hall, derived from the link's stored hash, so the old link's participant is known when it is replaced
     */
    public static function programIdentity(string $tokenHash): string
    {
        return LiveVideoIdentity::viewer(substr(hash('sha256', 'program|' . $tokenHash), 0, 16));
    }

    /**
     * A commentator seat in the hall: `k:{publicId}` (never `h:`), a host's seat with the `host` role, a seat by link the
     * `puzzler` role (camera and microphone, no screen - the host preset may turn others off, so never by link). Refused
     * for a removed seat
     *
     * @param list<string> $voices the Stage's list and the other seats on air - exact ids, a `*` is dropped as for the program
     *
     * @throws CommentatorSeatClosed removed or "Broadcast" off once the participant was made (deleted there again)
     * @throws RealtimeKitRequestFailed
     */
    public function commentator(OnlineBroadcastSeat $seat, CompetitionRound $round, array $voices): LiveVideoKey
    {
        if ($seat->isRemoved()) {
            throw new LogicException('A removed commentator seat gets no key');
        }

        $scope = LiveVideoScope::hall($round);
        $identity = LiveVideoIdentity::commentator($seat->publicId);
        $key = $this->realtimeKitKeys->key(
            $round,
            $scope,
            $identity,
            $seat->host !== null ? LiveVideoRole::Host : LiveVideoRole::Puzzler,
            self::exactVoices($voices),
            day: $seat->day->format('Y-m-d'),
        );

        // Asked again once the participant exists in the hall: a Remove or "Broadcast" off while the key was being made
        // found nobody to delete - deleted here, and nobody gets the key
        if ($this->seatRepository->isOpenNow($seat->id->toString()) === false) {
            $this->messageBus->dispatch(new RemoveFromLiveVideo(
                competitionId: $seat->competition->id->toString(),
                participantIds: [],
                scope: $scope->value,
                hostIdentities: [$identity],
            ));

            throw new CommentatorSeatClosed();
        }

        return $key;
    }

    /**
     * A key that hears only whom it is told (the program, a commentator seat): never everybody or every host
     *
     * @param list<string> $voices
     * @return list<string>
     */
    private static function exactVoices(array $voices): array
    {
        return array_values(array_filter(
            $voices,
            static fn (string $voice): bool => $voice !== LiveVideoVoices::EVERYBODY && $voice !== LiveVideoVoices::EVERY_HOST,
        ));
    }
}
