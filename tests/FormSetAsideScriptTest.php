<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Back to the add form finds what was typed - and only then (assets/form_set_aside.js, `.claude/rules/features/add-form.md`).
 * The real Turbo, Stimulus and the form's own controllers in jsdom (tests/form-set-aside-harness.mjs); the stand-in server
 * gives every fresh form an id of its own, so `id-1` is the form of the first page and any other id a fresh one.
 *
 * @phpstan-type Page array{title: null|string, comment: null|string, id: null|string, token: null|string, uploadToken: null|string, day: null|string, forms: int, startsToday?: string, refusal?: bool}
 */
final class FormSetAsideScriptTest extends TestCase
{
    private const string HARNESS = __DIR__ . '/form-set-aside-harness.mjs';
    // One request, and the history entry it had: "Show all" and the reader's row are remembered under it
    private const array LIST_AGAIN = ['again' => true, 'title' => '/en/player-results', 'added' => 0, 'sameEntry' => true, 'requests' => 1, 'allRows' => true];

    public static function tearDownAfterClass(): void
    {
        ScriptHarnessProcess::stop(self::HARNESS);
    }

    public function testBackFindsTheFormAsItWasWithTheFreshPagesTokens(): void
    {
        $facts = $this->scenario('back');

        self::assertSame('/en/messages', self::page($facts, 'away')['title']);
        self::assertSame(
            ['title' => 'Add', 'comment' => 'typed', 'id' => 'id-1', 'token' => 'token-2', 'uploadToken' => 'upload-2', 'day' => '27.12.2026', 'forms' => 1],
            $facts['back'],
        );
        self::assertSame([], $facts['errors']);

        self::assertSame('typed', self::page($this->scenario('back twice'))['comment']);
    }

