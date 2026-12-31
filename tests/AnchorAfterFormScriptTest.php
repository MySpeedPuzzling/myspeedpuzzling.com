<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A form that leads to a place on a page (assets/anchor_after_form.js), with the real Turbo: the page is at the place in the
 * first frame that is painted, and only then - never on Back, never by a later link. The server's part, the header that names
 * the place: AnchorAfterFormSubscriberTest.
 */
final class AnchorAfterFormScriptTest extends TestCase
{
    // The place stands at 1218 without a scroll-margin: below the site's bar of 95 px
    private const int PLACE = 1218 - 95 - 12;

    public function testWithoutUsThePageStartsAtItsTop(): void
    {
        self::assertSame(self::page(0), $this->walk('web', 'plain')['form'] ?? null);
    }

    public function testTheFormOpensThePageAtItsPlace(): void
    {
        self::assertSame([
            'form' => self::page(self::PLACE),
            'on' => ['title' => 'Other', 'at' => '/other', 'painted' => 0, 'y' => 0],
            // Left at 300
            'back' => self::page(300),
            'link' => self::page(0),
            // Its own scroll-margin is enough
            'margin' => self::page(2000 - 111),
            'letters' => self::page(1500 - 111),
            // A "Saved" too long to float
            'long' => ['title' => 'Long', 'at' => '/long', 'painted' => self::PLACE, 'y' => self::PLACE],
            'marks' => false,
        ], $this->walk('web'));
    }

    public function testNothingHappensWhereThereIsNothingToGoTo(): void
    {
        self::assertSame([
            'none' => self::page(0),
            'missing' => self::page(0),
            'folded' => self::page(0),
            // "A photo could not be saved" above the content must be read
            'notice' => ['title' => 'Notice', 'at' => '/notice', 'painted' => 0, 'y' => 0],
            // The form with its mistakes (422)
            'mistakes' => ['title' => 'Other', 'at' => '/form', 'painted' => 0, 'y' => 0],
            // The pages of online events, to them and from them
            'toOnline' => ['title' => 'Online', 'at' => '/online', 'painted' => 0, 'y' => 0],
            'fromOnline' => self::page(0),
        ], $this->walk('nothing'));
    }

    /** The app's bar is not on the page, so nothing covers the place - it keeps its distance from it all the same */
    public function testInTheAppThePlaceDoesNotTouchTheBar(): void
    {
        self::assertSame([
            'form' => self::page(1218 - 12),
            // Its own scroll-margin is enough
            'margin' => self::page(1700 - 16),
        ], $this->walk('app'));
    }

    /** Whichever of the scripts that hear of a new page comes first: error_page.js, native_new_page_at_top.js and ours */
    public function testTheIphoneAppsSecondPageStandsThereToo(): void
    {
        foreach (['ios', 'ios-other-order'] as $walk) {
            self::assertSame([
                'on' => self::page(self::PLACE),
                'oldPlace' => self::PLACE,
                'finger' => 600,
                'back0' => self::page(self::PLACE),
                'back3' => self::page(self::PLACE),
                // `first`: the page before it was painted there too
                'back40' => [...self::page(self::PLACE), 'first' => self::PLACE],
                'back113' => [...self::page(self::PLACE), 'first' => self::PLACE],
                // A Back of the player's own, 1.5 s later: where that page was left
                'late' => [...self::page(250), 'first' => self::PLACE],
                'elsewhere' => ['title' => 'Other', 'at' => '/other', 'painted' => 250, 'y' => 250],
                'notice' => ['title' => 'Profile', 'at' => '/notice', 'painted' => 250, 'y' => 250, 'first' => 0],
            ], $this->walk($walk), $walk);
        }
    }

    /** @return array{title: string, at: string, painted: int, y: int} */
    private static function page(int $y): array
    {
        return ['title' => 'Profile', 'at' => '/profile', 'painted' => $y, 'y' => $y];
    }

    /** @return array<mixed> */
    private function walk(string ...$walk): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/anchor-after-form-harness.mjs', ...$walk]);
        $process->mustRun();
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($facts);

        return $facts;
    }
}
