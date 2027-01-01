<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value\ParticipantNames;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\ParticipantNameOrder;
use SpeedPuzzling\Web\Value\ParticipantNames\ParticipantNamesPreview;
use SpeedPuzzling\Web\Value\ParticipantNames\ParticipantNamesSetting;
use SpeedPuzzling\Web\Value\ParticipantNames\PublicNames;
use SpeedPuzzling\Web\Value\ParticipantNames\ShortenedNames;
use SpeedPuzzling\Web\Value\ParticipantNamesShown;

/**
 * The one rule of shortened names (docs/features/competitions-management/participant-names-privacy.md). Made-up names.
 */
final class ShortenedNamesTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>, ParticipantNameOrder, string, string}>
     */
    public static function provideNames(): iterable
    {
        yield 'first last' => [['Anna Smith'], ParticipantNameOrder::FirstLast, 'Anna Smith', 'Anna S.'];
        yield 'last first' => [['Smith Anna'], ParticipantNameOrder::LastFirst, 'Smith Anna', 'Anna S.'];
        yield 'a comma says the last name, whatever the order' => [['Smith, Anna'], ParticipantNameOrder::FirstLast, 'Smith, Anna', 'Anna S.'];
        yield 'two given names stay' => [['Mary Ann Brown'], ParticipantNameOrder::FirstLast, 'Mary Ann Brown', 'Mary Ann B.'];
        yield 'one word stays as it is' => [['Alex'], ParticipantNameOrder::FirstLast, 'Alex', 'Alex'];
        yield 'extra spaces are tidied' => [['  Anna   Smith '], ParticipantNameOrder::FirstLast, '  Anna   Smith ', 'Anna S.'];
        yield 'an initial stays one letter' => [['Anna S.', 'Anna Smith'], ParticipantNameOrder::FirstLast, 'Anna S.', 'Anna S.'];
        yield 'accented initial' => [['Petr Šťastný'], ParticipantNameOrder::FirstLast, 'Petr Šťastný', 'Petr Š.'];
        yield 'lower-case last name gets a capital' => [['anna smith'], ParticipantNameOrder::FirstLast, 'anna smith', 'anna S.'];
        yield 'a name not in the set still shortens' => [['Anna Smith'], ParticipantNameOrder::FirstLast, 'Ben Jones', 'Ben J.'];
    }

    /**
     * @param list<string> $names
     */
    #[DataProvider('provideNames')]
    public function testShortensToTheFirstNameAndTheLastInitial(array $names, ParticipantNameOrder $order, string $name, string $expected): void
    {
        self::assertSame($expected, new ShortenedNames($names, $order)->shorten($name));
    }

    public function testTwoPeopleWhoWouldLookAlikeGetMoreLettersUntilTheyDiffer(): void
    {
        $names = new ShortenedNames(['Jessica Smith', 'Jessica Scott', 'Jessica Brown', 'Tom Smith'], ParticipantNameOrder::FirstLast);

        self::assertSame('Jessica Sm.', $names->shorten('Jessica Smith'));
        self::assertSame('Jessica Sc.', $names->shorten('Jessica Scott'));
        // Only the people who would collide get more letters
        self::assertSame('Jessica B.', $names->shorten('Jessica Brown'));
        self::assertSame('Tom S.', $names->shorten('Tom Smith'));
    }

    public function testLettersAreAddedAsLongAsNeeded(): void
    {
        $names = new ShortenedNames(['Eva Novak', 'Eva Novotna', 'Eva Nowak'], ParticipantNameOrder::FirstLast);

        self::assertSame('Eva Nova.', $names->shorten('Eva Novak'));
        self::assertSame('Eva Novo.', $names->shorten('Eva Novotna'));
        self::assertSame('Eva Now.', $names->shorten('Eva Nowak'));
    }

    public function testCollisionsIgnoreCaseAndAccents(): void
    {
        $names = new ShortenedNames(['Jana Kral', 'Jana Král', 'Jana Kos'], ParticipantNameOrder::FirstLast);

        // "Kral" and "Král" are the same last name - two people typed alike stay alike
        self::assertSame('Jana Kr.', $names->shorten('Jana Kral'));
        self::assertSame('Jana Kr.', $names->shorten('Jana Král'));
        self::assertSame('Jana Ko.', $names->shorten('Jana Kos'));
    }

    public function testAWholeLastNameIsNeverWrittenOut(): void
    {
        $names = new ShortenedNames(['Lee Smith', 'Lee Smithson'], ParticipantNameOrder::FirstLast);

        self::assertSame('Lee Smit.', $names->shorten('Lee Smith'));
        self::assertNotSame('Lee Smith', $names->shorten('Lee Smithson'));
        self::assertStringEndsWith('.', $names->shorten('Lee Smithson'));
    }

    public function testTheSameNamesGiveTheSameResultWhateverTheirOrder(): void
    {
        $one = new ShortenedNames(['Jessica Smith', 'Jessica Scott'], ParticipantNameOrder::FirstLast);
        $two = new ShortenedNames(['Jessica Scott', 'Jessica Smith'], ParticipantNameOrder::FirstLast);

        self::assertSame($one->shorten('Jessica Smith'), $two->shorten('Jessica Smith'));
        self::assertSame($one->shorten('Jessica Scott'), $two->shorten('Jessica Scott'));
    }

    public function testPublicNamesFullLeavesEverythingAlone(): void
    {
        $names = PublicNames::full('Hidden Puzzler');

        self::assertFalse($names->isShortened());
        self::assertSame('Anna Smith', $names->name('Anna Smith', false));
        self::assertSame('Team of Anna Smith', $names->teamName('Team of Anna Smith', [self::member('Anna Smith')]));
    }

    public function testPublicNamesShortenOnlyTheImportsMadeUpTeamName(): void
    {
        $names = PublicNames::shortened(new ShortenedNames(['Anna Smith'], ParticipantNameOrder::FirstLast), 'Hidden Puzzler');

        self::assertTrue($names->isShortened());
        self::assertSame('Anna S.', $names->name('Anna Smith', false));
        self::assertSame('Team of Anna S.', $names->teamName('Team of Anna Smith', [self::member('Anna Smith')]));
        // The organiser's own words stay
        self::assertSame('Smith & Sons', $names->teamName('Smith & Sons', [self::member('Anna Smith')]));
        self::assertNull($names->teamName(null, []));
    }

    public function testAHiddenPersonIsNamedByNobody(): void
    {
        foreach ([PublicNames::full('Hidden Puzzler'), PublicNames::shortened(new ShortenedNames(['Anna Smith'], ParticipantNameOrder::FirstLast), 'Hidden Puzzler')] as $names) {
            self::assertSame('Hidden Puzzler', $names->name('Max Holm', true));

            $pair = [self::member('Max Holm', isHidden: true), self::member('Anna Smith')];
            // Made up from the hidden one, also from the name they had before a correction
            self::assertNull($names->teamName('Team of Max Holm', $pair));
            self::assertNull($names->teamName('Team of Max Hólm', $pair));
            // Written with their name in it, whatever the order and the accents
            self::assertNull($names->teamName('Anna & Max Holm', $pair));
            self::assertNull($names->teamName('HOLM Max / Smith Anna', $pair));
            // People's own words stay, and so does a name made up from somebody who is shown
            self::assertSame('Mad Max', $names->teamName('Mad Max', $pair));
            self::assertNotNull($names->teamName('Team of Anna Smith', $pair));
            self::assertSame('Mad Max', $names->teamName('Mad Max', [self::member('Max', isHidden: true)]));
            // The deleted name of somebody who is no member any more, without the characters organisers tell people apart by
            self::assertSame('Hidden Puzzler & Anna Smith', $names->teamName('Hidden Puzzler 4F2A & Anna Smith', [self::member('Anna Smith')]));
            self::assertSame('Team of Hidden Puzzler', $names->teamName('Team of Hidden Puzzler 4F2A', [self::member('Anna Smith')]));
        }
    }

    public function testWhenNamesAreShortened(): void
    {
        $endsAt = new DateTimeImmutable('2026-12-06 23:00:00');
        $before = new DateTimeImmutable('2026-12-06 22:59:59');

        self::assertFalse(new ParticipantNamesSetting(null, ParticipantNameOrder::FirstLast, $endsAt)->shortensAt($endsAt));
        self::assertTrue(new ParticipantNamesSetting(ParticipantNamesShown::Shortened, ParticipantNameOrder::FirstLast, $endsAt)->shortensAt($before));

        $afterEvent = new ParticipantNamesSetting(ParticipantNamesShown::ShortenedAfterEvent, ParticipantNameOrder::FirstLast, $endsAt);
        self::assertFalse($afterEvent->shortensAt($before));
        self::assertTrue($afterEvent->shortensAt($endsAt));

        // An event without a date never ends
        self::assertFalse(new ParticipantNamesSetting(ParticipantNamesShown::ShortenedAfterEvent, ParticipantNameOrder::FirstLast, null)->shortensAt($endsAt));
    }

    public function testThePreviewShowsBothOrdersAndPutsTheToldApartNamesFirst(): void
    {
        $preview = ParticipantNamesPreview::of(['Ben Jones', 'Jessica Smith', 'Jessica Scott']);

        self::assertFalse($preview['sample']);
        self::assertSame('Jessica Smith', $preview['rows'][0]['name']);
        self::assertSame('Jessica Sm.', $preview['rows'][0]['firstLast']);
        self::assertSame('Ben Jones', $preview['rows'][2]['name']);
        self::assertSame('Ben J.', $preview['rows'][2]['firstLast']);
        self::assertSame('Jones B.', $preview['rows'][2]['lastFirst']);

        self::assertTrue(ParticipantNamesPreview::of([])['sample']);
    }

    /**
     * @return array{name: string, name_hidden: bool}
     */
    private static function member(string $name, bool $isHidden = false): array
    {
        return ['name' => $name, 'name_hidden' => $isHidden];
    }
}
