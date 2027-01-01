<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Somebody the captain writes down for their pair or team: a name, and the account when they were picked from the suggestions
 */
final readonly class TeammateToRegister
{
    public function __construct(
        public string $name,
        // Null = only typed, or picked and not to be told of it: a block, a private profile or an earlier "This is not me"
        public null|string $playerId = null,
        // They were picked: "Asked in their bell" is said either way, so nobody learns of a block
        public bool $isPicked = false,
    ) {
    }

    /**
     * @param array{name: string, player?: null|string, picked?: bool} $stored
     */
    public static function fromArray(array $stored): self
    {
        return new self($stored['name'], $stored['player'] ?? null, $stored['picked'] ?? false);
    }

    /**
     * @return array{name: string, player: null|string, picked: bool}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'player' => $this->playerId, 'picked' => $this->isPicked];
    }
}
