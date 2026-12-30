<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OrganizationCollections;

use SpeedPuzzling\Web\Value\ClubLoanAsItWas;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * The loans somebody has just recorded as returned, for the Undo in their rows (docs/features/undo.md). Several at a time: a row
 * keeps its Undo while the next one is recorded.
 */
final class ReturnedClubLoans
{
    private const string SESSION_KEY = 'returned_club_loans';
    /** A club evening's worth; the oldest makes room */
    private const int MOST = 50;

    public static function remember(SessionInterface $session, ClubLoanAsItWas $loan): void
    {
        $loans = self::all($session);
        unset($loans[$loan->loanId]);
        $loans[$loan->loanId] = $loan;
        $session->set(self::SESSION_KEY, array_slice($loans, -self::MOST, preserve_keys: true));
    }

    /**
     * Only what this player recorded: somebody else may have signed in since
     */
    public static function find(SessionInterface $session, string $loanId, string $playerId): null|ClubLoanAsItWas
    {
        $loan = self::all($session)[strtolower($loanId)] ?? null;

        return $loan?->returnedById === strtolower($playerId) ? $loan : null;
    }

    public static function forget(SessionInterface $session, string $loanId): void
    {
        $loans = self::all($session);
        unset($loans[strtolower($loanId)]);
        $session->set(self::SESSION_KEY, $loans);
    }

    /**
     * @return array<string, ClubLoanAsItWas>
     */
    private static function all(SessionInterface $session): array
    {
        $kept = $session->get(self::SESSION_KEY);
        $loans = [];

        foreach (is_array($kept) ? $kept : [] as $loan) {
            if ($loan instanceof ClubLoanAsItWas) {
                $loans[$loan->loanId] = $loan;
            }
        }

        return $loans;
    }
}
