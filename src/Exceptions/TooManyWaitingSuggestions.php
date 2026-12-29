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

    public function __construct()
    {
        parent::__construct(sprintf('%d suggestions of this player wait for review on this puzzle already', self::MAX));
    }

    /**
     * @param list<PuzzleChangeRequest> $pending the puzzle's pending change requests
     */
    public static function hasRoomFor(Player $player, array $pending): bool
    {
        if ($player->isAdmin || $player->isModerator()) {
            return true;
        }

        return count(array_filter(
            $pending,
            static fn (PuzzleChangeRequest $request): bool => $request->isFromPlayer() && $request->reporter->id->equals($player->id),
        )) < self::MAX;
    }

    /**
     * @param list<PuzzleChangeRequest> $pending the puzzle's pending change requests
     *
     * @throws self
     */
    public static function assertRoomFor(Player $player, array $pending): void
    {
        if (self::hasRoomFor($player, $pending) === false) {
            throw new self();
        }
    }
}
