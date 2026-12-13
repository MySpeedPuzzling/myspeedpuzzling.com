<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Value\AuthAuditEventType;

/**
 * The user agent a sign-up was sent with, for the players without player.registered_from - the sign-in log keeps it for
 * 24 months. Only read by BackfillRegistrationDevicesHandler.
 */
readonly final class GetRegistrationUserAgents
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return array<string, string> player id => user agent
     */
    public function ofPlayersWithoutDevice(): array
    {
        /** @var array<string, string> $rows */
        $rows = $this->database->fetchAllKeyValue(
            <<<SQL
SELECT DISTINCT ON (player.id) player.id, auth_audit_log.user_agent
FROM auth_audit_log
JOIN user_account ON user_account.id = auth_audit_log.user_account_id
JOIN player ON player.user_id = user_account.user_id
WHERE auth_audit_log.event_type IN (:types)
    AND auth_audit_log.user_agent IS NOT NULL
    AND player.registered_from IS NULL
ORDER BY player.id, auth_audit_log.occurred_at
SQL,
            ['types' => [AuthAuditEventType::Registration->value, AuthAuditEventType::OauthRegistration->value]],
            ['types' => ArrayParameterType::STRING],
        );

        return $rows;
    }
}
