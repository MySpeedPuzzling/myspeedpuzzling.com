<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\Conversation;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Query\HasExistingConversation;
use SpeedPuzzling\Web\Results\MessageRecipient;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * How the "New message" page and window and the page of a conversation show the player who is written to
 * (docs/features/private-profile-allow-list.md). The list of conversations keeps the same rule in GetConversations::forPlayer().
 */
readonly final class MessageRecipients
{
    public function __construct(
        private HasExistingConversation $hasExistingConversation,
        private PrivateProfileAccess $privateProfileAccess,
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
            return $this->hidden($player->playerId, $player->code);
        }

        return $this->named($player);
    }

    /**
     * The other player of a conversation: the same rule, so a request they never answered does not name them. About an offer
     * (a sold one keeps its puzzle only) they are always named.
     */
    public function ofConversation(Conversation $conversation, Player $other, string $viewerId): MessageRecipient
    {
        $playerId = $other->id->toString();

        if (
            $conversation->sellSwapListItem === null
            && $conversation->puzzle === null
            && $other->isPrivate
            && $this->privateProfileAccess->isRevealed($playerId) === false
            && $this->hasExistingConversation->withPartOf($playerId, $viewerId) === false
        ) {
            return $this->hidden($playerId, $other->code);
        }

        return new MessageRecipient(
            playerId: $playerId,
            name: PlayerDisplayName::of($other->name, $other->code),
            avatar: $other->avatar,
            country: $other->country,
            isHidden: false,
        );
    }

    /**
     * A message about an offer: the seller and who it is reserved for act in public, a private profile hides nothing there.
     */
    public function ofOffer(PlayerProfile $player): MessageRecipient
    {
        return $this->named($player);
    }

    private function hidden(string $playerId, string $code): MessageRecipient
    {
        return new MessageRecipient(
            playerId: $playerId,
            name: $this->translator->trans('secret_puzzler_name') . ' ' . PlayerDisplayName::code($code),
            avatar: null,
            country: null,
            isHidden: true,
        );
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
