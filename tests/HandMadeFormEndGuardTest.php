<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * The end of a form is `form/_end.html.twig`, two answers to one question stand in `.two-answers`
 * (docs/design-system/forms.md "The end of a form", buttons.md). A filled button that sends with another button beside it,
 * or a Cancel beside a filled link, made by hand somewhere else changes sides and sizes from page to page.
 */
final class HandMadeFormEndGuardTest extends TestCase
{
    private const string SHARED = 'templates/form/_end.html.twig';

    /** Admin pages, and the pages of a competition that runs live or online: they stay as they are for now (docs/TODO.md) */
    private const string OTHER_PAGES = '#^templates/(?:admin|compete|competition_toolkit|guest_registration|league_manage|league_wizard|live_results'
        . '|manage_round_stopwatch|official_results|online_[a-z]+|participant_claim|seating|unofficial_results)[/.]'
        . '|^templates/_event_claim_card\.#';

    /** @var array<string, string> file => why its buttons are not the end of a form */
    private const array KEPT = [
        'templates/_puzzle_selection_bar.html.twig' => 'the bar of chosen puzzles: tools, not an end',
        'templates/data_import/row.html.twig' => 'never both: one row has "Put back", another "Leave out"',
        'templates/event_wizard/_publish.html.twig' => 'the bar of the wizard, the same on each of its steps',
        'templates/event_wizard/link_results.html.twig' => 'the bar of the wizard',
        'templates/event_wizard/past_puzzles.html.twig' => 'the bar of the wizard',
        'templates/event_wizard/series_dates.html.twig' => 'the bar of the wizard',
        'templates/login.html.twig' => 'two ways to sign in, each with a form of its own',
        'templates/membership/_plan_switch.html.twig' => 'a line that says the plan, with a small button at its end',
        'templates/my_data/_selection_bar.html.twig' => 'the bar of chosen rows: tools, not an end',
        'templates/native/confirm_sign_in.html.twig' => 'signing in: one button over the whole width, as on its other pages',
        'templates/result_comments/_edit_form.html.twig' => 'a comment corrected in its place: small buttons under the text',
        'templates/settings/edit_profile.html.twig' => 'the bar that says "Not saved yet" and stays in sight',
    ];

    public function testAFormEndsWithTheSharedPart(): void
    {
        $found = [];
        $root = dirname(__DIR__);

        foreach (new Finder()->files()->in($root . '/templates')->name('*.html.twig')->sortByName() as $file) {
            $path = substr($file->getPathname(), strlen($root) + 1);

            if ($path !== self::SHARED && preg_match(self::OTHER_PAGES, $path) !== 1 && self::endsByHand($file->getContents())) {
                $found[] = $path;
            }
        }

        self::assertSame(
            array_keys(self::KEPT),
            $found,
            'Take form/_end.html.twig for the end of a form and `.two-answers` for two answers to one question; a file that has them now leaves KEPT',
        );
    }

    /** @var array<string, string> file => why its link says Cancel by itself */
    private const array OWN_CANCEL_LINKS = [
        'templates/_registration_actions.html.twig' => '"Cancel registration" of somebody who looks after a pair or team: it opens the question, it is no way back',
        'templates/account_deletion_confirm.html.twig' => '"I changed my mind" is an answer: it stays in the apps',
        'templates/data_import/undo_confirm.html.twig' => '"Keep it as it is" is an answer: it stays in the apps',
        'templates/organizer/_save_bar.html.twig' => 'a bar of its own, it asks page_shows_cancel() like the shared part',
        'templates/result_comments/_edit_form.html.twig' => 'closes the field of one comment, the page stays',
    ];

