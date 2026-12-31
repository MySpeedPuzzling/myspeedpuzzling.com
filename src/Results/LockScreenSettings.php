<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\LockScreenSwitch;

readonly final class LockScreenSettings
{
    /**
     * @param array<string, bool> $chosen LockScreenSwitch value => on; one missing here is at its default
     */
    public function __construct(
        private array $chosen = [],
    ) {
    }

    public function isOn(LockScreenSwitch $switch): bool
    {
        return $this->chosen[$switch->value] ?? $switch->enabledByDefault();
    }

    /**
     * @return array<string, bool> LockScreenSwitch value => on, every switch
     */
    public function all(): array
    {
        $all = [];

        foreach (LockScreenSwitch::cases() as $switch) {
            $all[$switch->value] = $this->isOn($switch);
        }

        return $all;
    }
}
