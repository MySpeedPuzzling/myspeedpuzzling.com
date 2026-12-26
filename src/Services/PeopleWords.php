<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzlingTeamNotFound;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetPuzzlingTeamDetail;
use SpeedPuzzling\Web\Value\ComparisonSubjectRef;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * How a person on one of the player's own lists is named, and what the message says when they leave it or come back
 * (docs/features/undo.md "People"). The rows (Twig `person_on_list()`) and the message ask the same function, so a private player
 * is "Hidden Puzzler #CODE" in both. A null name = they were not on the list, any id may have been sent: nobody is named.
 */
readonly final class PeopleWords
{
    /** With the longest names a message stays within five lines on the smallest phone. A Japanese letter counts as two */
    private const int NAME_UP_TO = 60;

    public function __construct(
        private TranslatorInterface $translator,
        private GetPlayerProfile $getPlayerProfile,
        private GetPuzzlingTeamDetail $getPuzzlingTeamDetail,
    ) {
    }

    /**
     * @param bool $isPrivate private to the player who looks (PrivateProfileAccess)
     */
    public function onList(null|string $name, string $code, bool $isPrivate): string
    {
        return $isPrivate
            ? $this->translator->trans('secret_puzzler_name') . ' ' . PlayerDisplayName::code($code)
            : PlayerDisplayName::of($name, $code);
    }

    /**
     * Somebody whose row is not at hand (the player header). Null = there is no such player.
     */
    public function ofPlayer(string $playerId, string $viewerId): null|string
    {
        try {
            $player = $this->getPlayerProfile->byId($playerId);
        } catch (PlayerNotFound) {
            return null;
        }

        return $this->onList($player->playerName, $player->code, $player->isPrivate && $player->playerId !== $viewerId);
    }

    /**
     * A player or a pair/team of the comparison (the player header, the team's page). Null = the player themselves, somebody hidden
     * from them, or a team without a name: the message names nobody.
     */
    public function ofSubject(ComparisonSubjectRef $ref, string $viewerId): null|string
    {
        try {
            if ($ref->isPlayer() === false) {
                $name = trim((string) $this->getPuzzlingTeamDetail->byId($ref->id, $viewerId)->name);

                return $name === '' ? null : $name;
            }

            $player = $this->getPlayerProfile->byId($ref->id);
        } catch (PlayerNotFound | PuzzlingTeamNotFound) {
            return null;
        }

        return $player->isPrivate || $player->playerId === $viewerId ? null : PlayerDisplayName::of($player->playerName, $player->code);
    }

    public function leftList(null|string $name): string
    {
        return $this->said('removal.person.left_list', $name, 'removal.person.left_list_unnamed');
    }

    public function backOnList(null|string $name): string
    {
        return $this->said('removal.person.back_on_list', $name, 'removal.person.back_unnamed');
    }

    public function leftFavorites(null|string $name): string
    {
        return $this->said('removal.person.left_favorites', $name, 'flashes.puzzler_removed_from_favorites');
    }

    public function backInFavorites(null|string $name): string
    {
        return $this->said('removal.person.back_in_favorites', $name, 'removal.person.back_unnamed');
    }

    public function leftComparison(null|string $name): string
    {
        return $this->said('removal.person.left_comparison', $name, 'comparison_entry.flash.removed');
    }

    public function backInComparison(null|string $name): string
    {
        return $this->said('removal.person.back_in_comparison', $name, 'removal.person.back_unnamed');
    }

    public function comparisonCleared(): string
    {
        return $this->translator->trans('removal.person.comparison_cleared');
    }

    public function allBackInComparison(): string
    {
        return $this->translator->trans('removal.person.all_back_in_comparison');
    }

    private function said(string $key, null|string $name, string $unnamed): string
    {
        if ($name === null) {
            return $this->translator->trans($unnamed);
        }

        return $this->translator->trans($key, [
            '%name%' => mb_strwidth($name) <= self::NAME_UP_TO ? $name : rtrim(mb_strimwidth($name, 0, self::NAME_UP_TO - 1)) . '…',
        ]);
    }
}
