<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\CompetitionDisplay;
use SpeedPuzzling\Web\Exceptions\CompetitionDisplayLimitReached;
use SpeedPuzzling\Web\Exceptions\CompetitionDisplayNotFound;
use SpeedPuzzling\Web\Message\CopyCompetitionDisplayToEvent;
use SpeedPuzzling\Web\Repository\CompetitionDisplayRepository;
use SpeedPuzzling\Web\Results\CopiedCompetitionDisplay;
use SpeedPuzzling\Web\Services\CompetitionToolkit\DisplayDesignSanitizer;
use SpeedPuzzling\Web\Services\CompetitionToolkit\DisplayImages;
use SpeedPuzzling\Web\Tests\CompetitionToolkit\CreatesCompetitionDisplays;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\DisplayFollowMode;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

final class CopyCompetitionDisplayToEventHandlerTest extends KernelTestCase
{
    use CreatesCompetitionDisplays;

    private const string SOURCE = OfficialResultsFixture::COMPETITION_RESULTS_CUP;
    private const string TARGET = OrganizationFixture::EDITION_LANTERN_1;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testTheCopyIsTheOtherEventsOwn(): void
    {
        $sameName = $this->division(self::SOURCE, 'Juniors');
        $targetDivision = $this->division(self::TARGET, 'juniors');
        $onlyThere = $this->division(self::SOURCE, 'Seniors');
        $logo = $this->picture('logo bytes');
        $gone = DisplayImages::PREFIX . self::SOURCE . '/' . Uuid::uuid7()->toString() . '.png';

        $source = $this->source([
            ['type' => 'image', 'props' => ['path' => $logo]],
            ['type' => 'rotator', 'props' => ['images' => [['path' => $logo], ['path' => $gone]]]],
            ['type' => 'leaderboard', 'props' => ['source' => 'live', 'division' => $sameName]],
            ['type' => 'ticker', 'props' => ['source' => 'live', 'division' => $onlyThere], 'hidden' => true],
            ['type' => 'standings', 'props' => ['standingId' => Uuid::uuid7()->toString()]],
            ['type' => 'text', 'props' => ['text' => 'Round 1, 13 January']],
        ], OfficialResultsFixture::ROUND_FINAL);

        [$copied, $copy] = $this->copy($source);

        self::assertSame(self::TARGET, $copy->competition->id->toString());
        self::assertSame($source->name, $copy->name);
        self::assertSame($source->locale, $copy->locale);
        self::assertSame($source->kind, $copy->kind);
        self::assertNotSame($source->token, $copy->token);
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $copy->createdBy?->id->toString());
        // A round of the other event is never followed here
        self::assertSame(DisplayFollowMode::Current, $copy->followMode);
        self::assertNull($copy->pinnedRound);
        self::assertNull($copy->followRoundIds);

        // One picture used twice is one file, the event's own; the lost one is left out
        $path = self::at($copy->design, 'elements.0.props.path');
        self::assertIsString($path);
        self::assertStringStartsWith(DisplayImages::PREFIX . self::TARGET . '/', $path);
        self::assertSame('logo bytes', $this->filesystem()->read($path));
        self::assertSame([['path' => $path]], self::at($copy->design, 'elements.1.props.images'));
        self::assertTrue($this->filesystem()->fileExists($logo));

        self::assertSame($targetDivision, self::at($copy->design, 'elements.2.props.division'));
        self::assertNull(self::at($copy->design, 'elements.3.props.division'));
        self::assertSame('auto', self::at($copy->design, 'elements.4.props.standingId'));

        // Nobody said yes to results before they are published here
        self::assertFalse($copy->usesLiveResults);
        self::assertTrue($copy->usesResults);
        self::assertSame($copy->design, self::getContainer()->get(DisplayDesignSanitizer::class)->normaliseArray($copy->design, self::TARGET));

