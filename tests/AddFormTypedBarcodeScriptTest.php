<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * "Type it" in the add form (docs/features/barcode-scanner/typed-barcode.md): a right number goes the way of a scan, a
 * wrong one nowhere, the field never touches the form - and a code no puzzle has is proposed for the puzzle picked by name.
 */
final class AddFormTypedBarcodeScriptTest extends TestCase
{
    private const string HARNESS = __DIR__ . '/add-form-lists-harness.mjs';
    private const string CODE = '4005556149322';
    private const string WRONG = '4005556149323';
    private const string BRAND = '018d0001-0000-0000-0000-000000000001';
    private const string OTHER_BRAND = '018d0001-0000-0000-0000-000000000002';
    private const string FOUND = '018d0003-0000-0000-0000-000000000001';
    private const string BY_NAME = '018d0003-0000-0000-0000-0000000000aa';
    private const string SUGGESTED = '018d0003-0000-0000-0000-0000000000bb';
    private const string NEW_NAME = 'Dunster, Somerset';

    public static function tearDownAfterClass(): void
    {
        ScriptHarnessProcess::stop(self::HARNESS);
    }

    public function testThirteenRightDigitsAreLookedUpAtOnceAsAScanWouldBe(): void
    {
        [$opened, $partly, $found, $enter] = $this->steps([['click' => '#type-it'], ['type' => '4 005556 1493'], ['type' => '4 005556 149322'], ['enter' => 'usb']], $this->found());

        self::assertTrue($opened['typing']);
        self::assertSame('number', $opened['active']);
        self::assertSame('Start', $opened['hint']);
        self::assertSame([], $partly['lookups']);

        self::assertSame(['/en/puzzle-by-ean-search/' . self::CODE . '?input=typed'], $found['lookups']);
        self::assertSame(self::FOUND, $found['puzzle']);
        self::assertSame('shared-code-found', $found['panel'], '"Not this one?" as after a scan');
        self::assertFalse($found['typing']);
        self::assertSame('', $found['number']);

        // A USB reader's Enter after the digits opens nothing, looks nothing up and saves nothing
        self::assertCount(1, $this->list($enter['lookups']));
        self::assertSame(0, $enter['saves']);
        self::assertSame(0, $enter['formEvents'], "the form's own listeners never hear the field");
    }

    public function testAWrongNumberIsSaidAndGoesNowhere(): void
    {
        [$wrong, $enter, $short, $asked, $long] = $this->steps([
            ['type' => self::WRONG], ['enter' => 'yes'], ['type' => '400555'], ['click' => '#find'], ['type' => self::CODE . '1'],
        ]);

        self::assertSame(['Wrong', true], [$wrong['hint'], $wrong['invalid']]);
        self::assertSame('Wrong', $enter['hint']);
        self::assertSame(['Start', false], [$short['hint'], $short['invalid']], 'still typing');
        self::assertSame(['Length 6', true], [$asked['hint'], $asked['invalid']]);
        self::assertSame('Length 14', $long['hint']);
        self::assertSame([], $long['lookups']);
        self::assertSame('', $long['ean']);
        self::assertSame(0, $long['saves']);
    }

    public function testAShorterCodeWaitsForFind(): void
    {
        [$typed, $asked] = $this->steps([['type' => '625012850605'], ['click' => '#find']], $this->found());

        self::assertSame(['Complete', []], [$typed['hint'], $typed['lookups']]);
        self::assertSame(self::FOUND, $asked['puzzle']);

        [$wrong] = $this->steps([['type' => '625012850606']]);
        self::assertSame(['Start', false], [$wrong['hint'], $wrong['invalid']], 'may be the start of 13 digits');
    }

    public function testTheReadersButtonOpensTheField(): void
    {
        [$scanner, $typing] = $this->steps([['click' => '#scan'], ['click' => '#type-instead']]);

        self::assertTrue($scanner['sheetOpen']);
        self::assertFalse($typing['sheetOpen']);
        self::assertTrue($typing['typing']);
        self::assertSame('number', $typing['active']);
    }

    public function testNoAnswerOffersTheTypedNumberAgain(): void
    {
        [$failed, $again] = $this->steps([['type' => self::CODE], ['click' => '[data-testid="scan-lookup-try-again"]']], [['network' => true], ...$this->found()], errors: 1);

        self::assertIsString($failed['message']);
        self::assertStringContainsString(self::CODE, $failed['message']);
        self::assertSame(self::FOUND, $again['puzzle']);
        self::assertSame(array_fill(0, 2, '/en/puzzle-by-ean-search/' . self::CODE . '?input=typed'), $again['lookups']);
    }

