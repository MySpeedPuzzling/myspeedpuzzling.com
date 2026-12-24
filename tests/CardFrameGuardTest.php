<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * A card is white with no line around it (DESIGN.md "The One Box Rule"): a coloured frame or a tinted ground says
 * something only by its colour - and stands here with its reason. Inside a card nothing is boxed again by hand: the shared
 * `.grey-tile` holds things that belong together or an example, a list has a line between its rows, one thing has no box.
 *
 * It reads the classes in the templates: a box drawn in a style file or by a script is not seen here.
 */
final class CardFrameGuardTest extends TestCase
{
    private const string ERROR = 'the red frame of an error';
    private const string NOTICE = 'a message, becomes a notice';

    /** @var array<string, array{int, string}> template => [how many, why it is coloured] */
    private const array COLOURED = [
        'data_import/_answer_said_message.html.twig' => [1, self::NOTICE],
        'data_import/_to_fix_group.html.twig' => [1, self::ERROR],
        'data_import/sheet.html.twig' => [1, self::ERROR],
    ];

    private const string CHOICE = 'an answer to pick: a choice keeps its line';
    private const string TRIAL = 'the free trial offer, decided together with the membership page';
    private const string PICTURE = 'a picture or the place of a missing one';

    /** What an event's visitors see: joining, claiming, a competitor's page - drawn with the event pages */
    private const string EVENT_PAGES = '#^(_event_registration|competition/|competitor_page/)#';

    /** @var array<string, array{int, string}> template => [how many, why it is no grey tile] */
    private const array BOXED = [
        '_feedback_screenshots.html.twig' => [1, self::PICTURE],
        'data_import/_puzzle_tile.html.twig' => [1, self::PICTURE],
        'data_import/add_list.html.twig' => [1, 'a row that is not imported lies flat among the cards'],
        'data_import/guide/_puzzle.html.twig' => [1, self::PICTURE],
        'first_try/_conflicts.html.twig' => [2, self::CHOICE],
        'membership/_free_trial_offer.html.twig' => [1, self::TRIAL],
        'membership/native_store.html.twig' => [1, self::TRIAL],
        'messaging/_system_message_bubble.html.twig' => [1, 'a line of the conversation, not decided yet'],
        'puzzle-report/pending_proposals_modal.html.twig' => [1, self::PICTURE],
        'unlisted_puzzles/_add_to_catalogue_form.html.twig' => [1, 'the white ground of the puzzle in a coral button'],
    ];

    /** @var array<string, int> template => cards that still carry a shadow class: only more than that fails, fewer is welcome */
    private const array SHADOWED = [
        '_copuzzler_picker.html.twig' => 1,
        '_event_claim_card.html.twig' => 1,
        '_event_registration_card.html.twig' => 1,
        '_solving_time_form.html.twig' => 2,
        'copy_photos/page.html.twig' => 1,
        'first_try/_conflicts.html.twig' => 1,
        'hidden_results/_profile_block.html.twig' => 1,
        'hidden_results/change_time.html.twig' => 1,
        'hidden_results/edit.html.twig' => 1,
        'listing_requests/detail.html.twig' => 1,
        'listing_requests/index.html.twig' => 1,
        'marketplace/how_it_works.html.twig' => 7,
        'organization_collection/_lent_off_the_list.html.twig' => 1,
        'organization_collection/attach.html.twig' => 1,
        'organization_collection/manage.html.twig' => 3,
        'participant_claim/page.html.twig' => 1,
        'partner_finder/request_reply.html.twig' => 1,
        'round_results/_puzzle_card.html.twig' => 1,
        'sell-swap/detail.html.twig' => 1,
        'sell-swap/edit_item.html.twig' => 1,
        'sell-swap/edit_settings.html.twig' => 1,
        'sell-swap/history.html.twig' => 1,
    ];

    public function testAPlayersPageHasNoColouredCard(): void
    {
        $this->assertOnlyKnown(
            self::COLOURED,
            self::found(self::colouredCards(...)),
            'A card has no coloured frame and no tinted ground (DESIGN.md "The One Box Rule"): say it in words, with a label or a notice. An error stands in COLOURED with its reason.',
            'COLOURED',
        );
    }

    public function testNothingIsBoxedByHand(): void
    {
        $found = array_filter(
            self::found(self::boxesByHand(...)),
            static fn (string $template): bool => preg_match(self::EVENT_PAGES, $template) !== 1,
            ARRAY_FILTER_USE_KEY,
        );

        $this->assertOnlyKnown(
            self::BOXED,
            $found,
            'No line and no ground of its own around a part of a card (DESIGN.md "The One Box Rule"): class "grey-tile" for things that belong together or an example, a line between the rows of a list, no box around one thing. A choice stands in BOXED with its reason.',
            'BOXED',
        );
    }