    /**
     * A result edited in the window over a list loads the list again (stay_in_place.js): in the same history entry, so one
     * press of Back is the form, and what was typed there is still there
     */
    public function testAResultEditedOnTheWayLeavesTheFormAlone(): void
    {
        $facts = $this->scenario('a result edited on the way');

        self::assertSame(self::LIST_AGAIN, $facts['edited']);
        self::assertSame(['Add', 'typed', 'id-1'], [self::page($facts)['title'], self::page($facts)['comment'], self::page($facts)['id']]);
        self::assertSame(0, $facts['saves']);

        $facts = $this->scenario('saved, then a result edited');
        self::assertSame(self::LIST_AGAIN, $facts['edited']);
        self::assertSame('/en/time-added/1', self::page($facts, 'saved')['title']);
        self::assertSame(1, $facts['saves']);

        $facts = $this->scenario('a result edited in an app');
        self::assertSame(self::LIST_AGAIN, $facts['edited']);
        self::assertSame([], $facts['proposed'], 'no visit for the app to open');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function freshForms(): iterable
    {
        yield 'a form nobody changed' => ['nothing changed'];
        yield 'a form only a script filled in' => ['never touched'];
        yield 'after a save' => ['back after saving'];
        yield 'after a save, from the page of another new form' => ['save and add another'];
        yield 'after a save and an edited result' => ['saved, then a result edited'];
        yield 'left while the save was on its way' => ['left while saving'];
        yield 'left before Save tries again by itself' => ['left before the second try'];
        yield 'another player, membership or release' => ['another mark'];
        yield 'switched off meanwhile' => ['no mark any more'];
        yield 'signed out and in again as the same player' => ['signed out and in again'];
        yield 'signed out from the form' => ['signed out from the form itself'];
        yield 'another account in the app' => ['another account in the app'];
        yield 'another language on the way' => ['another language on the way'];
        yield 'after two hours' => ['after two hours'];
        yield 'a controller that fails when it comes back' => ['a controller that does not survive'];
    }

    #[DataProvider('freshForms')]
    public function testBackShowsAFreshFormAsBefore(string $scenario): void
    {
        $facts = $this->scenario($scenario);

        self::assertSame('Add', self::page($facts)['title']);
        self::assertSame('', self::page($facts)['comment']);
        self::assertNotSame('id-1', self::page($facts)['id']);
        // Its own token: a whole fresh form, never half of the other one
        self::assertSame(str_replace('id-', 'token-', (string) self::page($facts)['id']), self::page($facts)['token']);
        self::assertSame(1, self::page($facts)['forms']);

        // The fresh form is alive: Save works
        if ($scenario === 'a controller that does not survive') {
            self::assertSame(['does not survive it'], $facts['errors']);
            self::assertSame(1, $facts['saves']);
        }
        if ($scenario === 'another mark' || $scenario === 'no mark any more') {
            self::assertSame([], $facts['errors']);
        }
        if ($scenario === 'another language on the way') {
            self::assertSame('', self::page($facts, 'atOnce')['comment']);
        }
        if ($scenario === 'another account in the app') {
            self::assertSame('typed again', self::page($facts, 'same')['comment']);
        }
        // Nothing sends itself a second time after Back
        if (str_starts_with($scenario, 'left')) {
            self::assertSame(1, $facts['saves']);
        }
    }

    public function testAFormThatCameBackIsSavedOnceAndNeverComesBackAfterIt(): void
    {
        $facts = $this->scenario('back after saving a form that came back');

        self::assertSame('Saved', self::page($facts, 'saved')['title']);
        self::assertSame([['id-1', 'typed']], $facts['saves']);
        self::assertSame('', self::page($facts)['comment']);
        self::assertNotSame('id-1', self::page($facts)['id']);
    }

    public function testOpeningTheFormFreshGivesAnEmptyOneAndForgetsTheOther(): void
    {
        $facts = $this->scenario('opened fresh');
        self::assertSame(['', 'id-2'], [self::page($facts, 'fresh')['comment'], self::page($facts, 'fresh')['id']]);
        self::assertSame('', self::page($facts, 'first')['comment']);

        self::assertSame('', self::page($this->scenario('another address'), 'fresh')['comment']);

        $newest = $this->scenario('only the newest');
        self::assertSame('second', self::page($newest, 'second')['comment']);
        self::assertSame('', self::page($newest, 'first')['comment']);
    }

    public function testASaveThatFailedOrWasRefusedKeepsTheForm(): void
    {
        $lost = $this->scenario('lost save');
        self::assertSame(['typed', 'id-1'], [self::page($lost)['comment'], self::page($lost)['id']]);
        // The tap and the one try by itself - none after Back
        self::assertSame(2, $lost['saves']);

        $refused = $this->scenario('refused save');
        self::assertTrue(self::page($refused, 'refused')['refusal'] ?? null);
        self::assertTrue(self::page($refused)['refusal'] ?? null);
        self::assertSame('typed', self::page($refused)['comment']);
        self::assertSame(self::page($refused, 'refused')['id'], self::page($refused)['id']);
    }

    public function testThePageKeepsItsFormUntilTheNextOneIsThere(): void
    {
        self::assertSame(['typed', 1], [self::page($this->scenario('visit that never answers'), 'waiting')['comment'], self::page($this->scenario('visit that never answers'), 'waiting')['forms']]);

        $facts = $this->scenario('offline page');
        self::assertSame('Offline', self::page($facts, 'offline')['title']);
        self::assertSame('typed', self::page($facts)['comment']);
    }

    public function testItIsKeptForTwoHoursAndAnUntouchedDayMovesOverMidnight(): void
    {
        self::assertSame('typed', self::page($this->scenario('within two hours'))['comment']);

        $untouched = self::page($this->scenario('past midnight'));
        self::assertSame(['typed', '28.12.2026', '28.12.2026'], [$untouched['comment'], $untouched['day'], $untouched['startsToday'] ?? null]);

        $evening = $this->scenario('an evening west of the server');
        self::assertSame(['27.12.2026', 'typed', '27.12.2026', '27.12.2026'], [$evening['first'], self::page($evening)['comment'], self::page($evening)['day'], self::page($evening)['startsToday'] ?? null]);

        self::assertSame('20.12.2026', self::page($this->scenario('past midnight with a chosen day'))['day']);
    }

    public function testARenderThatNeverEndedLeavesNothingBehind(): void
    {
        $facts = $this->scenario('a render that never ended');

        self::assertSame([true, true, true], [$facts['listening'], $facts['after'], $facts['plain']]);
        self::assertSame([], $facts['errors']);
        self::assertSame(1, self::page($facts)['forms']);
        self::assertNotNull(self::page($facts)['id']);
    }

    public function testAWindowLeftOpenIsShut(): void
    {
        $facts = $this->scenario('a window left open');

        self::assertSame('typed', self::page($facts)['comment']);
        self::assertFalse($facts['open']);
        self::assertSame('none', $facts['display']);
    }

    public function testThePaceIsAskedAboutOnce(): void
    {
        self::assertSame(['asked' => 1, 'askedAfterYes' => 1, 'saves' => 1, 'title' => 'Saved'], $this->scenario('the pace question'));
    }

    public function testTheCalendarIsBuiltAgainOnTheChosenDay(): void
    {
        $facts = $this->scenario('calendar');

        self::assertSame([1, 0, 1], [$facts['before'], $facts['away'], $facts['calendars']]);
        self::assertSame('20.12.2026', self::page($facts)['day']);
        self::assertSame([20], $facts['chosen']);
        self::assertSame(1, $facts['shown']);
    }

    public function testTheArtistsComeBackInTheirOrder(): void
    {
        $facts = $this->scenario('artists');

        self::assertSame([['a2', 'Second Artist'], ['a1', 'First Artist'], ['new:New One', 'New One']], $facts['sent']);
        self::assertSame(['a2', 'a1', 'new:New One'], $facts['shown']);
    }

    public function testPhotosGoOnUploadingAndAreLetGoWithTheForm(): void
    {
        $facts = $this->scenario('photos');

        self::assertSame(['states' => ['uploading', 'uploading'], 'revoked' => 0], $facts['away']);
        self::assertSame(
            ['same' => true, 'tiles' => 2, 'kept' => 2, 'states' => ['uploading', 'uploading'], 'revoked' => 0, 'added' => 3],
            $facts['after'],
        );
        self::assertSame(['states' => ['aborted', 'aborted'], 'revoked' => 3, 'tiles' => 0], $facts['gone']);
    }

    /**
     * @return array<string, mixed>
     */
    private function scenario(string $name): array
    {
        /** @var array<string, mixed> $facts */
        $facts = ScriptHarnessProcess::run(self::HARNESS, ['scenario' => $name]);

        return $facts;
    }

    /**
     * @param array<string, mixed> $facts
     * @return Page the page shown at that moment of the scenario
     */
    private static function page(array $facts, string $moment = 'back'): array
    {
        /** @var Page $page */
        $page = $facts[$moment];

        return $page;
    }
}
