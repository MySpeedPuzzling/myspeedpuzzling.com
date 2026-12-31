<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Results\PlayerProfile;
use Symfony\Component\HttpFoundation\Request;

/**
 * What narrows the times of one puzzle. The page (Component\PuzzleTimes) and the rows a tap adds (PuzzleTimesRowsController)
 * read it here, so both show the same list. The words are the ones of the page's address.
 */
final readonly class PuzzleTimesFilter
{
    public function __construct(
        public bool $onlyFirstTries = false,
        public bool $onlyUnboxed = false,
        public bool $onlyFavoritePlayers = false,
        public bool $onlyMyTeams = false,
        public null|CountryCode $country = null,
    ) {
    }

    public static function fromRequest(Request $request, null|PlayerProfile $viewer): self
    {
        $country = $request->query->getString('country');

        return new self(
            onlyFirstTries: $request->query->getBoolean('first_try'),
            onlyUnboxed: $request->query->getBoolean('unboxed'),
            onlyFavoritePlayers: $request->query->getBoolean('favorites'),
            onlyMyTeams: $request->query->getBoolean('mine'),
            country: $country === '' ? null : CountryCode::fromCode($country),
        )->allowedFor($viewer);
    }

    /**
     * An address can be typed or sent: the members' filters are dropped for everybody else, "mine" for a guest
     */
    public function allowedFor(null|PlayerProfile $viewer): self
    {
        $isMember = $viewer !== null && $viewer->activeMembership;

        return new self(
            onlyFirstTries: $isMember && $this->onlyFirstTries,
            onlyUnboxed: $isMember && $this->onlyUnboxed,
            onlyFavoritePlayers: $isMember && $this->onlyFavoritePlayers,
            onlyMyTeams: $viewer !== null && $this->onlyMyTeams,
            country: $isMember ? $this->country : null,
        );
    }

    /**
     * @return array<string, int|string> only what is on
     */
    public function params(): array
    {
        return array_filter([
            'first_try' => $this->onlyFirstTries ? 1 : 0,
            'unboxed' => $this->onlyUnboxed ? 1 : 0,
            'favorites' => $this->onlyFavoritePlayers ? 1 : 0,
            'mine' => $this->onlyMyTeams ? 1 : 0,
            'country' => $this->country->name ?? '',
        ], static fn (int|string $value): bool => $value !== 0 && $value !== '');
    }

    /**
     * The list in one word: rows opened belong to it, another one starts from its top
     */
    public function listKey(string $category): string
    {
        return implode('|', [
            $category,
            $this->onlyFirstTries ? 'first-tries' : '',
            $this->onlyUnboxed ? 'unboxed' : '',
            $this->onlyFavoritePlayers ? 'favorites' : '',
            $this->onlyMyTeams ? 'my-teams' : '',
            $this->country->name ?? '',
        ]);
    }
}