    public function testACardHasItsShadowWithoutAClass(): void
    {
        $more = array_filter(
            self::found(self::shadowedCards(...)),
            static fn (int $count, string $template): bool => $count > (self::SHADOWED[$template] ?? 0),
            ARRAY_FILTER_USE_BOTH,
        );

        self::assertSame([], $more, 'Every .card has the site\'s shadow already: leave out shadow, shadow-sm, shadow-lg and shadow-custom. A card inside a card lies flat.');
    }

    public function testItSeesAShadowClassOnACard(): void
    {
        self::assertSame(1, self::shadowedCards('<div class="card shadow-sm mb-3">'));
        self::assertSame(1, self::shadowedCards('<div class="mt-3{{ done ? \' card shadow\' }}">'));
        self::assertSame(1, self::shadowedCards("{{ include('_x.html.twig', {class: 'card card-body shadow-lg'}) }}"));

        self::assertSame(0, self::shadowedCards('<div class="card mb-3">'));
        self::assertSame(0, self::shadowedCards('<div class="card shadow-none">'));
        self::assertSame(0, self::shadowedCards('<div class="card"><span class="fi fi-cz shadow-custom"></span></div>'));
        self::assertSame(0, self::shadowedCards('{# <div class="card shadow"> #}'));
    }

    public function testAButtonHasNoShadow(): void
    {
        $glowing = [];

        foreach (new Finder()->files()->in([__DIR__ . '/../templates', __DIR__ . '/../assets', __DIR__ . '/../src'])->name(['*.twig', '*.scss', '*.js', '*.php'])->contains('/(?<![\w-])btn-shadow(?![\w-])/') as $file) {
            $glowing[] = $file->getRelativePathname();
        }

        self::assertSame([], self::found(self::shadowedButtons(...)), 'Buttons have no shadow (DESIGN.md "The One Box Rule"): leave out shadow, shadow-sm, shadow-lg and shadow-custom. One that floats over a picture, a chart or the camera takes $shadow-disc or $shadow-pill in its own style.');
        self::assertSame([], $glowing, 'Buttons have no shadow (DESIGN.md "The One Box Rule"): the class btn-shadow is gone. Something that floats over the page takes $shadow-pill in its own style.');
    }

    public function testItSeesAShadowClassOnAButton(): void
    {
        self::assertSame(1, self::shadowedButtons('<button class="btn btn-light shadow-sm">'));
        self::assertSame(1, self::shadowedButtons("{{ include('_x.html.twig', {class: 'btn shadow'}) }}"));

        self::assertSame(0, self::shadowedButtons('<button class="btn btn-light">'));
        self::assertSame(0, self::shadowedButtons('<div class="btn-group shadow-sm">'));
    }

    public function testItSeesEveryWayACardWasColoured(): void
    {
        self::assertSame(1, self::colouredCards('<div class="card border-primary shadow-sm">'));
        self::assertSame(1, self::colouredCards('<div class="card mb-3 bg-primary bg-opacity-10">'));
        self::assertSame(1, self::colouredCards('<div class="card{{ done ? \'\' : \' border-warning\' }}">'));
        self::assertSame(1, self::colouredCards('<div class="card h-100" style="background-color: rgba(var(--cz-primary-rgb), 0.1);">'));

        self::assertSame(0, self::colouredCards('<div class="card mb-3 border-0">'));
        self::assertSame(0, self::colouredCards('<div class="card-header border-primary">'));
        self::assertSame(0, self::colouredCards('{# <div class="card border-primary"> #}'));
    }

    public function testItSeesABoxMadeByHand(): void
    {
        self::assertSame(1, self::boxesByHand('<div class="border rounded p-2 mb-2">'));
        self::assertSame(1, self::boxesByHand('<div data-testid="a > b" class="d-flex bg-light rounded-3">'));
        self::assertSame(1, self::boxesByHand('<p class="p-2 rounded-2 bg-faded-primary">'));
        self::assertSame(1, self::boxesByHand('<div class="border rounded p-2 {{ empty ? \'d-none\' }}">'));
        self::assertSame(1, self::boxesByHand('<pre class="bg-secondary rounded">'));
        self::assertSame(1, self::boxesByHand('<div class="card bg-light border-0 mb-3">'));

        self::assertSame(0, self::boxesByHand('<div class="grey-tile p-2">'));
        self::assertSame(0, self::boxesByHand('<div class="border-top rounded">'));
        self::assertSame(0, self::boxesByHand('<img class="border rounded" alt="">'));
        self::assertSame(0, self::boxesByHand('<code class="bg-secondary rounded px-1">'));
        self::assertSame(0, self::boxesByHand('<span class="border rounded-circle">'));
        self::assertSame(0, self::boxesByHand('<div class="card border rounded">'));
        self::assertSame(0, self::boxesByHand('{# <div class="border rounded"> #}'));
    }

