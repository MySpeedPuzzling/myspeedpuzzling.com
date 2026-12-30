<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * A small pill that states a fact is one shared part (_label.html.twig, docs/design-system/labels.md). A `badge`, or a
 * class of its own ending with -badge, -pill, -tag or -new, is something else - and stands here with its reason.
 */
final class LabelGuardTest extends TestCase
{
    /** Admin pages, e-mails, and the pages of a competition that runs live: their pills are not decided yet */
    private const string OTHER_PAGES = '#^(
        (admin|analytics_studio|bundles|compete|competition_display|emails|live_results|official_results|online_[a-z]+
        |sandbox|unofficial_results)/
        |components/Admin/
        |_admin_menu_macros\.html\.twig$
    )#x';

    private const string COUNT = 'a number on a button or beside the word it counts';
    private const string EXAMPLE = 'a picture that shows how to do it right: wrong, all right, perfect';
    private const string LEVEL = 'a level of difficulty or skill in its own colour';
    private const string ROUND = 'a round in the colour its organiser chose';

    /** @var array<string, array{int, string}> template => [how many, why it is not a label] */
    private const array NOT_A_LABEL = [
        'borrow_requests/_ask_sheet_chip.html.twig' => [1, 'a chosen puzzle that is moved or taken out'],
        'competition/_round_badge_field.html.twig' => [1, self::ROUND],
        'competitor_page/_round.html.twig' => [4, 'the state of a round, changed by the live page'],
        'gallery/select.html.twig' => [1, self::COUNT],
        'messaging/_conversation_list_item.html.twig' => [1, 'the dot of an unread conversation'],
        'messaging/conversation_detail.html.twig' => [1, self::COUNT],
        'methodology/index.html.twig' => [1, self::LEVEL],
        'moderators/guide.html.twig' => [4, 'examples in the guide'],
        'puzzle/_photo_help.html.twig' => [3, self::EXAMPLE],
        'puzzle_intelligence/_macros.html.twig' => [2, self::LEVEL],
    ];

    /** @var array<string, string> class => what it is */
    private const array OWN_CLASSES = [
        'achievement-cell-new' => 'a new achievement among the medals',
        'add-as-new' => 'the last row of a search, a link to the form for a new puzzle',
        'activity-calendar-pill' => 'a day of the calendar',
        'barcode-scanner-pill' => 'a message over the camera',
        'beta-pill' => 'the organisers\' guide',
        'collection-list-badge' => 'its words are labels, the class only places them',
        'filter-pill' => 'a filter above a list (docs/design-system/filters.md)',
        'gallery-count-badge' => 'a number on a photo',
        'guest-home-pill' => 'the numbers on the first screen of the apps',
        'hf-new' => 'the dot of what is new in the feed',
        'hf-nothing-new' => 'a line of the feed',
        'hf-pill' => 'the button to newer posts of the feed',
        'hf-tag' => 'the event of a post, a link',
        'home-hero-pill' => 'the numbers on the homepage',
        'is-new' => 'marks what the player has not seen yet, no pill',
        'lb-move-new' => 'new on the board, beside the arrows up and down',
        'leaderboards-nav-pill' => 'a button of the boards\' navigation',
        'live-event-pill' => 'the floating link to an event that runs',
        'members-tag' => 'the mark of what members have (members_only/_tag.html.twig)',
        'mng-pill' => 'the pages of an online event keep it until they follow',
        'native-menu-tile-pill' => 'its words are labels, the class only places them',
        'offer-badge' => 'its words are labels, the class only places them',
        'online-stage-badge' => 'a commentator seat\'s on-air state, changed by the live page (as on the Stage and the Broadcast)',
        'page-head-badge' => 'its words are labels, the class only places them',
        'pill' => 'the organisers\' pages',
        'puzzle-offers-badge' => 'a fact in the head of the puzzle page, a link',
        'recap-levelup-pill' => 'the new level after a result',
        'recap-row-badge' => 'a medal after a result',
        'result-pill' => 'what is true about a result (_result_pill.html.twig)',
        'result-row-you-pill' => '"You" in the row of a result',
        'social-identity-badge' => 'the logo of a sign-in',
        'stopwatch-shelf-new' => 'the button for a new stopwatch',
        'unfinished-result-badge' => 'stands where the time stands',
    ];

    public function testAFactIsStatedByTheSharedLabel(): void
    {
        $badges = [];
        $classes = [];

        foreach (new Finder()->files()->in(__DIR__ . '/../templates')->name('*.html.twig')->sortByName() as $file) {
            $template = $file->getRelativePathname();

            if ($template === '_label.html.twig' || preg_match(self::OTHER_PAGES, $template) === 1) {
                continue;
            }

            // A comment may talk about a badge
            $markup = (string) preg_replace('/\{#.*?#\}/s', '', $file->getContents());
            preg_match_all('/\bclass\s*[=:]\s*("[^"]*"|\'[^\']*\')/', $markup, $attributes);

            foreach ($attributes[1] as $attribute) {
                // Not a glyph (`bi-tag`) and not a variable of the template: `badge.value`, `isBigMoment(badge)`
                preg_match_all('/(?<![\w(.-])(?!bi-)((?:\w+-)*(?:badge|pill)|(?:\w+-)+(?:tag|new))(?![\w).-])/', $attribute, $names);

                foreach ($names[1] as $name) {
                    if ($name === 'rounded-pill') {
                        continue;
                    }

                    if ($name === 'badge') {
                        $badges[$template] = ($badges[$template] ?? 0) + 1;
                    } else {
                        $classes[$name] = $template;
                    }
                }
            }
        }

        $allowed = array_map(static fn (array $entry): int => $entry[0], self::NOT_A_LABEL);

        self::assertSame([], array_diff_assoc($badges, $allowed), 'A pill that states a fact is _label.html.twig (docs/design-system/labels.md). Anything else stands in NOT_A_LABEL with its reason.');
        self::assertSame([], array_diff_assoc($allowed, $badges), 'Not there any more: take it off NOT_A_LABEL.');
        self::assertSame([], array_diff_key($classes, self::OWN_CLASSES), 'A pill with a class of its own: _label.html.twig, or OWN_CLASSES with what it is.');
        self::assertSame([], array_diff_key(self::OWN_CLASSES, $classes), 'Not there any more: take it off OWN_CLASSES.');
    }

    /** A row built in PHP renders the shared part too: "live" in the list of events stayed a green box, no template had it */
    public function testPhpBuildsNoPillOfItsOwn(): void
    {
        $found = [];

        foreach (new Finder()->files()->in(__DIR__ . '/../src')->name('*.php')->contains('/class=\\\\?"(?:badge|label-pill)\\b/')->sortByName() as $file) {
            $found[] = $file->getRelativePathname();
        }

        self::assertSame([], $found, 'Render _label.html.twig, as CompetitionChoicesBuilder does');
    }
}
