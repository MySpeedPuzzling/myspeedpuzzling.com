<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The iOS app keeps a composer's field and its button above the keyboard and its accessory bar (device walk 2026-12-12:
 * Post / Save / Answer sat under the bar on a short pushed page) - docs/features/mobile-apps/keyboard.md "Composers
 * under the accessory bar". assets/controllers/native_keyboard_fields_controller.js + assets/native_keyboard_keep.js in
 * jsdom (tests/native-keyboard-keep-harness.mjs: a fake visual viewport, boxes from page positions). Also the comment
 * composer: a tap on Post keeps the field focused, and the posted comment's stream morph keeps that field (real Turbo).
 */
final class NativeKeyboardKeepScriptTest extends TestCase
{
    public function testTheCommentFieldAndPostComeUpAboveTheKeyboard(): void
    {
        $facts = $this->scenario('composer');

        // Field 560-600 on a 675 px page, 362 px left: the field's bottom (Post inside it) to 8 px above the bar
        self::assertSame([246], $facts['scrolls']);
        self::assertSame(313, $facts['roomWithKeyboard'], 'the short page gets the keyboard\'s height to scroll into');
        self::assertSame([246], $facts['scrollsAfterTyping'], 'already in view: typing moves nothing');
        self::assertNull($facts['roomAfterKeyboard'], 'the spacer goes with the keyboard');
    }

    public function testAPostedCommentPushingTheComposerDownIsFollowed(): void
    {
        $facts = $this->scenario('posted');

        self::assertSame([246, 60], $facts['scrolls'], 'the composer moved 60 px down under the bar: up again');
    }

    public function testACommentStreamedInAfterSubmitEndIsFollowedAndNothingFightsIt(): void
    {
        $facts = $this->scenario('posted-late');

        self::assertSame([246, 60], $facts['scrolls'], 'the comment landed after submit-end and pushed the composer 60 px down: up again');
        self::assertSame(0, $facts['scrollIntoViewCalls'], 'the comments controller leaves the iOS app to the keyboard controller');
    }

    public function testTheFieldsTopWinsOverItsButton(): void
    {
        $facts = $this->scenario('answer');
        self::assertIsArray($facts['scrolls']);

        self::assertSame([], $facts['scrolls']['first'], 'field and button above the keyboard: nothing moves');
        self::assertSame([32], $facts['scrolls']['longField'], 'a long field: up only until its top reaches the top of what is left');
    }

    public function testOtherFormsAndWebModalsAreLeftAlone(): void
    {
        $facts = $this->scenario('ignored');

        self::assertSame([], $facts['scrolls']);
        self::assertNull($facts['room']);
    }

    public function testAndroidIsLeftToItsShell(): void
    {
        $facts = $this->scenario('composer', keep: false);

        self::assertSame([], $facts['scrolls'], 'without keep (Android: KeyboardFocus) the controller only does the pickers');
        self::assertNull($facts['roomWithKeyboard']);
    }

    public function testACopyKeptForBackHasNoSpacer(): void
    {
        $facts = $this->scenario('cache');

        self::assertSame(313, $facts['roomBefore']);
        self::assertNull($facts['roomAfter']);
    }

    public function testATapOnPostKeepsTheFieldFocused(): void
    {
        $facts = $this->scenario('post-tap', keep: false);

        self::assertTrue($facts['focusedTapKeepsFocus'], 'the tap does not take the focus off the field (the keyboard stays)');
        self::assertTrue($facts['unfocusedTapUntouched']);
    }

    public function testTheIosAppLetsTheKeyboardCloseOnPost(): void
    {
        $facts = $this->scenario('post-tap');

        self::assertFalse($facts['focusedTapKeepsFocus'], 'iOS app: the tap takes the focus (the keyboard closes, the composer stays in view)');
        self::assertTrue($facts['unfocusedTapUntouched']);
    }

    public function testThePostedCommentsMorphKeepsTheSameFocusedField(): void
    {
        $facts = $this->scenario('morph');

        self::assertTrue($facts['commentAppended']);
        self::assertTrue($facts['sameField'], 'the morph keeps the composer\'s field node');
        self::assertTrue($facts['stillFocused'], 'focus stays in the composer after posting');
        self::assertTrue($facts['emptied']);
    }

    /**
     * @return array<string, mixed>
     */
    private function scenario(string $scenario, bool $keep = true): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/native-keyboard-keep-harness.mjs']);
        $process->setInput(json_encode(['scenario' => $scenario, 'keep' => $keep], JSON_THROW_ON_ERROR));
        $process->setTimeout(90);
        $process->mustRun();

        /** @var array<string, mixed> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $facts;
    }
}