    /**
     * @param array<string, array{int, string}> $known
     * @param array<string, int> $found
     */
    private function assertOnlyKnown(array $known, array $found, string $message, string $list): void
    {
        $allowed = array_map(static fn (array $entry): int => $entry[0], $known);

        self::assertSame([], array_diff_assoc($found, $allowed), $message);
        self::assertSame([], array_diff_assoc($allowed, $found), 'Not there any more: take it off ' . $list . '.');
    }

    /**
     * @param callable(string): int $count
     * @return array<string, int> template => how many
     */
    private static function found(callable $count): array
    {
        $found = [];

        foreach (new Finder()->files()->in(__DIR__ . '/../templates')->name('*.html.twig')->sortByName() as $file) {
            $template = $file->getRelativePathname();
            $inTemplate = preg_match(FoldGuardTest::OTHER_PAGES, $template) === 1 ? 0 : $count($file->getContents());

            if ($inTemplate > 0) {
                $found[$template] = $inTemplate;
            }
        }

        return $found;
    }

    /** An element with round corners and a line or a pale ground - not a picture, a button, a field or a word in a sentence */
    private static function boxesByHand(string $template): int
    {
        $markup = (string) preg_replace('/\{#.*?#\}/s', '', $template);
        preg_match_all('/<(?!img|button|input|code|svg)\w+(?:[^<>"]|"[^"]*")*?\sclass="((?:\{\{.*?\}\}|\{%.*?%\}|[^"{])*)"/s', $markup, $elements);

        // .bg-light is white in our theme: a card with it is no grey box, only text with an indent
        $whiteCards = array_filter($elements[1], static fn (string $classes): bool => preg_match('/(?<![\w-])card(?![\w-])/', $classes) === 1
            && preg_match('/(?<![\w-])bg-light(?![\w-])/', $classes) === 1);

        return count($whiteCards) + count(array_filter($elements[1], static fn (string $classes): bool => preg_match('/(?<![\w-])rounded(-[1-4])?(?![\w-])/', $classes) === 1
            && preg_match('/(?<![\w-])(border|bg-(white|body|light|secondary)|bg-faded-\w+|bg-\w+-subtle)(?![\w-])/', $classes) === 1
            && preg_match('/(?<![\w-])(card|btn|badge|alert|form-control|dropdown-menu)(?![\w-])/', $classes) !== 1));
    }

    private static function shadowedCards(string $template): int
    {
        return self::withAShadowClass('card', $template);
    }

    private static function shadowedButtons(string $template): int
    {
        return self::withAShadowClass('btn', $template);
    }

    /** A shadow class beside $class, in class="…" or in a Twig `class: '…'` */
    private static function withAShadowClass(string $class, string $template): int
    {
        $markup = (string) preg_replace('/\{#.*?#\}/s', '', $template);
        preg_match_all('/\sclass="([^"]*)"|(?<![\w-])class: ?\'([^\']*)\'/', $markup, $elements, PREG_SET_ORDER);

        return count(array_filter($elements, static function (array $element) use ($class): bool {
            $classes = ($element[1] ?? '') . ' ' . ($element[2] ?? '');

            return preg_match('/(?<![\w-])' . $class . '(?![\w-])/', $classes) === 1
                && preg_match('/(?<![\w-])shadow(-sm|-lg|-custom)?(?![\w-])/', $classes) === 1;
        }));
    }

    private static function colouredCards(string $template): int
    {
        $markup = (string) preg_replace('/\{#.*?#\}/s', '', $template);
        // class="…" with the Twig parts in it, and the style beside it
        preg_match_all('/class="((?:\{\{.*?\}\}|\{%.*?%\}|[^"{])*)"(?:\s+style="([^"]*)")?/s', $markup, $elements, PREG_SET_ORDER);

        return count(array_filter($elements, static fn (array $element): bool => preg_match('/(?<![\w-])card(?![\w-])/', $element[1]) === 1
            && (preg_match('/(?<![\w-])(border-(primary|secondary|success|warning|danger|info|dark)|bg-opacity-\d+|bg-(primary|success|warning|danger|info)(-subtle)?)(?![\w])/', $element[1]) === 1
                || str_contains($element[2] ?? '', 'background'))));
    }
}
