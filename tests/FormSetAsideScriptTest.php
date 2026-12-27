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
 * @phpstan-type Page array{title: null|string, comment: null|string, id: null|string, token: null|string, uploadToken: null|string, day: null|string, forms: int}
 */
final class FormSetAsideScriptTest extends TestCase
{
    private const string HARNESS = __DIR__ . '/form-set-aside-harness.mjs';

    public static function tearDownAfterClass(): void
    {
        ScriptHarnessProcess::stop(self::HARNESS);
    }

    public function testBackFindsTheFormAsItWasWithTheFreshPagesTokens(): void
    {
        $facts = $this->scenario('back');

        self::assertSame('/en/messages', $facts['away']['title']);
        self::assertSame(
            ['title' => 'Add', 'comment' => 'typed', 'id' => 'id-1', 'token' => 'token-2', 'uploadToken' => 'upload-2', 'day' => '27.12.2026', 'forms' => 1],
            $facts['back'],
        );
        self::assertSame([], $facts['errors']);

        self::assertSame('typed', $this->scenario('back twice')['back']['comment']);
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

        self::assertSame('Add', $facts['back']['title']);
        self::assertSame('', $facts['back']['comment']);
        self::assertNotSame('id-1', $facts['back']['id']);
        // Its own token: a whole fresh form, never half of the other one
        self::assertSame(str_replace('id-', 'token-', (string) $facts['back']['id']), $facts['back']['token']);
        self::assertSame(1, $facts['back']['forms']);

        // The fresh form is alive: Save works
        if ($scenario === 'a controller that does not survive') {
            self::assertSame(['does not survive it'], $facts['errors']);
            self::assertSame(1, $facts['saves']);
        }
        if ($scenario === 'another mark' || $scenario === 'no mark any more') {
            self::assertSame([], $facts['errors']);
        }
        if ($scenario === 'another language on the way') {
            self::assertSame('', $facts['atOnce']['comment']);
        }
        if ($scenario === 'another account in the app') {
            self::assertSame('typed again', $facts['same']['comment']);
        }
        // Nothing sends itself a second time after Back
        if (str_starts_with($scenario, 'left')) {
            self::assertSame(1, $facts['saves']);
        }
    }

    public function testAFormThatCameBackIsSavedOnceAndNeverComesBackAfterIt(): void
    {
        $facts = $this->scenario('back after saving a form that came back');

        self::assertSame('Saved', $facts['saved']['title']);
        self::assertSame([['id-1', 'typed']], $facts['saves']);
        self::assertSame('', $facts['back']['comment']);
        self::assertNotSame('id-1', $facts['back']['id']);
    }

    public function testOpeningTheFormFreshGivesAnEmptyOneAndForgetsTheOther(): void
    {
        $facts = $this->scenario('opened fresh');
        self::assertSame(['', 'id-2'], [$facts['fresh']['comment'], $facts['fresh']['id']]);
        self::assertSame('', $facts['first']['comment']);

        self::assertSame('', $this->scenario('another address')['fresh']['comment']);

        $newest = $this->scenario('only the newest');
        self::assertSame('second', $newest['second']['comment']);
        self::assertSame('', $newest['first']['comment']);
    }

    public function testASaveThatFailedOrWasRefusedKeepsTheForm(): void
    {
        $lost = $this->scenario('lost save');
        self::assertSame(['typed', 'id-1'], [$lost['back']['comment'], $lost['back']['id']]);
        // The tap and the one try by itself - none after Back
        self::assertSame(2, $lost['saves']);

        $refused = $this->scenario('refused save');
        self::assertTrue($refused['refused']['refusal']);
        self::assertTrue($refused['back']['refusal']);
        self::assertSame('typed', $refused['back']['comment']);
        self::assertSame($refused['refused']['id'], $refused['back']['id']);
    }

    public function testThePageKeepsItsFormUntilTheNextOneIsThere(): void
    {
        self::assertSame(['typed', 1], [$this->scenario('visit that never answers')['waiting']['comment'], $this->scenario('visit that never answers')['waiting']['forms']]);

        $facts = $this->scenario('offline page');
        self::assertSame('Offline', $facts['offline']['title']);
        self::assertSame('typed', $facts['back']['comment']);
    }

    public function testItIsKeptForTwoHoursAndAnUntouchedDayMovesOverMidnight(): void
    {
        self::assertSame('typed', $this->scenario('within two hours')['back']['comment']);

        $untouched = $this->scenario('past midnight')['back'];
        self::assertSame(['typed', '28.12.2026', '28.12.2026'], [$untouched['comment'], $untouched['day'], $untouched['startsToday']]);

        self::assertSame('20.12.2026', $this->scenario('past midnight with a chosen day')['back']['day']);
    }

    public function testAWindowLeftOpenIsShut(): void
    {
        $facts = $this->scenario('a window left open');

        self::assertSame('typed', $facts['back']['comment']);
        self::assertFalse($facts['open']);
        self::assertSame('none', $facts['display']);
    }

    public function testThePaceIsAskedAboutOnce(): void
    {
        self::assertSame(['asked' => 1, 'askedAfterYes' => 1, 'saves' => 1, 'title' => 'Saved'], $this->scenario('the pace question'));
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
     * @return array<string, mixed>&array{back: Page, away: array{title: string}, saved: Page, fresh: Page, first: Page, second: Page, same: Page, atOnce: Page, waiting: Page, offline: Page}
     */
    private function scenario(string $name): array
    {
        /** @var array<string, mixed>&array{back: Page, away: array{title: string}, saved: Page, fresh: Page, first: Page, second: Page, same: Page, atOnce: Page, waiting: Page, offline: Page} $facts */
        $facts = ScriptHarnessProcess::run(self::HARNESS, ['scenario' => $name]);

        return $facts;
    }
}
