<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\GoldenFile;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\OwnIcons;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Baseline pin of the competition toolkit (R-review-and-plan.md §2.9, package A5): the public round page of rounds that
 * use no toolkit format (`total`), byte for byte - published official results for a guest and for an entrant who is
 * offered "Add to my profile", a published pair round, and an unpublished round. Pick rounds' per-puzzle chips and
 * per-puzzle "Add to my profile" are opt-in: a `total` round must stay exactly this. The analytics studio link (S4) is
 * the one element every round page gained - cut out before comparing (withoutTheAnalyticsStudioLink()).
 */
final class OfficialRoundResultsGoldenTest extends WebTestCase
{
    use GoldenFile;
    use OverridesFeatureFlagEnv;

    /** As the golden files call it */
    private const string VENDOR_FILE = '/build/vendors-node_modules_hotwired_turbo_dist_turbo_es2017-esm_js-node_modules_symfony_stimulus-br-60558f';

    /** The drawing the language had in the golden files */
    private const string GLOBE = '<circle class="own-icon__tone" cx="12" cy="9.75" r="7"/><path d="M12 16.75v4.25M8.25 21h7.5"/>'
        . '<path class="own-icon__in" d="M5 9.75h14M12 2.75c1.9 1.9 2.75 4.25 2.75 7s-.85 5.1-2.75 7c-1.9-1.9-2.75-4.25-2.75-7s.85-5.1 2.75-7z"/>';

    protected function setUp(): void
    {
        // The entrant is an admin, whose pages carry the dark look, the bar of a phone and its lists down to the keyboard: the files guard the
        // round's content, not the look
        $this->overrideFeatureFlagEnvValue('DARK_MODE', 'nobody');
        $this->overrideFeatureFlagEnvValue('PHONE_BAR_WEB', 'nobody');
        $this->overrideFeatureFlagEnvValue('LISTS_TO_KEYBOARD', 'nobody');
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, null|string, bool}>
     */
    public static function pages(): iterable
    {
        yield 'published, guest' => ['group-a', null, false];
        yield 'published, the entrant offered Add to my profile' => ['group-a', PlayerFixture::PLAYER_ADMIN, false];
        yield 'published pairs, guest' => ['pairs', null, true];
        yield 'unpublished, guest' => ['group-b', null, false];
    }

    #[DataProvider('pages')]
    public function testTheRoundPageOfAnUntouchedRoundIsUnchanged(string $round, null|string $viewer, bool $publishPairs): void
    {
        $browser = self::createClient();

        if ($publishPairs) {
            self::getContainer()->get(Connection::class)->executeStatement(
                'UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
                ['id' => OfficialResultsFixture::ROUND_PAIRS],
            );
        }

        if ($viewer !== null) {
            TestingLogin::asPlayer($browser, $viewer);
        }

        $browser->request('GET', '/en/events/results-cup/results/' . $round);

        self::assertResponseIsSuccessful();
        self::assertMatchesGoldenFile(
            __DIR__ . '/golden/round-results-' . $round . '-' . ($viewer === null ? 'guest' : 'entrant') . '.html',
            self::withTheSitesPartsAsTheyWere(self::withTheEmptyPlaceAsItWas(self::withoutTheAnalyticsStudioLink(self::withoutThePuzzlesCard(self::withoutTheViewersWords((string) $browser->getResponse()->getContent())), $round), $round), $viewer !== null),
            'The round page (' . $round . ')',
        );
    }

    /**
     * The round's puzzle opens its card since 30 December 2026: what its picture and name say for it, and what stands in the card
     * until it is there, are checked and cut out - the rest must still be its golden file byte for byte.
     */
    private static function withoutThePuzzlesCard(string $html): string
    {
        $html = (string) preg_replace('~(<a [^>]*?) data-opens-puzzle-card="/en/puzzle-card/[0-9a-f-]{36}" data-card-name="[^"]*" data-card-facts="[^"]*"(?: data-card-box="[a-z]+")?~', '$1', $html, -1, $links);
        self::assertGreaterThan(0, $links);
        self::assertSame(0, $links % 2, 'Picture and name of each puzzle');
        $html = (string) preg_replace('~<template id="puzzle-card-waiting">.*?</template>\n(?=\s*</section>\s*</main>)~s', '', $html, -1, $waiting);
        self::assertSame(1, $waiting);

        return $html;
    }

    /**
     * Every page's <body> says since 2 January 2027 what the buttons of the picture viewer are called, in the page's language: a
     * screen reader heard them in English (assets/viewer_words.js). That one attribute is checked and cut out - the rest must
     * still be its golden file byte for byte.
     */
    private static function withoutTheViewersWords(string $html): string
    {
        $words = ' data-gallery-texts-value="{&quot;close&quot;:&quot;Close&quot;,&quot;previous&quot;:&quot;Previous photo&quot;,&quot;next&quot;:&quot;Next photo&quot;,&quot;zoom&quot;:&quot;Zoom&quot;,&quot;fullscreen&quot;:&quot;Full screen&quot;}"';
        self::assertSame(1, substr_count($html, 'data-gallery-texts-value'), 'The words of the viewer stand on the page once');
        self::assertSame(1, preg_match('~<body [^>]*>~', $html, $body));
        self::assertStringContainsString($words, $body[0], 'Its five words, on <body>');

        return str_replace($words, '', $html);
    }