    /** A Cancel written by hand would show in the apps, where Back is at the top: form/_end.html.twig leaves it out there */
    public function testACancelThatLeadsAwayIsTheSharedOne(): void
    {
        $found = [];
        $root = dirname(__DIR__);

        foreach (new Finder()->files()->in($root . '/templates')->name('*.html.twig')->sortByName() as $file) {
            $path = substr($file->getPathname(), strlen($root) + 1);
            $code = (string) preg_replace('/\{#.*?#\}/s', '', $file->getContents());

            if ($path !== self::SHARED && preg_match(self::OTHER_PAGES, $path) !== 1 && preg_match("~<a\s[^<]*>[^<]*cancel'\|trans~", $code) === 1) {
                $found[] = $path;
            }
        }

        self::assertSame(array_keys(self::OWN_CANCEL_LINKS), $found, 'Give the address to form/_end.html.twig as `cancel`');
    }

    public function testWhatIsFound(): void
    {
        $send = '<button type="submit" class="btn btn-primary">Save</button>';
        $no = '<button type="submit" class="btn btn-outline-secondary">No</button>';
        $cancel = "<a href=\"/\" class=\"btn btn-outline-secondary\">{{ 'forms.cancel'|trans }}</a>";

        self::assertTrue(self::endsByHand('<div class="d-flex">' . $send . $no . '</div>'));
        self::assertTrue(self::endsByHand('<form>' . $send . '</form><form>' . $no . '</form>'));
        self::assertTrue(self::endsByHand('<a href="/" class="btn btn-primary">Become a member</a>' . $cancel));
        self::assertTrue(self::endsByHand('<div class="two-answers"></div>' . $send . $no), 'it stands beside the block, not in it');

        self::assertFalse(self::endsByHand('<div class="two-answers">' . $send . $no . '</div>'));
        self::assertFalse(self::endsByHand($send), 'one button alone');
        self::assertFalse(self::endsByHand('<a href="/" class="btn btn-primary">One</a><a href="/" class="btn btn-outline-primary">Two</a>'), 'two ways on');
        self::assertFalse(self::endsByHand($send . '<button type="button" class="btn-close"></button>'));
        self::assertFalse(self::endsByHand('{# ' . $send . $no . ' #}'));
    }

    private static function endsByHand(string $template): bool
    {
        $code = (string) preg_replace('/\{#.*?#\}/s', '', $template);
        preg_match_all('~<(a|button)\b[^<]*?class="([^"]*)"[^<]*>([^<]*(?:<(?!/\1)[^<]*)*)~', $code, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $buttons = array_values(array_filter($tags, static fn (array $tag): bool => preg_match('/(?<![\w-])btn(?![\w-])/', $tag[2][0]) === 1));

        foreach ($buttons as $i => $main) {
            if (preg_match('/(?<![\w-])btn-primary(?![\w-])/', $main[2][0]) !== 1 || str_contains($main[0][0], 'type="button"')) {
                continue;
            }

            foreach ([$buttons[$i - 1] ?? null, $buttons[$i + 1] ?? null] as $other) {
                if ($other === null || preg_match('/(?<![\w-])btn-(?:primary|icon)(?![\w-])/', $other[2][0]) === 1) {
                    continue;
                }

                [$first, $last] = $main[0][1] < $other[0][1] ? [$main, $other] : [$other, $main];
                $end = $first[0][1] + strlen($first[0][0]);
                $between = substr($code, $end, $last[0][1] - $end);

                // Not beside each other: another part of the page or a field begins between them
                if (strlen($between) > 420 || substr_count($between, '</div>') > 1 || preg_match('~</section>|<h\d|<input type="(?!hidden)~', $between) === 1) {
                    continue;
                }

                $isCancel = preg_match("/cancel'\|trans/", $other[3][0]) === 1;

                if (($main[1][0] === 'button' || $isCancel) && !self::isInTwoAnswers($code, $first[0][1])) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function isInTwoAnswers(string $code, int $button): bool
    {
        $before = substr($code, 0, $button);
        $block = strrpos($before, 'two-answers');

        return $block !== false && preg_match('~</(?:div|form)>~', substr($before, $block)) !== 1;
    }
}
