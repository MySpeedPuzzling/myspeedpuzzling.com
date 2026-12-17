<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A key to one live video room - the answer of every video key endpoint (docs/features/online-competitions/
 * contracts/phase-1b.md §5, venue.md §2.4): `provider` tells the page which adapter to load
 * (assets/online/live_session.js).
 * - LiveKit: `{provider, url, token, identity, room}` - the signed JWT and where to connect (LiveKitTokens).
 * - RealtimeKit: `{provider, token, identity, room, voices}` - the participant's key (it says where to connect
 *   itself), the `customParticipantId` everybody in the room sees, the room's scope, and who may be heard there now
 *   (LiveVideoVoices; `*` = everybody in the room).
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
        public int $expiresAtMs,
        public string $url = '',
        /** @var list<string> */
        public array $voices = [],
    ) {
    }

    public static function fromLiveKit(LiveKitToken $token): self
    {
        return new self(
            provider: LiveVideoProvider::LiveKit,
            token: $token->token,
            identity: $token->identity,
            room: $token->room,
            expiresAtMs: $token->expiresAtMs,
            url: $token->url,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        if ($this->provider === LiveVideoProvider::LiveKit) {
            return [
                'provider' => $this->provider->value,
                'url' => $this->url,
                'token' => $this->token,
                'identity' => $this->identity,
                'room' => $this->room,
            ];
        }

        return [
            'provider' => $this->provider->value,
            'token' => $this->token,
            'identity' => $this->identity,
            'room' => $this->room,
            'voices' => $this->voices,
        ];
    }
}
