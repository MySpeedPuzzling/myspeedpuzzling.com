<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Symfony\Component\HttpFoundation\Request;

/**
 * The switches of a posted settings form that share a name (`categories[<kind>]`, `lock_screen[<switch>]`). Changed is what the
 * player flipped, never one the form did not show: missing from the post must not read as "switched off". The script names the
 * switches, a form sent without it is compared with what is stored.
 */
final class PostedSwitches
{
    /**
     * @param list<string> $shown the ones the posted form had
     * @param array<string, bool> $stored
     * @return array<string, bool> only what changed
     */
    public static function changed(Request $request, string $group, array $shown, array $stored): array
    {
        $chosen = $request->request->all()[$group] ?? [];
        $named = SettingsAutosave::changedNames($request);
        $changed = [];

        foreach ($shown as $name) {
            $on = is_array($chosen) && ($chosen[$name] ?? null) === '1';
            $isChanged = $named !== null
                ? in_array("{$group}[{$name}]", $named, true)
                : $on !== $stored[$name];

            if ($isChanged) {
                $changed[$name] = $on;
            }
        }

        return $changed;
    }
}
