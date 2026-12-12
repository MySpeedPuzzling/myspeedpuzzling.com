<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One person of a line-up as the chooser and the card show them (docs/features/pair-team-predictions/README.md D7),
 * never the viewer themself. Already masked: a private player the viewer may not see (PrivateProfileAccess) is shown
 * by their code only - no name, no picture, and NEVER their player id (a DOM id or data-* attribute carrying it would
 * re-identify them); a guest has no account at all.
 */
readonly final class LineUpMember
{
    private function __construct(
        // What the card and the chooser print: the name, "#CODE" for a masked player or one without a name, a guest's name
        public string $label,
        // Only for a visible registered player - null for a masked one and a guest
        public null|string $playerId,
        // "#CODE" of a visible registered player (what "Choose people…" submits); null for a masked one and a guest
        public null|string $code,
        public null|string $avatar,
        public bool $masked,
        public bool $guest,
    ) {
    }

    public static function player(string $playerId, string $code, null|string $name, null|string $avatar): self
    {
        $code = strtoupper($code);

        return new self(PlayerDisplayName::of($name, $code), $playerId, '#' . $code, $avatar, masked: false, guest: false);
    }

    public static function masked(string $code): self
    {
        return new self('#' . strtoupper($code), null, null, null, masked: true, guest: false);
    }

    public static function guest(string $name): self
    {
        return new self($name, null, null, null, masked: false, guest: true);
    }

    /**
     * The letter on the avatar's circle
     */
    public function initial(): string
    {
        $label = ltrim($this->label, '#');

        return $label === '' ? '?' : mb_strtoupper(mb_substr($label, 0, 1));
    }
}
