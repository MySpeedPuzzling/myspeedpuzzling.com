<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\StageOnAir;
use SpeedPuzzling\Web\Value\StageScene;
use SpeedPuzzling\Web\Value\StageSource;
use SpeedPuzzling\Web\Value\StageSourceKind;

/**
 * What the stage shows now (venue-parts.md §3 "Rules and edge cases"), and its typed references ("Keep the door open"
 * rule 1): Off air shows no host, the fall-back takes the next host whose page is there with a camera, a shared screen
 * shows only while its host shares, and a reference of a kind this release does not know is skipped, never an error.
 */
final class StageOnAirTest extends TestCase
{
    private const string ANNA = '018d0000-0000-0000-0000-00000000000a';
    private const string BEN = '018d0000-0000-0000-0000-00000000000b';

    public function testTheFirstHostOnAirSpeaksAndAnotherTakesOverWhenTheyGo(): void
    {
        $onAir = [StageSource::host(self::ANNA), StageSource::host(self::BEN)];
        $both = [self::ANNA => self::here(), self::BEN => self::here()];

        $shown = StageOnAir::of(StageScene::Host, true, false, $onAir, null, $both);
        self::assertSame(StageScene::Host, $shown->scene);
        self::assertTrue($shown->speaker?->isHost(self::ANNA));
        self::assertCount(2, $shown->cameras);
        self::assertFalse($shown->fallback);

        // Anna's page went quiet: Ben speaks, said as a fall-back
        $shown = StageOnAir::of(StageScene::Host, true, false, $onAir, null, [self::BEN => self::here()]);
        self::assertTrue($shown->speaker?->isHost(self::BEN));
        self::assertTrue($shown->fallback);

        // Nobody on air is there, but another host's page is, with a camera
        $shown = StageOnAir::of(StageScene::Host, true, false, [StageSource::host(self::ANNA)], null, [self::BEN => self::here()]);
        self::assertTrue($shown->speaker?->isHost(self::BEN));
        self::assertTrue($shown->fallback);

        // Nobody at all: "We'll be right back"
        $shown = StageOnAir::of(StageScene::Host, true, false, $onAir, null, []);
        self::assertSame(StageScene::Break, $shown->scene);
        self::assertNull($shown->speaker);

        // A page there without its camera is no speaker
        $shown = StageOnAir::of(StageScene::Host, true, false, $onAir, null, [self::ANNA => self::here(camera: false)]);
        self::assertSame(StageScene::Break, $shown->scene);
    }

    public function testOffAirShowsNoHostButSlidesResultsAndBreaksGoOn(): void
    {
        $onAir = [StageSource::host(self::ANNA)];
        $present = [self::ANNA => self::here(screen: true)];

        $host = StageOnAir::of(StageScene::Host, false, true, $onAir, StageSource::host(self::ANNA), $present);
        self::assertNull($host->scene, 'off air the Host scene is an empty stage');
        self::assertSame([], $host->cameras);
        self::assertNull($host->speaker);
        self::assertNull($host->screen);

        $slide = StageOnAir::of(StageScene::Presentation, false, true, $onAir, StageSource::host(self::ANNA), $present);
        self::assertSame(StageScene::Presentation, $slide->scene);
        self::assertNull($slide->screen, 'no shared screen off air');
        self::assertSame(StageScene::Results, StageOnAir::of(StageScene::Results, false, false, $onAir, null, $present)->scene);
        self::assertSame(StageScene::Break, StageOnAir::of(StageScene::Break, false, false, $onAir, null, $present)->scene);
    }

    /**
     * Live shows the results and the puzzle cameras whatever the hosts do - their cameras only while on air and there
     */
    public function testLiveStaysWithTheHostsCamerasOnlyOnAir(): void
    {
        $onAir = [StageSource::host(self::ANNA)];

        $live = StageOnAir::of(StageScene::Live, true, false, $onAir, null, [self::ANNA => self::here()]);
        self::assertSame(StageScene::Live, $live->scene);
        self::assertTrue($live->speaker?->isHost(self::ANNA));
        self::assertCount(1, $live->cameras);

        $off = StageOnAir::of(StageScene::Live, false, false, $onAir, null, [self::ANNA => self::here()]);
        self::assertSame(StageScene::Live, $off->scene, 'off air the results and puzzle cameras go on');
        self::assertSame([], $off->cameras);

        $nobody = StageOnAir::of(StageScene::Live, true, false, $onAir, null, []);
        self::assertSame(StageScene::Live, $nobody->scene, 'no host there: no break, the round goes on');
        self::assertSame([], $nobody->cameras);
    }

    public function testAScreenShowsOnlyWhileItsHostShares(): void
    {
        $onAir = [StageSource::host(self::ANNA)];
        $sharing = StageOnAir::of(StageScene::Presentation, true, true, $onAir, StageSource::host(self::BEN), [self::ANNA => self::here(), self::BEN => self::here(screen: true)]);
        self::assertTrue($sharing->screen?->isHost(self::BEN));

        $stopped = StageOnAir::of(StageScene::Presentation, true, true, $onAir, StageSource::host(self::BEN), [self::ANNA => self::here(), self::BEN => self::here()]);
        self::assertNull($stopped->screen);
        self::assertSame(StageScene::Presentation, $stopped->scene, 'the slide shows instead');

        $nothing = StageOnAir::of(StageScene::Presentation, true, false, $onAir, StageSource::host(self::BEN), [self::ANNA => self::here()]);
        self::assertSame(StageScene::Host, $nothing->scene, 'neither screen nor slide: the Host rule');
    }

    public function testReferencesAreTypedAndAnUnknownKindIsSkipped(): void
    {
        $list = StageSource::listFrom([
            ['kind' => 'host', 'id' => strtoupper(self::ANNA)],
            ['kind' => 'participant', 'id' => 'p1'],
            ['kind' => 'camera', 'id' => 'venue-cam-1'],
            ['kind' => 'drone', 'id' => 'x'],
            ['kind' => 'host'],
            'nonsense',
        ]);

        self::assertCount(3, $list);
        self::assertSame(['kind' => 'host', 'id' => self::ANNA], $list[0]->toArray());
        self::assertSame(StageSourceKind::Participant, $list[1]->kind);
        self::assertSame(StageSourceKind::Camera, $list[2]->kind, 'a venue camera is a kind of its own, reserved');
        // A venue camera on air is never taken for a host's page: until it is built it shows nothing, a host's page there does
        self::assertSame(StageScene::Break, StageOnAir::of(StageScene::Host, true, false, [$list[2]], null, [])->scene);
        $shown = StageOnAir::of(StageScene::Host, true, false, [$list[2]], null, [self::BEN => self::here()]);
        self::assertTrue($shown->speaker?->isHost(self::BEN));
    }

    /**
     * @return array{seenMs: int, camera: bool, screen: bool}
     */
    private static function here(bool $camera = true, bool $screen = false): array
    {
        return ['seenMs' => 1, 'camera' => $camera, 'screen' => $screen];
    }
}
