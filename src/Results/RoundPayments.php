<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * Which payment of a person pays for which of their places (docs/features/competitions-management/registration.md
 * "Payments"). The one place that says who still owes what - the sheet, the card, the check-in, the export and the e-mails
 * all read it, through GetRoundRegistrations.
 *
 * A payment never moves. It pays for the round it was noted for while they have a place there. Without that place it pays
 * for one other place of theirs that has no payment of its own: the first payment for the place they got first. What is
 * left over is paid ahead - for the next place they get.
 *
 * A pair or team registered as a whole is paid once, by its own payment (RegisteredTeam). A place in one is never paid by a
 * payment for another round; what somebody paid for this very round before they were in the team stays there with them.
 */
readonly final class RoundPayments
{
    private function __construct(
        /** @var array<string, RoundPayment> round id => what pays for the place */
        public array $ofPlaces,
        /** @var list<RoundPayment> */
        public array $ahead,
    ) {
    }

    /**
     * @param list<string> $placeRoundIds rounds they have a place in, the one they got first first
     * @param list<RoundPayment> $payments the first one first
     * @param list<string> $wholeTeamRoundIds rounds they have a place in with a pair or team registered as a whole
     */
    public static function of(array $placeRoundIds, array $payments, array $wholeTeamRoundIds = []): self
    {
        $ofPlaces = [];
        $free = [];

        foreach ($payments as $payment) {
            if ($payment->roundId !== null && in_array($payment->roundId, [...$placeRoundIds, ...$wholeTeamRoundIds], true)) {
                $ofPlaces[$payment->roundId] = $payment;
            } else {
                $free[] = $payment;
            }
        }

        foreach ($placeRoundIds as $roundId) {
            if (isset($ofPlaces[$roundId])) {
                continue;
            }

            $payment = array_shift($free);

            if ($payment === null) {
                break;
            }

            $ofPlaces[$roundId] = $payment;
        }

        return new self($ofPlaces, $free);
    }
}
