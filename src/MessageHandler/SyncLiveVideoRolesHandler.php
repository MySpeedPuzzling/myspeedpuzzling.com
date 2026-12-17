<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Message\SyncLiveVideoRoles;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoRoles;
use SpeedPuzzling\Web\Services\LiveVideo\RealtimeKitApi;
use SpeedPuzzling\Web\Value\LiveVideoRole;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @return array<string, string> role → `created` | `updated` (or `would create` / `would update` in a dry run)
 *
 * @throws RealtimeKitRequestFailed
 */
#[AsMessageHandler]
readonly final class SyncLiveVideoRolesHandler
{
    public function __construct(
        private RealtimeKitApi $realtimeKitApi,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function __invoke(SyncLiveVideoRoles $message): array
    {
        $existing = $this->realtimeKitApi->presets();
        $report = [];

        foreach (LiveVideoRole::cases() as $role) {
            $definition = LiveVideoRoles::definition($role);
            $presetId = $existing[$role->value] ?? null;

            if ($message->dryRun) {
                $report[$role->value] = $presetId === null ? 'would create' : 'would update';

                continue;
            }

            if ($presetId === null) {
                $this->realtimeKitApi->createPreset($definition);
                $report[$role->value] = 'created';
            } else {
                $this->realtimeKitApi->updatePreset($presetId, $definition);
                $report[$role->value] = 'updated';
            }
        }

        return $report;
    }
}
