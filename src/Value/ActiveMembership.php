<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * "This player is a member right now" in SQL, for a joined `membership m` - the rule of PlayerProfile::$activeMembership (a
 * running subscription, a paid or granted period that has not ended; ActiveMembershipTest keeps the two equal). The
 * statement brings `:now` from the clock.
 */
final class ActiveMembership
{
    public const string SQL = <<<SQL
  (
    (m.ends_at IS NULL AND m.billing_period_ends_at IS NOT NULL)
    OR GREATEST(
        COALESCE(m.ends_at, m.billing_period_ends_at, '1970-01-01'::timestamp),
        COALESCE(m.granted_until, '1970-01-01'::timestamp)
    ) > CAST(:now AS timestamp)
  )
SQL;
}
