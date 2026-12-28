<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Results\PlayerProfile;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Back to the add form finds what was typed (assets/form_set_aside.js, `.claude/rules/features/add-form.md`): the filled
 * form is set aside in the browser and takes the place of the fresh one only when both carry this mark - the same player,
 * membership, language and release. Switched off (ADD_FORM_KEEPS_TYPED=0) the form has no mark and is never set aside.
 */
readonly final class AddFormSetAside
{
    public function __construct(
        #[Autowire(param: 'addFormKeepsTyped')]
        private bool $enabled,
        #[Autowire('%env(default::SENTRY_RELEASE)%')]
        private null|string $release,
    ) {
    }

    public function markFor(PlayerProfile $player, string $locale): null|string
    {
        if ($this->enabled === false) {
            return null;
        }

        return hash('xxh128', implode('|', [$player->playerId, $player->activeMembership ? 'member' : '', $locale, $this->release ?? '']));
    }
}
