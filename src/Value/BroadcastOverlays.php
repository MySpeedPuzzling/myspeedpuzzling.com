<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What the Broadcast's director chose beside the scene (venue-parts.md §3 "As built: B"), kept in the broadcast row's
 * `overlays` (jsonb, OnlineStage):
 * - the overlays the program page draws as HTML over the picture, never into a video: `name` (a pill with the name of
 *   whoever speaks), `clock` (the round's clock), `results` (a strip of the live results), `logo` (the event's logo),
 *   `soon` (a "Starting soon" card). A key never stored = its default (DEFAULTS);
 * - `hidden`: the Stage's hosts and guests the director keeps out of the Broadcast ("Hide from the broadcast") - typed
 *   references (StageSource) with **ids of ours** (a host's player id, a guest's participant id). They never leave the
 *   server: answer() is all a page gets (OnlineStageView), pinned by BroadcastOverlaysTest.
 */
final readonly class BroadcastOverlays
{
    public const array NAMES = ['name', 'clock', 'results', 'logo', 'soon'];
    public const array DEFAULTS = ['name' => true, 'clock' => false, 'results' => false, 'logo' => true, 'soon' => false];
    private const string HIDDEN = 'hidden';

    /**
     * @param array<string, bool> $shown every name of NAMES
     * @param list<StageSource> $hidden
     */
    private function __construct(
        public array $shown,
        public array $hidden,
    ) {
    }

    /**
     * @param array<mixed> $stored the row's `overlays` - anything unknown is skipped, never an error
     */
    public static function fromStored(array $stored): self
    {
        $shown = [];

        foreach (self::DEFAULTS as $name => $default) {
            $shown[$name] = is_bool($stored[$name] ?? null) ? $stored[$name] : $default;
        }

        return new self($shown, StageSource::listFrom($stored[self::HIDDEN] ?? []));
    }

    public static function isName(string $name): bool
    {
        return in_array($name, self::NAMES, true);
    }

    public function isOn(string $name): bool
    {
        return ($this->shown[$name] ?? false) === true;
    }

    public function with(string $name, bool $on): self
    {
        if (!self::isName($name)) {
            return $this;
        }

        return new self([...$this->shown, $name => $on], $this->hidden);
    }

    public function hiding(StageSource $source, bool $hidden): self
    {
        $others = array_values(array_filter($this->hidden, static fn (StageSource $one): bool => !$one->equals($source)));

        return new self($this->shown, $hidden ? [...$others, $source] : $others);
    }

    public function isHidden(StageSource $source): bool
    {
        foreach ($this->hidden as $one) {
            if ($one->equals($source)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function toStored(): array
    {
        return [...$this->shown, self::HIDDEN => array_map(static fn (StageSource $source): array => $source->toArray(), $this->hidden)];
    }

    /**
     * What a page gets: the overlays alone - never whom the director hid (ids of ours)
     *
     * @return array<string, bool>
     */
    public function answer(): array
    {
        return $this->shown;
    }
}