        self::assertEquals(new CopiedCompetitionDisplay(
            typedTexts: ['Round 1, 13 January'],
            roundLeftBehind: true,
            divisionMissing: true,
            liveResultsOff: true,
            picturesMissing: true,
        ), $copied);
    }

    public function testLiveResultsWithAYesAndANameThatIsTaken(): void
    {
        $source = $this->source([['type' => 'leaderboard', 'props' => ['source' => 'live']]]);
        self::createDisplay(self::TARGET);

        [$copied, $copy] = $this->copy($source, showLiveResults: true);

        self::assertTrue($copy->usesLiveResults);
        self::assertSame('Test display (copy)', $copy->name);
        self::assertFalse($copied->hasSomethingToCheck());
    }

    public function testTheSameFormTwiceMakesOneDisplay(): void
    {
        $source = $this->source([['type' => 'image', 'props' => ['path' => $this->picture('logo bytes')]]]);
        $id = Uuid::uuid7();

        [, $first] = $this->copy($source, $id);
        [$again, $second] = $this->copy($source, $id);

        self::assertSame($first->token, $second->token);
        self::assertFalse($again->hasSomethingToCheck());
        self::assertSame(1, $this->countOfTarget());

        // The id of another event's display is nobody's to take
        $this->expectException(CompetitionDisplayNotFound::class);
        $this->copy($source, $source->id);
    }

    public function testAFullEventTakesNoMoreAndNoPictureIsCopied(): void
    {
        $source = $this->source([['type' => 'image', 'props' => ['path' => $this->picture('logo bytes')]]]);

        for ($i = 0; $i < CompetitionDisplay::MAX_PER_COMPETITION; $i++) {
            self::createDisplay(self::TARGET);
        }

        try {
            $this->copy($source);
            self::fail('A 21st display was added');
        } catch (CompetitionDisplayLimitReached) {
        }

        self::assertSame(CompetitionDisplay::MAX_PER_COMPETITION, $this->countOfTarget());
        self::assertSame([], $this->filesystem()->listContents(DisplayImages::PREFIX . self::TARGET)->toArray());
    }

    /**
     * @param list<array<string, mixed>> $elements
     */
    private function source(array $elements, null|string $pinnedRoundId = null): CompetitionDisplay
    {
        $token = self::createDisplay(self::SOURCE, $elements, $pinnedRoundId);
        $display = self::getContainer()->get(EntityManagerInterface::class)->getRepository(CompetitionDisplay::class)->findOneBy(['token' => $token]);
        assert($display !== null);

        return $display;
    }

    /**
     * @return array{CopiedCompetitionDisplay, CompetitionDisplay}
     */
    private function copy(CompetitionDisplay $source, null|UuidInterface $id = null, bool $showLiveResults = false): array
    {
        $id ??= Uuid::uuid7();
        $copied = self::getContainer()->get(MessageBusInterface::class)->dispatch(new CopyCompetitionDisplayToEvent(
            sourceDisplayId: $source->id->toString(),
            targetCompetitionId: self::TARGET,
            newDisplayId: $id,
            nameWhenTaken: $source->name . ' (copy)',
            showLiveResults: $showLiveResults,
            actorPlayerId: PlayerFixture::PLAYER_WITH_STRIPE,
        ))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(CopiedCompetitionDisplay::class, $copied);

        return [$copied, self::getContainer()->get(CompetitionDisplayRepository::class)->get($id->toString())];
    }

    private function division(string $competitionId, string $name): string
    {
        $id = Uuid::uuid7()->toString();
        self::getContainer()->get(Connection::class)->insert('competition_division', ['id' => $id, 'competition_id' => $competitionId, 'name' => $name, 'position' => 1, 'created_at' => '2026-01-01 10:00:00']);

        return $id;
    }

    private function picture(string $bytes): string
    {
        $path = DisplayImages::PREFIX . self::SOURCE . '/' . Uuid::uuid7()->toString() . '.png';
        $this->filesystem()->write($path, $bytes);

        return $path;
    }

    private function filesystem(): Filesystem
    {
        return self::getContainer()->get(Filesystem::class);
    }

    private function countOfTarget(): int
    {
        $count = self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM competition_display WHERE competition_id = :id', ['id' => self::TARGET]);
        self::assertIsInt($count);

        return $count;
    }
}
