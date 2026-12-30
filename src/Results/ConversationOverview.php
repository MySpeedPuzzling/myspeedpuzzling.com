<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\ConversationStatus;

readonly final class ConversationOverview
{
    public function __construct(
        public string $conversationId,
        public string $otherPlayerName,
        public string $otherPlayerCode,
        public string $otherPlayerId,
        public null|string $otherPlayerAvatar,
        public null|string $otherPlayerCountry,
        public null|string $lastMessagePreview,
        public null|DateTimeImmutable $lastMessageAt,
        public int $unreadCount,
        public ConversationStatus $status,
        public null|string $puzzleName = null,
        public null|string $puzzleId = null,
        public null|string $sellSwapListItemId = null,
        public null|string $puzzleImage = null,
        public null|float $puzzleImageRatio = null,
        /** A competition keeps the picture secret: the puzzle is named, nothing shows it or leads to it */
        public bool $puzzleImageHidden = false,
        public null|string $listingType = null,
        public null|float $listingPrice = null,
        /** The seller's, only the requests load it (they show the price) */
        public null|string $listingCurrency = null,
        public bool $lastMessageSentByMe = false,
        public null|string $lastMessageSystemType = null,
        /** Hidden from the viewer: the name is only "#CODE", without picture and country (GetConversations::forPlayer()) */
        public bool $isOtherPlayerHidden = false,
        /** The puzzle itself is kept secret from the viewer: neither named nor led to, only that there is one */
        public bool $isPuzzleSecret = false,
    ) {
    }

    public function isAboutPuzzle(): bool
    {
        return $this->puzzleName !== null || $this->isPuzzleSecret;
    }
}