    public function testAnUnknownNumberStaysWithTheNewPuzzle(): void
    {
        [$missed, $changing, $typed, $saved] = $this->steps([
            ['type' => self::CODE], ['click' => '[data-testid="shared-code-changeNumber"]'], ['puzzle' => self::NEW_NAME], ['save' => 'yes'],
        ], $this->missed());

        self::assertSame(self::CODE, $missed['ean']);
        self::assertSame(self::BRAND, $missed['brand']);
        self::assertTrue($missed['newPuzzleShown']);
        self::assertSame([true, self::CODE], [$changing['typing'], $changing['number']]);
        self::assertSame(self::CODE, $typed['ean']);
        self::assertNull($typed['panel']);
        self::assertSame(1, $saved['saves']);
        self::assertSame([], $saved['links']);
    }

    /**
     * For a scan and for a typed number alike
     */
    public function testAnUnknownCodeIsProposedForThePuzzlePickedByName(): void
    {
        foreach (['type', 'scan'] as $how) {
            [$missed, $picked, $cleared, $again, $saved, $twice] = $this->steps([
                [$how => self::CODE], ['puzzle' => self::BY_NAME], ['clear' => 'puzzle'], ['puzzle' => self::BY_NAME], ['save' => 'yes'], ['save' => 'yes'],
            ], $this->missed());

            self::assertIsString($missed['message'], $how);
            self::assertSame(['missed-code-proposed', 'Suggest ' . self::CODE . 'Decline'], [$picked['panel'], $picked['panelText']], $how);
            self::assertNull($picked['message'], 'the question is answered');
            self::assertFalse($picked['newPuzzleShown']);

            self::assertNull($cleared['panel']);
            self::assertIsString($cleared['message'], 'and asked again');
            self::assertSame('missed-code-proposed', $again['panel']);

            self::assertSame(1, $saved['saves'], 'the save goes out as always');
            self::assertSame([['puzzle' => self::BY_NAME, 'ean' => self::CODE, 'proposeOnly' => true]], $saved['links']);
            self::assertCount(1, $this->list($twice['links']));
        }
    }

    public function testTheProposalCanBeTurnedDown(): void
    {
        [, $picked, $declined, $other, $saved] = $this->steps([
            ['type' => self::CODE], ['puzzle' => self::BY_NAME], ['click' => '[data-testid="shared-code-decline"]'], ['puzzle' => self::SUGGESTED], ['save' => 'yes'],
        ], $this->missed());

        self::assertSame('missed-code-proposed', $picked['panel']);
        self::assertSame([null, self::BY_NAME], [$declined['panel'], $declined['puzzle']], 'the puzzle stays');
        self::assertNull($other['panel'], 'nor for the next pick');
        self::assertSame(1, $saved['saves']);
        self::assertSame([], $saved['links']);
    }

    /**
     * Two boxes one after the other: the second one's code says nothing about the first one's puzzle
     */
    public function testThePuzzleOfTheLastCodeNeverGetsTheNextOne(): void
    {
        [$first, $second, , $saved] = $this->steps([['type' => self::CODE], ['type' => '5900511105568'], ['puzzle' => self::BY_NAME], ['save' => 'yes']], [...$this->found(), ...$this->missed()]);

        self::assertSame(self::FOUND, $first['puzzle']);
        self::assertContains($second['puzzle'], [null, '']);
        self::assertNull($second['panel']);
        self::assertIsString($second['message'], '"not found" is said');
        self::assertSame('5900511105568', $second['ean']);
        self::assertTrue($second['newPuzzleShown']);
        self::assertSame([['puzzle' => self::BY_NAME, 'ean' => '5900511105568', 'proposeOnly' => true]], $saved['links']);
    }

    public function testAPuzzleAlreadyChosenStaysAndGetsTheCodeProposed(): void
    {
        // The code's prefix belongs to another brand than the one chosen
        [, $chosen, $missed, $saved] = $this->steps([['brand' => self::OTHER_BRAND], ['puzzle' => self::BY_NAME], ['type' => self::CODE], ['save' => 'yes']], $this->missed());

        self::assertSame(self::BY_NAME, $chosen['puzzle']);
        self::assertSame([self::OTHER_BRAND, self::BY_NAME], [$missed['brand'], $missed['puzzle']]);
        self::assertSame('missed-code-proposed', $missed['panel']);
        self::assertFalse($missed['newPuzzleShown']);
        self::assertNull($missed['message']);
        self::assertSame([['puzzle' => self::BY_NAME, 'ean' => self::CODE, 'proposeOnly' => true]], $saved['links']);
    }

    public function testATypedNameStaysAndGetsTheCode(): void
    {
        [, , $missed] = $this->steps([['brand' => self::OTHER_BRAND], ['puzzle' => self::NEW_NAME], ['type' => self::CODE]], $this->missed());

        self::assertSame([self::OTHER_BRAND, self::NEW_NAME, self::CODE], [$missed['brand'], $missed['puzzle'], $missed['ean']]);
        self::assertTrue($missed['newPuzzleShown']);
        self::assertIsString($missed['message']);
    }