    /**
     * The one line every round page gained with the analytics studio (analytics-studio.md §8, S4): the single
     * `[data-analytics-studio-link]` element is checked and cut out - the rest of the page must still be its golden file
     * byte for byte, so the link is the only difference (the files are not regenerated for it).
     */
    private static function withoutTheAnalyticsStudioLink(string $html, string $round): string
    {
        self::assertSame(1, substr_count($html, 'data-analytics-studio-link'), 'One analytics studio link on the round page');

        $element = '~<a class="ev-round-link-quiet" href="([^"]+)" rel="nofollow" data-analytics-studio-link>[^<]+</a>~';
        self::assertSame(1, preg_match($element, $html, $match), 'The link is a single element');
        self::assertSame('/en/events/results-cup/analytics-studio/' . $round, $match[1]);

        return self::stable((string) preg_replace($element, '', $html, 1));
    }

    /**
     * A round without a time says so with an icon since 29 December 2026, never with drawn rows: that place is checked here and the old
     * block put back, so the rest of the page must still be its golden file byte for byte (the files are not regenerated for it).
     */
    private static function withTheEmptyPlaceAsItWas(string $html, string $round): string
    {
        $row = '<div><i></i><span><b></b><b></b></span><em></em></div>';
        $before = '<div class="nothing-here nothing-here--results nothing-here--short" data-testid="nothing-here">' . "\n"
            . '    <div class="nothing-here-rows" aria-hidden="true">' . $row . $row . '</div>';
        $now = '~<div class="nothing-here" data-testid="nothing-here">\n    <div class="nothing-here-icon"><i class="[^"]*\bown-icon\b[^"]*"[^>]*><svg [^>]*>(?:(?!</svg>).)+</svg></i></div>~s';
        $html = (string) preg_replace($now, $before, $html, -1, $places);
        self::assertSame($round === 'group-b' ? 1 : 0, $places, 'Only a round without a time has an empty place');

        return $html;
    }

    /**
     * Four parts of the site around the page since 30 December 2026: its bar shows one's own face as every list does, without
     * a photo the flag and no letter, the closed window about an estimated time has another sentence, scripts find two
     * drawings more, and the language has its own sign. Everything else must still be its golden file byte for byte.
     */
    private static function withTheSitesPartsAsTheyWere(string $html, bool $isSignedIn): string
    {
        $now = '        <span class="lb-avatar-img lb-avatar-flag fi fis fi-cz"></span>';
        $before = '<span class="lb-avatar-img lb-avatar-initial lb-tint-3" aria-hidden="true">A</span>';
        self::assertSame($isSignedIn ? 3 : 0, substr_count($html, $now), 'The phone\'s bar, the computer\'s bar and its menu');

        $html = str_replace($now, $before, $html);
        $html = str_replace('measure it yet. An estimated time has a dashed outline.</p>', 'measure it yet. Estimates have a dashed outline and a question mark.</p>', $html, $sentences);
        self::assertSame($isSignedIn ? 1 : 0, $sentences, 'The window about an estimated time');

        // The hat and glasses for a script that draws the face of a private player: nothing to see
        $html = (string) preg_replace('~<template data-own-icon="private(?:small)?">(?:(?!</template>).)+</template>~s', '', $html, -1, $drawings);
        self::assertSame($isSignedIn ? 2 : 0, $drawings, 'The drawings for the scripts');

        // The computer's bar had the globe for the language until 31 December 2026: only the drawing inside these two <svg> is put
        // back. Until the golden files are made anew, after the online events of February 2027
        $sign = '~((?:<button type="button" class="[^"]*\bdesk-tool--globe\b[^"]*"(?: [\w-]+="[^"]*")*>|<div class="desk-menu-foot(?: desk-menu-foot--moved)?">)<i class="own-icon" aria-hidden="true"><svg [^>]*>)'
            . preg_quote(OwnIcons::DRAWINGS['lang'], '~') . '(?=</svg></i>)~';
        $html = (string) preg_replace($sign, '$1' . self::GLOBE, $html, -1, $signs);
        self::assertSame($isSignedIn ? 1 : 2, $signs, 'The language: a guest\'s button in the bar and the foot of More');

        return $html;
    }

    /**
     * What belongs to the build or the request, not to the page: asset hashes, CSRF tokens, nonces, the moment of rendering.
     */
    private static function stable(string $html): string
    {
        $html = (string) preg_replace('~(/build/[^"\'\s]+?)\.[0-9a-f]{8,20}\.(js|css|svg|png|webp|woff2?)~', '$1.$2', $html);
        // Webpack names the shared vendor file after what is in it: another library in the main script is no change of the page. One more
        // file than before is still seen, for each keeps its place
        $html = (string) preg_replace('~/build/vendors-[\w-]+-[0-9a-f]{6}\.(js|css)~', self::VENDOR_FILE . '.$1', $html);
        $html = (string) preg_replace('~(integrity=")[^"]*(")~', '$1$2', $html);
        $html = (string) preg_replace('~(nonce=")[^"]*(")~', '$1$2', $html);
        $html = (string) preg_replace('~(<meta name="msp-rendered-at" content=")\d+(")~', '$1$2', $html);

        return (string) preg_replace('~((?:_token|csrf[_-]?token|data-csrf[a-z-]*)["\']?\s*(?:value|content|=|:)\s*=?\s*["\'])[^"\']+~i', '$1', $html);
    }
}
