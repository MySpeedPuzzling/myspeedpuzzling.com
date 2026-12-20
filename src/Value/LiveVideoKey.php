<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A key to one live video room - the answer of every video key endpoint (docs/features/online-competitions/
 * contracts/phase-1b.md §5, venue.md §2.4): `{provider, token, identity, room, voices}` - `provider` tells the page which
 * adapter to load (assets/online/live_session.js), `token` is the participant's key (it says where to connect itself),
 * `identity` the `customParticipantId` everybody in the room sees, `room` the room's scope, `voices` who may be heard
 * there now (LiveVideoVoices; `*` = everybody in the room).
 * Never a name: who is behind an identity the pages read from OnlinePeople.
 */
final readonly class LiveVideoKey
{
    public function __construct(
        public LiveVideoProvider $provider,
        #[\SensitiveParameter]
        public string $token,
        public string $identity,
        public string $room,
        /** @var list<string> */
        public array $voices = [],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'provider' => $this->provider->value,
            'token' => $this->token,
            'identity' => $this->identity,
            'room' => $this->room,
            'voices' => $this->voices,
        ];
    }
}
