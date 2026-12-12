<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Security;

use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\UserAccount;

/**
 * The Android app's personal home-screen widget asking for its player's numbers (NativeWidgetTokenAuthenticator,
 * docs/features/mobile-apps/widget.md "Personal widget"). An ApiUser, so the blocklist (HiddenPlayers) and the private
 * profile allow list (PrivateProfileAccess) read this player's own relations through ApiViewerRelations - the widget
 * shows what the player's own pages show them.
 */
final readonly class NativeWidgetUser implements ApiUser
{
    public const string ROLE = 'ROLE_NATIVE_WIDGET';

    public function __construct(
        private Player $player,
        public UserAccount $account,
    ) {
    }

    public function getPlayer(): Player
    {
        return $this->player;
    }

    public function getRoles(): array
    {
        return [self::ROLE];
    }

    public function eraseCredentials(): void
    {
        // No credentials stored
    }

    public function getUserIdentifier(): string
    {
        return $this->player->id->toString();
    }
}
