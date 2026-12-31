<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Entity\LiveCardToken;
use SpeedPuzzling\Web\Entity\PushDevice;
use SpeedPuzzling\Web\Results\RoundCardPhone;
use SpeedPuzzling\Web\Value\PushPlatform;
use SpeedPuzzling\Web\Value\RoundCardId;

/**
 * The phones of a round's card: iPhones by their tokens, Android, which has none, by the player's devices
 * (docs/features/mobile-apps/push-notifications.md "Lock screen cards")
 */
readonly final class GetRoundCardPhones
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param list<string> $playerIds who may have the card (GetRoundCard::people())
     * @return list<RoundCardPhone> also the iPhones that have the card of somebody who may not any more
     */
    public function of(string $roundId, array $playerIds): array
    {
        /** @var list<array{target_id: string, player_id: string, platform: string, app_version: null|string, only_starts: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT card.id AS target_id, card.player_id, 'ios' AS platform, NULL AS app_version, false AS only_starts
FROM live_card_token card
WHERE card.card_id = :cardId
UNION ALL
SELECT starts.id, starts.player_id, 'ios', NULL, true
FROM live_card_token starts
WHERE starts.card_id = :starts AND starts.player_id IN (:playerIds)
    AND NOT EXISTS (
        SELECT 1 FROM live_card_token card WHERE card.installation_id = starts.installation_id AND card.card_id = :cardId
    )
UNION ALL
SELECT push_device.id, push_device.player_id, 'android', push_device.app_version, false
FROM push_device
WHERE push_device.platform = 'android' AND push_device.player_id IN (:playerIds)
ORDER BY platform, target_id
SQL,
            ['cardId' => RoundCardId::of($roundId), 'starts' => LiveCardToken::STARTS_CARDS, 'playerIds' => $playerIds !== [] ? $playerIds : [null]],
            ['playerIds' => ArrayParameterType::STRING],
        );

        $phones = [];

        foreach ($rows as $row) {
            if ($row['app_version'] === null || PushDevice::isVersionWithLiveCards($row['app_version'])) {
                $phones[] = new RoundCardPhone(PushPlatform::from($row['platform']), $row['target_id'], strtolower($row['player_id']), $row['only_starts']);
            }
        }

        return $phones;
    }

    /**
     * Of these phones (push_device ids): the ones on which the card says "Your round starts soon" itself, so the ordinary push
     * about it would be a second alert. Not whether the card is there already - it may come between two questions.
     *
     * @param list<string> $deviceIds
     * @return list<string>
     */
    public function remindedByCard(array $deviceIds): array
    {
        if ($deviceIds === []) {
            return [];
        }

        /** @var list<string> */
        return $this->database->fetchFirstColumn(
            <<<SQL
SELECT push_device.id
FROM push_device
INNER JOIN live_card_token ON live_card_token.installation_id = push_device.installation_id
    AND live_card_token.player_id = push_device.player_id AND live_card_token.card_id = :starts
WHERE push_device.id IN (:deviceIds)
SQL,
            ['starts' => LiveCardToken::STARTS_CARDS, 'deviceIds' => $deviceIds],
            ['deviceIds' => ArrayParameterType::STRING],
        );
    }
}
