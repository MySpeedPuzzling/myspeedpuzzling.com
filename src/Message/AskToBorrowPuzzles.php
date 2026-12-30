<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\BorrowRequestLock;

/**
 * One "Send" of the ask-to-borrow sheet (docs/features/wishlist-availability.md): a borrow request to every owner, for
 * the puzzles assigned to them. The send id makes it idempotent - a resent form asks nobody twice. Answers a
 * BorrowAskOutcome.
 */
readonly final class AskToBorrowPuzzles implements SerializedByLock
{
    public const int MAX_OWNERS = 10;
    public const int MAX_PUZZLES = 30;

    /**
     * @param array<string, list<string>> $puzzlesByOwner owner id => puzzle ids
     * @param array<string, null|string> $notes owner id => an optional note to them
     * @param array<string, list<string>> $puzzlesByOrganization organization id => puzzle ids: asking a club to lend
     *        (docs/features/collections/organization-collections.md O14); organizations and owners count together
     *        against MAX_OWNERS
     * @param array<string, null|string> $organizationNotes organization id => an optional note to its team
     * @param array<string, string> $collections puzzle id => the club's collection it is asked from (O25); one that the
     *        club or the asker does not have it in is left out, the ask goes to the club all the same
     * @param list<string> $librariansReadFrom the collections the asker was told about that their librarians read the request
     *        too (O30); of any other the team alone reads it
     */
    public function __construct(
        public string $sendId,
        public string $askerId,
        public array $puzzlesByOwner,
        public array $notes = [],
        public array $puzzlesByOrganization = [],
        public array $organizationNotes = [],
        public array $collections = [],
        public array $librariansReadFrom = [],
    ) {
    }

    public function lockKey(): string
    {
        return BorrowRequestLock::askerKey($this->askerId);
    }
}
