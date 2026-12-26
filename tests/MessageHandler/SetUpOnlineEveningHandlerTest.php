<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\AutomaticRevealChangedMeanwhile;
use SpeedPuzzling\Web\Message\AddCompetition;
use SpeedPuzzling\Web\Message\AddCompetitionRound;
use SpeedPuzzling\Web\Message\AddPuzzleToCompetitionRound;
use SpeedPuzzling\Web\Message\ChangeRoundPuzzleReveal;
use SpeedPuzzling\Web\Message\EnableOnlineJoin;
use SpeedPuzzling\Web\Message\EnableOnlineRound;
use SpeedPuzzling\Web\Message\PublishCompetition;
use SpeedPuzzling\Web\Message\SaveEventWizardExtras;
use SpeedPuzzling\Web\Message\SetUpOnlineEvening;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardRefusal;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\PuzzleHideMode;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * "An online evening" in one transaction (SetUpOnlineEvening, creation-wizard.md "An online evening"): the same page
 * sent again writes nothing, and a refusal of any part leaves nothing behind.
 */
final class SetUpOnlineEveningHandlerTest extends KernelTestCase
{
    public function testTheSameEveningSentAgainWritesNothing(): void
    {
        self::bootKernel();
        $competitionId = Uuid::uuid7()->toString();
        $startsAt = TestClock::now()->modify('+5 days')->setTime(18, 0);

        self::assertTrue($this->dispatch(self::evening($competitionId, $startsAt, RoundPuzzleReveal::automaticRevealAt($startsAt, RoundPuzzleReveal::DEFAULT_DELAY_MINUTES))));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        // The page's second submit carries the same event id - and new ids for its rounds
        self::assertFalse($this->dispatch(self::evening($competitionId, $startsAt, RoundPuzzleReveal::automaticRevealAt($startsAt, RoundPuzzleReveal::DEFAULT_DELAY_MINUTES))));

        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM competition_round WHERE competition_id = :id', $competitionId));
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM online_round o JOIN competition_round cr ON cr.id = o.round_id WHERE cr.competition_id = :id', $competitionId));
        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM competition WHERE id = :id AND is_draft = false AND online_join_token IS NOT NULL", $competitionId));
    }

    public function testARefusedPartLeavesNothingBehind(): void
    {
        self::bootKernel();
        $competitionId = Uuid::uuid7()->toString();
        $startsAt = TestClock::now()->modify('+5 days')->setTime(18, 0);

        try {
            // The reveal the page "saw" is not the round's: the puzzle is refused, after the event and its round were added
            $this->dispatch(self::evening($competitionId, $startsAt, $startsAt->modify('-1 hour')));
            self::fail('A secret puzzle for another reveal than the round\'s is refused');
        } catch (\Throwable $failure) {
            self::assertNotNull(EventWizardRefusal::find($failure, AutomaticRevealChangedMeanwhile::class), (string) $failure);
        }

        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM competition WHERE id = :id', $competitionId));
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM competition_round WHERE competition_id = :id', $competitionId));
    }

    /**
     * The round keeps the name it was sent with; the mark of a name we made (RoundNames) stays only while it is our text
     */
    public function testANameWeSuggestedIsMarkedAndAChangedOneIsNot(): void
    {
        self::bootKernel();
        $startsAt = TestClock::now()->modify('+5 days')->setTime(18, 0);
        $reveal = RoundPuzzleReveal::automaticRevealAt($startsAt, RoundPuzzleReveal::DEFAULT_DELAY_MINUTES);

        foreach (['Solo' => true, 'Solo by candlelight' => false] as $name => $marked) {
            $competitionId = Uuid::uuid7()->toString();
            self::assertTrue($this->dispatch(self::evening($competitionId, $startsAt, $reveal, $name, GeneratedRoundName::category(RoundCategory::Solo))));

            self::assertSame(1, $this->rows(
                "SELECT COUNT(*) FROM competition_round WHERE competition_id = :id AND name = '{$name}' AND generated_name IS " . ($marked ? 'NOT NULL' : 'NULL'),
                $competitionId,
            ), $name);
        }
    }

    private function dispatch(SetUpOnlineEvening $message): bool
    {
        $stamp = self::getContainer()->get(MessageBusInterface::class)->dispatch($message)->last(HandledStamp::class);
        self::assertNotNull($stamp);
        $result = $stamp->getResult();
        self::assertIsBool($result);

        return $result;
    }

    private function rows(string $sql, string $competitionId): int
    {
        $count = self::getContainer()->get(Connection::class)->fetchOne($sql, ['id' => $competitionId]);
        self::assertIsNumeric($count);

        return (int) $count;
    }

    public static function evening(string $competitionId, DateTimeImmutable $startsAt, DateTimeImmutable $shownAutomaticRevealAt, string $roundName = 'Solo', null|GeneratedRoundName $generatedName = null): SetUpOnlineEvening
    {
        $roundId = Uuid::uuid7();
        $roundPuzzleId = Uuid::uuid7();

        return new SetUpOnlineEvening(
            competitionId: $competitionId,
            competition: new AddCompetition(
                competitionId: Uuid::fromString($competitionId),
                playerId: PlayerFixture::PLAYER_WITH_STRIPE,
                name: 'Thursday Evening',
                shortcut: null,
                description: null,
                link: null,
                registrationLink: null,
                resultsLink: null,
                location: null,
                locationCountryCode: 'us',
                dateFrom: $startsAt->setTime(0, 0),
                dateTo: $startsAt->setTime(0, 0),
                isOnline: true,
                logo: null,
                maintainerIds: [],
                notifyAdmin: false,
                organizationId: OrganizationFixture::ORGANIZATION_RIVERBEND,
                isDraft: true,
            ),
            rounds: [new AddCompetitionRound(
                roundId: $roundId,
                competitionId: $competitionId,
                name: $roundName,
                minutesLimit: 60,
                startsAt: $startsAt,
                timezone: 'America/New_York',
                badgeBackgroundColor: null,
                badgeTextColor: null,
                generatedName: $generatedName,
            )],
            puzzles: [new AddPuzzleToCompetitionRound(
                roundPuzzleId: $roundPuzzleId,
                roundId: $roundId->toString(),
                userId: PlayerFixture::PLAYER_WITH_STRIPE_USER_ID,
                brand: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
                puzzle: PuzzleFixture::PUZZLE_500_01,
                piecesCount: null,
                puzzlePhoto: null,
                eans: EanList::fromInputs([]),
                brandCodes: BrandCodeList::fromInputs([]),
                hideUntilRoundStarts: true,
                shownAutomaticRevealAt: $shownAutomaticRevealAt,
            )],
            reveals: [new ChangeRoundPuzzleReveal(
                roundPuzzleId: $roundPuzzleId->toString(),
                hideMode: PuzzleHideMode::Entirely,
                revealMode: RoundPuzzleReveal::Stopwatch,
                shownAutomaticRevealAt: $shownAutomaticRevealAt,
            )],
            onlineTiming: new SaveEventWizardExtras(
                competitionId: $competitionId,
                enableOnlineRounds: [new EnableOnlineRound($competitionId, $roundId->toString(), PlayerFixture::PLAYER_WITH_STRIPE)],
                onlineCameraMode: null,
                enableOnlineJoin: new EnableOnlineJoin($competitionId),
                onlineConfirmation: OnlineConfirmation::Automatic,
            ),
            publish: new PublishCompetition($competitionId, notifyAdmin: false),
        );
    }
}
