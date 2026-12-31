<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Nothing turns while something loads (docs/design-system/loading.md): a part of a page and an open list have grey shapes, a button
 * has its ring. The wheels that are left are here with their reason. And a picker that fetches its entries takes the grey rows, or
 * Tom Select draws a wheel of its own.
 */
final class TurningWheelGuardTest extends TestCase
{
    private const array WHEELS = [
        // The camera opens: a picture is coming that has no shape
        'templates/_barcode_scanner_viewfinder.html.twig',
        // As before until March 2027 (docs/TODO.md)
        'templates/compete/_ready_sum.html.twig',
        'templates/online_venue/page.html.twig',
        'templates/participants_sheet/page.html.twig',
        'assets/participants_sheet/preview_dialog.js',
        'assets/controllers/results_desk_controller.js',
        'assets/controllers/results_import_check_controller.js',
        // Its wheel is for the online events' pages alone (assets/waiting_rows.js)
        'assets/controllers/puzzle_search_picker_controller.js',
    ];

    public function testNoNewWheel(): void
    {
        $found = [];

        foreach (new Finder()->files()->in([__DIR__ . '/../templates', __DIR__ . '/../assets'])->name(['*.twig', '*.js']) as $file) {
            if (preg_match('#spinner-(border|grow)#', $file->getContents()) === 1) {
                $found[] = str_replace('\\', '/', substr($file->getPathname(), strlen(__DIR__ . '/../')));
            }
        }

        sort($found);
        $wheels = self::WHEELS;
        sort($wheels);

        self::assertSame($wheels, $found, 'Grey shapes (_loading.html.twig, assets/waiting_rows.js) or a button\'s ring (assets/button_ring.js), never a wheel.');
    }

    public function testEveryPickerThatFetchesHasGreyRows(): void
    {
        $without = [];

        foreach (new Finder()->files()->in(__DIR__ . '/../assets/controllers')->name('*.js') as $file) {
            $script = $file->getContents();

            if (
                preg_match('#new TomSelect\(|autocomplete:pre-connect#', $script) === 1
                && preg_match('#^\s+load: \(query|options\.load = |\.loading(\+\+| = )#m', $script) === 1
                && !str_contains($script, 'showWaitingRows(')
            ) {
                $without[] = $file->getFilename();
            }
        }

        self::assertSame([], $without, 'showWaitingRows() of assets/waiting_rows.js, last before Tom Select starts.');
    }
}
