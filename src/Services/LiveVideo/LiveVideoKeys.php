<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use LogicException;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Exceptions\LiveVideoBanned;
use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Message\RemoveFromLiveVideo;
use SpeedPuzzling\Web\Query\GetLiveVideoHiddenIdentities;
use SpeedPuzzling\Web\Repository\LiveVideoBanRepository;
use SpeedPuzzling\Web\Services\LiveKit\LiveKitTokens;
use SpeedPuzzling\Web\Value\LiveKitParticipantRole;
use SpeedPuzzling\Web\Value\LiveKitRoomKind;
use SpeedPuzzling\Web\Value\LiveVideoIdentity;
use SpeedPuzzling\Web\Value\LiveVideoKey;
use SpeedPuzzling\Web\Value\LiveVideoRole;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The keys of the live video rooms, whoever carries the video (LiveVideoSettings, docs/features/online-competitions/
 * venue.md §2.3-2.4) - what the key endpoints call once they checked the right to a key:
 * - LiveKit: LiveKitTokens' JWTs, as before (rooms per round, identities `p:` / `p:…:screen` / `m:` / `s:`);
 * - RealtimeKit: RealtimeKitKeys - the hall of the event day, the round's studio, `p:` for every device of a
 *   participant (the page tells the camera device by what it publishes), `h:{random}` for hosts, `s:` for viewers.
 * A participant a host kept out (LiveVideoBan) gets no key from either. With RealtimeKit the ban is looked at once more
 * when the key is made: a ban of the same moment deleted the participants it knew, not the one this request was making.
 * A participant's key names the people they blocked (`hidden`) - the hosts see everybody, they run the event.
 */
final readonly class LiveVideoKeys
{
    public function __construct(
        private LiveVideoSettings $settings,
        private LiveKitTokens $liveKitTokens,
        private RealtimeKitKeys $realtimeKitKeys,
        private LiveVideoVoices $liveVideoVoices,
        private LiveVideoBanRepository $liveVideoBanRepository,
        private GetLiveVideoHiddenIdentities $getLiveVideoHiddenIdentities,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LiveVideoBanned
     * @throws RealtimeKitRequestFailed
     */
    public function participant(
        OnlineAccessContext $context,
        string $deviceId,
        LiveKitRoomKind $room,
        LiveKitParticipantRole $role,
    ): LiveVideoKey {
        $round = $context->round ?? throw new LogicException('A video key needs the round the personal link is about');
        $participant = $context->participant;

        if ($this->isBanned($context)) {
            throw new LiveVideoBanned();
        }

        $hidden = $participant->player === null ? [] : $this->getLiveVideoHiddenIdentities->forPlayer(
            $context->competition->id->toString(),
            $round->id->toString(),
            $participant->player->id->toString(),
        );

        if ($this->settings->isRealtimeKit() === false) {
            return LiveVideoKey::fromLiveKit($this->liveKitTokens->participant($context, $deviceId, $room, $role))->hiding($hidden);
        }

        $scope = LiveVideoScope::of($room, $round);
        $identity = LiveVideoIdentity::participant($participant->id->toString());

        $key = $this->realtimeKitKeys->key(
            $round,
            $scope,
            $identity,
            LiveVideoRole::Puzzler,
            LiveVideoNames::participant($participant),
            $this->liveVideoVoices->of($scope),
        );

        if ($this->isBanned($context)) {
            $this->messageBus->dispatch(new RemoveFromLiveVideo(
                competitionId: $context->competition->id->toString(),
                customParticipantIds: [$identity],
            ));

            throw new LiveVideoBanned();
        }

        return $key->hiding($hidden);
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
     * @throws RealtimeKitRequestFailed
     */
    public function moderator(string $playerId, CompetitionRound $round, LiveKitRoomKind $room, null|string $name, bool $isPrivate): LiveVideoKey
    {
        if ($this->settings->isRealtimeKit() === false) {
            return LiveVideoKey::fromLiveKit($this->liveKitTokens->moderator($playerId, $round->id->toString(), $room, $name));
        }

        $scope = LiveVideoScope::of($room, $round);

        return $this->realtimeKitKeys->key(
            $round,
            $scope,
            $this->realtimeKitKeys->hostIdentity($round->competition, $playerId),
            LiveVideoRole::Host,
            LiveVideoNames::host($name, $isPrivate),
            $this->liveVideoVoices->of($scope),
        );
    }

    /**
     * @throws RealtimeKitRequestFailed
     */
    public function spectator(CompetitionRound $round): LiveVideoKey
    {
        if ($this->settings->isRealtimeKit() === false) {
            return LiveVideoKey::fromLiveKit($this->liveKitTokens->spectator($round->id->toString()));
        }

        return $this->realtimeKitKeys->viewer($round);
    }
}
