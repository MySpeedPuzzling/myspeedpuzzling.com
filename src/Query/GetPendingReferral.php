<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\PendingReferral;
use SpeedPuzzling\Web\Results\PendingReferralAffiliate;

/**
 * Who a player's own account remembers as the one who sent them - shown to that player only, whoever it is: they came
 * with that person's link or typed their code (docs/features/referral-program.md)
 */
readonly final class GetPendingReferral
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    public function ofPlayer(string $playerId): null|PendingReferralAffiliate
    {
        /** @var false|array{id: string, code: string, name: null|string} $row */
        $row = $this->database->fetchAssociative(<<<SQL
SELECT affiliate.id, affiliate.code, affiliate.name
FROM pending_referral
INNER JOIN player affiliate ON affiliate.id = pending_referral.affiliate_player_id
WHERE pending_referral.player_id = :playerId
    AND pending_referral.remembered_at > :since
    AND affiliate.referral_program_joined_at IS NOT NULL
    AND affiliate.referral_program_suspended = false
SQL, [
            'playerId' => $playerId,
            'since' => $this->clock->now()->modify('-' . PendingReferral::LIFETIME_DAYS . ' days')->format('Y-m-d H:i:s'),
        ]);

        return $row === false ? null : new PendingReferralAffiliate($row['id'], $row['code'], $row['name']);
    }
}
