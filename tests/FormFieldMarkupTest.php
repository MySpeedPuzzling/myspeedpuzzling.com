<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * A page that uses our form fields (docs/design-system/forms.md) uses them for all its fields: no name, star or switch
 * written by hand beside them, or the page says " * Required" next to a plain star. Pages move family by family.
 */
final class FormFieldMarkupTest extends TestCase
{
    private const array BY_HAND = [
        '/class="[^"]*(?<![\w-])form-label(?![\w-])/' => 'a name by hand: include form/_label.html.twig',
        '/class="[^"]*(?<![\w-])form-switch(?![\w-])/' => 'a switch by hand: include form/_choice.html.twig with kind: \'switch\'',
        '/<(?:div|fieldset)[^>]*class="[^"]*(?<![\w-])required(?![\w-])/' => 'a wrapper that prints a second star',
    ];

    // Parts of a form that also stand on pages without our fields (moderators): the page says which name it wants
    private const array SHARED = ['event_wizard/_puzzle_search.html.twig', 'puzzle/_code_inputs.html.twig', 'puzzle/_names_editor.html.twig'];

    // Settings that save at once: rows with their switch on the right (docs/design-system/forms.md)
    private const array ROWS_WITH_A_SWITCH = ['push/_settings_macros.html.twig', 'home_feed/_settings_form.html.twig'];

    public function testAPageWithOurFieldsHasNoneByHand(): void
    {
        $problems = [];

        foreach ((new Finder())->files()->in(__DIR__ . '/../templates')->name('*.twig')->notPath('#^form/#') as $file) {
            $content = $file->getContents();

            if (preg_match('#form/(?:fields|_label|_choice)\.html\.twig#', $content) !== 1 || in_array($file->getRelativePathname(), self::SHARED, true)) {
                continue;
            }

            if (in_array($file->getRelativePathname(), self::ROWS_WITH_A_SWITCH, true)) {
                $content = str_replace('form-switch', '', $content);
            }

            foreach (self::BY_HAND as $pattern => $what) {
                if (preg_match($pattern, $content) === 1) {
                    $problems[] = $file->getRelativePathname() . ' has ' . $what;
                }
            }
        }

        self::assertSame([], $problems);
    }

    /**
     * The apps' look of a field is a matter of the styles (.ns-ios, .ns-android), never of a second theme: that one knows no
     * marks and keeps the help beside an error.
     */
    public function testNoFormTakesTheOldThemeInTheApps(): void
    {
        $others = [];

        foreach ((new Finder())->files()->in(__DIR__ . '/../templates')->name('*.twig')->notPath('#^form/#')->contains('bootstrap_5_layout.html.twig') as $file) {
            $others[] = $file->getRelativePathname();
        }

        // Four switches there are lines written by the page
        self::assertSame(['manage_competition_registration.html.twig'], $others);
    }

    /**
     * A new step of a wizard gets our fields too, or one step says " * Required" between those with a plain star.
     */
    public function testEveryStepOfAWizardHasOurFields(): void
    {
        $steps = $without = [];

        foreach ((new Finder())->files()->in([__DIR__ . '/../templates/event_wizard', __DIR__ . '/../templates/league_wizard'])->name('*.twig') as $file) {
            $content = $file->getContents();

            if (str_contains($content, 'form_start(') === false) {
                continue;
            }

            $steps[] = $file->getFilename();

            if (str_contains($content, "{% form_theme form 'form/fields.html.twig' %}") === false) {
                $without[] = basename($file->getPath()) . '/' . $file->getFilename();
            }
        }

        self::assertContains('scoring.html.twig', $steps);
        self::assertSame([], $without);
    }

    /**
     * `flex: 1 1 8rem` of a low window is the main button's width in a row. Under each other it would be its height: a button of 128 px
     * with the keyboard up, twice that with the largest letters.
     */
    public function testTheMainButtonOfAColumnKeepsItsHeightInALowWindow(): void
    {
        $styles = (string) file_get_contents(__DIR__ . '/../assets/styles/components/_field.scss');
        $low = strpos($styles, '@container low-window');
        $column = strpos($styles, "\n.form-end-column.form-end {");

        self::assertIsInt($low);
        self::assertIsInt($column);
        self::assertGreaterThan($low, $column, 'the column comes after the row it corrects');
        self::assertMatchesRegularExpression('/^\n\.form-end-column\.form-end \{(?:(?!\n\}).)*> \.form-end-main \{\s*flex: none;/s', substr($styles, $column));
    }
}
