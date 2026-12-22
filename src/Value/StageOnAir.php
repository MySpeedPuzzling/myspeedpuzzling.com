<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What the stage shows now, from what the hosts chose and who is really there (docs/features/online-competitions/
 * venue-parts.md §3 "Rules and edge cases") - computed at every read, never stored, so a host coming back takes their
 * place again without a click:
 *
 * - **Off air** (`live` false): no host's camera, screen or voice - slides, results and "We'll be right back" go on; the
 *   Host scene shows nothing (`scene` null = the stage is empty, pages hide it).
 * - **The fall-back**: the hosts on air in their order, each only while their stage page beat within
 *   StagePresence::GONE_AFTER_MS with the camera or the microphone on (camera off = their initials on the phones); the
 *   first of them speaks. A host whose page went away (StagePresence `away`: a reload) keeps the place for the grace,
 *   behind the hosts on air who are really there - so a reload never shows the break, and another host's camera is the
 *   one shown meanwhile. Nobody of them there: the next host with a camera whose page is open; nobody at all: "We'll
 *   be right back" (`Break`) with the event's logo. Slides stay.
 * - **The screen**: shown while its host's page is there and says it shares.
 * - **Presentation**: the screen, else the slide, big; neither = the Host scene's rule.
 * - **Live**: always shown, like Results - with the hosts' cameras while on air.
 */
final readonly class StageOnAir
{
    /**
     * @param list<StageSource> $cameras  on camera now, the speaker first
     */
    public function __construct(
        public null|StageScene $scene,
        public null|StageSource $speaker,
        public array $cameras,
        public null|StageSource $screen,
        public bool $fallback,
    ) {
    }

    /**
     * @param list<StageSource> $onAir
     * @param array<string, array{seenMs: int, camera: bool, microphone?: bool, screen: bool, away?: bool, ...}> $present player id => their stage page (StagePresence)
     */
    public static function of(StageScene $scene, bool $live, bool $hasSlide, array $onAir, null|StageSource $screen, array $present): self
    {
        $here = static fn (StageSource $source, string $what): bool => $source->kind === StageSourceKind::Host
            && ($present[$source->id][$what] ?? false) === true;
        $onStage = static fn (StageSource $source): bool => $here($source, 'camera') || $here($source, 'microphone');
        $isAway = static fn (StageSource $source): bool => $here($source, 'away');

        $shownHosts = $live ? array_values(array_filter($onAir, $onStage)) : [];
        // The hosts really there first, in their order; the ones coming back after a reload behind them
        $cameras = [...array_values(array_filter($shownHosts, static fn (StageSource $source): bool => !$isAway($source))), ...array_values(array_filter($shownHosts, $isAway))];
        $fallback = false;

        if ($live && $cameras === []) {
            $candidates = $present;
            // A page there now before one coming back
            uasort($candidates, static fn (array $one, array $other): int => (int) ($one['away'] ?? false) <=> (int) ($other['away'] ?? false));

            foreach ($candidates as $playerId => $presence) {
                if ($presence['camera']) {
                    $cameras = [StageSource::host((string) $playerId)];

                    break;
                }
            }
        }

        $speaker = $cameras[0] ?? null;

        if ($live && $onAir !== [] && ($speaker === null || $speaker->equals($onAir[0]) === false)) {
            $fallback = true;
        }

        $shownScreen = $live && $screen !== null && $here($screen, 'screen') ? $screen : null;
        $hostScene = $speaker !== null ? StageScene::Host : ($live ? StageScene::Break : null);

        $shown = match ($scene) {
            StageScene::Host => $hostScene,
            StageScene::Presentation => $shownScreen !== null || $hasSlide ? StageScene::Presentation : $hostScene,
            StageScene::Results => StageScene::Results,
            StageScene::Break => StageScene::Break,
            // The results and the puzzle cameras go on without a host (off air, nobody there): the hosts' tiles only go
            StageScene::Live => StageScene::Live,
        };

        return new self($shown, $speaker, $cameras, $shown === StageScene::Presentation ? $shownScreen : null, $fallback);
    }
}
