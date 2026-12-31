<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Message\EditPushSettings;
use SpeedPuzzling\Web\Query\GetPushTargets;
use SpeedPuzzling\Web\Value\PushCategory;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The phone's switches of a posted settings form (`categories[<kind>]`, push/_settings_macros.html.twig): saved is what the
 * player flipped (PostedSwitches)
 */
readonly final class PushSettingsForm
{
    public function __construct(
        private GetPushTargets $getPushTargets,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @param list<PushCategory> $shown the kinds the posted form had a switch for
     */
    public function save(string $playerId, Request $request, array $shown): void
    {
        $changed = PostedSwitches::changed(
            $request,
            'categories',
            array_map(static fn (PushCategory $category): string => $category->value, $shown),
            $this->getPushTargets->settingsOf($playerId),
        );

        if ($changed !== []) {
            $this->messageBus->dispatch(new EditPushSettings($playerId, $changed));
        }
    }
}
