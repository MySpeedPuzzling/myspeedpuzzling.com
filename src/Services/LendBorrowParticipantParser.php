<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Exceptions\CannotLendToSelf;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\LendBorrowParticipant;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * The person on the other side of a lend: `#code` of a registered player, or
 * any other text as the name of somebody without an account. The one place for
 * that convention - the lend / borrow / pass forms and the multiscan tray share it.
 */
readonly final class LendBorrowParticipantParser
{
    public function __construct(
        private PlayerRepository $playerRepository,
    ) {
    }

    /**
     * The other side of a player's own lend, borrow or pass: never the player themselves.
     *
     * @throws PlayerNotFound
     * @throws CannotLendToSelf
     */
    public function parse(string $input, string $actingPlayerId): LendBorrowParticipant
    {
        $participant = $this->parseAnybody($input);

        if ($participant->playerId === $actingPlayerId) {
            throw new CannotLendToSelf();
        }

        return $participant;
    }

    /**
     * Who borrows from an organization (organization-collections.md O20): the lender is the club, so whoever records the
     * loan may be the borrower too.
     *
     * @throws PlayerNotFound
     */
    public function parseAnybody(string $input): LendBorrowParticipant
    {
        $cleaned = trim($input, "# \t\n\r\0");

        if (str_starts_with(trim($input), '#')) {
            $player = $this->playerRepository->getByCode($cleaned);

            return new LendBorrowParticipant($player->id->toString(), null, PlayerDisplayName::of($player->name, $player->code));
        }

        return new LendBorrowParticipant(null, $cleaned, $cleaned);
    }
}
