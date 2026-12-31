<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Message\EditPushSettings;
use SpeedPuzzling\Web\Query\GetPushTargets;
use SpeedPuzzling\Web\Value\PushCategory;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The phone's switches of a posted settings form (`categories[<kind>]`, push/_settings_macros.html.twig). Saved is what the
 * player flipped, never a kind the form did not show: missing from the post must not read as "switched off". The script
 * names the switches, a form sent without it is compared with what is stored.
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
        $chosen = $request->request->all()['categories'] ?? [];
        $named = SettingsAutosave::changedNames($request);
        $stored = $this->getPushTargets->settingsOf($playerId);
        $changed = [];

        foreach ($shown as $category) {
            $on = is_array($chosen) && ($chosen[$category->value] ?? null) === '1';
            $isChanged = $named !== null
                ? in_array("categories[{$category->value}]", $named, true)
                : $on !== $stored[$category->value];

            if ($isChanged) {
                $changed[$category->value] = $on;
            }
        }

        if ($changed !== []) {
            $this->messageBus->dispatch(new EditPushSettings($playerId, $changed));
        }
    }
}
