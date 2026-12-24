<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\HasExistingConversation;
use SpeedPuzzling\Web\Results\MessageRecipient;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * How the "New message" page and window show the player who is written to (docs/features/private-profile-allow-list.md).
 */
readonly final class MessageRecipients
{
    public function __construct(
        private HasExistingConversation $hasExistingConversation,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * A message to a player: somebody hidden from this viewer (`PlayerProfile::$isPrivate`, decided by PrivateProfileAccess)
     * stays hidden until they took part in a conversation with the viewer themselves.
     */
    public function ofNewMessage(PlayerProfile $player, string $viewerId): MessageRecipient
    {
        if ($player->isPrivate && $this->hasExistingConversation->withPartOf($player->playerId, $viewerId) === false) {
            return new MessageRecipient(
                playerId: $player->playerId,
                name: $this->translator->trans('secret_puzzler_name') . ' ' . PlayerDisplayName::code($player->code),
                avatar: null,
                country: null,
                isHidden: true,
            );
        }

        return $this->named($player);
    }

    /**
     * A message about an offer: the seller and who it is reserved for act in public, a private profile hides nothing there.
     */
    public function ofOffer(PlayerProfile $player): MessageRecipient
    {
        return $this->named($player);
    }

    private function named(PlayerProfile $player): MessageRecipient
    {
        return new MessageRecipient(
            playerId: $player->playerId,
            name: PlayerDisplayName::of($player->playerName, $player->code),
            avatar: $player->avatar,
            country: $player->country,
            isHidden: false,
        );
    }
}
