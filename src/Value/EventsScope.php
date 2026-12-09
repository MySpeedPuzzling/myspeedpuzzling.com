<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Where the events page looks (docs/features/events-page/README.md, "Scope"): everywhere, online, one country, or one
 * US state (docs/features/us-states.md). Online occurrences count under Online only, never under a country - an online
 * series whose country is Canada is not in the Canada view. A state's key is `<country>-<state>` (`us-wi`): a country
 * scope matches its own key and every key under it, a state scope its own key only (`scopeMatches()` in
 * assets/events_index.js keeps the same rule).
 */
readonly final class EventsScope
{
    private const string EVERYWHERE = 'all';
    private const string ONLINE = 'online';

    private function __construct(
        private string $key,
        private null|CountryCode $country,
        private null|UsState $state = null,
    ) {
    }

    public static function everywhere(): self
    {
        return new self(self::EVERYWHERE, null);
    }

    public static function online(): self
    {
        return new self(self::ONLINE, null);
    }

    public static function country(CountryCode $country, null|UsState $state = null): self
    {
        $state = UsState::forCountry($country->name, $state?->value);

        return new self(self::countryKey($country, $state), $country, $state);
    }

    /**
     * `?country=cz` (or a state, `?country=us-wi`) and `?onlineOnly=1` from the URL - onlineOnly wins, an unknown
     * country means everywhere, an unknown state the whole country.
     */
    public static function fromQuery(mixed $country, mixed $onlineOnly): self
    {
        if ($onlineOnly === '1' || $onlineOnly === 'true' || $onlineOnly === true || $onlineOnly === 1) {
            return self::online();
        }

        if (is_string($country) && $country !== '') {
            $parts = explode('-', $country, 2);
            $code = CountryCode::fromCode($parts[0]);

            if ($code !== null) {
                return self::country($code, isset($parts[1]) ? UsState::forCountry($code->name, $parts[1]) : null);
            }
        }

        return self::everywhere();
    }

    /**
     * The scope key of an occurrence or a series line - what matches() compares (the `sc` of the index, `data-ev-scope`).
     */
    public static function keyOf(bool $isOnline, null|CountryCode $country, null|UsState $state = null): string
    {
        if ($isOnline) {
            return self::ONLINE;
        }

        if ($country === null) {
            return '';
        }

        return self::countryKey($country, UsState::forCountry($country->name, $state?->value));
    }

    public function matches(bool $isOnline, null|CountryCode $country, null|UsState $state = null): bool
    {
        if ($this->key === self::EVERYWHERE) {
            return true;
        }

        if ($this->key === self::ONLINE) {
            return $isOnline;
        }

        if ($isOnline || $country !== $this->country) {
            return false;
        }

        return $this->state === null || $state === $this->state;
    }

    /**
     * `all` / `online` / a lowercase country code / `us-wi`
     */
    public function key(): string
    {
        return $this->key;
    }

    /**
     * @return array<string, string>
     */
    public function toQuery(): array
    {
        if ($this->key === self::ONLINE) {
            return ['onlineOnly' => '1'];
        }

        if ($this->country !== null) {
            return ['country' => $this->key];
        }

        return [];
    }

    public function isEverywhere(): bool
    {
        return $this->key === self::EVERYWHERE;
    }

    public function isOnline(): bool
    {
        return $this->key === self::ONLINE;
    }

    public function countryCode(): null|CountryCode
    {
        return $this->country;
    }

    public function state(): null|UsState
    {
        return $this->state;
    }

    /**
     * Whether an index entry's scope key (its `sc`) belongs to this scope - the same rule as `scopeMatches()` in
     * assets/events_index.js: a country scope takes its states' keys too
     */
    public function matchesKey(null|string $scopeKey): bool
    {
        $scopeKey ??= '';

        if ($this->key === self::EVERYWHERE || $scopeKey === $this->key) {
            return true;
        }

        return $this->country !== null && $this->state === null && str_starts_with($scopeKey, $this->key . '-');
    }

    /**
     * Whether the US state chips show: in the US view and in each of its states
     */
    public function showsStatesOf(CountryCode $country): bool
    {
        return $this->country === $country;
    }

    private static function countryKey(CountryCode $country, null|UsState $state): string
    {
        return $state === null ? $country->name : $country->name . '-' . $state->urlCode();
    }
}
