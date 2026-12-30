<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\IsOrganizationPubliclyVisible;

/**
 * Whom a player's loans name to anybody but that player (docs/features/collections/loan-names.md): a player the viewer may see,
 * and a club that is public. A name typed for somebody without an account is the owner's alone. Whoever is not named leaves the
 * same row behind as a borrower who deleted their account, so nothing tells why.
 */
readonly final class LoanNames
{
    /**
     * The club behind a loan, `lp` = lent_puzzle
     */
    public const string SQL_CLUB = '(SELECT o.name FROM organization o WHERE o.id = lp.organization_id AND ' . IsOrganizationPubliclyVisible::SQL_CONDITION . ')';

    public function __construct(
        private PrivateProfileAccess $privateProfileAccess,
        private HiddenPlayers $hiddenPlayers,
    ) {
    }

    /**
     * The note of a loan (`lp`): for the player whose list it is and for the other side of that loan, nobody else. Binds :viewerId
     * when it asks for the other side
     */
    public static function sqlNote(string $otherSide, bool $toThemselves, null|string $viewerId): string
    {
        return match (true) {
            $toThemselves => 'lp.notes',
            $viewerId === null => 'NULL::text',
            default => "CASE WHEN {$otherSide} = :viewerId THEN lp.notes END",
        };
    }

    /**
     * For the ON of the LEFT JOIN that brings the person (leading " AND"): somebody the viewer may not see is not joined at all, so
     * neither their id nor their picture comes along
     */
    public function sqlOnlyNamed(string $alias): string
    {
        return " AND {$this->privateProfileAccess->sqlIsPublic($alias)}{$this->hiddenPlayers->sqlExclude("{$alias}.id")}";
    }
}
