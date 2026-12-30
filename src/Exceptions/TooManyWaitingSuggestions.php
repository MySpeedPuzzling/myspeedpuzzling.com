<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PuzzleChangeRequest;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * One person has MAX suggestions waiting for the puzzle - more would only fill the moderators' queue. Who decides about
 * suggestions, an admin or a moderator, has no limit.
 */
final class TooManyWaitingSuggestions extends ConflictHttpException
{
    public const int MAX = 5;

    /**
     * @param int $room How many more may wait - not enough for what was sent, so nothing of it was filed
     */
    public function __construct(
        readonly public int $room = 0,
    ) {
        parent::__construct(sprintf('%d suggestions of this player wait for review on this puzzle already', self::MAX - $room));
    }

    /**
     * @param list<PuzzleChangeRequest> $pending the puzzle's pending change requests
     */
    public static function hasRoomFor(Player $player, array $pending): bool
    {
        return self::room($player, $pending) > 0;
    }

    /**
     * @param list<PuzzleChangeRequest> $pending the puzzle's pending change requests
     *
     * @throws self
     */
    public static function assertRoomFor(Player $player, array $pending, int $suggestions = 1): void
    {
        $room = self::room($player, $pending);

        if ($room < $suggestions) {
            throw new self($room);
        }
    }

    /**
     * @param list<PuzzleChangeRequest> $pending
     */
    private static function room(Player $player, array $pending): int
    {
        if ($player->isAdmin || $player->isModerator()) {
            return self::MAX;
        }

        return max(0, self::MAX - count(array_filter(
            $pending,
            static fn (PuzzleChangeRequest $request): bool => $request->isFromPlayer() && $request->reporter->id->equals($player->id),
        )));
    }
}
