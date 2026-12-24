<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\StageOnAir;
use SpeedPuzzling\Web\Value\StageScene;
use SpeedPuzzling\Web\Value\StageSource;

/**
 * The Stage (A) of a day, derived (venue-parts.md §3 "As built: A0"): joining is going on air, a guest stands without
 * any host, a slide or a screen is the presentation, nobody there = nothing shown - and never "We'll be right back".
 * The Broadcast keeps StageOnAir::of() (StageOnAirTest).
 */
final class StageOnAirForStageTest extends TestCase
{
    private const string ANNA = '018d0000-0000-0000-0000-00000000000a';
    private const string BEN = '018d0000-0000-0000-0000-00000000000b';
    private const string SEAT = '018d0000-0000-0000-0000-0000000000c1';

    public function testAHostWhoJoinedAndIsThereIsOnAirWithoutGoingLive(): void
    {
        $shown = StageOnAir::forStage(false, false, [StageSource::host(self::ANNA)], null, [self::ANNA => self::here()], false);

        self::assertTrue($shown->live);
        self::assertSame(StageScene::Host, $shown->scene, 'the pages of the release before draw the call as the Host scene');
        self::assertSame(StageOnAir::LAYOUT_CALL, $shown->layout);
        self::assertTrue($shown->speaker?->isHost(self::ANNA));
        self::assertFalse($shown->fallback);

        // The microphone alone keeps them there (camera off); neither = gone
        self::assertTrue(StageOnAir::forStage(false, false, [StageSource::host(self::ANNA)], null, [self::ANNA => self::here(camera: false, microphone: true)], false)->live);
        self::assertFalse(StageOnAir::forStage(false, false, [StageSource::host(self::ANNA)], null, [self::ANNA => self::here(camera: false)], false)->live);
    }

    public function testNobodyThereShowsNothingNeverTheBreakAndAHostWhoDidNotJoinIsNotTaken(): void
    {
        $empty = StageOnAir::forStage(false, false, [], null, [], false);
        self::assertFalse($empty->live);
        self::assertNull($empty->scene);
        self::assertSame(StageOnAir::LAYOUT_CALL, $empty->layout);
        self::assertSame([], $empty->cameras);

        // Ben's page is open with a camera, but he did not join: the Broadcast's fall-back is not the Stage's
        $notJoined = StageOnAir::forStage(false, false, [StageSource::host(self::ANNA)], null, [self::BEN => self::here()], false);
        self::assertFalse($notJoined->live);
        self::assertNotSame(StageScene::Break, $notJoined->scene);
        self::assertSame([], $notJoined->cameras);
    }

    public function testAGuestStandsWithoutAnyHost(): void
    {
        $shown = StageOnAir::forStage(false, false, [], null, [], true);

        self::assertTrue($shown->live, 'a guest standing is heard with no host there');
        self::assertSame(StageScene::Host, $shown->scene);
        self::assertNull($shown->speaker);
    }

    public function testTheHostsInTheirOrderAReloadingOneBehindAndNeverASeat(): void
    {
        $onAir = [StageSource::host(self::ANNA), StageSource::seat(self::SEAT), StageSource::host(self::BEN)];
        $shown = StageOnAir::forStage(false, false, $onAir, null, [self::ANNA => self::here(away: true), self::BEN => self::here(), self::SEAT => self::here()], false);

        self::assertSame([self::BEN, self::ANNA], array_map(static fn (StageSource $source): string => $source->id, $shown->cameras));
    }

    public function testASlideOrAScreenIsThePresentation(): void
    {
        $onAir = [StageSource::host(self::ANNA)];

        $slide = StageOnAir::forStage(true, true, $onAir, null, [self::ANNA => self::here()], false);
        self::assertSame(StageScene::Presentation, $slide->scene);
        self::assertSame(StageOnAir::LAYOUT_PRESENTATION, $slide->layout);
        self::assertCount(1, $slide->cameras, 'the cameras stay, small');

        // A slide put on stays on with nobody there; Slide off (not presenting) is the call again
        self::assertSame(StageScene::Presentation, StageOnAir::forStage(true, true, [], null, [], false)->scene);
        self::assertSame(StageOnAir::LAYOUT_CALL, StageOnAir::forStage(false, true, $onAir, null, [self::ANNA => self::here()], false)->layout);

        // A screen only while its host is there and shares
        $screen = StageOnAir::forStage(false, false, $onAir, StageSource::host(self::ANNA), [self::ANNA => self::here(screen: true)], false);
        self::assertSame(StageScene::Presentation, $screen->scene);
        self::assertTrue($screen->screen?->isHost(self::ANNA));
        self::assertNull(StageOnAir::forStage(false, false, $onAir, StageSource::host(self::ANNA), [self::ANNA => self::here()], false)->screen);
    }

    /**
     * @return array{seenMs: int, camera: bool, microphone: bool, screen: bool, away: bool}
     */
    private static function here(bool $camera = true, bool $screen = false, bool $microphone = false, bool $away = false): array
    {
        return ['seenMs' => 1, 'camera' => $camera, 'microphone' => $microphone, 'screen' => $screen, 'away' => $away];
    }
}