    public function testASuggestedPuzzleKeepsItsOwnLink(): void
    {
        $answers = $this->missed([['id' => self::SUGGESTED, 'name' => 'Suggested', 'brandId' => self::BRAND, 'brandName' => 'Ravensburger', 'piecesCount' => 500, 'imageUrl' => '', 'brandCode' => '14932', 'option' => ['value' => self::SUGGESTED, 'text' => 'Suggested', 'name' => 'Suggested']]]);

        [, $picked, $saved] = $this->steps([['type' => self::CODE], ['suggested' => self::SUGGESTED], ['save' => 'yes']], $answers);
        self::assertSame(self::SUGGESTED, $picked['puzzle']);
        self::assertNull($picked['panel'], 'not said twice, and not two things at once');
        self::assertIsString($picked['message']);
        self::assertSame([['puzzle' => self::SUGGESTED, 'ean' => self::CODE]], $saved['links']);

        // Then another one by name after all
        [, , $other, $saved] = $this->steps([['type' => self::CODE], ['suggested' => self::SUGGESTED], ['puzzle' => self::BY_NAME], ['save' => 'yes']], $answers);
        self::assertSame('missed-code-proposed', $other['panel']);
        self::assertNull($other['message'], '"Picked" is not true any more');
        self::assertSame([['puzzle' => self::BY_NAME, 'ean' => self::CODE, 'proposeOnly' => true]], $saved['links']);
    }

    public function testACodeChangedInTheEanFieldIsNotProposed(): void
    {
        foreach (['', self::WRONG] as $ean) {
            [, , $picked, $saved] = $this->steps([['type' => self::CODE], ['ean' => $ean], ['puzzle' => self::BY_NAME], ['save' => 'yes']], $this->missed());

            self::assertNull($picked['panel']);
            self::assertSame([], $saved['links']);
        }
    }

    public function testAnotherLookupForgetsTheMissedCode(): void
    {
        [, , $found, , $saved] = $this->steps([['type' => self::CODE], ['puzzle' => self::BY_NAME], ['type' => self::CODE], ['puzzle' => self::BY_NAME], ['save' => 'yes']], [...$this->missed(), ...$this->found()]);

        self::assertSame(self::FOUND, $found['puzzle']);
        self::assertSame([['puzzle' => self::BY_NAME, 'ean' => self::CODE, 'alsoOnOtherPuzzles' => true]], $saved['links']);
    }

    /**
     * The kill switch TYPED_BARCODE: a missed scan is forgotten with the pick, as before
     */
    public function testSwitchedOffAMissedScanIsForgottenAsBefore(): void
    {
        [$missed, $picked, $saved] = $this->steps([['scan' => self::CODE], ['puzzle' => self::BY_NAME], ['save' => 'yes']], $this->missed(), switchedOn: false);

        self::assertSame(self::CODE, $missed['ean']);
        self::assertNull($picked['panel']);
        self::assertIsString($picked['message']);
        self::assertSame([], $saved['links']);
        self::assertSame(['/en/puzzle-by-ean-search/' . self::CODE], $saved['lookups']);
    }

    /**
     * @return list<mixed>
     */
    private function list(mixed $value): array
    {
        self::assertIsArray($value);

        return array_values($value);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function found(): array
    {
        return [['status' => 200, 'body' => [
            'puzzles' => [['id' => self::FOUND, 'name' => 'Coffee Delight', 'brandId' => self::BRAND, 'brandName' => 'Ravensburger', 'option' => ['value' => self::FOUND, 'text' => '<div>Coffee Delight</div>', 'name' => 'Coffee Delight', 'piecesCount' => 500]]],
            'brands' => [['id' => self::BRAND, 'name' => 'Ravensburger']],
            'correctedEan' => null,
        ]]];
    }

    /**
     * @param list<array<string, mixed>> $suggestions
     * @return list<array<string, mixed>>
     */
    private function missed(array $suggestions = []): array
    {
        return [['status' => 200, 'body' => ['puzzles' => [], 'brands' => [['id' => self::BRAND, 'name' => 'Ravensburger']], 'correctedEan' => null, 'suggestions' => $suggestions]]];
    }

    /**
     * @param list<array<string, string>> $steps
     * @param list<array<string, mixed>> $answers
     * @return list<array<string, mixed>>
     */
    private function steps(array $steps, array $answers = [], bool $switchedOn = true, int $errors = 0): array
    {
        $facts = ScriptHarnessProcess::run(self::HARNESS, [
            'name' => 'typed barcode',
            'page' => ['scanner' => true, 'sharedCode' => true, 'typed' => $switchedOn],
            'eanAnswers' => $answers,
            'steps' => $steps,
        ]);

        self::assertIsArray($facts);
        self::assertIsArray($facts['consoleErrors']);
        self::assertCount($errors, $facts['consoleErrors'], implode("\n", array_map(static fn (mixed $error): string => is_string($error) ? $error : '', $facts['consoleErrors'])));
        self::assertIsArray($facts['steps']);

        /** @var list<array<string, mixed>> $result */
        $result = $facts['steps'];

        return $result;
    }
}
