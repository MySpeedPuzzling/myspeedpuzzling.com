<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What becomes of somebody's rounds when they take over another name of the event (docs/features/competitions-management/
 * participant-linking.md "Rounds when somebody takes over another name")
 */
readonly final class RoundsUnderAnotherName
{
    public function __construct(
        /** @var list<RoundUnderAnotherName> still ahead, by start: the pages name them, the handler gives back exactly these */
        public array $givenBack = [],
        /** @var list<RoundUnderAnotherName> begun: the place goes along, unless the new name has one in the round */
        public array $goingAlong = [],
    ) {
    }

    /**
     * What the page told and the form sends back
     *
     * @return list<string>
     */
    public function givenBackRoundIds(): array
    {
        return self::sorted(array_map(static fn (RoundUnderAnotherName $round): string => $round->roundId, $this->givenBack));
    }

    /**
     * @param null|list<string> $told null = the page said nothing of rounds (one from before, or not a page at all)
     */
    public function isWhatWasTold(null|array $told): bool
    {
        return $told === null || self::sorted($told) === $this->givenBackRoundIds();
    }

    public function othersKeepTheirSpot(): bool
    {
        return array_any($this->givenBack, static fn (RoundUnderAnotherName $round): bool => $round->isWithOthers);
    }

    /**
     * A link made from a name while the round runs sends no time (TimeProposalOwnership)
     *
     * @return list<RoundUnderAnotherName>
     */
    public function leftToTheReferee(): array
    {
        return array_values(array_filter($this->goingAlong, static fn (RoundUnderAnotherName $round): bool => $round->isRunningWithoutTheirTime));
    }

    /**
     * @param list<string> $roundIds
     *
     * @return list<string>
     */
    private static function sorted(array $roundIds): array
    {
        $roundIds = array_values(array_unique(array_map(strtolower(...), $roundIds)));
        sort($roundIds);

        return $roundIds;
    }
}
